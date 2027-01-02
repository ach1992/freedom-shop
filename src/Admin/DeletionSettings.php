<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/Access.php';
require_once __DIR__.'/../Subscription/AutomaticDeletion.php';
require_once __DIR__.'/../Presentation/Text.php';
require_once __DIR__.'/../Telegram/Conversation.php';

use AchBot\Telegram\Conversation;

/** Bind both controls and the typed edit to the same displayed policy.
 * A fresh revision on each write rejects old buttons after off/on cycles. */
function achbotAutoDeleteVersion(array $state): string {
    return substr(hash('sha256',json_encode([achbotAutoDeletePolicy($state),
        $state['autoDeleteRevision']??null],JSON_THROW_ON_ERROR)),0,24);
}

function achbotAutoDeleteSettingsKeys(array $state): string {
    $policy=achbotAutoDeletePolicy($state);
    $version=achbotAutoDeleteVersion($state);
    $on=$policy['enabled']==='on';
    $status=match($policy['enabled']) {
        'on'=>achbotMessage('admin_settings.auto_delete.on'),
        'off'=>achbotMessage('admin_settings.auto_delete.off'),
        default=>achbotMessage('admin_settings.auto_delete.invalid'),
    };
    return json_encode(['inline_keyboard'=>[
        [achbotInlineButton($status,'ad|'.($on || $policy['enabled']===null?'off':'on').'|'.$version)],
        [achbotInlineButton(achbotMessage('admin_settings.auto_delete.days',[
            'value'=>$policy['days']??achbotMessage('admin_settings.auto_renew.invalid_stored')]),'ad|days|'.$version)],
        [achbotInlineButton(achbotMessage('legacy_buttons.back_button'),'botSettings')]
    ]],JSON_THROW_ON_ERROR);
}

function achbotAutoDeleteSettingsRoute(mysqli $db,int $actor,$update,array $cached,string $cancelKey): bool {
    $action=$update->callback_query->data??null;
    $callback=is_string($action) && str_starts_with($action,'ad|');
    $pending=preg_match('/\AautoDeleteDays_([a-f0-9]{24})\z/D',(string)($cached['step']??''),$editor)===1;
    $text=$update->message->text??null;
    if (!$callback && (!$pending || isset($update->callback_query) || !is_string($text) ||
        $text===achbotMessage('legacy_buttons.cancel') || Conversation\homeRequested($update,$actor))) return false;
    $source=Conversation\source($update,$actor,$callback);
    $primary=(int)$GLOBALS['admin'];
    $updateId=$update->update_id??null;
    if (!$source || !is_int($updateId) || $updateId<=0 || !achbotAdminCanFor($db,$actor,$primary,'bot_settings')) return true;
    $title=achbotMessage('admin_settings.auto_delete.title');
    $failed=achbotMessage('admin_settings.auto_delete.failed');
    $authorize=static function(mysqli $db) use ($actor,$primary): void {
        if (!achbotAdminCanLocked($db,$actor,$primary,'bot_settings'))
            throw new DomainException('auto_delete_role_revoked');
    };
    $days=null;
    if ($callback) {
        if (!Conversation\verifiedCallback($update,$actor,$source->message_id)) return true;
        if ($action!=='ad|m' && !preg_match('/\Aad\|(days|on|off)\|([a-f0-9]{24})\z/D',$action,$match)) return true;
        $state=achbotAutoDeleteRead($db);
        if ($state===null) {alert($failed,true);return true;}
        $version=achbotAutoDeleteVersion($state);
        if ($action!=='ad|m' && $version!==$match[2]) {
            alert($failed,true);
            Conversation\replaceTransient($actor,$source->message_id,$title,achbotAutoDeleteSettingsKeys($state));
            return true;
        }
        $command=$match[1]??'menu';
        if ($command==='menu' || $command==='days') {
            $edit=$command==='days';
            $row=Conversation\transitionEditor($db,$actor,$cached,$edit?'autoDeleteDays_'.$version:'none',
                $edit?$updateId.':'.time():null,$authorize,$update);
            if (!$row) return true;
            if ($edit) {
                $response=sendMessage(achbotMessage('admin_settings.auto_delete.prompt'),$cancelKey,'HTML',$actor);
                $id=Conversation\acknowledgedMessage($response,$actor);
                if ($id!==null && $id!==$source->message_id)
                    try {delMessage($source->message_id,$actor);} catch (Throwable $ignored) {}
            } else {
                if (Conversation\abandonedEditorPresentation($row,$actor)==='reply')
                    Conversation\removeReplyKeyboard(achbotMessage('legacy_messages.operation_canceled'),$actor);
                Conversation\replaceTransient($actor,$source->message_id,$title,achbotAutoDeleteSettingsKeys($state));
            }
            return true;
        }
    } else {
        $generation=Conversation\editorOpeningGeneration($cached);
        if (!$generation || !Conversation\updateAfterOpening($generation,$updateId,$source->date??null)) return true;
        $version=$editor[1];
        $command='days';
        $digits=\AchBot\Presentation\Text\decimalDigits(trim($text));
        $days=achbotServiceNonnegative(ltrim($digits,'0'));
        if (achbotAutoDeleteDeadline($days,time())===null) {
            sendMessage(achbotMessage('admin_settings.auto_delete.invalid_input'),$cancelKey,'HTML',$actor);
            return true;
        }
    }

    // Existing writer owns the installation lock, current actor and exact
    // settings document. Invalid or stale actions cannot invert a newer choice.
    $saved=achbotMutateBotStates(static function(array $state) use ($version,$command,$days): array {
        if (achbotAutoDeleteVersion($state)!==$version) throw new DomainException('auto_delete_policy_changed');
        if ($command==='days') {
            if (achbotAutoDeleteDeadline($days,time())===null) throw new DomainException('auto_delete_days_invalid');
            $state['autoDeleteDays']=$days;
        } else {
            $policy=achbotAutoDeletePolicy($state);
            if ($command==='on' && ($policy['enabled']!=='off' || $policy['days']===null))
                throw new DomainException('auto_delete_enable_invalid');
            $state['autoDeleteEnabled']=$command;
        }
        $state['autoDeleteRevision']=bin2hex(random_bytes(12));
        return $state;
    },static function(mysqli $db) use ($actor,$cached,$update,$authorize): void {
        $row=Conversation\lockEditor($db,$actor,$cached);
        $authorize($db);
        if (achbotAutoDeleteRead($db)===null) throw new DomainException('auto_delete_policy_invalid');
        Conversation\writeEditorLocked($db,$row,'none',null,$update);
    });
    if (!$saved) {
        if ($callback) alert($failed,true);
        else sendMessage($failed,$cancelKey,'HTML',$actor);
        return true;
    }
    $keys=achbotAutoDeleteSettingsKeys($GLOBALS['botState']);
    if ($callback) {
        if (Conversation\abandonedEditorPresentation($cached,$actor)==='reply')
            Conversation\removeReplyKeyboard(achbotMessage('legacy_messages.operation_canceled'),$actor);
        Conversation\replaceTransient($actor,$source->message_id,$title,$keys);
    } else {
        Conversation\removeReplyKeyboard(achbotMessage('legacy_messages.saved_successfuly'),$actor);
        sendMessage($title,$keys,'HTML',$actor);
    }
    return true;
}
