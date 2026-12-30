<?php
declare(strict_types=1);
namespace AchBot\Presentation\Customer;

use AchBot\Presentation\AdminRich as R;
use AchBot\Presentation\HomeIntro;
use AchBot\Presentation\Text;
use AchBot\Telegram\Conversation;
use AchBot\Telegram\Presentation\RichLabel;
use AchBot\Telegram\Response;

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/HomeIntro.php';
require_once __DIR__.'/../Telegram/Conversation.php';

function facts(array $pairs): array {
    $rows=[];
    foreach ($pairs as [$label,$value]) $rows[]=[R\customerCell($value),R\customerCell(new RichLabel($label))];
    return factTable($rows);
}

function factTable(array $rows): array {
    return ['type'=>'table','cells'=>$rows,'is_compact'=>false,'is_bordered'=>true];
}

/** The ordinary binders have already escaped names for HTML. Rich text is literal. */
function literal(string $html): string {
    return html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8');
}

function account(int $actor,string $name,string $username,string $balance,int $orders,string $phone): array {
    $handle=literal($username);
    if (preg_match('/\A@?([A-Za-z0-9_]{1,32})\z/D',$handle,$match))
        $handle=R\copyValue($match[1],'@'.$match[1]);
    return [
        ['type'=>'table','is_bordered'=>false,'is_compact'=>true,'cells'=>[[
            R\customerCell(['type'=>'bold','text'=>new RichLabel(\achbotMessage('legacy_buttons.my_info'))])
        ]]],
        facts([
            [\achbotMessage('customer_views.balance'),['type'=>'bold','text'=>$balance]],
            [\achbotMessage('customer_views.identity'),R\copyValue((string)$actor)],
            [\achbotMessage('customer_views.orders'),(string)$orders],
            [\achbotMessage('customer_views.name'),literal($name)],
            [\achbotMessage('customer_views.username'),$handle],
            [\achbotMessage('customer_views.phone'),literal($phone)],
        ]),
    ];
}

/** Keep configured destinations in their original order. Only Back is a callback. */
function guides(array $rows,string $support,bool $hasChannel=false): ?array {
    $back=array_pop($rows);
    if (!$rows || ($back[0]['callback_data']??null)!=='mainMenu') return null;
    $blocks=[R\heading(new RichLabel(\achbotMessage('customer_views.guides'))),
        R\paragraph(\achbotMessage('customer_views.choose'))];
    foreach ($rows as $index=>$row) {
        $url=$row[0]['url']??'';
        $title=$row[0]['text']??'';
        if (count($row)!==1 || !is_string($url) || $url==='' || Text\destinationUrl($url)!==$url ||
            !is_string($title) || trim($title)==='') return null;
        $blocks[]=['type'=>'buttons','buttons'=>[['text'=>$hasChannel && $index===array_key_last($rows)
            ?new RichLabel($title):$title,'url'=>$url]]];
    }
    if ($support!=='') $blocks[]=R\paragraph([new RichLabel(\achbotMessage('customer_views.support')),$support]);
    return [$blocks,json_encode(['inline_keyboard'=>[$back]],JSON_THROW_ON_ERROR)];
}

/** Clipboard payloads are limited to 256 characters. Leave longer
 * credentials intact as code, never split or abbreviate a credential. */
function copyable(string $value): bool {
    return $value!=='' && mb_strlen($value,'UTF-8')<=256;
}

function credentialBlocks(string $primary,array $backups,array $configs): array {
    $blocks=$quick=$inside=[];
    if (copyable($primary))
        $quick[]=R\copyValue($primary,\achbotMessage('customer_views.primary'))['button']+['style'=>'primary'];
    if (count($backups)===1 && copyable($backups[0]))
        $quick[]=R\copyValue($backups[0],\achbotMessage('customer_views.auxiliary'))['button'];
    if ($quick) $blocks[]=['type'=>'buttons','buttons'=>$quick];
    foreach ([
        [\achbotMessage('customer_views.primary_heading'),$primary!==''?[$primary]:[]],
        [trim(strip_tags(\achbotMessage('subscription.presentation.view_backup_heading'))),$backups],
        [trim(\achbotMessage('subscription.buy_helpers.build_links_and_send_qr.acc_text.2f530a8e37')),$configs]
    ] as [$label,$values]) {
        if (!$values) continue;
        $inside[]=R\paragraph(['type'=>'bold','text'=>new RichLabel($label)]);
        foreach ($values as $value) {
            $inside[]=R\paragraph(copyable($value)
                ?["\u{200E}",R\copyValue($value)]
                :["\u{2066}",['type'=>'code','text'=>$value],"\u{2069}"]);
        }
    }
    if ($inside) $blocks[]=['type'=>'details','summary'=>new RichLabel(\achbotMessage('customer_views.links')),
        'blocks'=>$inside];
    return $blocks;
}

function subscription(array $view,array $rows): ?array {
    foreach ([0,1] as $i)
        if (count($rows[$i]??[])!==2 || array_column($rows[$i],'callback_data')!==['wizwizch','wizwizch']) return null;
    if (count($rows)<3) return null;
    $blocks=[facts([
        [\achbotMessage('customer_views.status'),new RichLabel($view['status'])],
        [\achbotMessage('customer_views.login'),copyable($view['login'])?R\copyValue($view['login']):$view['login']],
        [$rows[1][1]['text'],new RichLabel($rows[1][0]['text'])],
        [$rows[0][1]['text'],new RichLabel($rows[0][0]['text'])],
        [\achbotMessage('customer_views.service'),$view['service']],
        [\achbotMessage('customer_views.category'),$view['category']],
        [\achbotMessage('legacy_buttons.plan_name'),$view['plan']],
    ])];
    if ($view['plan_warning'])
        $blocks[]=R\paragraph(new RichLabel(\achbotMessage('subscription.account_details.get_order_status_text.label.ff02acf7a2')));
    if ($view['notice']!=='') $blocks[]=R\paragraph(new RichLabel(literal($view['notice'])));
    array_push($blocks,...credentialBlocks($view['primary'],$view['backups'],$view['configs']));
    if ($view['change_hint'])
        $blocks[]=R\paragraph(new RichLabel(literal(\achbotMessage('subscription.presentation.config_message.text.359fef2e2b'))));
    $actions=array_slice($rows,2);
    foreach ($actions as &$row) foreach ($row as &$button) {
        $action=$button['callback_data']??'';
        if (str_starts_with($action,'renewAccountAsk')) $button['style']='success';
        elseif (str_starts_with($action,'toggleAutoRenew')) $button['style']='primary';
        elseif (str_starts_with($action,'deleteMyConfig')) $button['style']='danger';
    }
    unset($row,$button);
    return [$blocks,json_encode(['inline_keyboard'=>$actions],JSON_THROW_ON_ERROR)];
}

/** null permits the original presentation. An unknown result is final.
 * Only the existing owned-transient path may retire navigation controls. */
function deliver(?array $view,int $actor,?int $target,bool $owned=false): ?bool {
    if ($view===null || $actor<=0) return null;
    [$blocks,$keys]=$view;
    if (!R\fits(...R\cost($blocks))) return null;
    $doc=['blocks'=>$blocks,'is_rtl'=>false];
    if (!empty($view['skip_entity_detection'])) $doc['skip_entity_detection']=true;
    try {
        if ($owned && $target!==null) {
            $report=Conversation\replaceTransientResult($actor,$target,$doc,$keys);
            $outcome=$report['edit_outcome'];
            if ($report['message_id']!==null) return true;
            if (isset($outcome['reason'])) return false;
        } else {
            $result=$target===null?\sendMessage($doc,$keys,'HTML',$actor):\editText($target,$doc,$keys,'HTML',$actor);
            $outcome=Response\messageDeliveryOutcome($result,(string)$actor,$target);
        }
    } catch (\Throwable $error) {
        error_log('achbot_customer_rich_unknown class='.get_class($error));
        return false;
    }
    if ($outcome['result']==='acknowledged') return true;
    if ($outcome['result']==='rejected' && in_array($outcome['code'],[400,404],true)) return null;
    error_log('achbot_customer_rich_unconfirmed result='.$outcome['result']);
    return false;
}
