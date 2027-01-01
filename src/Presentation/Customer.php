<?php
declare(strict_types=1);
namespace AchBot\Presentation\Customer;

use AchBot\Presentation\AdminRich as R;
use AchBot\Presentation\CustomerLayout as Layout;
use AchBot\Presentation\Text;
use AchBot\Telegram\Conversation;
use AchBot\Telegram\Presentation\RichLabel;
use AchBot\Telegram\Response;

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/HomeIntro.php';
require_once __DIR__.'/../Telegram/Conversation.php';

function facts(array $pairs): array {
    $rows=[];
    foreach ($pairs as $pair) {
        [$label,$value]=$pair;
        $rows[]=Layout\row(new RichLabel($label),$value,$pair[2]??false);
    }
    return Layout\facts($rows);
}

/** The ordinary binders have already escaped names for HTML. Rich text is literal. */
function literal(string $html): string {
    return html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8');
}

function account(int $actor,string $name,string $username,string $balance,int $orders,string $phone): array {
    $handle=literal($username);
    $name=literal($name);
    $phone=literal($phone);
    if (preg_match('/\A@?([A-Za-z0-9_]{1,32})\z/D',$handle,$match))
        $handle=R\copyValue($match[1],'@'.$match[1]);
    return [
        Layout\title(new RichLabel(\achbotMessage('legacy_buttons.my_info'))),
        facts([
            [\achbotMessage('customer_views.balance'),['type'=>'bold','text'=>Layout\quantity($balance)],true],
            [\achbotMessage('customer_views.identity'),R\copyValue((string)$actor),true],
            [\achbotMessage('customer_views.orders'),(string)$orders,true],
            [\achbotMessage('customer_views.name'),$name,Layout\compactValue($name)],
            [\achbotMessage('customer_views.username'),$handle,is_array($handle) || Layout\compactValue($handle)],
            [\achbotMessage('customer_views.phone'),$phone,Layout\compactValue($phone)],
        ]),
    ];
}

/** Reuse the existing count, Jalali dates and Back without another query. */
function partner(string $body,string $keys): ?array {
    $rows=json_decode($keys,true)['inline_keyboard']??[];
    if (count($rows)!==4 || count($rows[3])!==1 || array_column($rows[3],'callback_data')!==['mainMenu']) return null;
    $back=array_pop($rows);
    $cells=[];
    foreach ($rows as $i=>$pair) {
        if (count($pair)!==2 || array_column($pair,'callback_data')!==['wizwizch','wizwizch']) return null;
        $value=Text\decimalDigits((string)$pair[0]['text']);
        if ($i>0 && !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D',$value)) return null;
        $cells[]=[$i===0?Layout\cell($value,true):Layout\deadline($value),
            Layout\cell(new RichLabel($pair[1]['text']))];
    }
    $lines=preg_split('/\n+/',$body);
    $heading=array_shift($lines);
    $instructions=array_map(static fn($line)=>Layout\cell(new RichLabel($line)),$lines);
    return [[Layout\title(new RichLabel($heading)),Layout\facts($cells),Layout\compactRows($instructions)],
        json_encode(['inline_keyboard'=>[$back]],JSON_THROW_ON_ERROR)];
}

function notifications(string $body,string $status,string $keys): ?array {
    $parts=explode("\n\n",$body);
    if (count($parts)!==3 || !str_ends_with($parts[1],': '.$status)) return null;
    $label=substr($parts[1],0,-strlen(': '.$status));
    return [[Layout\title(new RichLabel(literal($parts[0]))),
        facts([[$label,['type'=>'bold','text'=>$status],true]]),Layout\line($parts[2])],$keys];
}

/** Keep configured destinations in their original order. Only Back is a callback. */
function guides(array $rows,string $support,bool $hasChannel=false): ?array {
    $back=array_pop($rows);
    if (!$rows || ($back[0]['callback_data']??null)!=='mainMenu') return null;
    $blocks=[Layout\title(new RichLabel(\achbotMessage('customer_views.guides'))),
        Layout\line(\achbotMessage('customer_views.choose'))];
    foreach ($rows as $index=>$row) {
        $url=$row[0]['url']??'';
        $title=$row[0]['text']??'';
        if (count($row)!==1 || !is_string($url) || $url==='' || Text\destinationUrl($url)!==$url ||
            !is_string($title) || trim($title)==='') return null;
        $blocks[]=['type'=>'buttons','buttons'=>[['text'=>$hasChannel && $index===array_key_last($rows)
            ?new RichLabel($title):\AchBot\Telegram\Presentation\Authored::rich($title,[]),'url'=>$url]]];
    }
    if ($support!=='') $blocks[]=Layout\line([new RichLabel(\achbotMessage('customer_views.support')),$support]);
    return [$blocks,json_encode(['inline_keyboard'=>[$back]],JSON_THROW_ON_ERROR)];
}

/** Clipboard payloads are limited to 256 characters. Leave longer
 * credentials intact as code, never split or abbreviate a credential. */
function copyable(string $value): bool {
    return $value!=='' && mb_strlen($value,'UTF-8')<=256;
}

/** One complete credential per left-aligned row. Never put a name,
 * decoration or directional marker in the native clipboard payload. */
function credentialSection(string $label,array $values,array $names=[]): array {
    $cells=[Layout\cell(['type'=>'bold','text'=>new RichLabel($label)])];
    foreach ($values as $i=>$value) {
        if (($names[$i]??'')!=='')
            $cells[]=Layout\literalCell(['type'=>'bold','text'=>[
                new RichLabel(\achbotMessage('delivery.location').' '),$names[$i]]]);
        $cells[]=Layout\literalCell(copyable($value)?R\copyValue($value):['type'=>'code','text'=>$value]);
    }
    return Layout\compactRows($cells);
}

/** Reopen keeps its paired shortcuts. Delivery keeps its own captions
 * and separate shortcut rows. Both expose values directly without a shortcut. */
function credentialBlocks(string $primary,array $backups,array $configs,array $names=[],
    bool $delivery=false,array $guidance=[]): array {
    $quick=$inside=[];
    if ($primary!=='') {
        if (copyable($primary)) {
            $label=$delivery?\achbotMessage('delivery.primary'):\achbotMessage('customer_views.primary');
            $quick[]=R\copyValue($primary,$label)['button']+['style'=>'primary'];
        }
        $inside[]=credentialSection($delivery?\achbotMessage('delivery.primary_heading'):
            \achbotMessage('customer_views.primary_heading'),[$primary]);
    }
    if ($backups) {
        if (count($backups)===1 && copyable($backups[0])) {
            $label=$delivery?\achbotMessage('delivery.auxiliary'):\achbotMessage('customer_views.auxiliary');
            $quick[]=R\copyValue($backups[0],$label)['button'];
        }
        $inside[]=credentialSection($delivery?\achbotMessage('delivery.backup_heading'):
            trim(strip_tags(\achbotMessage('subscription.presentation.view_backup_heading'))),$backups);
    }
    if ($configs)
        $inside[]=credentialSection($delivery?\achbotMessage('delivery.configs'):
            trim(\achbotMessage('subscription.buy_helpers.build_links_and_send_qr.acc_text.2f530a8e37')),$configs,$names);
    if (!$quick) return [...$guidance,...$inside];
    $blocks=[];
    foreach (array_chunk($quick,$delivery?1:2) as $row)
        $blocks[]=['type'=>'buttons','buttons'=>$row];
    $summary=$delivery?\achbotMessage('delivery.links'):new RichLabel(\achbotMessage('customer_views.links'));
    return [...$blocks,...$guidance,['type'=>'details','summary'=>$summary,'blocks'=>$inside]];
}

function subscription(array $view,array $rows): ?array {
    foreach ([0,1] as $i)
        if (count($rows[$i]??[])!==2 || array_column($rows[$i],'callback_data')!==['wizwizch','wizwizch']) return null;
    if (count($rows)<3) return null;
    $copyLogin=copyable($view['login']);
    $blocks=[facts([
        [\achbotMessage('customer_views.status'),new RichLabel($view['status']),Layout\compactValue($view['status'])],
        [\achbotMessage('customer_views.login'),$copyLogin?R\copyValue($view['login']):$view['login'],Layout\compactValue($view['login'])],
        [$rows[1][1]['text'],new RichLabel(Layout\generatedUnits($rows[1][0]['text'])),true],
        [$rows[0][1]['text'],new RichLabel(Layout\generatedUnits($rows[0][0]['text'])),true],
        [\achbotMessage('customer_views.service'),$view['service'],Layout\compactValue($view['service'])],
        [\achbotMessage('customer_views.category'),$view['category'],Layout\compactValue($view['category'])],
        [\achbotMessage('legacy_buttons.plan_name'),$view['plan'],Layout\compactValue($view['plan'])],
    ])];
    if ($view['plan_warning'])
        $blocks[]=Layout\line(new RichLabel(\achbotMessage('subscription.account_details.get_order_status_text.label.ff02acf7a2')));
    if ($view['notice']!=='') $blocks[]=Layout\line(new RichLabel(literal($view['notice'])));
    array_push($blocks,...credentialBlocks($view['primary'],$view['backups'],$view['configs'],$view['names']??[]));
    if ($view['change_hint'])
        $blocks[]=Layout\line(new RichLabel(literal(\achbotMessage('subscription.presentation.config_message.text.359fef2e2b'))));
    $actions=array_slice($rows,2);
    foreach ($actions as &$row) foreach ($row as &$button) {
        $action=$button['callback_data']??'';
        if (str_starts_with($action,'renewAccountAsk')) $button['style']='primary';
        elseif (str_starts_with($action,'toggleAutoRenew')) $button['style']=$view['auto_renew']?'success':'danger';
        elseif (str_starts_with($action,'deleteMyConfig')) $button['style']='danger';
    }
    unset($row,$button);
    return [$blocks,json_encode(['inline_keyboard'=>$actions],JSON_THROW_ON_ERROR)];
}

/** null permits the original presentation. An unknown result is final.
 * Only the existing owned-transient path may retire navigation controls. */
function deliver(?array $view,int $actor,?int $target,bool $owned=false,?bool &$targetUnavailable=null): ?bool {
    $targetUnavailable=false;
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
    // Only the caller can decide whether a non-owned view may be sent anew.
    if (!$owned && $target!==null && Response\editTargetFailure($result)!==null) {
        $targetUnavailable=true;
        return false;
    }
    if ($outcome['result']==='rejected' && in_array($outcome['code'],[400,404],true)) return null;
    error_log('achbot_customer_rich_unconfirmed result='.$outcome['result']);
    return false;
}
