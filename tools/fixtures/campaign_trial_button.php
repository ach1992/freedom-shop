<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new mysqli('localhost','root','',$argv[2],0,$argv[1]);
$db->set_charset('utf8mb4');
require_once __DIR__.'/../../src/Broadcast/ComposerRoutes.php';
require_once __DIR__.'/../../src/Broadcast/TrialEntry.php';
function check(bool $condition,string $case): void {
    if (!$condition) throw new RuntimeException($case);
}
$trial=achbotMessage('broadcast.cta.trial');
check($trial==='🎁 دریافت تست رایگان','label');
$db->query("INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
    VALUES (23,'Named offer',31,7,2,524288000,43200,'both',10,'paused',REPEAT('a',32))");
$e=['screen'=>'button_kind','button_form'=>['index'=>0,'button'=>['kind'=>'buy','text'=>'']],
    'draft'=>achbotBroadcastWorkingDraft()];
$e['draft']['content']['type']='text';
achbotBroadcastWorkingAction($db,$e,'kind_trial',1700000000);
check($e['screen']==='button_trial','composer offer prompt');
$db->query('UPDATE trial_offers SET current_round=2 WHERE id=23');
try {achbotBroadcastWorkingAction($db,$e,'trial_23_1',1700000000);throw new RuntimeException('accepted stale picker');}
catch (DomainException $error) {check($error->getMessage()==='broadcast_draft_stale','stale picker round');}
$db->query('UPDATE trial_offers SET current_round=1 WHERE id=23');
achbotBroadcastWorkingAction($db,$e,'trial_23_1',1700000000);
check($e['draft']['buttons']===[[['kind'=>'trial','text'=>$trial,'offer_id'=>23,'offer_round'=>1]]],'composer offer');

$job=['id'=>42,'type'=>'text','button_definition'=>json_encode($e['draft']['buttons'],JSON_THROW_ON_ERROR)];
$markup=achbotBroadcastButtonMarkup($job,'fixturebot');
check(json_decode($markup,true)['inline_keyboard'][0][0]['callback_data']==='bcTrial_42_23','delivery markup');
check(achbotBroadcastButtonDefinition($job['button_definition'])===$e['draft']['buttons'],'draft roundtrip');
$stage=achbotCampaignStageNew();
$stage['message']['title']='Fixture stage';
$stage['message']['content']=array_replace($stage['message']['content'],['type'=>'text','text'=>'x','text_html'=>'x']);
$stage['message']['buttons']=$e['draft']['buttons'];
$reminder=achbotCampaignTrialReminder($stage,0);
check($reminder['message']['buttons']===$stage['message']['buttons'],'reminder destination');
check($reminder['conditions']['conditions']===[
    ['kind'=>'stage_ack','stage'=>$stage['key']],
    ['kind'=>'trial_claimed','offer_id'=>23,'round'=>1,'negated'=>true,'follow_button'=>true]],'scoped reminder');
$manual=['kind'=>'trial_claimed','offer_id'=>23,'round'=>1,'negated'=>true];
$reminder['conditions']['conditions'][]=$manual;
$edit=['campaign_stage'=>$reminder,'draft'=>$reminder['message'],'button_form'=>['index'=>0,
    'button'=>array_replace($reminder['message']['buttons'][0][0],['offer_round'=>2])]];
achbotBroadcastWorkingButtonCommit($edit);
$nodes=$edit['campaign_stage']['conditions']['conditions'];
check($nodes[1]['round']===2 && $nodes[2]===$manual,'only the generated exclusion follows the new round');
$deps=[];$refs=[];
check(achbotCampaignStageCondition($db,$nodes[1],1700000000,false,$deps,$refs)===array_replace($manual,['round'=>2]),'resolved reminder');
$config=['mode'=>'schedule','start_at'=>1700000000,'period_seconds'=>0,'grace_seconds'=>300,'cooldown_seconds'=>0];
$scheduled=achbotCampaignStageJob($stage,['kind'=>'campaign_stage'], $config,str_repeat('a',32),1700000000);
check(achbotBroadcastButtonDefinition($scheduled['button_definition'])===$e['draft']['buttons'],'campaign stage scheduled definition');
foreach ([0,-1,'23',null] as $bad) {
    try {
        achbotBroadcastButtonDefinition(json_encode([[['kind'=>'trial','text'=>'x','offer_id'=>$bad]]],JSON_THROW_ON_ERROR));
        throw new RuntimeException('invalid offer accepted');
    } catch (DomainException $expected) {}
}
$db->query("INSERT INTO customer_segments(id,title,definition,revision) VALUES
    (31,'Campaign','{\"kind\":\"users\",\"ids\":[1001]}',REPEAT('1',32))");
$db->query("INSERT INTO discounts(id,hash_id,type,amount,expire_date,expire_count,rule_mode,starts_at,ends_at,rule_config)
    VALUES(31,'fixture','amount',1,0,-1,'campaign',100,2000000000,
    '{\"routes\":[\"standard\"],\"stack\":false,\"segments\":[31]}')");
$db->query("INSERT INTO send_list(id,type,state,title,text,text_html) VALUES(40,'text',5,'template','x','x')");
$db->query("INSERT INTO broadcast_automations(id,template_job_id,actor,actor_row_id,revision,approval_token,mode,start_at,period_seconds,grace_seconds,cooldown_seconds,next_due,campaign_id,campaign_stage_key,campaign_stage_position)
    VALUES(41,40,9001,(SELECT id FROM users WHERE userid=9001),REPEAT('a',32),REPEAT('b',24),'schedule',100,0,300,0,100,31,REPEAT('c',32),0)");
$definition=$db->real_escape_string($job['button_definition']);
$savedMarkup=$db->real_escape_string($markup);
$snapshot=$db->real_escape_string('{"kind":"campaign_stage","campaign_id":31}');
$db->query("INSERT INTO send_list(id,type,state,audience_snapshot,audience_frozen_at,confirmed_by,delivery_purpose,automation_id,occurrence_at,automation_actor_row_id,button_definition)
    VALUES(42,'text',3,'$snapshot',NOW(6),9001,'marketing',41,100,(SELECT id FROM users WHERE userid=9001),'$definition')");
$db->query("INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at)
    SELECT 42,id,userid,'acknowledged',NOW(6),NOW(6) FROM users WHERE userid=1001");
$db->query("INSERT INTO bc_messages(broadcast_id,userid,message_id,reply_markup) VALUES(42,1001,777,'$savedMarkup')");
check(achbotBroadcastTrialGuard($db,1001,42,777,23,1700000000)===31,'eligible campaign');
// Hold the customer's campaign lock while an admin applies that same offer.
// A timed-out rule lock must leave the offer available to the customer.
require_once __DIR__.'/../../src/Finance/PromotionDrafts.php';
require_once __DIR__.'/../../src/Purchase/TrialOfferEntry.php';
$adminDb=new mysqli('localhost','root','',$argv[2],0,$argv[1]);
$adminDb->set_charset('utf8mb4');
$adminDb->query('SET SESSION innodb_lock_wait_timeout=1');
$draft=achbotPromotionAdminDraft(achbotPromotionAdminRule($adminDb,31,'campaign'),'campaign',1700000000);
$draft['config']['trial']=['offer_id'=>23,'round'=>1];
$db->begin_transaction();
$adminDb->begin_transaction();
try {
    achbotPromotionAdminRule($db,31,'campaign',true);
    try {
        achbotPromotionDraftFacts($adminDb,['state'=>'open','draft'=>$draft],9001,'apply',1700000000,true);
        throw new RuntimeException('expected blocked campaign update');
    } catch (AchbotProviderStorageException $error) {
        if ($error->sqlErrno!==1205) throw $error;
    }
    $db->query('SELECT id FROM trial_offers WHERE id=23 FOR UPDATE NOWAIT');
    check(achbotTrialOfferCampaignLocked($db,1001,23,42,777,1700000000)===31,'concurrent entry');
} finally {
    $adminDb->rollback();$adminDb->close();$db->rollback();
}
$db->query('UPDATE trial_offers SET current_round=2 WHERE id=23');
check(achbotBroadcastTrialGuard($db,1001,42,777,23,1700000000)===null,'old round');
$db->begin_transaction();
check(achbotBroadcastTrialGuard($db,1001,42,777,23,1700000000,true)===null,'locked old round');
$db->rollback();
$db->query('UPDATE trial_offers SET current_round=1 WHERE id=23');
$db->query("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[9001]}' WHERE id=31");
check(achbotBroadcastTrialGuard($db,1001,42,777,23,1700000000)===null,'removed campaign member');
$db->query("UPDATE customer_segments SET definition='{\"kind\":\"all\",\"conditions\":[{\"kind\":\"everyone\"},{\"kind\":\"users\",\"ids\":[1001],\"negated\":true}]}' WHERE id=31");
check(achbotBroadcastTrialGuard($db,1001,42,777,23,1700000000)===null,'current exclusion');
$db->query("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[1001]}' WHERE id=31");
check(achbotBroadcastTrialGuard($db,9001,42,777,23,1700000000)===null,'forwarded');
check(achbotBroadcastTrialGuard($db,1001,42,778,23,1700000000)===null,'wrong message');
check(achbotBroadcastTrialGuard($db,1001,42,777,24,1700000000)===null,'wrong offer');
check(achbotBroadcastTrialGuard($db,1001,42,777,23,2000000000)===null,'expired');
$db->query("UPDATE discounts SET is_active=0 WHERE id=31");
check(achbotBroadcastTrialGuard($db,1001,42,777,23,1700000000)===null,'paused');
$db->query("UPDATE discounts SET is_active=1 WHERE id=31");
$db->query("UPDATE bc_messages SET reply_markup=NULL WHERE broadcast_id=42");
check(achbotBroadcastTrialGuard($db,1001,42,777,23,1700000000)===null,'unknown markup');
$db->query('DELETE FROM trial_offers WHERE id=23');
echo "PASS\n";
