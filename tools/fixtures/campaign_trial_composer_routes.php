<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require_once __DIR__.'/../../src/Telegram/Conversation.php';
require_once __DIR__.'/../../src/Broadcast/ComposerRoutes.php';
$connection=new mysqli('localhost','root','',$argv[2],0,$argv[1]);
$connection->set_charset('utf8mb4');
$from_id=9001;$admin=9001;$message_id=55;$botToken='123:fixture';$events=[];$sequence=100;
function editText($id,$body,$keys,$mode,$actor) {
    $GLOBALS['events'][]=['edit',$body,json_decode($keys,true)];
    return ['ok'=>true,'result'=>['message_id'=>$id,'chat'=>['id'=>$actor]]];
}
function alert($text,$show=false) {$GLOBALS['events'][]=['alert',$text];}
function sendMessage($body,$keys,$mode,$actor=null) {$GLOBALS['events'][]=['send',$body];}
function checkRoute(bool $condition,string $name): void {if (!$condition) throw new RuntimeException($name);}
function routeState(): array {
    global $connection,$from_id;
    return json_decode(achbotProviderRow($connection,'SELECT temp FROM users WHERE userid=?','i',[$from_id])['temp'],true,512,JSON_THROW_ON_ERROR);
}
function routeAction(string $action,?string $token=null): array {
    global $connection,$from_id,$admin,$update,$events,$sequence;
    $state=routeState();$data='broadcastW_'.($token??$state['token']).'_'.$action;
    checkRoute(strlen($data)<=64,'callback bytes');
    $message=['message_id'=>55,'date'=>time(),'chat'=>['id'=>$from_id,'type'=>'private'],
        'from'=>['id'=>123,'is_bot'=>true],'reply_markup'=>['inline_keyboard'=>[[['callback_data'=>$data]]]]];
    $update=json_decode(json_encode(['update_id'=>++$sequence,'callback_query'=>['data'=>$data,
        'from'=>['id'=>$from_id,'is_bot'=>false],'message'=>$message]]));
    $events=[];$cached=achbotProviderRow($connection,'SELECT * FROM users WHERE userid=?','i',[$from_id]);
    checkRoute(achbotBroadcastWorkingHandle($connection,$from_id,$admin,$cached,$update),'handled');
    return routeState();
}
function routeText(string $text): array {
    global $connection,$from_id,$admin,$update,$events,$sequence;
    $update=json_decode(json_encode(['update_id'=>++$sequence,'message'=>['message_id'=>55,'date'=>time(),
        'chat'=>['id'=>$from_id,'type'=>'private'],'from'=>['id'=>$from_id,'is_bot'=>false],'text'=>$text]]));
    $events=[];$cached=achbotProviderRow($connection,'SELECT * FROM users WHERE userid=?','i',[$from_id]);
    checkRoute(achbotBroadcastWorkingHandle($connection,$from_id,$admin,$cached,$update),'text handled');
    return routeState();
}
for ($i=1;$i<=25;$i++) $connection->query("INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
    VALUES ($i,'Offer $i',31,7,2,524288000,43200,'both',10,'paused',REPEAT('a',32))");
$stage=achbotCampaignStageNew();
$e=achbotBroadcastWorkingSession($stage['message']);
$e['draft']['content']['type']='text';$e['draft']['buttons']=[];$e['screen']='buttons';$e['button_page']=0;
$e['campaign_parent']=['draft'=>['stages'=>[]]];$e['campaign_stage']=$stage;$e['stage_index']=null;
$e['stage_baseline']=achbotServiceJson($stage);$e['update']=99;$e['opened_at']=time();
$json=$connection->real_escape_string(json_encode($e,JSON_THROW_ON_ERROR));
$connection->query("UPDATE users SET step='broadcastCompose',temp='$json' WHERE userid=9001");
$e=routeAction('button_add');
$e=routeAction('kind_trial');
checkRoute($e['screen']==='button_trial' && str_contains(json_encode($events,JSON_UNESCAPED_UNICODE),'متوقف | #1 — Offer 1'),'named picker');
$old=$e['token'];
$e=routeAction('trial_25_1');
checkRoute($e['screen']==='button_trial' && $events[0][0]==='alert','forged off-page');
$e=routeAction('trial_next');
checkRoute($e['trial_page']===1 && str_contains(json_encode($events,JSON_UNESCAPED_UNICODE),'Offer 25'),'next page');
$admin=9999;
$denied=routeAction('trial_24_1');
checkRoute($denied===$e && $events===[],'lost operations permission');
$admin=9001;
$after=$e;
$e=routeAction('trial_1_1',$old);
checkRoute($e===$after && $events[0][0]==='alert','stale token');
$e=routeAction('trial_prev');
checkRoute($e['trial_page']===0,'previous page');
$e=routeAction('back');
checkRoute($e['screen']==='buttons' && $e['draft']['buttons']===[],'back cancels');
$e=routeAction('button_add');$e=routeAction('kind_trial');
$e=routeText(achbotMessage('legacy_buttons.cancel'));
checkRoute($e['screen']==='buttons' && $e['draft']['buttons']===[],'text cancel');
$e=routeAction('button_add');$e=routeAction('kind_trial');$e=routeAction('trial_public');
checkRoute($e['draft']['buttons']===[[['kind'=>'trial','text'=>achbotMessage('broadcast.cta.trial')]]],'public selection');
$e=routeAction('button_add');$e=routeAction('kind_trial');$e=routeAction('trial_next');
$connection->query('DELETE FROM trial_offers WHERE id=25');
$e=routeAction('trial_25_1');
checkRoute($e['screen']==='button_trial' && $events[0][0]==='alert','deleted offer rejected');
$e=routeAction('trial_24_1');
checkRoute($e['draft']['buttons'][1][0]['offer_id']===24,'named group selection');
$connection->query('DELETE FROM trial_offers');
echo "PASS\n";
