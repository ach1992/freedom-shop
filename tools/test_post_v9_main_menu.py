#!/usr/bin/env python3
"""Current main-menu roles, feature gates, callback identities and grouping."""
from __future__ import annotations

import json
from pathlib import Path
import subprocess
import tempfile
from catalog_fixture import message

ROOT = Path(__file__).resolve().parents[1]

PHP = r'''<?php
error_reporting(E_ALL);
set_error_handler(static function($level,$message) { throw new ErrorException($message,0,$level); });
$root=$argv[1];
$spec=json_decode($argv[2],true,512,JSON_THROW_ON_ERROR);
require_once $root.'/src/Presentation/Text.php';
require_once $root.'/src/Purchase/AgentPricing.php';
require_once $root.'/messages/loader.php';
$admin=9001;
$from_id=!empty($spec['admin'])?9001:2002;
$userInfo=['is_agent'=>array_key_exists('agent_status',$spec)?(int)$spec['agent_status']:(empty($spec['agent'])?0:1),
           'isAdmin'=>!empty($spec['admin'])||!empty($spec['secondary_admin']),
           'freetrial'=>!empty($spec['trial_eligible'])?'not_used':'used'];
$botState=['agencyState'=>'on','sellState'=>!empty($spec['sales_off'])?'off':'on',
           'testAccount'=>!empty($spec['trial_on'])?'on':'off',
           'sharedExistence'=>'off','individualExistence'=>'off',
           'searchState'=>!empty($spec['search_on'])?'on':'off','supportID'=>'',
           'cooperationUrl'=>!empty($spec['extra'])?'@fixture_partners':'',
           'helpChannel'=>'@fixture_help'];
$botState=array_replace($botState,$spec['state']??[]);
if (!empty($spec['legacy_contact'])) unset($botState['cooperationUrl']);
class Result {
    public int $num_rows;
    private int $index=0;
    public function __construct(private array $rows){$this->num_rows=count($rows);}
    public function fetch_assoc(){return $this->rows[$this->index++]??null;}
}
class Statement {
    public function __construct(private string $kind='custom'){}
    public function execute():bool {return true;}
    public function get_result():Result {
        global $spec;
        if ($this->kind==='banner') return new Result(!empty($spec['no_referral'])?[]:[["value"=>json_encode(["type"=>"text","text"=>"fixture LINK"])]]);
        if ($this->kind==='apps') return new Result(!empty($spec['no_apps'])?[]:[['link'=>'https://fixture.invalid/app','title'=>'Fixture app']]);
        $buttons=[
            ['id'=>7,'type'=>'MAIN_BUTTONSسؤال متداول'],
            ['id'=>8,'type'=>'MAIN_BUTTONSپیگیری سفارش'],
            ['id'=>9,'type'=>'MAIN_BUTTONSراهنمای پرداخت'],
        ];
        $count=$spec['custom_buttons']??(!empty($spec['extra'])?1:0);
        if (!is_int($count) || $count<0 || $count>count($buttons))
            throw new RuntimeException('invalid_fixture_button_count');
        return new Result(array_slice($buttons,0,$count));
    }
    public function close():void {}
}
class DB {
    public function prepare($query):Statement {
        $sql=str_replace(chr(96),'',trim($query));
        if ($sql==="SELECT value FROM setting WHERE type='INVITE_BANNER_TEXT'") return new Statement('banner');
        if ($sql==="SELECT * FROM needed_sofwares WHERE status=1") return new Statement('apps');
        if ($sql!=="SELECT * FROM setting WHERE BINARY LEFT(type,12)=BINARY 'MAIN_BUTTONS' AND CHAR_LENGTH(type)>12")
            throw new RuntimeException('unexpected_custom_button_query');
        return new Statement();
    }
}
$connection=new DB();
require_once $root.'/src/Presentation/MainMenu.php';
require_once $root.'/src/Purchase/Core.php';
require_once $root.'/tools/source_scan.php';
eval(achbotExtractFunction($root.'/config.php','getMainKeys'));
$rows=json_decode(getMainKeys(),true,512,JSON_THROW_ON_ERROR)['inline_keyboard'];
// Every existing role/feature combination must
// have a lossless optional projection, including persisted custom buttons.
require_once $root.'/src/Telegram/Presentation.php';
$blocks=\AchBot\Telegram\Presentation\richButtonRows($rows);
if ($blocks===null || json_encode(array_column($blocks,'buttons'))!==json_encode($rows))
    throw new RuntimeException('rich_menu_projection_mismatch');
function achbotWebhookIngressAuthenticated(): bool {return $GLOBALS['signed']??true;}
$botToken='123:fixture';
$keys=getMainKeys();
$lead=achbotMessage('instance_content.default_start');
if (\AchBot\Presentation\Home\document($lead,$keys,$from_id)!==null) throw new LogicException('unexpected_default');
$achbotTelegramPresentation=['rich_home_enabled'=>true,'premium_emoji_enabled'=>true,
    'premium_emoji_owner_id'=>9001,'home_icons'=>['🏠'=>['id'=>'13','emoji'=>'🏠'],'🔐'=>['id'=>'14','emoji'=>'👤'],'🎁'=>['id'=>'15','emoji'=>'🎁']]];
$rich=\AchBot\Presentation\Home\document($lead,$keys,$from_id);
if (!$rich || $rich['is_rtl'] || count($rich['blocks'])>500 ||
    \AchBot\Presentation\Home\document('<pre>formatted</pre>',$keys,$from_id)!==null) throw new LogicException('home_projection');
require_once $root.'/src/Admin/InstanceContent.php';
$intro=achbotInstanceMessage(['instanceMessages'=>['start_message'=>'HELPCHANNEL & SUPPORTID'],
    'helpChannel'=>'https://t.me/example','supportID'=>'@fixture_help'],'start_message');
$linked=\AchBot\Presentation\Home\document($intro,$keys,$from_id);
if (($linked['skip_entity_detection']??false) || $linked['blocks'][0]['cells'][0][0]['align']!=='right' ||
    ($linked['blocks'][0]['cells'][0][0]['text'][1]??null)!=='https://t.me/example & @fixture_help')
    throw new LogicException('home_link_detection');
$onlyUrl=achbotInstanceMessage(['instanceMessages'=>['start_message'=>'HELPCHANNEL'],
    'helpChannel'=>'https://t.me/example'],'start_message');
foreach ([[$onlyUrl,false],["Intro\n\n".$onlyUrl,false],[$onlyUrl."\n\nHelp",true]] as [$leadText,$brief]) {
    $doc=\AchBot\Presentation\Home\document($leadText,$keys,$from_id,$brief);
    $intro=$doc['blocks'][0];
    $linkCell=($intro['blocks'][0]??$intro)['cells'][0][0];
    if ($linkCell['align']!=='left' || $linkCell['text']!==["\u{200E}",$brief?['type'=>'bold','text'=>$onlyUrl]:$onlyUrl])
        throw new LogicException('standalone_link_direction');
    $menu=(object)['chat'=>(object)['id'=>$from_id],'rich_message'=>json_decode(json_encode($doc))];
    if (!isset(\AchBot\Presentation\Home\bodyActions($menu)['myInfo'])) throw new LogicException('standalone_link_proof');
    $menu->rich_message->blocks[1]->cells[0][0]->text[1]->button->copy_text->text='wrong';
    if (\AchBot\Presentation\Home\bodyActions($menu)!==null) throw new LogicException('standalone_link_id_check');
}
$identity=achbotMessage('instance_content.home_identity');
$url='https://example.org/'.str_repeat('a',880);
$pages=implode("\n\n",array_fill(0,22,'Guide'));
$link=\AchBot\Telegram\Presentation\inputHtml($pages,[['type'=>'text_link','offset'=>0,'length'=>strlen($pages),'url'=>$url]]);
$savedLink=\AchBot\Presentation\HomeIntro\compile($link);
$readLink=achbotInstanceStored(['instanceMessages'=>['start_message'=>['format'=>'rich','blocks'=>$savedLink]]],'start_message');
if ($readLink!==$link || substr_count($readLink,$url)!==1 ||
    count(\AchBot\Presentation\HomeIntro\paragraphs($readLink,$from_id))!==22) throw new LogicException('home_link_roundtrip');
$span=\AchBot\Telegram\Presentation\inputHtml("Title\n\nBody\n".$identity." userid",
    [['type'=>'bold','offset'=>0,'length'=>strlen(mb_convert_encoding("Title\n\nBody\n".$identity." userid",'UTF-16LE','UTF-8'))/2]]);
$split=\AchBot\Presentation\HomeIntro\compile($span);
$formatted=achbotInstanceMessage(['instanceMessages'=>['start_message'=>['format'=>'rich','blocks'=>$split]]],'start_message',$from_id);
$view=\AchBot\Presentation\Home\document($formatted,$keys,$from_id);
if ($view['blocks'][0]['type']!=='details' || $view['blocks'][0]['summary']!==['type'=>'bold','text'=>'Title'] ||
    $view['blocks'][0]['blocks'][0]['cells'][0][0]['text'][1]!==['type'=>'bold','text'=>'Body'] ||
    $view['blocks'][1]['type']!=='table' || substr_count(json_encode($view),(string)$from_id)!==2 ||
    !str_contains(\AchBot\Presentation\HomeIntro\ordinary($formatted,$from_id,false),"<b>Title</b>\n\n<b>Body</b>"))
    throw new LogicException('format_spanning_home_footer');
$testHtml='<b>Offer &amp; details</b>'."\n\n".'🚀 <a href="https://example.org/info">Guide</a>'."\n".
    '<tg-emoji emoji-id="17">🔥</tg-emoji> <i>News</i> <code>123</code>'."\n\n".$identity.' <code>userid</code>';
$stored=\AchBot\Presentation\HomeIntro\compile($testHtml);
if (count($stored)!==1 || $stored[0]['text'][0]['type']!=='bold' ||
    \AchBot\Presentation\HomeIntro\fallback($stored)!==$testHtml ||
    \AchBot\Presentation\HomeIntro\compile('<a href="javascript:alert(1)">x</a>')!==null ||
    \AchBot\Presentation\HomeIntro\fallback([['type'=>'buttons','buttons'=>[]]])!==null)
    throw new LogicException('home_template_contract');
$instance=['instanceMessages'=>['start_message'=>['format'=>'rich','blocks'=>$stored]]];
$achbotTelegramPresentation['home_icons']+=['requestAgency'=>['id'=>'21','emoji'=>'👤'],'identity'=>['id'=>'18','emoji'=>'🪪'],'🚀'=>['id'=>'19','emoji'=>'🚀']];
foreach ([2002,909090] as $viewer) {
    $custom=achbotInstanceMessage($instance,'start_message',$viewer);
    $full=\AchBot\Presentation\Home\document($custom,$keys,$viewer);
    $compact=\AchBot\Presentation\Home\document($custom,$keys,$viewer,compact:true);
    $notice=\AchBot\Presentation\Home\document($custom,$keys,$viewer,compact:true,abandoned:'inline');
    $reply=\AchBot\Presentation\Home\document($custom,$keys,$viewer,abandoned:'reply');
    $cancelStart=\AchBot\Presentation\Home\document($custom,$keys,$viewer,abandoned:'inline');
    if ($full['blocks'][0]['type']!=='details' || !empty($full['blocks'][0]['is_open']) ||
        $full['blocks'][1]['type']!=='table' || $full['blocks'][1]['cells'][0][0]['text'][1]['button']['copy_text']['text']!==(string)$viewer ||
        $compact['blocks'][0]['type']!=='table' || $compact['blocks'][0]['cells'][0][0]['text'][1]!==$full['blocks'][0]['summary'] ||
        $full['blocks'][1]!=$compact['blocks'][1] || $compact['blocks'][2]['type']!=='buttons' ||
        $notice['blocks'][0]['cells'][0][0]['text'][1]->text!==achbotMessage('legacy_messages.operation_canceled') ||
        $cancelStart!=$notice || array_slice($notice['blocks'],1)!=array_slice($compact['blocks'],1) ||
        array_slice($reply['blocks'],0)!=array_slice($compact['blocks'],1)) throw new LogicException('home_identity_return');
    foreach ([$full,$compact,$notice,$reply] as $view) {
        $sentSource=(object)['chat'=>(object)['id'=>$viewer],'rich_message'=>json_decode(json_encode($view,JSON_THROW_ON_ERROR))];
        if (!isset(\AchBot\Presentation\Home\bodyActions($sentSource)['myInfo'])) throw new LogicException('home_action_rows');
    }
    $legacy=json_decode(json_encode($compact,JSON_THROW_ON_ERROR));
    $legacy->blocks[0]=(object)['type'=>'paragraph','text'=>'old slogan'];
    $prior=(object)['chat'=>$sentSource->chat,'rich_message'=>$legacy];
    if (!isset(\AchBot\Presentation\Home\bodyActions($prior)['myInfo'])) throw new LogicException('older_intro');
    $legacy->blocks[0]=json_decode(json_encode($compact['blocks'][0]));
    $legacy->blocks[0]->is_bordered=true;
    if (\AchBot\Presentation\Home\bodyActions($prior)!==null) throw new LogicException('unexpected_intro_table');
    array_splice($legacy->blocks,1,1);
    $legacy->blocks[0]->is_bordered=false;
    if (\AchBot\Presentation\Home\bodyActions($prior)!==null) throw new LogicException('intro_cannot_replace_identity');
    $idCell=$sentSource->rich_message->blocks[0]->cells[0][0];
    $idCell->text[1]->button->copy_text->text='wrong';
    if (\AchBot\Presentation\Home\bodyActions($sentSource)!==null) throw new LogicException('wrong_clipboard');
    $idCell->text=(object)['type'=>'code','text'=>(string)$viewer];
    if (!isset(\AchBot\Presentation\Home\bodyActions($sentSource)['myInfo'])) throw new LogicException('older_code_identity');
    $sentSource->chat->id++;
    if (\AchBot\Presentation\Home\bodyActions($sentSource)!==null) throw new LogicException('foreign_identity');
    if (str_contains(\AchBot\Presentation\HomeIntro\ordinary($custom,$viewer,true),achbotMessage('instance_content.default_return')))
        throw new LogicException('unexpected_home_title');
    $plain=json_encode($full,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $wire=json_encode(\AchBot\Telegram\Presentation\prepare('sendRichMessage',['rich_message'=>$full]),JSON_THROW_ON_ERROR);
    if (substr_count($plain,(string)$viewer)!==2 || str_contains($plain,'custom_emoji') ||
        !str_contains($plain,'🔥') || !str_contains($wire,'"custom_emoji_id":"17"') ||
        !str_contains($wire,'"custom_emoji_id":"18"') || !str_contains($wire,'"custom_emoji_id":"19"') ||
        !str_contains($wire,'"type":"url"')) throw new LogicException('home_template_emoji');
    if (substr_count(\AchBot\Presentation\HomeIntro\ordinary($custom,$viewer,false),(string)$viewer)!==1 ||
        !str_contains(\AchBot\Presentation\HomeIntro\ordinary($custom,$viewer,true),'<b>Offer &amp; details</b>') ||
        str_contains(\AchBot\Presentation\HomeIntro\ordinary($custom,$viewer,true),'Guide') ||
        str_contains(\AchBot\Presentation\HomeIntro\ordinary('<pre>hidden</pre>',$viewer,true),'hidden'))
        throw new LogicException('home_fallback_identity');
}
$wire=['chat_id'=>$from_id,'rich_message'=>$rich];
foreach ([true,false,true] as $flag) {
    $sent=[];
    \AchBot\Telegram\Presentation\dispatch('sendRichMessage',$wire,
        static function($payload) use (&$sent) {$sent[]=$payload;return (object)['ok'=>true];},
        static fn($id)=>$id===9001 && $flag);
    if (count($sent)!==1) throw new LogicException('home_duplicate');
    $result=json_decode(json_encode($sent[0]['rich_message'],JSON_THROW_ON_ERROR));
    $profile=null;
    foreach (array_slice($result->blocks,2) as $row) foreach ($row->buttons as $item) {
        if (($item->callback_data??null)==='myInfo') $profile=$item->text;
        if (($item->callback_data??null)==='requestAgency') {
            if ($flag && (count($item->text)!==2 || $item->text[0]->custom_emoji_id!=='21' ||
                $item->text[1]!==' درخواست همکاری')) throw new LogicException('single_agency_icon');
            if (!$flag && $item->text!=='🤝 درخواست همکاری')
                throw new LogicException('single_agency_fallback');
        }
    }
    if ($flag && ($profile[0]->alternative_text??null)!=='👤') throw new LogicException('pack_alternative');
    if (!$flag && json_encode($result)!==json_encode($rich)) throw new LogicException('unicode_not_restored');
    if ($flag && ($result->blocks[1]->cells[0][1]->text[1][0]->custom_emoji_id??'')!=='18') throw new LogicException('owner_decorations');
}
$source=(object)['rich_message'=>$result,'message_id'=>63,'from'=>(object)['is_bot'=>true,'id'=>123],
    'chat'=>(object)['type'=>'private','id'=>$from_id]];
$old=json_decode(json_encode($source));
array_unshift($old->rich_message->blocks,(object)['type'=>'heading']);
if (!isset(\AchBot\Presentation\Home\bodyActions($old)['myInfo'])) throw new LogicException('existing_home');
array_splice($old->rich_message->blocks,0,1);
array_splice($old->rich_message->blocks,1,1);
if (\AchBot\Presentation\Home\bodyActions($old)!==null) throw new LogicException('missing_identity');
$frame=(object)['message'=>$source,'from'=>(object)['is_bot'=>false,'id'=>$from_id]];
$update=(object)['callback_query'=>$frame];
foreach ($rows as $row) foreach ($row as $b) {
    if (!isset($b['callback_data'])) continue;
    $frame->data=$b['callback_data'];
    if (!\AchBot\Presentation\Home\admitted($update,$from_id,63,static fn()=>$keys) ||
        \AchBot\Presentation\Home\admitted($update,$from_id,62,static fn()=>$keys) ||
        \AchBot\Presentation\Home\admitted($update,$from_id,63,static fn()=>'{}') ||
        \AchBot\Telegram\Conversation\verifiedCallback($update,$from_id,63)) throw new LogicException('body_proof');
}
$frame->data='myInfo';
$configSource=file_get_contents($root.'/config.php');
$begin=strpos($configSource,'$homeSource=$update');
$guard=substr($configSource,$begin,strpos($configSource,'$supportID =',$begin)-$begin);
if (substr_count($guard,' exit;')!==1) throw new LogicException('dispatcher_guard');
$guard=str_replace(' exit;',' return false;',$guard).' return true;';
function alert($text){$GLOBALS['homeAnswers'][]=$text;}
$dispatch=static function($message,$current,?array $profile=null,?array $states=null) use($guard,$frame,$from_id,$admin) {
    $callback=clone $frame;
    $callback->message=$message;
    $update=(object)['callback_query'=>$callback];
    $userInfo=$profile??['userid'=>$from_id];$message_id=63;
    $botState=$states??$GLOBALS['botState'];
    $snapshot=$userInfo;
    $result=eval(str_replace("'getMainKeys'",'static fn()=>$current',$guard));
    if ($snapshot!==$userInfo) throw new LogicException('home_editor_changed');
    return $result;
};
if (!$dispatch($source,$keys) || $dispatch($source,'{}')) throw new LogicException('dispatcher_current');
// Replay a real previously rendered Home against the current role/menu.
if ($from_id!==$admin) {
    foreach (['buySubscription','agentOneBuy','agentMuchBuy'] as $action) {
        if (!isset(\AchBot\Presentation\Home\bodyActions($source)[$action])) continue;
        $frame->data=$action;
        $actor=$userInfo+['userid'=>$from_id,'step'=>'enterAccountName7_1_none','temp'=>'unchanged'];
        $denials=[[$actor,array_replace($botState,['sellState'=>'off']),'legacy_messages.selling_is_off']];
        if ($action!=='buySubscription') {
            $denials[]=[array_replace($actor,['is_agent'=>0]),$botState,'purchase.catalogue.alert.10fd7f4fa9'];
            $denials[]=[$actor,array_replace($botState,['agencyState'=>'off']),'purchase.catalogue.alert.10fd7f4fa9'];
        }
        foreach ($denials as [$profile,$states,$error]) {
            $current=achbotMainMenuForContext($connection,$profile,$from_id,$admin,$states);
            $homeAnswers=[];
            if ($dispatch($source,$current,$profile,$states) || $homeAnswers!==[achbotMessage($error)])
                throw new LogicException('stale_home_buy_'.$action);
            $homeAnswers=[];
            $foreign=json_decode(json_encode($source));$foreign->from->id=124;
            $signed=false;
            if ($dispatch($source,$current,$profile,$states)) throw new LogicException('unsigned_home_purchase');
            $signed=true;
            if ($dispatch($foreign,$current,$profile,$states) || $dispatch($source,$current,[],$states) ||
                !$dispatch($source,$keys,$actor,$botState) || $homeAnswers) throw new LogicException('home_purchase_proof');
        }
    }
    $frame->data='myInfo';
}
$bad=json_decode(json_encode($source));
$cell=$bad->rich_message->blocks[1]->cells[0][0];
$btn=$cell->text[1]->button;
$btn->text='wrong';
if ($dispatch($bad,$keys)) throw new LogicException('dispatcher_wrong_label');
$btn->text=(string)$from_id;
$btn->copy_text->text='wrong';
if ($dispatch($bad,$keys)) throw new LogicException('dispatcher_wrong_copy');
$cell->text=(object)['type'=>'code','text'=>(string)$from_id];
if (!$dispatch($bad,$keys)) throw new LogicException('dispatcher_code');
array_unshift($bad->rich_message->blocks,(object)['type'=>'heading']);
if (!$dispatch($bad,$keys)) throw new LogicException('dispatcher_headed');
$bad->rich_message->blocks=[(object)['type'=>'buttons','buttons'=>[(object)['callback_data'=>'other']]]];
if (!$dispatch($bad,'{}')) throw new LogicException('dispatcher_unrelated');
$signed=false;
if (\AchBot\Presentation\Home\admitted($update,$from_id,63,static fn()=>$keys)) throw new LogicException('unsigned');
$signed=true;$source->from->id=124;
if (\AchBot\Presentation\Home\admitted($update,$from_id,63,static fn()=>$keys)) throw new LogicException('foreign_bot');
$source->from->id=123;$frame->data='walletGift';
if (\AchBot\Presentation\Home\admitted($update,$from_id,63,static fn()=>$keys)) throw new LogicException('forged');
$retry=[];
\AchBot\Telegram\Presentation\dispatch('sendRichMessage',$wire,static function($packet) use (&$retry) {
    $retry[]=$packet;
    return (object)['ok'=>false,'error_code'=>400,'description'=>'Bad Request: RICH_MESSAGE_EMOJI_INVALID'];
},static fn()=>true);
if (count($retry)!==2 || $retry[1]!==$wire) throw new LogicException('pack_rejection');
$plainRows=array_column(array_slice($rich['blocks'],2),'buttons');

function sendMessage($body,$keys,$mode,$actor) {
    $GLOBALS['lastBody']=$body;
    $GLOBALS['delivery'][]=[is_array($body),$keys,$actor];
    return $GLOBALS['answer'];
}
foreach ([400,404,403,429,500,null] as $code) {
    $delivery=[];
    $answer=$code===null?null:(object)['ok'=>false,'error_code'=>$code,'description'=>'fixture'];
    \AchBot\Presentation\Home\present($lead,$keys,$from_id);
    $expected=[[true,null,$from_id]];
    if (in_array($code,[400,404],true)) $expected[]=[false,$keys,$from_id];
    if ($delivery!==$expected) throw new LogicException('home_delivery');
}
foreach (['inline','reply'] as $abandoned) {
    $delivery=[];
    $answer=(object)['ok'=>false,'error_code'=>400,'description'=>'fixture'];
    \AchBot\Presentation\Home\present($custom,$keys,$viewer,abandoned:$abandoned);
    if (count($delivery)!==2 || str_contains($lastBody,'Offer') || str_contains($lastBody,'Guide') ||
        substr_count($lastBody,(string)$viewer)!==1 ||
        substr_count($lastBody,achbotMessage('legacy_messages.operation_canceled'))!==(int)($abandoned==='inline'))
        throw new LogicException('cancelled_home_fallback');
}
function editText($messageId,$body,$keys,$mode) {
    $GLOBALS['education']=['body'=>$body,'rows'=>json_decode($keys,true,512,JSON_THROW_ON_ERROR)['inline_keyboard'],'mode'=>$mode];
}
$education=null;
$data='reciveApplications';$message_id=100;$supportID=$botState['supportID']??'';
$source=file_get_contents($root.'/botRuntime.php');
$start=strpos($source,"if(\$data == 'reciveApplications')");
$end=strpos($source,'// Final ordinary-editor cancellation',$start);
if ($start===false || $end===false) throw new RuntimeException('fixture_education_source_missing');
eval(substr($source,$start,$end-$start));
echo json_encode(['home'=>$rows,'rich'=>$plainRows,'education'=>$education],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
'''


def check(root: Path = ROOT) -> dict:
    def button(callback, key):
        return {"callback_data": callback, "text": message(key)}
    def legacy(callback, key):
        return button(callback, "legacy_buttons." + key)
    agency = [legacy("requestAgency", "request_agency")]
    agency_settings = [legacy("agencySettings", "agency_setting")]
    charge = legacy("increaseMyWallet", "sharj")
    buy = legacy("buySubscription", "buy_subscriptions")
    bulk = [legacy("agentOneBuy", "agent_one_buy"), legacy("agentMuchBuy", "agent_much_buy")]
    trial = [legacy("getTestAccount", "test_account")]
    account = [legacy("myInfo", "my_info"), legacy("mySubscriptions", "my_subscriptions")]
    agent_account = [legacy("myInfo", "my_info"), legacy("agentConfigsList", "my_subscriptions")]
    referral = [legacy("inviteFriends", "invite_friends"), legacy("reciveApplications", "application_links")]
    add = legacy("showUUIDLeft", "search_config")
    search = legacy("searchUsersConfig", "search_agent_config")
    manage = [button("managePanel", "admin_settings.config.get_main_keys.button.d9c51cced4")]
    help_row = [{"url": "https://t.me/fixture_help", "text": message("instance_content.help_button")}]
    education = [legacy("reciveApplications", "application_links")]
    ticket = [button("supportSection","instance_content.support_button")]
    legacy_contact = [{"url":"https://t.me/legacy_contact","text":message("admin_settings.config.get_main_keys.button.b7d6aa7173")}]
    partner = [{"url": "https://t.me/fixture_partners", "text": message("admin_settings.config.get_main_keys.button.b7d6aa7173")}]
    assert ticket[0]["text"]=="🎫 تیکت پشتیبانی"
    assert partner[0]["text"]==legacy_contact[0]["text"]=="💬 پشتیبانی مستقیم"
    stock = [legacy("availableServers2", "individual_existence")]
    custom = [
        [{"text":"سؤال متداول","callback_data":"showMainButtonAns7"},
         {"text":"پیگیری سفارش","callback_data":"showMainButtonAns8"}],
        [{"text":"راهنمای پرداخت","callback_data":"showMainButtonAns9"}],
    ]
    customer = [agency, [charge,buy], account, referral]
    agent = [agency_settings,[charge],bulk,agent_account,referral]
    staff = [agency,[charge,buy],account,[add,search],education,manage]
    cases = [
        ("ordinary", {}, customer),
        ("no_referral", {"no_referral":True}, customer[:3]+[referral[1:]]),
        ("customer_support", {"state":{"supportButtonState":"on"}}, customer+[ticket]),
        ("agent_support", {"agent":True,"state":{"supportButtonState":"on"}}, agent+[ticket]),
        ("staff_support_hidden", {"admin":True,"state":{"supportButtonState":"on"}}, staff),
        ("eligible_trial", {"trial_on":True,"trial_eligible":True}, customer[:2]+[trial]+customer[2:]),
        ("used_trial", {"trial_on":True}, customer),
        ("agent", {"agent":True}, agent),
        ("agent_trial", {"agent":True,"trial_on":True,"trial_eligible":True}, agent[:3]+[trial]+agent[3:]),
        ("owner", {"admin":True,"trial_on":True}, staff[:2]+[trial]+staff[2:]),
        ("staff_sales_closed", {"secondary_admin":True,"sales_off":True}, [agency,[charge],account,[add,search],education,manage]),
        ("staff_agent_sales_closed", {"secondary_admin":True,"agent":True,"sales_off":True}, [agency_settings,[charge],agent_account,[add,search],education,manage]),
        ("owner_sales_closed", {"admin":True,"sales_off":True}, staff),
        ("owner_nonagent", {"admin":True,"agent_status":-1}, staff[1:]),
        ("customer_sales_closed", {"sales_off":True}, [agency,[charge],account,referral]),
        ("customer_search", {"search_on":True,"extra":True,"custom_buttons":3}, customer+custom+[[add],partner]),
        ("agent_without_import", {"agent":True,"extra":True,"custom_buttons":0}, agent+[partner]),
        ("customer_stock_hidden", {"state":{"individualExistence":"on","sharedExistence":"on"}}, customer),
        ("agent_stock", {"agent":True,"state":{"individualExistence":"on"}}, agent+[stock]),
        ("agent_feature_off_stock_hidden", {"agent":True,"state":{"agencyState":"off","individualExistence":"on"}}, [[charge,buy],agent_account,referral]),
        ("pending_agency_stock_hidden", {"agent_status":2,"state":{"individualExistence":"on"}}, customer[1:]),
        ("rejected_agency_stock_hidden", {"agent_status":-1,"state":{"individualExistence":"on"}}, customer[1:]),
        ("direct_only", {"state":{"cooperationUrl":"@fixture_partners"}}, customer+[partner]),
        ("both_supports", {"state":{"supportButtonState":"on","cooperationUrl":"@fixture_partners"}}, customer+[ticket+partner]),
        ("agent_both_supports", {"agent":True,"state":{"supportButtonState":"on","cooperationUrl":"@fixture_partners"}}, agent+[ticket+partner]),
        ("legacy_contact_inherited", {"legacy_contact":True,"state":{"supportID":"@legacy_contact"}}, customer+[legacy_contact]),
        ("explicit_clear_keeps_legacy_contact_hidden", {"state":{"supportID":"@legacy_contact","cooperationUrl":""}}, customer),
        ("invalid_destination_keeps_legacy_contact_hidden", {"state":{"supportID":"@legacy_contact","cooperationUrl":"javascript:invalid"}}, customer),
        ("null_destination_keeps_legacy_contact_hidden", {"state":{"supportID":"@legacy_contact","cooperationUrl":None}}, customer),
        ("staff_no_help", {"secondary_admin":True,"state":{"helpChannel":""}}, staff[:4]+[manage]),
        ("staff_valid_help_with_no_apps", {"secondary_admin":True,"no_apps":True}, staff),
        ("invalid_help", {"state":{"helpChannel":"javascript:invalid"}}, customer),
        ("no_apps", {"no_apps":True}, customer),
        ("no_agency_help", {"state":{"agencyState":"off","helpChannel":""}}, customer[1:]),
    ]
    # All independent utility/support combinations, for both customer roles,
    # with and without custom buttons. Support must always be the last row,
    # with no row placeholders or changed action identities.
    from itertools import product
    for is_agent, has_stock, has_import, has_ticket, has_direct, has_custom in product((False, True), repeat=6):
        spec={"agent":is_agent,"search_on":has_import,"custom_buttons":3 if has_custom else 0,
              "state":{"individualExistence":"on" if has_stock else "off",
                       "supportButtonState":"on" if has_ticket else "off",
                       "cooperationUrl":"@fixture_partners" if has_direct else ""}}
        expected=list(agent if is_agent else customer)
        if has_custom: expected+=custom
        utilities=(stock if is_agent and has_stock else [])+([add] if has_import else [])
        support=(ticket if has_ticket else [])+(partner if has_direct else [])
        if utilities: expected.append(utilities)
        if support: expected.append(support)
        cases.append(("optional_bottom_"+''.join(str(int(x)) for x in
            (is_agent,has_stock,has_import,has_ticket,has_direct,has_custom)),spec,expected))
    cases.append(("staff_stock_and_custom_unchanged",
        {"secondary_admin":True,"custom_buttons":3,"state":{"individualExistence":"on","supportButtonState":"on","cooperationUrl":"@fixture_partners"}},
        staff[:3]+[stock, [add,search]]+custom+[education,manage]))
    with tempfile.TemporaryDirectory(prefix="achbot-main-menu-") as temp:
        driver = Path(temp)/"menu.php"
        driver.write_text(PHP)
        for name, spec, expected in cases:
            proc = subprocess.run(["php",str(driver),str(root),json.dumps(spec)],
                                  capture_output=True,text=True,timeout=10)
            assert proc.returncode == 0, (name,proc.stderr)
            result=json.loads(proc.stdout)
            assert result["home"] == expected, (name,result["home"],expected)
            def actions(rows):
                return sorted((b.get('callback_data',''),b.get('url',''),b['text']) for row in rows for b in row)
            assert actions(result['rich']) == actions(expected),name
            if name in ('eligible_trial','ordinary'):
                first = [['getTestAccount']] if name == 'eligible_trial' else []
                assert [[b.get('callback_data') for b in row] for row in result['rich']] == first + [
                    ['buySubscription','mySubscriptions'], ['increaseMyWallet','myInfo'],
                    ['reciveApplications','inviteFriends'], ['requestAgency']],name
            for row in result['rich']:
                for b in row:
                    style={'buySubscription':'primary','getTestAccount':'success','trialOffer':'success'}.get(b.get('callback_data'))
                    assert b.get('style')==style,(name,b)
            assert all(result["home"]), (name,"empty rows")
            assert not any(b.get("url")=="https://t.me/fixture_help" for row in result["home"] for b in row),name
            app=[] if spec.get("no_apps") else [[{"text":"Fixture app","url":"https://fixture.invalid/app"}]]
            help_expected=help_row if spec.get("state",{}).get("helpChannel","@fixture_help")=="@fixture_help" else []
            expected_education=app+([help_expected] if help_expected else [])+[[legacy("mainMenu","back_to_main")]]
            assert result["education"]["rows"]==expected_education,(name,result["education"],expected_education)
            assert result["education"]["mode"]=="html"
    return {"complete":True,"status":"PASS","cases":len(cases),"network_calls":0}


if __name__ == "__main__":
    print(json.dumps(check(), ensure_ascii=False))
