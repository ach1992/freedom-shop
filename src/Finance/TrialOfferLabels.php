<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}

function achbotTrialPickerLabel(array $offer,int $now): string {
    $status=match(true) {
        $offer['status']==='paused'=>'paused',
        $offer['ends_at']!==null && (int)$offer['ends_at']<=$now=>'expired',
        $offer['starts_at']!==null && (int)$offer['starts_at']>$now=>'scheduled',
        default=>'open'
    };
    return achbotMessage('trial_admin.'.$status).' | #'.$offer['id'].' — '.$offer['name'];
}
