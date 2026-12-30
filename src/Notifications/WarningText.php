<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/../../messages/loader.php';
require_once __DIR__.'/../Panel/ServiceLifecycle.php';

/** Use the scheduler's observation and clock. Exhaustion overrides a
 * simultaneous near-expiry warning, without changing the delivery policy. */
function achbotServiceWarningText(string $remark,array $observation,array $policy,int $now): string {
    $bounds=achbotServiceBoundaries($observation,$now);
    if ($bounds===null || $policy['warning']==='') throw new LogicException('service_warning_unavailable');
    $status=match(true) {
        $bounds['ended_time'] && $bounds['ended_volume']=>achbotMessage('notifications.warnings.both_ended'),
        $bounds['ended_time']=>achbotMessage('notifications.warnings.time_ended'),
        $bounds['ended_volume']=>achbotMessage('notifications.warnings.volume_ended'),
        $policy['warning']==='time'=>achbotMessage('notifications.warnings.time'),
        default=>achbotMessage('notifications.warnings.volume'),
    };
    return achbotMessage('notifications.warnings.msg.804056ecc4',[
        'remark'=>htmlspecialchars($remark,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),'status'=>$status,
        'advice'=>$policy['ended']?achbotMessage('notifications.warnings.next_renewal'):achbotMessage('notifications.warnings.before_expiry')]);
}
