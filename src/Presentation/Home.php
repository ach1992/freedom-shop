<?php
declare(strict_types=1);
namespace AchBot\Presentation\Home;

use AchBot\Presentation\AdminRich as Rich;
use AchBot\Telegram\Conversation;
use AchBot\Telegram\Presentation;
use AchBot\Telegram\Response;
use AchBot\Presentation\HomeIntro;

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/HomeIntro.php';
require_once __DIR__.'/../Telegram/Conversation.php';
require_once __DIR__.'/../Telegram/Markup.php';
require_once __DIR__.'/../Telegram/Presentation.php';

/** Rearrange only the primary rows. Keep each conditional, custom, staff,
 * agency and utility action from the canonical keyboard exactly once. */
function rows(array $source): array {
    $primary=[];$rest=[];
    $groups=[
        ['trialOffer','getTestAccount'],
        ['buySubscription','mySubscriptions','agentConfigsList'],
        ['increaseMyWallet','myInfo'],
        ['reciveApplications','inviteFriends']
    ];
    $known=array_flip(array_merge(...$groups));
    foreach ($source as $row) {
        if (!is_array($row) || !array_is_list($row) || !$row || count($row)>8) return $source;
        $extra=[];
        foreach ($row as $button) {
            $action=$button['callback_data']??'';
            if (!is_string($action)) return $source;
            if (!isset($known[$action])) {$extra[]=$button;continue;}
            if (isset($primary[$action])) return $source;
            if ($action==='buySubscription') $button['style']='primary';
            if ($action==='trialOffer' || $action==='getTestAccount') $button['style']='success';
            $primary[$action]=$button;
        }
        if ($extra) $rest[]=$extra;
    }
    $rows=[];
    foreach ($groups as $group) {
        $line=[];
        foreach ($group as $action) if (isset($primary[$action])) $line[]=$primary[$action];
        if ($line) $rows[]=$line;
    }
    return array_merge($rows,$rest);
}

/** Unsupported formatting stays intact on the ordinary path. */
function document(string $html,string $keys,int $actor,bool $compact=false,string $abandoned='idle'): ?array {
    $policy=Presentation\policy();
    if (($policy['rich_home_enabled']??false)!==true || $actor<=0) return null;
    $source=json_decode($keys,true)['inline_keyboard']??null;
    if (!is_array($source) || !$source || !array_is_list($source)) return null;
    foreach ($source as $i=>$row) {
        if (!is_array($row)) return null;
        foreach ($row as $j=>$button)
            if (is_array($button)) unset($source[$i][$j]['_ach_icon']);
    }
    $blocks=Presentation\richButtonRows(rows($source));
    if ($blocks===null) return null;
    foreach ($blocks as &$block) {
        foreach ($block['buttons'] as &$button) {
            $action=$button['callback_data']??'';
            if (str_starts_with($action,'showMainButtonAns'))
                $button['text']=Presentation\Authored::rich($button['text']->text,
                    Presentation\Authored::get('main',(int)substr($action,strlen('showMainButtonAns'))));
            else $button['text']=new Presentation\RichLabel($button['text']->text,true,
                $action==='requestAgency'?'requestAgency':null);
        }
        unset($button);
    }
    unset($block);
    $intro=HomeIntro\introduction($html,$actor,$compact,$abandoned,
        is_array($policy['home_icons']??null)?$policy['home_icons']:[]);
    if ($intro===null) return null;
    $all=array_merge($intro,$blocks);
    if (!Rich\fits(...Rich\cost($all))) return null;
    // Home introductions can include public help URLs and mentions.
    // Retain Telegram's default entity detection for this customer surface.
    $rich=['blocks'=>$all,'is_rtl'=>false];
    // The pack's alternative may contain a variation selector absent from
    // the original. Budget both representations before the first request.
    $wire=Presentation\prepare('sendRichMessage',['rich_message'=>$rich])['rich_message'];
    return $wire===$rich || Rich\fits(...Rich\cost($wire['blocks']))?$rich:null;
}

/** Return to the current webhook actor's own menu, never a notification
 * recipient's. The domain owner has already committed any cancellation.
 * "reply" owns one keyboard removal; "notified" leaves it to the separate
 * receipt recovery notice. Neither repeats the notice in the menu. */
function navigate(int $actor,string $abandoned='idle',?int $edit=null,
    bool $retireRejectedControls=false,?string $ordinary=null): bool {
    if ($actor<=0 || $actor!==(int)($GLOBALS['from_id']??0)) return false;
    if ($abandoned==='reply')
        Conversation\removeReplyKeyboard(\achbotMessage('legacy_messages.operation_canceled'),$actor);
    $home=(Presentation\policy()['rich_home_enabled']??false)===true
        ?\achbotCurrentMessage('start_message'):($ordinary??\achbotCurrentMessage('reached_main_menu'));
    return present($home,\getMainKeys(),$actor,$edit,true,$abandoned,$retireRejectedControls);
}

/** Some financial editors own a specific, already approved completion
 * notice. Keep that single removal separate from the optional Home.
 * Presentation failure must not report a committed decision as uncertain. */
function afterCancellation(int $actor,string $notice): void {
    Conversation\removeReplyKeyboard($notice,$actor);
    if ((Presentation\policy()['rich_home_enabled']??false)!==true) return;
    try {
        if (navigate($actor,'notified')) return;
    } catch (\Throwable $ignored) {}
    error_log('achbot_cancel_home_unconfirmed actor='.$actor);
}

/** Only disposable Home screens use this path. Preserve exact-target
 * replacement and acknowledgement semantics for checkout and notifications. */
function present(string $html,string $keys,int $actor,?int $edit=null,bool $compact=false,
    string $abandoned='idle',bool $retireRejectedControls=false): bool {
    $rich=document($html,$keys,$actor,$compact,$abandoned);
    if ($rich!==null) {
        if ($edit!==null) {
            $report=Conversation\replaceTransientResult($actor,$edit,$rich,null,$retireRejectedControls);
            // Target-specific failure already took the single replacement
            // path. Its send may be unknown, so never retry as ordinary.
            $outcome=$report['edit_outcome'];
            if (($outcome['reason']??null)!==null) return $report['message_id']!==null;
        } else {
            $outcome=Response\deliveryOutcome(\sendMessage($rich,null,'HTML',$actor));
        }
        if ($outcome['result']!=='rejected' || !in_array($outcome['code'],[400,404],true))
            return $outcome['result']==='acknowledged';
    }
    if ((Presentation\policy()['rich_home_enabled']??false)===true)
        $html=HomeIntro\ordinary($html,$actor,$compact,$abandoned);
    if ($abandoned==='inline') $html=Presentation\CatalogOffsets::join("\n\n",[
        \achbotMessage('legacy_messages.operation_canceled'),$html]);
    if ($edit!==null)
        return Conversation\replaceTransient($actor,$edit,$html,$keys,$retireRejectedControls)!==null;
    return Response\isSuccessful(\sendMessage($html,$keys,'HTML',$actor));
}

/** Classify the surface before validating it. A malformed identity must
 * never turn a Home callback into ordinary, unchecked navigation. */
function isMenuBody(object $message): bool {
    if (isset($message->reply_markup)) return false;
    $profile=$wallet=false;
    foreach ($message->rich_message->blocks??[] as $block) {
        if (($block->type??null)!=='buttons') continue;
        foreach ($block->buttons??[] as $button) {
            $action=$button->callback_data??null;
            if ($action==='myInfo') $profile=true;
            if ($action==='increaseMyWallet') $wallet=true;
        }
    }
    return $profile && $wallet;
}

/** Accept the original paragraph and its single-column presentation. Neither
 * can substitute for the separate two-cell identity or an action row. */
function introLine(mixed $block): bool {
    if (($block->type??null)==='paragraph') return true;
    $cells=$block->cells??null;
    if (($block->type??null)!=='table' || !empty($block->is_bordered) ||
        !is_array($cells) || !$cells || !array_is_list($cells)) return false;
    foreach ($cells as $row)
        if (!is_array($row) || count($row)!==1 || !isset($row[0]->text) ||
            !in_array($row[0]->align??'left',['right','left'],true)) return false;
    return true;
}

/** Home owns a disposable body, never a nested CTA or an inline keyboard
 * attached to an unrelated report. Two permanent actions identify the menu. */
function bodyActions(object $message): ?array {
    $blocks=$message->rich_message->blocks??null;
    if (!is_array($blocks) || isset($message->reply_markup)) return null;
    // Previously sent Home menus may still carry their heading.
    $headed=($blocks[0]->type??null)==='heading';
    $at=$headed?1:0;
    while (introLine($blocks[$at]??null)) $at++;
    if (($blocks[$at]->type??null)==='details') {
        foreach ($blocks[$at]->blocks??[] as $child) if (!introLine($child)) return null;
        $at++;
    }
    if (($blocks[$at]->type??null)==='table') {
        $cells=$blocks[$at]->cells??null;
        if (!is_array($cells) || count($cells)!==1 || !is_array($cells[0]??null) || count($cells[0])!==2) return null;
        if (!$headed) {
            $id=$cells[0][0]->text??null;
            if (!isset($message->chat->id)) return null;
            $actor=(string)$message->chat->id;
            // Older signed menus used a code span. Check both the displayed
            // identity and the native clipboard value in current messages.
            if (is_array($id)) {
                if (count($id)!==2 || ($id[0]??null)!=="\u{200E}" ||
                    ($id[1]->type??null)!=='button' || ($id[1]->button->text??null)!==$actor ||
                    ($id[1]->button->copy_text->text??null)!==$actor) return null;
            } elseif (($id->type??null)!=='code' || ($id->text??null)!==$actor) return null;
        }
        $at++;
    } elseif (!$headed || $at!==2 || $blocks[1]->type!=='paragraph') return null;
    $actions=[];
    foreach (array_slice($blocks,$at) as $block) {
        if (($block->type??null)!=='buttons' || !is_array($block->buttons??null)) return null;
        foreach ($block->buttons as $button) {
            $action=$button->callback_data??null;
            if ($action===null && is_string($button->url??null)) continue;
            if (!is_string($action) || isset($actions[$action]) ||
                !\AchBot\Telegram\Markup\richButtonHasCallback($button,$action)) return null;
            $actions[$action]=true;
        }
    }
    return isset($actions['myInfo'],$actions['increaseMyWallet'])?$actions:null;
}

/** Require a signed private, bot-owned Home and the same action in the
 * current actor's keyboard. The destination retains its own business checks. */
function admitted(object $update,int $actor,int $message,callable $current,?callable $onRemoved=null): bool {
    $source=Conversation\source($update,$actor,true);
    if (!$source || !\achbotWebhookIngressAuthenticated() ||
        !Conversation\verifiedCallback($update,$actor,$message,true)) return false;
    $action=$update->callback_query->data;
    if (!isset(bodyActions($source)[$action])) return false;
    foreach (json_decode($current(),true)['inline_keyboard']??[] as $row)
        foreach ($row as $button) if (($button['callback_data']??null)===$action) return true;
    // Only a proven original control can get feedback. It stays rejected.
    if ($onRemoved!==null) $onRemoved($action);
    return false;
}

/** A second, retained Home can be tapped while a customer is still
 * entering text. Only a proven top-level choice leaves these disposable
 * inputs. Dedicated receipt, transfer entry, admin and contact flows keep their
 * own transitions. Never cancel merely because a message was sent. */
function leaveCustomerInput(\mysqli $db,int $actor,array &$user,$update): bool {
    $action=$update->callback_query->data??null;
    // Use the actual current menu, including trial, agency and configured
    // destinations. The admin panel and agency request own their outcomes.
    if (!is_string($action) || in_array($action,['managePanel','requestAgency'],true)) return true;
    $step=(string)($user['step']??'');
    $transfer=str_starts_with($step,'achbotTransferConfirm:');
    // Replacement and both decision buttons belong to the transfer route.
    // In particular, a stale decision must never cancel a newer review.
    if ($transfer && ($action==='transferMyWallet' || str_starts_with($action,'wt_'))) return true;
    $amount=preg_match('/\AachbotWalletTopup:amount:([1-9][0-9]*):[1-9][0-9]*:([1-9][0-9]*)\z/D',$step,$opening);
    if (!$amount && !$transfer && !preg_match('/\A(?:
        (?:newTicket|sendTicket|sendMsg)_[1-9][0-9]*_[1-9][0-9]*|
        (?:searchMyConfig|searchAgentConfig|discountCheckout)_[1-9][0-9]*|
        (?:selectPlan|enterAccountName)[1-9][0-9]*_[1-9][0-9]*_(?:none|one|much)|
        (?:selectCustomPlanGB|selectCustomPlanDay|enterCustomPlanName)[1-9][0-9]*(?:_[1-9][0-9]*){1,3}_(?:none|one)
    )\z/Dx',$step)) return true;
    $source=Conversation\source($update,$actor,true);
    if (!$source || !Conversation\verifiedCallback($update,$actor,$source->message_id,true)) return true;
    // Rich Home has already passed admitted() at webhook bootstrap.
    if (!isset(bodyActions($source)[$action])) {
        $actions=[];
        foreach ($source->reply_markup->inline_keyboard??[] as $row)
            foreach ($row as $button) if (is_string($button->callback_data??null)) $actions[$button->callback_data]=true;
        // Profile Back (preferences, contact or gift receipt) and direct
        // shortcuts can leave a financial review without a full Home row.
        if (!isset($actions[$action]) || (!$transfer && !isset($actions['myInfo'],$actions['increaseMyWallet']))) return true;
        $current=json_decode(\getMainKeys(),true)['inline_keyboard']??[];
        if (!in_array($action,array_column(array_merge(...$current),'callback_data'),true)) return true;
    }
    // Preserve the top-up route's sequence rule, including Telegram's
    // update ID reset after an idle week.
    if ($amount) {
        $id=$update->update_id??null;
        if (!is_int($id) || $id<=0 || $id===(int)$opening[1] ||
            ($id<(int)$opening[1] && time()-(int)$opening[2]<7*86400)) return false;
    }
    $closed=Conversation\transitionEditor($db,$actor,$user,update:$update);
    if ($closed===null) return false;
    $user['step']='none';$user['temp']=null;
    if (Conversation\abandonedEditorPresentation($closed,$actor)==='reply')
        Conversation\removeReplyKeyboard(\achbotMessage('legacy_messages.operation_canceled'),$actor);
    return true;
}
