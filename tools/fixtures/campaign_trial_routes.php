<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new mysqli('localhost','root','',$argv[2],0,$argv[1]);
$db->set_charset('utf8mb4');
require_once __DIR__.'/../../src/Broadcast/TrialEntry.php';
require_once __DIR__.'/../../src/Purchase/TrialOfferEntry.php';
function check(bool $condition,string $case): void {
    if (!$condition) throw new RuntimeException($case);
}
$publicJob=['id'=>42,'type'=>'text','button_definition'=>json_encode([[['kind'=>'trial','text'=>'trial']]],JSON_THROW_ON_ERROR)];
$publicDefinition=$db->real_escape_string($publicJob['button_definition']);
$publicMarkup=achbotBroadcastButtonMarkup($publicJob,'fixturebot');
$db->query("UPDATE send_list SET button_definition='$publicDefinition' WHERE id=42");
$db->query("UPDATE bc_messages SET reply_markup='".$db->real_escape_string($publicMarkup)."' WHERE broadcast_id=42");
function achbotWebhookIngressAuthenticated(): bool {return true;}
function achbotAvailablePlans(...$args): array {return [['id'=>7,'catid'=>3,'category_title'=>'category','title'=>'plan']];}
function alert($message,$modal=false): void {$GLOBALS['test_alerts'][]=$message;}
function sendMessage($text,$keyboard=null,$parse='HTML'): object {
    $GLOBALS['test_sent'][]=['text'=>$text,'keyboard'=>json_decode($keyboard,true)];
    return (object)['ok'=>true,'result'=>(object)['message_id'=>888,'chat'=>(object)['id'=>1001]]];
}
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
check(($GLOBALS['test_sent'][0]['keyboard']['inline_keyboard'][0][0]['callback_data']??null)==='bcTrialPlan_42_777_7','public direct selection');
$db->query("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[9001]}' WHERE id=31");
$before=count($GLOBALS['test_alerts']);
provision($db,callbackUpdate(1001,888,'bcTrialPlan_42_777_7'),['testAccount'=>'on'],['freetrial'=>'no']);
check(count($GLOBALS['test_alerts'])===$before+1,'public removal after click rejected');
$GLOBALS['test_sent']=[];
catalogue($db,callbackUpdate(1001,777,'bcTrial_42_0'),['testAccount'=>'on'],['freetrial'=>'no']);
check($GLOBALS['test_sent']===[],'public removal after send rejected');
$db->query("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[1001]}' WHERE id=31");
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
$db->query("INSERT INTO customer_segments(id,title,definition,revision) VALUES
    (1,'Selected','{\"kind\":\"users\",\"ids\":[1001]}',REPEAT('1',32))");
$db->query("INSERT INTO server_categories(id,title,parent,active) VALUES (1,'Trial',0,1)");
$db->query("INSERT INTO server_info(id,title,ucount,remark,flag,active,state) VALUES (2,'Fixture','10','fixture','',1,1)");
$db->query("INSERT INTO server_config(id,panel_url,type,username,password,provider_connection_id,provider_instance_key,provider_version,provider_enabled)
    VALUES (2,'https://fixture.invalid','pasarguard','fixture','fixture',2,REPEAT('a',32),'5.5.1',1)");
$db->query("INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids)
    VALUES (7,1,2,'Trial',86400,1073741824,0,'fixture',1,'fixture','[1]')");
$db->query("INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
    VALUES (23,'Group trial',1,7,2,524288000,43200,'both',1,'open',REPEAT('a',32))");
check(str_contains(achbotMessage('trial_offer.completed'),'مشاهده اشتراک‌ها'),'completion points to the subscription list');
$db->query("INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES (23,1,9001)");
$db->query("UPDATE send_list SET button_definition='".$db->real_escape_string($offerJob['button_definition'])."' WHERE id=42");
$db->query("UPDATE bc_messages SET reply_markup='".$db->real_escape_string(achbotBroadcastButtonMarkup($offerJob,'fixturebot'))."' WHERE broadcast_id=42");
// Campaign expiry forbids entry through this message. A valid independent
// Home offer remains discoverable, without promising it in the alert.
$db->query("UPDATE discounts SET ends_at=UNIX_TIMESTAMP()-1 WHERE id=31");
catalogue($db,callbackUpdate(1001,777,'bcTrial_42_23'),['testAccount'=>'off'],['freetrial'=>'used']);
check(!$GLOBALS['test_sent'] && end($GLOBALS['test_alerts'])===achbotMessage('trial_offer.unavailable') &&
    str_contains(end($GLOBALS['test_alerts']),'منوی اصلی'),'expired campaign suggests checking Home');
$available=achbotTrialOfferEntryTransaction($db,static fn()=>achbotTrialOfferSelectLocked($db,1001,time()));
check($available['offer_id']===23 && (int)$db->query("SELECT COUNT(*) FROM trial_claims")->fetch_row()[0]===0,
    'Home availability independent of campaign and no claim');
$db->query("UPDATE discounts SET ends_at=2000000000 WHERE id=31");
catalogue($db,callbackUpdate(1001,777,'bcTrial_42_23'),['testAccount'=>'off'],['freetrial'=>'used']);
check(count($GLOBALS['test_sent'])===1 && str_contains($GLOBALS['test_sent'][0]['text'],'500'),'group terms displayed');
$confirmation=$GLOBALS['test_sent'][0]['keyboard']['inline_keyboard'][0][0]['callback_data'];
check(preg_match('/\AtoC_([0-9a-z]+)_([0-9a-z]+)_([0-9a-z]+)_([0-9a-f]{32})\z/D',$confirmation,$parts)===1,'confirmation shape');
check(strlen($confirmation)<=64,'callback length');
$offer=(int)base_convert($parts[1],36,10);$broadcast=(int)base_convert($parts[2],36,10);
$original=(int)base_convert($parts[3],36,10);
check([$offer,$broadcast,$original]===[23,42,777],'original broadcast in confirmation');
$db->query("UPDATE customer_segments SET definition='{\"kind\":\"all\",\"conditions\":[{\"kind\":\"everyone\"},{\"kind\":\"users\",\"ids\":[1001],\"negated\":true}]}' WHERE id=31");
$before=count($GLOBALS['test_alerts']);
check(achbotTrialOfferHandle($db,1001,callbackUpdate(1001,888,$confirmation),888),'group confirmation handled');
check(count($GLOBALS['test_alerts'])===$before+1 &&
    end($GLOBALS['test_alerts'])===achbotMessage('trial_offer.unavailable'),'group exclusion after click rejected');
check((int)$db->query("SELECT COUNT(*) AS n FROM trial_claims")->fetch_assoc()['n']===0,'no excluded claim');
$GLOBALS['test_sent']=[];
catalogue($db,callbackUpdate(1001,777,'bcTrial_42_23'),['testAccount'=>'off'],['freetrial'=>'used']);
check($GLOBALS['test_sent']===[],'group exclusion after send rejected');
$db->query("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[1001]}' WHERE id=31");
$GLOBALS['test_sent']=[];
catalogue($db,callbackUpdate(9001,777,'bcTrial_42_23'),['testAccount'=>'off'],['freetrial'=>'used']);
check($GLOBALS['test_sent']===[],'foreign group entry rejected');
$db->query("UPDATE discounts SET is_active=0 WHERE id=31");
try {achbotTrialOfferEntryClaim($db,1001,$offer,$broadcast,$original,$parts[4]);throw new RuntimeException('paused accepted');}
catch (DomainException $expected) {check($expected->getMessage()==='trial_campaign_unavailable','paused confirmation');}
$db->query("UPDATE discounts SET is_active=1 WHERE id=31");
try {achbotTrialOfferEntryClaim($db,1001,$offer,0,0,$parts[4]);throw new RuntimeException('direct bypass accepted');}
catch (DomainException $expected) {check($expected->getMessage()==='trial_claim_terms_changed','no direct bypass');}
$claim=achbotTrialOfferEntryClaim($db,1001,$offer,$broadcast,$original,$parts[4]);
check($claim['created'] && json_decode($claim['claim']['snapshot'],true)['campaign_id']===31,'trusted claim attribution');
$origin=json_decode($claim['claim']['snapshot'],true)['entry_origin'];
check($origin['kind']==='campaign' && $origin['broadcast_id']===42 && $origin['message_id']===777,'campaign source');
$condition=['kind'=>'trial_claimed','offer_id'=>23,'round'=>1,'negated'=>true];
check(!achbotAudienceMatches($db,1001,$condition,time()),'exclude claimant');
$condition['round']=2;
check(achbotAudienceMatches($db,1001,$condition,time()),'separate round');
check((int)$db->query('SELECT COUNT(*) FROM trial_interactions WHERE offer_id=23 AND round_no=1 AND broadcast_id=42 AND campaign_id=31')->fetch_row()[0]===1,'authenticated update deduplication');
echo "PASS\n";
