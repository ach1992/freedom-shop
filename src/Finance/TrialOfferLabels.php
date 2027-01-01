<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}

function achbotTrialPickerStatus(array $offer,int $now): string {
    return match(true) {
        $offer['status']==='paused'=>achbotMessage('trial_admin.paused'),
        $offer['ends_at']!==null && (int)$offer['ends_at']<=$now=>achbotMessage('trial_admin.expired'),
        $offer['starts_at']!==null && (int)$offer['starts_at']>$now=>achbotMessage('trial_admin.scheduled'),
        default=>achbotMessage('trial_admin.open')
    };
}
function achbotTrialPickerLabel(array $offer,int $now): string {
    return achbotTrialPickerStatus($offer,$now).' | #'.$offer['id'].' — '.$offer['name'].' | '.
        achbotMessage('trial_admin.round',['value'=>$offer['current_round']]);
}

function achbotTrialPickerItems(mysqli $db,int $page): array {
    if ($page<0 || $page>intdiv(PHP_INT_MAX,20)-1) throw new DomainException('broadcast_draft_stale');
    $q=achbotProviderStatement($db,'SELECT id,name,status,starts_at,ends_at,current_round FROM trial_offers ORDER BY priority DESC,id ASC LIMIT 21 OFFSET '.($page*20));
    try {return $q->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$q->close();}
}
function achbotCampaignTrialLabel(array $trial): string {
    return $trial['offer_id']===0?achbotMessage('broadcast.cta.trial_public'):
        '#'.$trial['offer_id'].' | '.achbotMessage('trial_admin.round',['value'=>$trial['round']]);
}
