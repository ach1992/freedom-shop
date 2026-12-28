<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/../Customers/Segments.php';
require_once __DIR__.'/../Panel/ProviderRuntime.php';

/** These commands require a caller-owned transaction. They never call Native. */
function achbotTrialOfferTransaction(mysqli $db): void {
    if ((int)achbotProviderRow($db,'SELECT @@in_transaction AS active')['active']!==1)
        throw new DomainException('trial_offer_transaction_required');
}
/** Serialize catalogue decisions and edits even at READ COMMITTED, where
 * range reads alone cannot lock a concurrently inserted offer. */
function achbotTrialOfferGuardLocked(mysqli $db): void {
    if (!achbotProviderRow($db,'SELECT id FROM trial_offer_guard WHERE id=1 FOR UPDATE'))
        throw new RuntimeException('trial_offer_guard_unavailable');
}
function achbotTrialOfferTermKeys(): array {
    return ['name','group_id','plan_id','server_id','volume_bytes','duration_seconds','eligibility','priority','status','starts_at','ends_at'];
}
/** Read-only validation for a working offer. Writes repeat under locks. */
function achbotTrialOfferValidateTerms(mysqli $db,array $terms,int $now,bool $locked=false): array {
    $keys=achbotTrialOfferTermKeys();
    if (array_diff($keys,array_keys($terms)) || array_diff(array_keys($terms),$keys))
        throw new InvalidArgumentException('trial_offer_terms');
    if (!is_string($terms['name']) || trim($terms['name'])==='' ||
        !mb_check_encoding($terms['name'],'UTF-8') || mb_strlen($terms['name'],'UTF-8')>255)
        throw new InvalidArgumentException('trial_offer_terms');
    foreach (['group_id','plan_id','server_id','volume_bytes','duration_seconds'] as $key)
        if (!is_int($terms[$key]) || $terms[$key]<=0) throw new InvalidArgumentException('trial_offer_terms');
    if ($terms['duration_seconds']>achbotUnitDurationLimit($now)) throw new InvalidArgumentException('trial_offer_terms');
    if (!is_int($terms['priority']) || $terms['priority']< -2147483648 || $terms['priority']>2147483647 ||
        !in_array($terms['eligibility'],['first','regrant','both'],true) || !in_array($terms['status'],['open','paused'],true))
        throw new InvalidArgumentException('trial_offer_terms');
    foreach (['starts_at','ends_at'] as $key)
        if ($terms[$key]!==null && (!is_int($terms[$key]) || $terms[$key]<=0)) throw new InvalidArgumentException('trial_offer_terms');
    if ($terms['starts_at']!==null && $terms['ends_at']!==null && $terms['ends_at']<=$terms['starts_at'])
        throw new InvalidArgumentException('trial_offer_terms');
    $group=achbotSegmentRead($db,$terms['group_id'],$now,$locked);
    if (!$group) throw new DomainException('trial_offer_group_unavailable');
    foreach ($group['dependencies']??[] as $dep)
        if ($dep['revision']===null) throw new DomainException('trial_offer_group_unavailable');
    return $group;
}
function achbotTrialOfferWriteLocked(mysqli $db,int $actor,int $primary,?int $id,?string $expected,array $terms,int $now): array {
    achbotTrialOfferTransaction($db);
    if (!achbotAdminCanLocked($db,$actor,$primary,'operations')) throw new DomainException('trial_offer_unauthorized');
    achbotTrialOfferGuardLocked($db);
    achbotTrialOfferValidateTerms($db,$terms,$now,true);
    $keys=achbotTrialOfferTermKeys();
    $revision=bin2hex(random_bytes(16));
    // Preserve the declared column order regardless of caller array order.
    $values=array_map(static fn($key)=>$terms[$key],$keys);
    if ($id===null) {
        if ($expected!==null) throw new DomainException('trial_offer_stale');
        $q=achbotProviderStatement($db,'INSERT INTO trial_offers(name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,starts_at,ends_at,revision) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            'siiiiisisiis',[...$values,$revision]);
        $id=(int)$db->insert_id;
    } else {
        $current=achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=? FOR UPDATE','i',[$id]);
        if (!$current || $expected===null || !hash_equals($current['revision'],$expected)) throw new DomainException('trial_offer_stale');
        $q=achbotProviderStatement($db,'UPDATE trial_offers SET name=?,group_id=?,plan_id=?,server_id=?,volume_bytes=?,duration_seconds=?,eligibility=?,priority=?,status=?,starts_at=?,ends_at=?,revision=? WHERE id=?',
            'siiiiisisiisi',[...$values,$revision,$id]);
    }
    $changed=$q->affected_rows;$q->close();
    if ($changed!==1 || $id<=0 || $db->warning_count) throw new RuntimeException('trial_offer_write_unconfirmed');
    if ($expected===null) {
        $q=achbotProviderStatement($db,'INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES (?,1,?)','ii',[$id,$actor]);
        $q->close();
        if ($db->warning_count) throw new RuntimeException('trial_offer_round_unconfirmed');
    }
    return achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=? FOR UPDATE','i',[$id]);
}
function achbotTrialOfferRegrantLocked(mysqli $db,int $actor,int $primary,int $id,string $expected): array {
    achbotTrialOfferTransaction($db);
    if (!achbotAdminCanLocked($db,$actor,$primary,'operations')) throw new DomainException('trial_offer_unauthorized');
    achbotTrialOfferGuardLocked($db);
    $offer=achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=? FOR UPDATE','i',[$id]);
    if (!$offer || !hash_equals($offer['revision'],$expected)) throw new DomainException('trial_offer_stale');
    $round=(int)$offer['current_round']+1;
    if ($round>4294967295) throw new DomainException('trial_offer_round_exhausted');
    $revision=bin2hex(random_bytes(16));
    $q=achbotProviderStatement($db,"UPDATE trial_offers SET current_round=?,revision=? WHERE id=?",'isi',[$round,$revision,$id]);$q->close();
    $q=achbotProviderStatement($db,'INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES (?,?,?)','iii',[$id,$round,$actor]);$q->close();
    if ($db->warning_count) throw new RuntimeException('trial_offer_round_unconfirmed');
    return achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=? FOR UPDATE','i',[$id]);
}

function achbotTrialAdminTerms(array $offer): array {
    $keys=achbotTrialOfferTermKeys();
    $terms=[];
    foreach ($keys as $key) {
        $value=$offer[$key];
        $terms[$key]=in_array($key,['group_id','plan_id','server_id','volume_bytes','duration_seconds','priority','starts_at','ends_at'],true)
            ?($value===null?null:(int)$value):$value;
    }
    return $terms;
}
/**
 * Caller owns the transaction, operation receipt and explicit approval.
 * Regrant never reopens the offer. A lost response must not trigger replay.
 */
function achbotTrialOfferTransitionLocked(mysqli $db,int $actor,int $primary,int $id,string $expected,string $action,int $now): array {
    achbotTrialOfferTransaction($db);
    if (!achbotAdminCanLocked($db,$actor,$primary,'operations')) throw new DomainException('trial_offer_unauthorized');
    achbotTrialOfferGuardLocked($db);
    $offer=achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=? FOR UPDATE','i',[$id]);
    if (!$offer || !hash_equals($offer['revision'],$expected)) throw new DomainException('trial_offer_stale');
    if ($action==='resume') {
        if ($offer['status']!=='paused') throw new DomainException('trial_offer_stale');
        if (!achbotTrialOfferPlanLocked($db,$offer,$now)) throw new DomainException('trial_claim_plan_unavailable');
        $terms=achbotTrialAdminTerms($offer);
        $terms['status']='open';
        return achbotTrialOfferWriteLocked($db,$actor,$primary,$id,$expected,$terms,$now);
    }
    if ($action==='regrant') {
        if ($offer['status']==='open') {
            $terms=achbotTrialAdminTerms($offer);
            $terms['status']='paused';
            $offer=achbotTrialOfferWriteLocked($db,$actor,$primary,$id,$expected,$terms,$now);
        }
        return achbotTrialOfferRegrantLocked($db,$actor,$primary,$id,$offer['revision']);
    }
    if ($action!=='pause' || $offer['status']!=='open') throw new DomainException('trial_offer_stale');
    // Pausing is status-only and remains possible if the group was archived.
    $revision=bin2hex(random_bytes(16));
    $q=achbotProviderStatement($db,"UPDATE trial_offers SET status='paused',revision=? WHERE id=?",
        'si',[$revision,$id]);
    $changed=$q->affected_rows;$q->close();
    if ($changed!==1 || $db->warning_count) throw new RuntimeException('trial_offer_write_unconfirmed');
    return achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=? FOR UPDATE','i',[$id]);
}

/** Check the actual current catalogue and registered provider, under locks.
 * Offer units override only the immutable claim, never the plan. */
function achbotTrialOfferPlanLocked(mysqli $db,array $offer,int $now): ?array {
    $plan=achbotProviderRow($db,'SELECT p.* FROM server_plans p JOIN server_info i ON i.id=p.server_id
        JOIN server_config c ON c.id=p.server_id JOIN server_categories cat ON cat.id=p.catid
        WHERE p.id=? AND p.server_id=? AND p.active=1 AND p.price=0 AND i.active=1 AND i.state=1
        AND i.ucount>0 AND cat.active=1 AND cat.parent=0 FOR UPDATE','ii',[(int)$offer['plan_id'],(int)$offer['server_id']]);
    if (!$plan || !achbotSupportsPlan($db,(int)$offer['plan_id'],(int)$offer['server_id'],true) ||
        achbotPlanUnit($offer,'days',false,$now)===null) return null;
    return $plan;
}

/** Raw offer ordering for a selector: priority descending, then ID ascending.
 * This is not an eligibility decision and does not authorize a claim. */
function achbotTrialOfferList(mysqli $db): array {
    $q=achbotProviderStatement($db,'SELECT * FROM trial_offers ORDER BY priority DESC,id ASC');
    try {return $q->get_result()->fetch_all(MYSQLI_ASSOC);}
    finally {$q->close();}
}
function achbotTrialOfferOwnerLocked(mysqli $db,int $userid): array {
    achbotTrialOfferTransaction($db);
    if ($userid<=0) throw new InvalidArgumentException('trial_claim_input');
    $q=achbotProviderStatement($db,'SELECT id,userid,step,freetrial FROM users WHERE userid=? LIMIT 2 FOR UPDATE','i',[$userid]);
    $users=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
    if (count($users)!==1 || in_array($users[0]['step'],['banned','Bot_Blocked'],true))
        throw new DomainException('trial_claim_owner_unavailable');
    return $users[0];
}
/** A reserved ordinary trial or an admitted offer is not proof of receipt.
 * They still prevent first-time admission while their outcome is unresolved. */
function achbotTrialOfferHistoryLocked(mysqli $db,array $user): array {
    $userid=(int)$user['userid'];
    $received=$user['freetrial']==='used' || (bool)achbotProviderRow($db,
        "SELECT id FROM service_effects WHERE actor_userid=? AND source_kind IN ('free_trial','free_trial_offer')
         AND effect_kind='create' AND state IN ('verified','local_recorded') LIMIT 1 FOR UPDATE",'i',[$userid]);
    $pending=$user['freetrial']==='reserved' || (bool)achbotProviderRow($db,
        "SELECT c.id FROM trial_claims c WHERE c.userid=? AND
         (c.dispatch_failed=0 OR EXISTS (SELECT 1 FROM service_effects e
          WHERE e.source_kind='free_trial_offer'
          AND e.source_ref=CONCAT('trial_offer:',c.userid,':',c.id) AND e.ordinal=1))
         LIMIT 1 FOR UPDATE",'i',[$userid]);
    return ['received'=>$received,'pending'=>$pending];
}
/** Evaluate current terms for display or admission. This is not a reservation.
 * Campaign and transport authorization are deliberately not implemented here. */
function achbotTrialOfferQuoteLocked(mysqli $db,int $userid,int $offerId,int $round,string $revision,int $now): array {
    if ($offerId<=0 || $round<=0) throw new InvalidArgumentException('trial_claim_input');
    $user=achbotTrialOfferOwnerLocked($db,$userid);
    achbotTrialOfferGuardLocked($db);
    // The guard also fences concurrent insertions and priority changes.
    $q=achbotProviderStatement($db,'SELECT * FROM trial_offers ORDER BY id ASC FOR UPDATE');
    try {$offers=$q->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$q->close();}
    $offer=null;
    foreach ($offers as $candidate) if ((int)$candidate['id']===$offerId) {$offer=$candidate;break;}
    if (!$offer || (int)$offer['current_round']!==$round || !hash_equals($offer['revision'],$revision))
        throw new DomainException('trial_claim_stale');
    if ($offer['status']!=='open' || ($offer['starts_at']!==null && $now<(int)$offer['starts_at']) ||
        ($offer['ends_at']!==null && $now>=(int)$offer['ends_at'])) throw new DomainException('trial_claim_unavailable');
    $history=achbotTrialOfferHistoryLocked($db,$user);
    usort($offers,static fn($a,$b)=>((int)$b['priority']<=>(int)$a['priority']) ?: ((int)$a['id']<=>(int)$b['id']));
    $group=null;
    foreach ($offers as $candidate) {
        if ($candidate['status']!=='open' || ($candidate['starts_at']!==null && $now<(int)$candidate['starts_at']) ||
            ($candidate['ends_at']!==null && $now>=(int)$candidate['ends_at'])) continue;
        $candidateGroup=achbotSegmentRead($db,(int)$candidate['group_id'],$now,true);
        $available=$candidateGroup!==null;
        foreach ($candidateGroup['dependencies']??[] as $dep)
            if ($dep['revision']===null) $available=false;
        if (!$available) {
            if ((int)$candidate['id']===$offerId) throw new DomainException('trial_claim_group_unavailable');
            continue;
        }
        if (!achbotAudienceMatches($db,$userid,$candidateGroup['definition'],$now,true)) {
            if ((int)$candidate['id']===$offerId) throw new DomainException('trial_claim_not_member');
            continue;
        }
        $ownClaim=achbotProviderRow($db,'SELECT id FROM trial_claims WHERE offer_id=? AND round_no=? AND userid=? FOR UPDATE',
            'iii',[(int)$candidate['id'],(int)$candidate['current_round'],$userid]);
        $eligible=match($candidate['eligibility']) {
            'first'=>!$history['received'] && !$history['pending'],
            'regrant'=>$history['received'],
            'both'=>$history['received'] || !$history['pending'],
            default=>false
        };
        if (!$eligible && !$ownClaim) {
            if ((int)$candidate['id']===$offerId)
                throw new DomainException(match($candidate['eligibility']) {
                    'regrant'=>'trial_claim_not_previous',
                    'both'=>'trial_claim_pending',
                    default=>'trial_claim_not_first'
                });
            continue;
        }
        if (!achbotTrialOfferPlanLocked($db,$candidate,$now)) {
            if ((int)$candidate['id']===$offerId) throw new DomainException('trial_claim_plan_unavailable');
            continue;
        }
        if ((int)$candidate['id']!==$offerId) throw new DomainException('trial_claim_higher_priority');
        $group=$candidateGroup;
        break;
    }
    if ($group===null) throw new DomainException('trial_claim_unavailable');
    return ['offer_id'=>$offerId,'name'=>$offer['name'],'round'=>$round,'offer_revision'=>$revision,
        'group'=>$group,'plan_id'=>(int)$offer['plan_id'],'server_id'=>(int)$offer['server_id'],
        'volume_bytes'=>(int)$offer['volume_bytes'],'duration_seconds'=>(int)$offer['duration_seconds'],
        'starts_at'=>$offer['starts_at']===null?null:(int)$offer['starts_at'],
        'ends_at'=>$offer['ends_at']===null?null:(int)$offer['ends_at'],
        'eligibility'=>$offer['eligibility']];
}
/** Admit exactly the displayed group revision and duration, not a changed plan.
 * Caller must validate any campaign context inside the same transaction. */
function achbotTrialOfferClaimLocked(mysqli $db,int $userid,int $offerId,int $round,string $revision,
    string $groupRevision,int $duration,int $now,int $campaignId=0,?array $origin=null): array {
    if ($offerId<=0 || $round<=0) throw new InvalidArgumentException('trial_claim_input');
    if ($campaignId<0) throw new InvalidArgumentException('trial_claim_input');
    $user=achbotTrialOfferOwnerLocked($db,$userid);
    achbotTrialOfferGuardLocked($db);
    $existing=achbotProviderRow($db,'SELECT * FROM trial_claims WHERE offer_id=? AND round_no=? AND userid=? FOR UPDATE',
        'iii',[$offerId,$round,$userid]);
    if ($existing) {
        if ((int)$existing['user_row_id']!==(int)$user['id']) throw new DomainException('trial_claim_owner_changed');
        return ['created'=>false,'claim'=>$existing];
    }
    $quote=achbotTrialOfferQuoteLocked($db,$userid,$offerId,$round,$revision,$now);
    if (!hash_equals($quote['group']['revision'],$groupRevision) || $quote['duration_seconds']!==$duration)
        throw new DomainException('trial_claim_terms_changed');
    if ($origin!==null) $quote['entry_origin']=$origin;
    if ($campaignId>0) $quote['campaign_id']=$campaignId;
    $snapshot=json_encode($quote,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $q=achbotProviderStatement($db,'INSERT INTO trial_claims(offer_id,round_no,user_row_id,userid,snapshot) VALUES (?,?,?,?,?)',
        'iiiis',[$offerId,$round,(int)$user['id'],$userid,$snapshot]);
    $id=(int)$db->insert_id;$q->close();
    if ($id<=0 || $db->warning_count) throw new RuntimeException('trial_claim_write_unconfirmed');
    return ['created'=>true,'claim'=>achbotProviderRow($db,'SELECT * FROM trial_claims WHERE id=? FOR UPDATE','i',[$id])];
}
