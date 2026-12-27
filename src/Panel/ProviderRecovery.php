<?php
/**
 * Provider implementations of the same original-payment recovery contract.
 *
 * Finance, staff UI and renewal scheduling never branch on provider names.
 * Each adapter owns only its Native protocol, identity and mutation evidence.
 * No adapter charges money, edits a payment, or sends a customer message.
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../Diagnostics/EventLog.php';

/** GET only: neither absence nor an ambiguous result authorizes a CREATE. */
function achbotPgOfferRecoveryObserve(mysqli $db,array $effect): array {
    $snapshot=achbotProviderCanonicalSnapshot(json_decode((string)$effect['provider_snapshot'],true,64,JSON_THROW_ON_ERROR));
    $account=achbotProviderAccountRow($effect);
    $entitlement=achbotProviderEntitlement(json_decode((string)($effect['provider_entitlement_snapshot']??''),true,64,JSON_THROW_ON_ERROR));
    if (!$account || $account['id']!==(int)$effect['id'] ||
        $account['operation_marker']!=='achbot:v1:'.$effect['operation_id'] ||
        !in_array($account['state'],['dispatching','verified'],true) ||
        $effect['target_key']!=='pg:'.$snapshot['instance_key'] ||
        $entitlement!==['data_limit'=>(int)$effect['requested_bytes'],
            'expire'=>(int)$effect['requested_expire'],'group_ids'=>$snapshot['group_ids'],'status'=>'active'])
        throw new RuntimeException('offer_recovery_reservation_invalid');
    $panel=achbotProviderPanelForSnapshot($db,$snapshot);
    $current=achbotPgServerPanel($db,(int)$effect['target_server_id']);
    if ($current['id']!==$panel['id'] || $current['instance_key']!==$panel['instance_key'])
        throw new RuntimeException('offer_recovery_target_changed');
    $found=achbotPgUserResult(achbotPgRequest($panel,'GET',
        '/api/user/by-username/'.rawurlencode($effect['remote_username'])));
    if (($found['success']??false)!==true) throw new RuntimeException('offer_recovery_read_unverified');
    $read=achbotPasarGuardBuyReadback($panel,$snapshot,$effect,$found['user']);
    if (($read['success']??false)!==true) throw new RuntimeException('offer_recovery_identity_unverified');
    $identity=['remote_user_id'=>$read['user']['id'],'remote_created_at'=>$read['user']['created_at'],
        'operation_marker'=>'achbot:v1:'.$effect['operation_id']];
    $links=achbotPgLinks($panel,$identity);
    $user=$read['user'];
    $user['links']=($links['success']??false)===true?($links['links']??[]):[];
    $user['provider']='pasarguard';$user['success']=true;$user['verified']=true;
    return ['user'=>$read['user'],'response'=>(object)$user,
        'credentials_sha256'=>hash('sha256',$panel['api_key'])];
}

/** Recheck the pinned endpoint and account fence under the caller's locks. */
function achbotPgOfferRecoveryApplyLocked(mysqli $db,array $effect,array $observation): void {
    $snapshot=achbotProviderCanonicalSnapshot(json_decode((string)$effect['provider_snapshot'],true,64,JSON_THROW_ON_ERROR));
    $panel=achbotProviderPanelForSnapshot($db,$snapshot,true);
    $current=achbotPgServerPanel($db,(int)$effect['target_server_id']);
    if ($current['id']!==$panel['id'] || $current['instance_key']!==$panel['instance_key'] ||
        !is_string($observation['credentials_sha256']??null) ||
        !hash_equals($observation['credentials_sha256'],hash('sha256',$panel['api_key'])))
        throw new RuntimeException('offer_recovery_target_changed');
    if (!is_array($observation['user']??null)) throw new RuntimeException('offer_recovery_observation_invalid');
    achbotProviderVerifyAccount($db,(int)$effect['id'],$observation['user']);
    if ($effect['state']==='dispatching') {
        $s=achbotProviderStatement($db,"UPDATE service_effects SET state='verified',verified_at=NOW()
            WHERE id=? AND state='dispatching' AND order_id IS NULL",'i',[(int)$effect['id']]);
        $n=$s->affected_rows;$s->close();
        if ($n!==1) throw new RuntimeException('offer_recovery_verify_unconfirmed');
    } elseif ($effect['state']!=='verified') throw new RuntimeException('offer_recovery_state_changed');
}

/**
 * Originating CREATE/IMPORT rows pin their one local order. Historical
 * migrations keep a NULL origin and admit either an immutable old customer
 * reference OR a later independently proven PasarGuard external attachment.
 * The shared account-by-order validator owns both proofs and rechecks the
 * current owner, Native incarnation, imported origin and provider account.
 * Never rewrite the migration reference list or invent an originating order.
 */
function achbotPgRecoveryOrderOriginMatches(mysqli $db,array $ctx,int $orderId): bool {
    $account=$ctx['account']??null;
    $order=$ctx['order']??null;
    if ($orderId<=0 || !is_array($account) || !is_array($order) ||
        (int)($order['id']??0)!==$orderId ||
        (int)($order['provider_effect_id']??0)!==(int)($account['effect_id']??0))
        return false;
    if ($account['order_id']!==null)
        return (int)$account['order_id']===$orderId;
    try {
        // Already used by achbotPgOrderContext(): includes the immutable
        // migration refs AND modern ACHBOT_SERVICE_ORIGIN PasarGuard imports.
        // Recheck at recovery admission; the returned account must still be
        // precisely the same physical account captured by this payment.
        $validated=achbotProviderAccountByOrder($db,$orderId);
        return $validated!==null && $validated['order_id']===null &&
            $validated['id']===$account['id'] &&
            $validated['effect_id']===$account['effect_id'] &&
            $validated['panel_id']===$account['panel_id'] &&
            $validated['instance_key']===$account['instance_key'] &&
            $validated['endpoint_sha256']===$account['endpoint_sha256'] &&
            $validated['remote_user_id']===$account['remote_user_id'] &&
            $validated['remote_created_at']===$account['remote_created_at'] &&
            $validated['remote_username']===$account['remote_username'] &&
            $validated['operation_marker']===$account['operation_marker'];
    } catch (Throwable $error) {
        return false;
    }
}
