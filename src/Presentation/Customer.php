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
    foreach ($pairs as [$label,$value]) $rows[]=[R\cell($value),R\cell(new RichLabel($label),true)];
    return ['type'=>'table','cells'=>$rows,'is_compact'=>true,'is_bordered'=>true];
}

/** The ordinary binders have already escaped names for HTML. Rich text is literal. */
function literal(string $html): string {
    return html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8');
}

function account(int $actor,string $name,string $username,string $balance,int $orders,string $phone): array {
    $handle=literal($username);
    if (preg_match('/\A[A-Za-z0-9_]+\z/D',$handle)) $handle='@'.$handle;
    return [
        R\heading(new RichLabel(\achbotMessage('legacy_buttons.my_info'))),
        facts([
            [\achbotMessage('customer_views.balance'),['type'=>'bold','text'=>$balance]],
            [\achbotMessage('customer_views.identity'),['type'=>'code','text'=>(string)$actor]],
            [\achbotMessage('customer_views.orders'),(string)$orders],
            [\achbotMessage('customer_views.name'),literal($name)],
            [\achbotMessage('customer_views.username'),$handle],
        ]),
        R\paragraph($phone===\achbotMessage('phone_assurance.status_none')
            ?\achbotMessage('customer_views.no_phone'):literal($phone)),
        R\paragraph(new RichLabel(\achbotMessage('customer_views.balance_tip'))),
    ];
}

/** Keep configured destinations in their original order. Only Back is a callback. */
function guides(array $rows,string $support): ?array {
    $back=array_pop($rows);
    if (!$rows || ($back[0]['callback_data']??null)!=='mainMenu') return null;
    $blocks=[R\heading(new RichLabel(\achbotMessage('customer_views.guides'))),
        R\paragraph(\achbotMessage('customer_views.choose'))];
    foreach ($rows as $row) {
        $url=$row[0]['url']??'';
        $title=$row[0]['text']??'';
        if (count($row)!==1 || !is_string($url) || $url==='' || Text\destinationUrl($url)!==$url ||
            !is_string($title) || trim($title)==='') return null;
        $blocks[]=['type'=>'buttons','buttons'=>[['text'=>$title===\achbotMessage('instance_content.help_button')
            ?new RichLabel($title):$title,'url'=>$url]]];
    }
    if ($support!=='') $blocks[]=R\paragraph([new RichLabel(\achbotMessage('customer_views.support')),$support]);
    return [$blocks,json_encode(['inline_keyboard'=>[$back]],JSON_THROW_ON_ERROR)];
}

/** Keep the existing projection, including all display policies and copyable
 * credential bytes. Only tag the catalogue prefixes preceding bold labels. */
function subscription(string $html,array $rows): ?array {
    $pairs=[];
    foreach ([0,1] as $i) {
        if (count($rows[$i]??[])!==2 || array_column($rows[$i],'callback_data')!==['wizwizch','wizwizch']) return null;
        $pairs[]=[$rows[$i][1]['text'],new RichLabel($rows[$i][0]['text'])];
    }
    $parsed=HomeIntro\compile($html);
    if (!$parsed || count($rows)<3) return null;
    $blocks=[facts($pairs)];
    // A double newline inside a credential must never become a block break.
    // The ordinary multipart path already preserves such opaque values.
    if (preg_match('~<code>[^<]*\n\n~u',$html)) return null;
    foreach (HomeIntro\splitText($parsed[0]['text'],"\n\n") as $text) {
        if ($text==='') continue;
        if (is_array($text) && array_is_list($text)) {
            $marked=[];
            foreach ($text as $i=>$part) {
                if (($part['type']??null)==='bold' && is_string($part['text'])) {
                    $part['text']=new RichLabel($part['text']);
                } elseif (is_string($part) && count($blocks)===1) {
                    // The first section contains only status copy and the
                    // code-formatted remark. The latter remains a literal.
                    $part=new RichLabel($part);
                } elseif (is_string($part) && ($text[$i+1]['type']??null)==='bold' &&
                    preg_match('/(?:^|\n)(\X +)\z/u',$part,$tail)) {
                    $before=substr($part,0,-strlen($tail[1]));
                    if ($before!=='') $marked[]=$before;
                    $part=new RichLabel($tail[1]);
                }
                $marked[]=$part;
            }
            $text=$marked;
        }
        $blocks[]=R\paragraph($text);
    }
    return [$blocks,json_encode(['inline_keyboard'=>array_slice($rows,2)],JSON_THROW_ON_ERROR)];
}

/** null permits the original presentation. An unknown result is final.
 * Only the existing owned-transient path may retire navigation controls. */
function deliver(?array $view,int $actor,?int $target,bool $owned=false): ?bool {
    if ($view===null || $actor<=0) return null;
    [$blocks,$keys]=$view;
    if (!R\fits(...R\cost($blocks))) return null;
    $doc=['blocks'=>$blocks,'is_rtl'=>true];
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
