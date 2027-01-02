<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/../Database/SettingsDocument.php';
require_once __DIR__.'/../Panel/ServiceLifecycle.php';

/** Absent keys keep the installed defaults. Invalid explicit values never
 * confer authority to delete. A switch does not rewrite stored deadlines. */
function achbotAutoDeletePolicy(array $state): array {
    $enabled=array_key_exists('autoDeleteEnabled',$state)?$state['autoDeleteEnabled']:'on';
    $days=array_key_exists('autoDeleteDays',$state)?achbotServiceNonnegative($state['autoDeleteDays']):10;
    return ['enabled'=>in_array($enabled,['on','off'],true)?$enabled:null,
        // Existing deadlines outlive the ability to represent a new one.
        // Only reject a duration that never fits a positive INT timestamp.
        'days'=>achbotAutoDeleteDeadline($days,1)!==null?$days:null];
}

/** orders_list.notif is signed INT. Test before multiplying, both when
 * saving a setting and at each actual observation. Never clamp a deadline. */
function achbotAutoDeleteDeadline(?int $days,int $now): ?int {
    if ($now<=0 || $days===null || $days<1 || $days>intdiv(2147483647-$now,86400)) return null;
    return $now+$days*86400;
}

/** The settings document is not unique by type. Distinguish an unchanged
 * installation from an ambiguous or unreadable configuration. Do not let
 * unrelated optional settings disable lifecycle processing. */
function achbotAutoDeleteRead(mysqli $db,bool $locked=false): ?array {
    try {
        // Scope the current read to the exact type, like imported origins.
        // A full-table locking scan could block unrelated payment settings.
        $s=achbotProviderStatement($db,'SELECT type,value FROM setting'.($locked?' FORCE INDEX (idx_setting_type)':'').
            " WHERE type='BOT_STATES' LIMIT 2".($locked?' LOCK IN SHARE MODE':''));
        $rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();
        if (!$rows) return [];
        if (count($rows)!==1 || $rows[0]['type']!=='BOT_STATES')
            throw new DomainException('auto_delete_document_ambiguous');
        $raw=$rows[0]['value'];
        $state=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        $duplicates=achbotSettingsInspectMembers($raw)['duplicates'];
        foreach (['autoDeleteEnabled','autoDeleteDays','autoDeleteRevision'] as $field)
            if (isset($duplicates[$field])) throw new DomainException('auto_delete_setting_ambiguous');
        return $state;
    } catch (Throwable $error) {
        error_log('achbot_auto_delete_policy_unavailable class='.get_class($error).' code='.(int)$error->getCode());
        return null;
    }
}

function achbotAutoDeleteAllowed(?array $state): bool {
    if ($state===null) return false;
    $policy=achbotAutoDeletePolicy($state);
    return $policy['enabled']==='on' && $policy['days']!==null;
}

/** The same strict boundary is used in the scheduled scan and claim. */
function achbotAutoDeleteDue(array $order,int $now): bool {
    return achbotServiceGraceValid($order) && (int)$order['notif']<$now;
}
