<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/../Finance/ServiceEffects.php';
require_once __DIR__.'/../Finance/ServiceConversionFacts.php';

/** Read-only report contract:
 * offer_id, round, total, unattributed and campaigns (ordered by campaign_id).
 * Each bucket contains claims, provisioned, pending, failed, unknown,
 * paid_purchases, paid_customers, paid_amount, paid_unknown and conversion.
 * Conversion is {numerator: paid_customers, denominator: claims, complete},
 * or null for an empty bucket. When incomplete, the numerator is only a
 * lower bound. It is an observed cohort ratio, not causal attribution.
 *
 * A paid purchase is a verified full-success BUY, with positive original debit
 * and an exact completion instant strictly after the claim. Its operation is
 * counted once per offer/round, not once per receipt or service line. No
 * historical receipt, free operation, refund or partial resolution is inferred
 * to be a paid conversion. Missing clock or invalid evidence is paid_unknown.
 * The claim timestamp is interpreted in the database session's time zone, as
 * for other DATETIME values; callers must use the installation's time zone.
 *
 * An absent campaign_id is unattributed, not proof of a direct entry. A
 * malformed campaign_id is also unattributed and increments attribution_unknown.
 * No assignment or experiment journal is modified or reconstructed.
 */
function achbotTrialOfferReportBucket(): array {
    return ['claims'=>0,'provisioned'=>0,'pending'=>0,'failed'=>0,'unknown'=>0,
        'paid_purchases'=>0,'paid_customers'=>0,'paid_amount'=>0,'paid_unknown'=>0,
        'attribution_unknown'=>0];
}
function achbotTrialOfferReportIncrement(array &$bucket,string $field,int $amount=1): void {
    if ($amount<0 || $bucket[$field]>PHP_INT_MAX-$amount) throw new OverflowException('trial_offer_report_overflow');
    $bucket[$field]+=$amount;
}
function achbotTrialOfferReportFinish(array $bucket): array {
    $bucket['conversion']=$bucket['claims']>0?
        ['numerator'=>$bucket['paid_customers'],'denominator'=>$bucket['claims'],
            'complete'=>$bucket['paid_unknown']===0]:null;
    return $bucket;
}
// Compare all verified offer services of this owner. Equal-second ordering is unknown.
function achbotTrialLatestService(mysqli $db,array $claim,int $success): ?int {
    $q=achbotProviderStatement($db,"SELECT c.*,o.id AS linked_order,UNIX_TIMESTAMP(c.created_at) AS claimed_s,e.id AS effect_id,UNIX_TIMESTAMP(e.verified_at) AS instant
        FROM trial_claims c JOIN service_effects e ON e.source_kind='free_trial_offer'
          AND e.source_ref=CONCAT('trial_offer:',c.userid,':',c.id) AND e.ordinal=1
        LEFT JOIN orders_list o ON o.id=e.order_id AND o.provider_effect_id=e.id AND o.userid=c.userid
        WHERE c.user_row_id=? AND c.userid=? AND e.state='local_recorded' AND e.provider_state='linked'
          AND (UNIX_TIMESTAMP(e.verified_at) IS NULL OR UNIX_TIMESTAMP(e.verified_at)<=?)
        ORDER BY instant IS NULL DESC,instant DESC LIMIT 2",'iii',
        [(int)$claim['user_row_id'],(int)$claim['userid'],intdiv($success,1000000)]);
    try {$rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$q->close();}
    if (!isset($rows[0]['instant']) || (int)$rows[0]['instant']===intdiv($success,1000000) ||
        (isset($rows[1]) && $rows[1]['instant']===$rows[0]['instant'])) return null;
    $winner=$rows[0];
    if (!$winner['linked_order'] || (int)$winner['dispatch_failed'] || !$winner['claimed_s'] ||
        (int)$winner['instant']<(int)$winner['claimed_s']) return null;
    if ((int)$winner['id']!==(int)$claim['id']) {
        // The current claim was validated by the report. Apply the same
        // evidence contract to an intervening service in another cohort.
        $effect=achbotProviderRow($db,'SELECT * FROM service_effects WHERE id=?','i',[(int)$winner['effect_id']]);
        if (!$effect) return null;
        try {achbotOfferEffectAssertLocked($db,$winner,$effect,(int)$claim['userid']);}
        catch (RuntimeException|JsonException $e) {return null;}
    }
    return (int)$winner['id'];
}
function achbotTrialOfferReport(mysqli $db,int $offerId,int $round,?int $days=null): array {
    if ($days!==null && ($days<1 || $days>intdiv(PHP_INT_MAX,86400000000))) throw new InvalidArgumentException('trial_offer_report_input');
    if ($offerId<=0 || $round<=0) throw new InvalidArgumentException('trial_offer_report_input');
    if ((int)achbotProviderRow($db,'SELECT @@in_transaction AS active')['active']!==0)
        throw new LogicException('trial_offer_report_requires_read_snapshot');
    if (!$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') ||
        !$db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT))
        throw new RuntimeException('trial_offer_report_snapshot');
    try {
        if (!achbotProviderRow($db,'SELECT offer_id FROM trial_offer_rounds WHERE offer_id=? AND round_no=?','ii',[$offerId,$round]))
            throw new DomainException('trial_offer_round_missing');
        $total=achbotTrialOfferReportBucket();$unattributed=achbotTrialOfferReportBucket();$campaigns=[];
        $windows=[];
        foreach (array_unique([1,3,7,14,30,0,$days??0]) as $length)
            $windows[$length]=['customers'=>0,'purchases'=>0,'amount'=>0,'unknown'=>0,'attributed'=>0,'attribution_unknown'=>0];
        $delivered=0;$clockMissing=0;$dispatches=[];
        $q=achbotProviderStatement($db,'SELECT broadcast_id,campaign_id,stage_key,COUNT(*) AS clicks,
            COUNT(DISTINCT user_row_id) AS customers FROM trial_interactions
            WHERE offer_id=? AND round_no=? AND broadcast_id IS NOT NULL GROUP BY broadcast_id,campaign_id,stage_key',
            'ii',[$offerId,$round]);
        try {
            foreach ($q->get_result() as $row) $dispatches[(int)$row['broadcast_id']]=[
                'campaign_id'=>$row['campaign_id'],'stage_key'=>$row['stage_key'],'clicks'=>(int)$row['clicks'],
                'customers'=>(int)$row['customers'],'claims'=>0,'provisioned'=>0,'paid_customers'=>0,'paid_amount'=>0];
        } finally {$q->close();}
        $sources=['direct'=>0,'broadcast'=>0,'automation'=>0,'campaign'=>0,'unknown'=>0];
        $cursor=0;
        do {
            $q=achbotProviderStatement($db,"SELECT c.*,CAST(UNIX_TIMESTAMP(c.created_at)*1000000 AS UNSIGNED) AS claim_us,
                u.id AS owner_row FROM trial_claims c LEFT JOIN users u ON u.id=c.user_row_id AND u.userid=c.userid
                WHERE c.offer_id=? AND c.round_no=? AND c.id>? ORDER BY c.id LIMIT 500",
                'iii',[$offerId,$round,$cursor]);
            try {$claims=$q->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$q->close();}
            foreach ($claims as $claim) {
                $cursor=(int)$claim['id'];$campaign=null;$badCampaign=false;
                $snapshot=json_decode($claim['snapshot'],true);
                $valid=is_array($snapshot) && ($snapshot['offer_id']??null)===$offerId && ($snapshot['round']??null)===$round;
                if (is_array($snapshot) && array_key_exists('campaign_id',$snapshot) && $snapshot['campaign_id']!==null) {
                    if (is_int($snapshot['campaign_id']) && $snapshot['campaign_id']>0) $campaign=$snapshot['campaign_id'];
                    else $badCampaign=true;
                }
                $origin=$snapshot['entry_origin']??null;
                $kind=$origin['kind']??null;
                $known=$valid && !$badCampaign && is_string($kind) && isset($sources[$kind])
                    && (($kind==='campaign')===($campaign!==null))
                    && ($kind==='direct' || (is_int($origin['broadcast_id']??null) && $origin['broadcast_id']>0));
                ++$sources[$known?$kind:'unknown'];
                if ($campaign===null) $bucket=&$unattributed;
                else {
                    if (!isset($campaigns[$campaign])) $campaigns[$campaign]=achbotTrialOfferReportBucket();
                    $bucket=&$campaigns[$campaign];
                }
                achbotTrialOfferReportIncrement($total,'claims');achbotTrialOfferReportIncrement($bucket,'claims');
                if ($badCampaign) {
                    achbotTrialOfferReportIncrement($total,'attribution_unknown');
                    achbotTrialOfferReportIncrement($bucket,'attribution_unknown');
                }
                $effect=achbotProviderRow($db,"SELECT e.*,UNIX_TIMESTAMP(e.verified_at) AS verified_s,
                    EXISTS(SELECT 1 FROM payment_delivery_intents d WHERE d.effect_id=e.id AND d.order_id=e.order_id
                        AND d.user_id=e.actor_userid AND d.service_operation_id IS NULL AND d.state='acknowledged') AS delivered
                    FROM service_effects e WHERE source_kind='free_trial_offer' AND source_ref=? AND ordinal=1",
                    's',['trial_offer:'.(int)$claim['userid'].':'.(int)$claim['id']]);
                $status='unknown';
                if ($valid && (int)$claim['owner_row']===(int)$claim['user_row_id']) {
                    if (!$effect) $status=(int)$claim['dispatch_failed']===1?'failed':'pending';
                    elseif ((int)$claim['dispatch_failed']===1) $status='unknown';
                    else {
                        try {
                            achbotOfferEffectAssertLocked($db,$claim,$effect,(int)$claim['userid']);
                            if ($effect['state']==='cancelled' && $effect['provider_state']==='cancelled') $status='failed';
                            elseif (in_array($effect['state'],['dispatching','verified'],true) && $effect['order_id']===null) $status='pending';
                            elseif ($effect['state']==='local_recorded' && $effect['provider_state']==='linked' && $effect['order_id']!==null) {
                                $order=achbotProviderRow($db,'SELECT id FROM orders_list WHERE id=? AND userid=? AND provider_effect_id=?',
                                    'iii',[(int)$effect['order_id'],(int)$claim['userid'],(int)$effect['id']]);
                                if ($order) $status='provisioned';
                            }
                        } catch (RuntimeException|JsonException $e) {}
                    }
                }
                achbotTrialOfferReportIncrement($total,$status);achbotTrialOfferReportIncrement($bucket,$status);
                // Include only this exact original owner; no join to receipts or
                // delivery lines that could multiply an operation.
                $q=achbotProviderStatement($db,'SELECT '.achbotServiceOriginalEvidenceJson(achbotServiceOriginalProjection()).
                    " AS evidence FROM service_operations o".achbotServiceConversionJoins().
                    " LEFT JOIN users u ON u.id=o.user_row_id AND u.userid=o.userid
                    WHERE o.user_row_id=? AND o.userid=? AND o.kind='BUY'
                    AND o.command_kind='checkout' AND o.stage='completed' AND o.resolution_kind IS NULL
                    AND o.price_toman>0",'ii',[(int)$claim['user_row_id'],(int)$claim['userid']]);
                $paid=0;$afterAmount=0;$converted=[];$anchor=null;
                if ($status==='provisioned') {
                    $delivered+=(int)$effect['delivered'];
                    if ($effect['verified_s']!==null && $claim['claim_us'] &&
                        (int)$effect['verified_s']>=intdiv((int)$claim['claim_us'],1000000))
                        $anchor=(int)$effect['verified_s']*1000000;
                    else ++$clockMissing;
                }
                try {
                    $rows=$q->get_result();
                    while ($row=$rows->fetch_assoc()) {
                        $evidence=json_decode($row['evidence'],true);
                        $fact=is_array($evidence)?achbotServiceFullSuccessFact($evidence):null;
                        if ($anchor!==null) {
                            $success=$fact['successful_at_us']??null;
                            // Native verification has second precision. Do not infer order inside that second.
                            $latest=$success!==null && $success>=$anchor+1000000 && $fact['net']>0
                                ?achbotTrialLatestService($db,$claim,$success):null;
                            foreach ($windows as $length=>&$window) {
                                if ($success===null || ($success>=$anchor && $success<$anchor+1000000)) {
                                    ++$window['unknown'];continue;
                                }
                                if ($success<$anchor || $fact['net']<=0) continue;
                                if ($length && $success-$anchor>$length*86400000000) {
                                    // The true verification instant can be up to 999999 us later.
                                    if ($success-$anchor-$length*86400000000<1000000) ++$window['unknown'];
                                    continue;
                                }
                                if (!isset($converted[$length])) {++$window['customers'];$converted[$length]=true;}
                                if ($latest===null) ++$window['attribution_unknown'];
                                elseif ($latest===(int)$claim['id']) achbotTrialOfferReportIncrement($window,'attributed',$fact['net']);
                                if (!$length) $afterAmount+=$fact['net'];
                                ++$window['purchases'];achbotTrialOfferReportIncrement($window,'amount',$fact['net']);
                            }
                            unset($window);
                        }
                        if ($fact===null || $fact['successful_at_us']===null || !$claim['claim_us']) {
                            achbotTrialOfferReportIncrement($total,'paid_unknown');achbotTrialOfferReportIncrement($bucket,'paid_unknown');
                        } elseif ($fact['successful_at_us']>(int)$claim['claim_us'] && $fact['net']>0) {
                            ++$paid;
                            foreach (['paid_purchases'=>1,'paid_amount'=>$fact['net']] as $key=>$value) {
                                achbotTrialOfferReportIncrement($total,$key,$value);achbotTrialOfferReportIncrement($bucket,$key,$value);
                            }
                        }
                    }
                } finally {$q->close();}
                if ($paid>0) {
                    achbotTrialOfferReportIncrement($total,'paid_customers');achbotTrialOfferReportIncrement($bucket,'paid_customers');
                }
                if ($known && $kind!=='direct') {
                    $dispatch=$origin['broadcast_id'];
                    $dispatches[$dispatch]??=['campaign_id'=>$campaign,'stage_key'=>$origin['stage_key']??null,
                        'clicks'=>0,'customers'=>0,'claims'=>0,'provisioned'=>0,'paid_customers'=>0,'paid_amount'=>0];
                    ++$dispatches[$dispatch]['claims'];
                    if ($status==='provisioned') ++$dispatches[$dispatch]['provisioned'];
                    if (isset($converted[0])) ++$dispatches[$dispatch]['paid_customers'];
                    achbotTrialOfferReportIncrement($dispatches[$dispatch],'paid_amount',$afterAmount);
                }
                unset($bucket);
            }
        } while (count($claims)===500);
        ksort($campaigns,SORT_NUMERIC);$byCampaign=[];
        foreach ($campaigns as $id=>$bucket) $byCampaign[]=['campaign_id'=>$id]+achbotTrialOfferReportFinish($bucket);
        $entry=achbotProviderRow($db,'SELECT COUNT(*) AS clicks,COUNT(DISTINCT user_row_id) AS customers
            FROM trial_interactions WHERE offer_id=? AND round_no=?','ii',[$offerId,$round]);
        ksort($dispatches,SORT_NUMERIC);
        $result=['dispatches'=>$dispatches,'after_provision'=>['denominator'=>$total['provisioned'],'delivered'=>$delivered,
                'missing_clock'=>$clockMissing,'windows'=>$windows],'entries'=>array_map('intval',$entry),'offer_id'=>$offerId,'round'=>$round,'total'=>achbotTrialOfferReportFinish($total),
            'unattributed'=>achbotTrialOfferReportFinish($unattributed),'campaigns'=>$byCampaign,'claim_sources'=>$sources];
        if (!$db->commit()) throw new RuntimeException('trial_offer_report_commit');
        return $result;
    } catch (Throwable $e) {
        $db->rollback();throw $e;
    }
}
