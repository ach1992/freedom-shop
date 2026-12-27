<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new mysqli('localhost','root','',$argv[2],0,$argv[1]);
$db->set_charset('utf8mb4');
require_once __DIR__.'/../../src/Broadcast/TrialEntry.php';
function check(bool $condition,string $case): void {
    if (!$condition) throw new RuntimeException($case);
}
$publicJob=['id'=>42,'type'=>'text','button_definition'=>json_encode([[['kind'=>'trial','text'=>'trial']]],JSON_THROW_ON_ERROR)];
$publicDefinition=$db->real_escape_string($publicJob['button_definition']);
$publicMarkup=achbotBroadcastButtonMarkup($publicJob,'fixturebot');
$db->query("UPDATE send_list SET button_definition='$publicDefinition' WHERE id=42");
$db->query("UPDATE bc_messages SET reply_markup='".$db->real_escape_string($publicMarkup)."' WHERE broadcast_id=42");
function achbotWebhookIngressAuthenticated(): bool {return true;}
function achbotAvailablePlans(...$args): array {return [['id'=>7,'category_title'=>'category','title'=>'plan']];}
function achbotTrialOfferCampaignEntry(mysqli $db,int $userId,int $offerId,int $campaignId): void {
    $GLOBALS['test_offer']=[$userId,$offerId,$campaignId];
}
function alert($message,$modal=false): void {$GLOBALS['test_alerts'][]=$message;}
function sendMessage($text,$keyboard=null,$parse='HTML'): void {$GLOBALS['test_sent'][]=json_decode($keyboard,true);}
function editText($id,$text,$keyboard=null,$parse='HTML'): void {$GLOBALS['test_edits'][]=json_decode($keyboard,true);}
function callbackUpdate(int $actor,int $message,string $data): object {
    return json_decode(json_encode(['update_id'=>101,'callback_query'=>[
        'from'=>['id'=>$actor],'data'=>$data,'message'=>['message_id'=>$message,
        'chat'=>['id'=>$actor,'type'=>'private'],'from'=>['id'=>123,'is_bot'=>true],
        'reply_markup'=>['inline_keyboard'=>[[['text'=>'x','callback_data'=>$data]]]]]]]));
}
function catalogue(mysqli $db,object $update,array $state,array $user): void {
    $connection=$db;$data=$update->callback_query->data;$from_id=$update->callback_query->from->id;
    $message_id=$update->callback_query->message->message_id;$botState=$state;$userInfo=$user;$admin=9001;
    require __DIR__.'/../../src/Purchase/TrialCatalogue.php';
}
function provision(mysqli $db,object $update,array $state,array $user): void {
    $connection=$db;$data=$update->callback_query->data;$from_id=$update->callback_query->from->id;
    $message_id=$update->callback_query->message->message_id;$botState=$state;$userInfo=$user;$admin=9001;
    require __DIR__.'/../../src/Purchase/TrialProvision.php';
}
$GLOBALS['botToken']='123:fixture';
$GLOBALS['test_sent']=[];$GLOBALS['test_alerts']=[];
catalogue($db,callbackUpdate(1001,777,'bcTrial_42_0'),['testAccount'=>'on'],['freetrial'=>'no']);
check(($GLOBALS['test_sent'][0]['inline_keyboard'][0][0]['callback_data']??null)==='bcTrialPlan_42_777_7','public direct selection');
$GLOBALS['test_sent']=[];
catalogue($db,callbackUpdate(9001,777,'bcTrial_42_0'),['testAccount'=>'on'],['freetrial'=>'no']);
check($GLOBALS['test_sent']===[],'foreign cannot select');
catalogue($db,callbackUpdate(1001,777,'bcTrial_42_0'),['testAccount'=>'off'],['freetrial'=>'no']);
check($GLOBALS['test_sent']===[],'disabled cannot select');
catalogue($db,callbackUpdate(1001,777,'bcTrial_42_0'),['testAccount'=>'on'],['freetrial'=>'used']);
check($GLOBALS['test_sent']===[],'used cannot select');
$before=count($GLOBALS['test_alerts']);
$db->query("UPDATE discounts SET is_active=0 WHERE id=31");
provision($db,callbackUpdate(1001,888,'bcTrialPlan_42_777_7'),['testAccount'=>'on'],['freetrial'=>'no']);
check(count($GLOBALS['test_alerts'])===$before+1,'stale confirmation rejected');
$db->query("UPDATE discounts SET is_active=1 WHERE id=31");
provision($db,callbackUpdate(1001,888,'bcTrialPlan_42_777_7'),['testAccount'=>'off'],['freetrial'=>'no']);
check(count($GLOBALS['test_alerts'])===$before+2,'disabled at confirmation rejected');
$offerJob=['id'=>42,'type'=>'text','button_definition'=>json_encode([[['kind'=>'trial','text'=>'trial','offer_id'=>23]]],JSON_THROW_ON_ERROR)];
$db->query("UPDATE send_list SET button_definition='".$db->real_escape_string($offerJob['button_definition'])."' WHERE id=42");
$db->query("UPDATE bc_messages SET reply_markup='".$db->real_escape_string(achbotBroadcastButtonMarkup($offerJob,'fixturebot'))."' WHERE broadcast_id=42");
catalogue($db,callbackUpdate(1001,777,'bcTrial_42_23'),['testAccount'=>'off'],['freetrial'=>'used']);
check(($GLOBALS['test_offer']??null)===[1001,23,31],'group entry independent of public trial');
unset($GLOBALS['test_offer']);
catalogue($db,callbackUpdate(9001,777,'bcTrial_42_23'),['testAccount'=>'off'],['freetrial'=>'used']);
check(!isset($GLOBALS['test_offer']),'foreign group entry rejected');
echo "PASS\n";
