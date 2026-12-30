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
    $blocks=Presentation\richButtonRows(rows($source));
    if ($blocks===null) return null;
    foreach ($blocks as &$block) {
        foreach ($block['buttons'] as &$button) {
            $action=$button['callback_data']??'';
            if (str_starts_with($action,'showMainButtonAns'))
                $button['text']=$button['text']->text;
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

/** Only disposable Home screens use this path. Preserve the existing
 * exact-target replacement semantics and never replay an uncertain send. */
function present(string $html,string $keys,int $actor,?int $edit=null,bool $compact=false,string $abandoned='idle'): void {
    $rich=document($html,$keys,$actor,$compact,$abandoned);
    if ($rich!==null) {
        if ($edit!==null) {
            $report=Conversation\replaceTransientResult($actor,$edit,$rich,null);
            $outcome=$report['edit_outcome'];
            if (($outcome['reason']??null)!==null) return;
        } else {
            $outcome=Response\deliveryOutcome(\sendMessage($rich,null,'HTML',$actor));
        }
        if ($outcome['result']!=='rejected' || !in_array($outcome['code'],[400,404],true)) return;
    }
    if ((Presentation\policy()['rich_home_enabled']??false)===true)
        $html=HomeIntro\ordinary($html,$actor,$compact,$abandoned);
    if ($abandoned==='inline') $html=\achbotMessage('legacy_messages.operation_canceled')."\n\n".$html;
    if ($edit!==null) Conversation\replaceTransient($actor,$edit,$html,$keys);
    else \sendMessage($html,$keys,'HTML',$actor);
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

/** Home owns a disposable body, never a nested CTA or an inline keyboard
 * attached to an unrelated report. Two permanent actions identify the menu. */
function bodyActions(object $message): ?array {
    $blocks=$message->rich_message->blocks??null;
    if (!is_array($blocks) || isset($message->reply_markup)) return null;
    // Previously sent Home menus may still carry their heading.
    $headed=($blocks[0]->type??null)==='heading';
    $at=$headed?1:0;
    while (($blocks[$at]->type??null)==='paragraph') $at++;
    if (($blocks[$at]->type??null)==='details') {
        foreach ($blocks[$at]->blocks??[] as $child) if (($child->type??null)!=='paragraph') return null;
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
function admitted(object $update,int $actor,int $message,callable $current): bool {
    $source=Conversation\source($update,$actor,true);
    if (!$source || !\achbotWebhookIngressAuthenticated() ||
        !Conversation\verifiedCallback($update,$actor,$message,true)) return false;
    $action=$update->callback_query->data;
    if (!isset(bodyActions($source)[$action])) return false;
    foreach (json_decode($current(),true)['inline_keyboard']??[] as $row)
        foreach ($row as $button) if (($button['callback_data']??null)===$action) return true;
    return false;
}
