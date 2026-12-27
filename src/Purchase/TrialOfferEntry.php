<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/TrialOffers.php';
require_once __DIR__.'/../Broadcast/TrialEntry.php';
require_once __DIR__.'/../Telegram/Conversation.php';
require_once __DIR__.'/../../messages/loader.php';

/** The caller owns the transaction, including campaign and offer checks. */
function achbotTrialOfferCampaignLocked(mysqli $db,int $userId,int $offerId,int $broadcastId,int $messageId,int $now): int {
    achbotTrialOfferOwnerLocked($db,$userId);
    $campaign=achbotBroadcastTrialGuard($db,$userId,$broadcastId,$messageId,$offerId,$now,true);
    if ($campaign===null || $campaign<=0) throw new DomainException('trial_campaign_unavailable');
    return $campaign;
}

/** Returns the winning offer, or null if no group offer applies.
 * Unexpected failures are not interpreted as permission to use another offer. */
function achbotTrialOfferSelectLocked(mysqli $db,int $userId,int $now): ?array {
    // Serialize both entry paths on the same customer before any audience locks.
    achbotTrialOfferOwnerLocked($db,$userId);
    achbotTrialOfferGuardLocked($db);
    foreach (achbotTrialOfferList($db) as $offer) {
        if ($offer['status']!=='open' || ($offer['starts_at']!==null && $now<(int)$offer['starts_at']) ||
            ($offer['ends_at']!==null && $now>=(int)$offer['ends_at'])) continue;
        // QuoteLocked can report a pending allowance before checking group
        // membership. Do not surface another group's pending state here.
        $group=achbotSegmentRead($db,(int)$offer['group_id'],$now,true);
        if (!$group) continue;
        $available=true;
        foreach ($group['dependencies']??[] as $dependency)
            if ($dependency['revision']===null) $available=false;
        if (!$available) continue;
        if (!achbotAudienceMatches($db,$userId,$group['definition'],$now,true)) continue;
        try {
            return achbotTrialOfferQuoteLocked($db,$userId,(int)$offer['id'],
                (int)$offer['current_round'],(string)$offer['revision'],$now);
        } catch (DomainException $e) {
            if (!in_array($e->getMessage(),['trial_claim_unavailable','trial_claim_not_member',
                'trial_claim_not_first','trial_claim_not_previous','trial_claim_plan_unavailable',
                'trial_claim_group_unavailable','trial_claim_higher_priority'],true)) throw $e;
        }
    }
    return null;
}

/** Execute a read or admission atomically without committing a caller's transaction. */
function achbotTrialOfferEntryTransaction(mysqli $db,callable $operation): mixed {
    $active=(int)achbotProviderRow($db,'SELECT @@in_transaction AS active')['active']===1;
    if (!$active && !$db->begin_transaction()) throw new RuntimeException('trial_entry_begin');
    try {
        $result=$operation();
        if (!$active && !$db->commit()) throw new RuntimeException('trial_entry_commit_unknown');
        return $result;
    } catch (Throwable $e) {
        if (!$active) try {$db->rollback();} catch (Throwable $ignored) {}
        throw $e;
    }
}

/** Entry point for campaign integrations. A campaign never grants membership. */
function achbotTrialOfferCampaignEntry(mysqli $db,int $userId,int $offerId,int $broadcastId,int $messageId): array {
    return achbotTrialOfferEntryTransaction($db,static function() use ($db,$userId,$offerId,$broadcastId,$messageId): array {
        $now=time();
        $campaign=achbotTrialOfferCampaignLocked($db,$userId,$offerId,$broadcastId,$messageId,$now);
        $quote=achbotTrialOfferSelectLocked($db,$userId,$now);
        if (!$quote || $quote['offer_id']!==$offerId) throw new DomainException('trial_claim_unavailable');
        return ['quote'=>$quote,'campaign_id'=>$campaign];
    });
}

function achbotTrialOfferEntryToken(array $quote,int $userId,int $broadcastId,int $messageId,int $campaignId): string {
    return substr(hash('sha256',json_encode([$userId,$broadcastId,$messageId,$campaignId,$quote],
        JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)),0,32);
}

/** Match only the original displayed quote, never a mutable current offer.
 * Campaign authorization is checked separately before this read. */
function achbotTrialOfferEntryExistingLocked(mysqli $db,array $user,int $offerId,int $broadcastId,int $messageId,int $campaignId,string $token): ?array {
    $q=achbotProviderStatement($db,'SELECT * FROM trial_claims WHERE offer_id=? AND userid=? AND user_row_id=? FOR UPDATE',
        'iii',[$offerId,(int)$user['userid'],(int)$user['id']]);
    try {$claims=$q->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$q->close();}
    foreach ($claims as $claim) {
        $quote=json_decode((string)$claim['snapshot'],true,64,JSON_THROW_ON_ERROR);
        if (!is_array($quote) || ($quote['offer_id']??null)!==$offerId ||
            ($quote['round']??null)!==(int)$claim['round_no'])
            throw new RuntimeException('trial_claim_snapshot_invalid');
        unset($quote['campaign_id']);
        if (hash_equals(achbotTrialOfferEntryToken($quote,(int)$user['userid'],$broadcastId,$messageId,$campaignId),$token))
            return ['created'=>false,'claim'=>$claim];
    }
    return null;
}

/** Existing claims are read back first; fresh admission rechecks mutable facts. */
function achbotTrialOfferEntryClaim(mysqli $db,int $userId,int $offerId,int $broadcastId,int $messageId,string $token): array {
    return achbotTrialOfferEntryTransaction($db,static function() use ($db,$userId,$offerId,$broadcastId,$messageId,$token): array {
        $now=time();
        if (($broadcastId===0)!==($messageId===0) || $broadcastId<0 || $messageId<0)
            throw new DomainException('trial_campaign_unavailable');
        $user=achbotTrialOfferOwnerLocked($db,$userId);
        $campaignId=$broadcastId>0?achbotTrialOfferCampaignLocked($db,$userId,$offerId,$broadcastId,$messageId,$now):0;
        $existing=achbotTrialOfferEntryExistingLocked($db,$user,$offerId,$broadcastId,$messageId,$campaignId,$token);
        if ($existing!==null) return $existing;
        $quote=achbotTrialOfferSelectLocked($db,$userId,$now);
        if (!$quote || $quote['offer_id']!==$offerId ||
            !hash_equals(achbotTrialOfferEntryToken($quote,$userId,$broadcastId,$messageId,$campaignId),$token))
            throw new DomainException('trial_claim_terms_changed');
        // A new view of edited terms must not impersonate the original
        // confirmation of an already admitted round.
        if (achbotProviderRow($db,'SELECT id FROM trial_claims WHERE offer_id=? AND round_no=? AND userid=? FOR UPDATE',
            'iii',[$offerId,$quote['round'],$userId]))
            throw new DomainException('trial_claim_terms_changed');
        return achbotTrialOfferClaimLocked($db,$userId,$offerId,$quote['round'],$quote['offer_revision'],
            $quote['group']['revision'],$quote['duration_seconds'],$now,$campaignId);
    });
}

/** Observe local completion evidence only. Never invoke provisioning/recovery. */
function achbotTrialOfferEntryStatus(mysqli $db,int $userId,int $claimId): string {
    require_once __DIR__.'/../Finance/ServiceEffects.php';
    require_once __DIR__.'/../Finance/ServiceDelivery.php';
    return achbotTrialOfferEntryTransaction($db,static function() use ($db,$userId,$claimId): string {
        $user=achbotTrialOfferOwnerLocked($db,$userId);
        $claim=achbotProviderRow($db,'SELECT * FROM trial_claims WHERE id=? AND userid=? AND user_row_id=? FOR UPDATE',
            'iii',[$claimId,$userId,(int)$user['id']]);
        if (!$claim) throw new DomainException('trial_claim_owner_unavailable');
        $source='trial_offer:'.$userId.':'.$claimId;
        $effect=achbotProviderRow($db,"SELECT * FROM service_effects WHERE source_kind='free_trial_offer'
            AND source_ref=? AND ordinal=1 FOR UPDATE",'s',[$source]);
        if (!$effect || $effect['state']!=='local_recorded' || $effect['provider_state']!=='linked' ||
            (int)$effect['order_id']<=0) return 'review';
        achbotOfferEffectAssertLocked($db,$claim,$effect,$userId);
        $order=achbotProviderRow($db,'SELECT * FROM orders_list WHERE id=? AND userid=? AND provider_effect_id=? FOR UPDATE',
            'iii',[(int)$effect['order_id'],$userId,(int)$effect['id']]);
        $delivery=achbotProviderRow($db,'SELECT * FROM payment_delivery_intents WHERE effect_id=? AND order_id=? AND user_id=? FOR UPDATE',
            'iii',[(int)$effect['id'],(int)$effect['order_id'],$userId]);
        if (!$order || !$delivery) return 'review';
        if (achbotDeliveryRetainedMarker($delivery)) {
            require_once __DIR__.'/../Finance/DeliveryRetention.php';
            $binding=achbotDeliveryRetainedEvidenceLocked($db,$delivery);
            $expected=['v'=>3,'service_id'=>null,'source_kind'=>'free_trial_offer',
                'source_ref'=>$source,'ordinal'=>1,'user_id'=>$userId,'effect_id'=>(int)$effect['id'],
                'order_id'=>(int)$effect['order_id'],'server_id'=>(int)$effect['target_server_id'],
                'native_operation'=>$effect['operation_id'],'native_target_key'=>$effect['target_key'],
                'native_request_sha256'=>$effect['request_sha256'],
                'native_user_id'=>(int)$effect['provider_remote_user_id'],
                'native_created_at'=>$effect['provider_remote_created_at'],
                'remark'=>$effect['remote_username'],'expire'=>(int)$effect['requested_expire']];
            if (!is_array($binding)) return 'review';
            foreach ($expected as $key=>$value)
                if (!array_key_exists($key,$binding) || $binding[$key]!==$value) return 'review';
        } else achbotNonpaidDeliveryValidateLocked($db,$delivery);
        return 'completed';
    });
}

function achbotTrialOfferEntryView(array $quote,int $userId,int $broadcastId=0,int $messageId=0,int $campaignId=0): array {
    $deadline=$quote['ends_at']===null?achbotMessage('trial_offer.no_deadline'):
        (new DateTimeImmutable('@'.$quote['ends_at']))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i:s').' (Asia/Tehran)';
    $body=achbotMessageHtml('trial_offer.terms',[
        'name'=>$quote['name'],
        'volume'=>achbotUnitLabel(achbotUnitEncode($quote['volume_bytes'],'volume'),'volume',true),
        'duration'=>achbotUnitLabel(achbotUnitEncode($quote['duration_seconds'],'days'),'days'),
        'deadline'=>$deadline]);
    // These three identities are stored in signed INT columns; base36 keeps
    // their full range and the complete token within Telegram's 64-byte limit.
    $action='toC_'.base_convert((string)$quote['offer_id'],10,36).'_'.
        base_convert((string)$broadcastId,10,36).'_'.base_convert((string)$messageId,10,36).'_'.
        achbotTrialOfferEntryToken($quote,$userId,$broadcastId,$messageId,$campaignId);
    if (strlen($action)>64) throw new RuntimeException('trial_entry_callback_too_long');
    return [$body,json_encode(['inline_keyboard'=>[
        [['text'=>achbotMessage('trial_offer.confirm'),'callback_data'=>$action]],
        [['text'=>achbotMessage('legacy_buttons.back_to_main'),'callback_data'=>'navHome']]
    ]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
}

/** Customer callbacks, always authenticated against the actual bot message. */
function achbotTrialOfferHandle(mysqli $db,int $userId,$update,int $messageId): bool {
    $data=$update->callback_query->data??null;
    if (!is_string($data) || !($data==='trialOffer' ||
        preg_match('/\AtoE_[0-9]+_[0-9]+\z/D',$data) ||
        preg_match('/\AtoC_([1-9a-z][0-9a-z]{0,6})_(0|[1-9a-z][0-9a-z]{0,6})_(0|[1-9a-z][0-9a-z]{0,6})_([0-9a-f]{32})\z/D',$data,$confirm))) return false;
    if (!achbotWebhookIngressAuthenticated() ||
        !\AchBot\Telegram\Conversation\verifiedCallback($update,$userId,$messageId)) return true;
    $admitted=false;
    try {
        if (isset($confirm) && $confirm) {
            $claim=achbotTrialOfferEntryClaim($db,$userId,(int)base_convert($confirm[1],36,10),
                (int)base_convert($confirm[2],36,10),(int)base_convert($confirm[3],36,10),$confirm[4]);
            $admitted=true;
            // A retry is observation only, including when no effect was
            // recorded. Never turn missing evidence into another dispatch.
            if (!$claim['created']) {
                $status=achbotTrialOfferEntryStatus($db,$userId,(int)$claim['claim']['id']);
                alert(achbotMessage('trial_offer.'.$status),true);
                return true;
            }
            require_once __DIR__.'/TrialOfferProvision.php';
            $result=achbotTrialOfferProvision($db,$userId,(int)$claim['claim']['id']);
            alert(match($result['status']) {
                'completed'=>achbotMessage('trial_offer.completed'),
                default=>achbotMessage('trial_offer.review')
            },true);
        } else {
            if ($data!=='trialOffer') throw new DomainException('trial_campaign_unavailable');
            $quote=achbotTrialOfferEntryTransaction($db,static fn()=>achbotTrialOfferSelectLocked($db,$userId,time()));
            if (!$quote) throw new DomainException('trial_claim_unavailable');
            [$body,$keyboard]=achbotTrialOfferEntryView($quote,$userId);
            alert(achbotMessage('legacy_messages.receving_information'));
            editText($messageId,$body,$keyboard,'HTML');
        }
    } catch (Throwable $e) {
        error_log('achbot_trial_entry user_id='.$userId.' class='.get_class($e).
            ($e instanceof DomainException?' reason='.preg_replace('/[^a-z0-9_]/','',strtolower($e->getMessage())):''));
        alert($admitted || ($e instanceof DomainException && $e->getMessage()==='trial_claim_pending')
            ?achbotMessage('trial_offer.review'):achbotMessage('trial_offer.unavailable'),true);
    }
    return true;
}
