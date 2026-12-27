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
function achbotTrialOfferReport(mysqli $db,int $offerId,int $round): array {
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
                $effect=achbotProviderRow($db,"SELECT * FROM service_effects
                    WHERE source_kind='free_trial_offer' AND source_ref=? AND ordinal=1",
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
                $paid=0;
                try {
                    $rows=$q->get_result();
                    while ($row=$rows->fetch_assoc()) {
                        $evidence=json_decode($row['evidence'],true);
                        $fact=is_array($evidence)?achbotServiceFullSuccessFact($evidence):null;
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
                unset($bucket);
            }
        } while (count($claims)===500);
        ksort($campaigns,SORT_NUMERIC);$byCampaign=[];
        foreach ($campaigns as $id=>$bucket) $byCampaign[]=['campaign_id'=>$id]+achbotTrialOfferReportFinish($bucket);
        $entry=achbotProviderRow($db,'SELECT COUNT(*) AS clicks,COUNT(DISTINCT user_row_id) AS customers
            FROM trial_interactions WHERE offer_id=? AND round_no=?','ii',[$offerId,$round]);
        $result=['entries'=>array_map('intval',$entry),'offer_id'=>$offerId,'round'=>$round,'total'=>achbotTrialOfferReportFinish($total),
            'unattributed'=>achbotTrialOfferReportFinish($unattributed),'campaigns'=>$byCampaign,'claim_sources'=>$sources];
        if (!$db->commit()) throw new RuntimeException('trial_offer_report_commit');
        return $result;
    } catch (Throwable $e) {
        $db->rollback();throw $e;
    }
}
