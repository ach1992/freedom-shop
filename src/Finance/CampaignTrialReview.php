<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/TrialOfferLabels.php';
require_once __DIR__.'/../Telegram/Presentation.php';
use AchBot\Telegram\Presentation\Authored;

function achbotCampaignTrialWindow(?int $start,?int $end): string {
    $date=static fn(int $stamp)=>(new DateTimeImmutable('@'.$stamp))->setTimezone(new DateTimeZone('Asia/Tehran'))->format($stamp%60===0?'Y-m-d H:i':'Y-m-d H:i:s');
    if ($start===null) return $end===null?achbotMessage('trial_admin.unbounded'):
        achbotMessage('fsdisplay.trial_until',['end'=>$date($end)]);
    return $end===null?achbotMessage('fsdisplay.trial_from',['start'=>$date($start)]):
        achbotMessage('fsdisplay.trial_range',['start'=>$date($start),'end'=>$date($end)]);
}

/** Read-only button destination. A selected round and an open time window
 * do not imply a customer claim. Keep the original pin even if it is stale. */
function achbotCampaignTrialReview(mysqli $db,array $button,int $now,?int $send=null,
        ?int $campaignEnd=null,?int $campaignStart=null): array {
    $id=$button['offer_id']??0;$pin=$button['offer_round']??null;
    $lines=[$id===0?achbotMessage('broadcast.cta.trial_public'):
        achbotMessage('fsdisplay.trial_group',['id'=>$id]).($pin===null?'':' — '.achbotMessage('trial_admin.round',['value'=>$pin]))];
    if ($campaignEnd!==null || $campaignStart!==null) {
        $lines[]=achbotMessage('fsdisplay.trial_button_window',['window'=>achbotCampaignTrialWindow($campaignStart,$campaignEnd)]);
        if ($send!==null && $campaignStart!==null && $send<$campaignStart) $lines[]=achbotMessage('fsdisplay.trial_early_campaign');
    }
    if ($id===0) return $lines;
    $offer=achbotProviderRow($db,'SELECT name,status,starts_at,ends_at,current_round FROM trial_offers WHERE id=?','i',[$id]);
    if (!$offer) return [...$lines,achbotMessage('fsdisplay.trial_missing')];
    $lines[]=Authored::display($offer['name'],Authored::get('trial',$id,'name'),'',' — '.achbotTrialPickerStatus($offer,$now));
    $round=(int)$offer['current_round'];
    if ($pin===null || $round!==$pin)
        $lines[]=achbotMessage($pin===null?'fsdisplay.trial_unpinned':'fsdisplay.trial_stale',['round'=>$round]);
    $start=$offer['starts_at']===null?null:(int)$offer['starts_at'];
    $end=$offer['ends_at']===null?null:(int)$offer['ends_at'];
    $lines[]=achbotMessage('fsdisplay.trial_claim_window',['window'=>achbotCampaignTrialWindow($start,$end)]);
    if ($send!==null && $start!==null && $send<$start) $lines[]=achbotMessage('fsdisplay.trial_before');
    if ($send!==null && $end!==null && $send>=$end) $lines[]=achbotMessage('fsdisplay.trial_after');
    if (($campaignEnd!==null && $start!==null && $campaignEnd<=$start) ||
        ($campaignStart!==null && $end!==null && $end<=$campaignStart)) $lines[]=achbotMessage('fsdisplay.trial_disjoint');
    elseif ($campaignEnd!==null && ($end===null || $end>$campaignEnd)) $lines[]=achbotMessage('fsdisplay.trial_longer');
    elseif ($campaignEnd!==null && $end<$campaignEnd) $lines[]=achbotMessage('fsdisplay.trial_shorter');
    return [...$lines,achbotMessage('fsdisplay.trial_recheck')];
}
