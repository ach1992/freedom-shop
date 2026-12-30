<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/Core.php';
require_once __DIR__.'/../Finance/ServiceEffects.php';
require_once __DIR__.'/../Finance/ServiceDelivery.php';

/** The caller authenticates the customer and commits a new claim first. */
function achbotTrialOfferProvision(mysqli $db,int $userid,int $claimId): array {
    return achbotTrialOfferProvisionWithMode($db,$userid,$claimId,false);
}

/** Recover an authenticated existing claim. Missing effects never authorize CREATE. */
function achbotTrialOfferRecover(mysqli $db,int $userid,int $claimId): array {
    return achbotTrialOfferProvisionWithMode($db,$userid,$claimId,true);
}

function achbotTrialOfferProvisionWithMode(mysqli $db,int $userid,int $claimId,bool $recoveryOnly): array {
    if ($userid<=0 || $claimId<=0) throw new InvalidArgumentException('trial_offer_provision_input');
    achbotEffectRequireAutocommit($db);
    $claim=achbotProviderRow($db,'SELECT c.* FROM trial_claims c JOIN users u
        ON u.id=c.user_row_id AND u.userid=c.userid WHERE c.id=? AND c.userid=?',
        'ii',[$claimId,$userid]);
    if (!$claim) throw new DomainException('trial_offer_provision_owner');
    if ($recoveryOnly) {
        $effect=achbotProviderRow($db,"SELECT id FROM service_effects
            WHERE source_kind='free_trial_offer' AND source_ref=? AND ordinal=1",
            's',['trial_offer:'.$userid.':'.$claimId]);
        if (!$effect) return ['status'=>(int)$claim['dispatch_failed']===1?'failed':'review',
            'effect_id'=>null,'order_id'=>null];
    }
    // Cover preflight as well as reservation: an absent effect is not evidence
    // of failure while a second invocation is still preparing the same claim.
    $lease=achbotDatabaseLockName($db,'trial-offer:'.$claimId);
    $held=achbotProviderRow($db,'SELECT GET_LOCK(?,0) AS acquired','s',[$lease]);
    if (($held['acquired']??null)===null) throw new RuntimeException('trial_offer_lease_unavailable');
    if ((int)$held['acquired']!==1) return ['status'=>'review','effect_id'=>null,'order_id'=>null];
    try {
        return achbotTrialOfferProvisionOwned($db,$userid,$claimId,$recoveryOnly);
    } finally {
        try {achbotProviderRow($db,'SELECT RELEASE_LOCK(?) AS released','s',[$lease]);}
        catch (Throwable $e) {error_log('achbot_trial_offer_lease claim_id='.$claimId.' reason=release_unconfirmed');}
    }
}

/** Called only while holding the database-scoped claim lease. */
function achbotTrialOfferProvisionOwned(mysqli $db,int $userid,int $claimId,bool $recoveryOnly): array {
    $claim=achbotProviderRow($db,'SELECT c.* FROM trial_claims c JOIN users u
        ON u.id=c.user_row_id AND u.userid=c.userid WHERE c.id=? AND c.userid=?',
        'ii',[$claimId,$userid]);
    if (!$claim) throw new DomainException('trial_offer_provision_owner');
    $source='trial_offer:'.$userid.':'.$claimId;
    $status=static function() use ($db,$source,$userid,$claimId): ?array {
        $e=achbotProviderRow($db,'SELECT e.id,e.actor_userid,e.state,e.provider_state,e.order_id,
                o.userid AS order_userid,o.provider_effect_id,d.id AS delivery_id,d.state AS delivery_state
            FROM service_effects e LEFT JOIN orders_list o ON o.id=e.order_id
            LEFT JOIN payment_delivery_intents d ON d.effect_id=e.id AND d.order_id=o.id AND d.user_id=o.userid
            WHERE e.source_kind=? AND e.source_ref=? AND e.ordinal=1',
            'ss',['free_trial_offer',$source]);
        if (!$e) return null;
        if ((int)$e['actor_userid']!==$userid) throw new RuntimeException('trial_offer_effect_owner');
        if ($e['state']==='local_recorded' && $e['provider_state']==='linked' &&
            (int)$e['order_id']>0 && (int)$e['order_userid']===$userid &&
            (int)$e['provider_effect_id']===(int)$e['id'] && (int)$e['delivery_id']>0) {
            try {
                if (!$db->begin_transaction()) throw new RuntimeException('offer_status_begin');
                $user=achbotProviderRow($db,'SELECT id FROM users WHERE userid=? FOR UPDATE','i',[$userid]);
                $claim=achbotProviderRow($db,'SELECT * FROM trial_claims WHERE id=? FOR UPDATE','i',[$claimId]);
                $effect=achbotProviderRow($db,'SELECT * FROM service_effects WHERE id=? FOR UPDATE','i',[(int)$e['id']]);
                $delivery=achbotProviderRow($db,'SELECT * FROM payment_delivery_intents WHERE id=? FOR UPDATE','i',[(int)$e['delivery_id']]);
                if (!$user || !$claim || !$effect || !$delivery ||
                    (int)$claim['user_row_id']!==(int)$user['id'])
                    throw new RuntimeException('offer_status_binding_missing');
                achbotOfferEffectAssertLocked($db,$claim,$effect,$userid);
                if (achbotDeliveryRetainedMarker($delivery)) {
                    require_once __DIR__.'/../Finance/DeliveryRetention.php';
                    $binding=achbotDeliveryRetainedEvidenceLocked($db,$delivery);
                    $expected=['v'=>3,'service_id'=>null,'source_kind'=>'free_trial_offer',
                        'source_ref'=>$source,'ordinal'=>1,'user_id'=>$userid,
                        'effect_id'=>(int)$effect['id'],'order_id'=>(int)$effect['order_id'],
                        'server_id'=>(int)$effect['target_server_id'],
                        'native_operation'=>$effect['operation_id'],'native_target_key'=>$effect['target_key'],
                        'native_request_sha256'=>$effect['request_sha256'],
                        'native_user_id'=>(int)$effect['provider_remote_user_id'],
                        'native_created_at'=>$effect['provider_remote_created_at'],
                        'remark'=>$effect['remote_username'],'expire'=>(int)$effect['requested_expire']];
                    if (!is_array($binding)) throw new RuntimeException('offer_status_receipt_invalid');
                    foreach ($expected as $key=>$value)
                        if (!array_key_exists($key,$binding) || $binding[$key]!==$value)
                            throw new RuntimeException('offer_status_receipt_invalid');
                } else achbotNonpaidDeliveryValidateLocked($db,$delivery);
                if (!$db->commit()) throw new RuntimeException('offer_status_commit_unknown');
                return ['status'=>'completed','effect_id'=>(int)$e['id'],'order_id'=>(int)$e['order_id'],
                    'delivery_state'=>$delivery['state']];
            } catch (Throwable $error) {
                try {$db->rollback();} catch (Throwable $ignored) {}
                error_log('achbot_trial_offer_status effect_id='.(int)$e['id'].' reason=binding_unverified');
            }
        }
        return ['status'=>'review','effect_id'=>(int)$e['id'],'order_id'=>null];
    };
    $existing=$status();
    if ((int)$claim['dispatch_failed']===1) return $existing!==null?
        ['status'=>'review','effect_id'=>$existing['effect_id'],'order_id'=>null]:
        ['status'=>'failed','effect_id'=>null,'order_id'=>null];
    if ($recoveryOnly && $existing===null)
        return ['status'=>'review','effect_id'=>null,'order_id'=>null];
    if (($existing['status']??null)==='completed') return $existing;
    $startedWithoutEffect=$existing===null;
    $beforeCreate=true;
    try {
        $snapshot=json_decode($claim['snapshot'],true,64,JSON_THROW_ON_ERROR);
        if (!is_array($snapshot) || !is_int($snapshot['plan_id']??null) || $snapshot['plan_id']<=0 ||
            !is_int($snapshot['server_id']??null) || $snapshot['server_id']<=0 ||
            !is_int($snapshot['volume_bytes']??null) || $snapshot['volume_bytes']<=0 ||
            !is_int($snapshot['duration_seconds']??null) || $snapshot['duration_seconds']<=0)
            throw new RuntimeException('trial_offer_snapshot_invalid');
        $volume=achbotUnitEncode($snapshot['volume_bytes'],'volume');
        $days=achbotUnitEncode($snapshot['duration_seconds'],'days');
        $serverId=$snapshot['server_id'];$planId=$snapshot['plan_id'];
        $server=achbotProviderRow($db,'SELECT * FROM server_info WHERE id=?','i',[$serverId]);
        $config=achbotProviderRow($db,'SELECT * FROM server_config WHERE id=?','i',[$serverId]);
        if (!$server || !$config) throw new RuntimeException('trial_offer_server_unavailable');
        $botState=$GLOBALS['botState']??null;
        if (!is_array($botState)) throw new RuntimeException('trial_offer_presentation_unavailable');
        if ($existing===null) {
            // Offer confirmation has no manual-name input.
            $naming=$botState;
            if (($naming['remark']??'')==='manual') $naming['remark']='';
            $remark=buildRemark($naming,(string)$server['remark'],'',$userid);
            $beforeCreate=false;
            [$response,$remark,,$effectId]=achbotCreateNonPaymentAccount(
                $db,'free_trial_offer',$source,$userid,1,1,[
                    'user_id'=>$userid,'server_type'=>$config['type'],'server_id'=>$serverId,
                    'plan_id'=>$planId,'remark'=>$remark,'naming_mode'=>(string)($naming['remark']??''),
                    'volume'=>$volume,'days'=>$days]);
        } else {
            $effectId=$existing['effect_id'];
            $effect=achbotProviderRow($db,'SELECT * FROM service_effects WHERE id=?','i',[$effectId]);
            $owner=achbotProviderRow($db,'SELECT id FROM users WHERE id=? AND userid=?','ii',[(int)$claim['user_row_id'],$userid]);
            if (!$effect || !$owner || $effect['order_id']!==null ||
                !in_array($effect['state'],['dispatching','verified'],true))
                throw new RuntimeException('offer_recovery_state_invalid');
            achbotOfferEffectAssertLocked($db,$claim,$effect,$userid);
            $pinned=json_decode((string)$effect['provider_snapshot'],true,64,JSON_THROW_ON_ERROR);
            $adapter=achbotProviderDefinition($pinned['provider']??null);
            if (!$adapter || ($pinned['provider']??null)!==$config['type'] ||
                !isset($adapter['offer_recovery_observe'],$adapter['offer_recovery_apply']))
                throw new RuntimeException('offer_recovery_provider_unavailable');
            $observation=($adapter['offer_recovery_observe'])($db,$effect);
            $response=$observation['response']??null;
            $remark=$effect['remote_username'];
        }
        if (!is_object($response) || ($response->success??false)!==true ||
            (int)($response->expire??0)<=0)
            throw new RuntimeException('trial_offer_create_unconfirmed');
        require_once __DIR__.'/../Subscription/Delivery.php';
        $delivery=achbotNonpaidPurchasePacket($db,$config['type'],$serverId,$config,$botState,
            (string)($GLOBALS['botUsername']??''),(string)($GLOBALS['botUrl']??''),
            $remark,$response,$volume,$days,$userid);
        if (!$db->begin_transaction()) throw new RuntimeException('trial_offer_order_begin');
        try {
            $user=achbotProviderRow($db,'SELECT id,userid,name,username FROM users WHERE id=? AND userid=? FOR UPDATE',
                'ii',[(int)$claim['user_row_id'],$userid]);
            $lockedClaim=achbotProviderRow($db,'SELECT * FROM trial_claims WHERE id=? FOR UPDATE','i',[$claimId]);
            $lockedEffect=achbotProviderRow($db,'SELECT * FROM service_effects WHERE id=? FOR UPDATE','i',[$effectId]);
            if (!$user || !$lockedClaim || !$lockedEffect ||
                (int)$lockedClaim['user_row_id']!==(int)$user['id'] ||
                $lockedClaim['snapshot']!==$claim['snapshot'])
                throw new RuntimeException('trial_offer_owner_changed');
            achbotOfferEffectAssertLocked($db,$lockedClaim,$lockedEffect,$userid);
            if ($remark!==$lockedEffect['remote_username'] ||
                (int)$response->expire!==(int)$lockedEffect['requested_expire'] ||
                ($existing!==null && ($lockedEffect['request_sha256']!==$effect['request_sha256'] ||
                    $lockedEffect['provider_snapshot']!==$effect['provider_snapshot'])))
                throw new RuntimeException('trial_offer_effect_changed');
            if ($lockedEffect['order_id']!==null) {
                $db->rollback();
                return $status()??throw new RuntimeException('trial_offer_completion_missing');
            }
            if ($existing!==null) ($adapter['offer_recovery_apply'])($db,$lockedEffect,$observation);
            elseif ($lockedEffect['state']!=='verified')
                throw new RuntimeException('trial_offer_effect_unverified');
            $orderId=insertOrder($db,$userid,'',$planId,$serverId,$remark,
                generateUID(),(int)$response->expire,$delivery['link'],0,time(),0,true);
            achbotLinkNonPaymentAccountEffect($db,$effectId,$orderId);
            $deliveryId=achbotNonpaidDeliveryInsertLocked($db,$effectId,$orderId,$delivery['packet']);
            require_once __DIR__.'/../Finance/OperationalReports.php';
            $usernameText=!empty($user['username'])?'@'.$user['username']:
                achbotMessage('purchase.trial_provision.text.8c2d826d72');
            $message=achbotMessageHtml('purchase.trial_provision.channel_message.d22e3c7448',[
                'userId'=>$userid,'fullName'=>$user['name']??'---','usernameText'=>$usernameText,
                'remark'=>$remark,'volume'=>achbotUnitLabel($volume,'volume',true),
                'days'=>achbotUnitLabel($days,'days')]);
            $reportRef='trial_offer:'.$effectId;
            $message=\achbotCompose($message, "\n", achbotMessageHtml('operational_reports.service_order',['order'=>$orderId]), "\n",
                achbotMessageHtml('operational_reports.source_reference',['reference'=>$reportRef]));
            achbotOperationalReportStageLocked($db,$reportRef,$userid,0,'operations',$message);
            if (!$db->commit()) throw new RuntimeException('trial_offer_order_commit_unknown');
        } catch (Throwable $e) {
            try {$db->rollback();} catch (Throwable $ignored) {}
            throw $e;
        }
    } catch (Throwable $e) {
        $diagnostic=achbotEffectSafeFailure($e);
        error_log('achbot_trial_offer_provision claim_id='.$claimId.
            ' stage=provision reason='.$diagnostic['reason'].' class='.$diagnostic['class']);
        $existing=$status();
        if ($existing!==null) return $existing;
        // These source-owned exceptions are thrown before reservation commit
        // and before dispatch. SQL/commit errors and arbitrary adapter errors
        // are never converted into proof of non-application.
        $knownPreDispatch=$startedWithoutEffect && ($beforeCreate || in_array($e->getMessage(),[
            'nonpaid_effect_invalid_request','nonpaid_effect_source_binding_invalid',
            'nonpaid_effect_admin_required','nonpaid_effect_target_changed',
            'nonpaid_offering_denied','nonpaid_effect_capacity_insufficient'
        ],true) && ($e instanceof DomainException || get_class($e)===RuntimeException::class));
        if ($knownPreDispatch) {
            try {
                if (!$db->begin_transaction()) throw new RuntimeException('trial_offer_failure_begin');
                $user=achbotProviderRow($db,'SELECT id FROM users WHERE userid=? FOR UPDATE','i',[$userid]);
                $locked=achbotProviderRow($db,'SELECT * FROM trial_claims WHERE id=? FOR UPDATE','i',[$claimId]);
                $effect=achbotProviderRow($db,"SELECT id FROM service_effects
                    WHERE source_kind='free_trial_offer' AND source_ref=? AND ordinal=1 FOR UPDATE",'s',[$source]);
                if (!$user || !$locked || (int)$locked['userid']!==$userid ||
                    (int)$locked['user_row_id']!==(int)$user['id'] ||
                    $locked['snapshot']!==$claim['snapshot'] || $effect)
                    throw new RuntimeException('trial_offer_failure_binding_unconfirmed');
                $q=achbotProviderStatement($db,'UPDATE trial_claims SET dispatch_failed=1 WHERE id=? AND dispatch_failed=0',
                    'i',[$claimId]);
                $changed=$q->affected_rows;$q->close();
                if ($changed!==1 || $db->warning_count) throw new RuntimeException('trial_offer_failure_write_unconfirmed');
                if (!$db->commit()) throw new RuntimeException('trial_offer_failure_commit_unknown');
                return ['status'=>'failed','effect_id'=>null,'order_id'=>null];
            } catch (Throwable $failure) {
                try {$db->rollback();} catch (Throwable $ignored) {}
                error_log('achbot_trial_offer_failure claim_id='.$claimId.' reason=record_unconfirmed');
            }
        }
        return ['status'=>'review','effect_id'=>null,'order_id'=>null];
    }
    try {achbotOperationalReportDispatch($db,$reportRef);} catch (Throwable $e) {
        error_log('achbot_trial_offer_report effect_id='.$effectId.' class='.get_class($e));
    }
    try {achbotServiceDeliveryDispatch($db,$deliveryId);} catch (Throwable $e) {
        error_log('achbot_trial_offer_delivery effect_id='.$effectId.' class='.get_class($e));
    }
    return $status()??throw new RuntimeException('trial_offer_completion_missing');
}
