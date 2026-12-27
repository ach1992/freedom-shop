<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new mysqli('localhost','root','',$argv[2],0,$argv[1]);
$db->set_charset('utf8mb4');
ini_set('error_log',dirname($argv[1]).'/public-trial-test.log');
require_once __DIR__.'/../../src/Broadcast/TrialEntry.php';
require_once __DIR__.'/../../src/Finance/ServiceEffects.php';

function check(bool $condition,string $case): void {
    if (!$condition) throw new RuntimeException($case);
}
function achbotWebhookIngressAuthenticated(): bool {return $GLOBALS['authenticated'];}
function callbackUpdate(int $actor,int $message,string $data): object {
    return json_decode(json_encode(['update_id'=>101,'callback_query'=>[
        'from'=>['id'=>$actor],'data'=>$data,'message'=>['message_id'=>$message,
        'chat'=>['id'=>$actor,'type'=>'private'],'from'=>['id'=>123,'is_bot'=>true],
        'reply_markup'=>['inline_keyboard'=>[[['text'=>'x','callback_data'=>$data]]]]]]]));
}
function alert(...$args): void {$GLOBALS['alerts'][]=$args;}
function delMessage(): void {}
function getPlanDetails($db,$id): array {
    if ($GLOBALS['change_after_guard']) {
        $db->query("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[9001]}' WHERE id=31");
    }
    return ['plan'=>['server_id'=>2],'days'=>1,'volume'=>1,'date'=>time()];
}
function ensureServerCapacity(...$args): void {}
function generateUID(): string {return 'fixture';}
function getServerInfoAndConfig(...$args): array {return [['remark'=>'fixture'],['type'=>'pasarguard']];}
function buildRemark(...$args): string {return 'fixture-public';}
require_once __DIR__.'/../../src/Purchase/Core.php';
function provision(mysqli $db,object $update): void {
    $connection=$db;$data=$update->callback_query->data;$from_id=1001;$message_id=888;
    $botState=['testAccount'=>'on'];$userInfo=['freetrial'=>null];$admin=9001;
    require __DIR__.'/../../src/Purchase/TrialProvision.php';
}
function reserve(mysqli $db,?object $update,int $plan=7,int $actor=1001): string {
    try {
        achbotCreateNonPaymentAccount($db,'free_trial','trial:'.$actor,$actor,1,1,[
            'server_type'=>'pasarguard','server_id'=>2,'plan_id'=>$plan,
            'remark'=>'fixture-'.$actor,'volume'=>1,'days'=>1],$update);
        return 'success';
    } catch (Throwable $e) {return $e->getMessage();}
}
function unchanged(mysqli $db,string $case): void {
    $row=$db->query("SELECT freetrial FROM users WHERE userid=1001")->fetch_assoc();
    check(!in_array($row['freetrial'],['reserved','used'],true),$case.' user');
    check((int)$db->query("SELECT ucount FROM server_info WHERE id=2")->fetch_assoc()['ucount']===10,$case.' capacity');
    check((int)$db->query("SELECT COUNT(*) AS n FROM service_effects WHERE actor_userid=1001")->fetch_assoc()['n']===0,$case.' effect');
}

$GLOBALS['admin']=9001;$GLOBALS['botToken']='123:fixture';
$GLOBALS['telegramWebhookSecret']='FixturePublicTrialSecret2026';
$GLOBALS['authenticated']=true;$GLOBALS['change_after_guard']=false;$GLOBALS['alerts']=[];
$job=['id'=>42,'type'=>'text','button_definition'=>json_encode([[['kind'=>'trial','text'=>'trial']]],JSON_THROW_ON_ERROR)];
$db->query("UPDATE send_list SET button_definition='".$db->real_escape_string($job['button_definition'])."' WHERE id=42");
$db->query("UPDATE bc_messages SET reply_markup='".$db->real_escape_string(achbotBroadcastButtonMarkup($job,'fixturebot'))."' WHERE broadcast_id=42");
$db->query("INSERT INTO setting(type,value) VALUES ('BOT_STATES','{\"testAccount\":\"on\"}')");
$db->query("UPDATE users SET step='none',freetrial=NULL WHERE userid=1001");
$update=callbackUpdate(1001,888,'bcTrialPlan_42_777_7');
check(achbotBroadcastTrialGuard($db,1001,42,777,0,time())===31,'initial campaign eligible');

// A concurrent campaign or segment writer cannot invalidate the checked
// policy before the transaction owning that check is finished.
$other=new mysqli('localhost','root','',$argv[2],0,$argv[1]);
$other->query('SET SESSION innodb_lock_wait_timeout=1');
$db->begin_transaction();
check(achbotBroadcastTrialGuard($db,1001,42,777,0,time(),true)===31,'locked campaign eligible');
foreach (["UPDATE discounts SET is_active=0 WHERE id=31",
          "UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[9001]}' WHERE id=31"] as $write) {
    try {$other->query($write);throw new RuntimeException('policy write escaped lock');}
    catch (mysqli_sql_exception $e) {check($e->getCode()===1205,'policy write blocked');}
}
$db->rollback();$other->close();

// Exercise the actual route: the policy changes after its first guard, before
// it invokes the shared effect reservation.
$GLOBALS['change_after_guard']=true;
provision($db,$update);
check(count($GLOBALS['alerts'])===1 &&
    $GLOBALS['alerts'][0][0]===achbotMessage('purchase.trial_provision.alert.efb178e861'),
    'route reports unavailable reservation');
unchanged($db,'membership changed during route');
$GLOBALS['change_after_guard']=false;
check(reserve($db,$update)==='nonpaid_campaign_unavailable','current membership at reservation');
$db->query("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[1001]}' WHERE id=31");

$db->query("UPDATE discounts SET is_active=0 WHERE id=31");
check(reserve($db,$update)==='nonpaid_campaign_unavailable','campaign paused at reservation');
$db->query("UPDATE discounts SET is_active=1 WHERE id=31");
check(reserve($db,callbackUpdate(1001,888,'bcTrialPlan_42_778_7'))==='nonpaid_campaign_unavailable','wrong origin');
check(reserve($db,$update,8)==='nonpaid_campaign_unavailable','plan bound to callback');
$GLOBALS['authenticated']=false;
check(reserve($db,$update)==='nonpaid_campaign_unavailable','unauthenticated callback');
$GLOBALS['authenticated']=true;
$forged=callbackUpdate(1001,888,'bcTrialPlan_42_777_7');
$forged->callback_query->message->from->id=999;
check(reserve($db,$forged)==='nonpaid_campaign_unavailable','untrusted selection message');
$forged=callbackUpdate(1001,888,'bcTrialPlan_42_777_7');
$forged->callback_query->message->reply_markup->inline_keyboard[0][0]->callback_data='bcTrialPlan_42_777_8';
check(reserve($db,$forged)==='nonpaid_campaign_unavailable','callback not on keyboard');
check(reserve($db,callbackUpdate(9002,888,'bcTrialPlan_42_777_7'))==='nonpaid_campaign_unavailable','forwarded selection');
unchanged($db,'invalid origins');

// A valid origin and an ordinary trial both proceed past the campaign gate to
// the real locked plan check; a stale plan cannot reserve either way.
$db->query("UPDATE server_plans SET active=0 WHERE id=7");
check(reserve($db,$update)==='nonpaid_effect_target_changed','valid origin reaches plan check');
check(reserve($db,null)==='nonpaid_effect_target_changed','ordinary trial reaches plan check');
unchanged($db,'stale plan');
$db->query("UPDATE server_plans SET active=1 WHERE id=7");

// No Native transport is available in this fixture. Once a valid reservation is
// committed, an uncertain dispatch must never be issued a second time.
$first=reserve($db,$update);
$effect=$db->query("SELECT state FROM service_effects WHERE actor_userid=1001")->fetch_assoc();
check($effect!==null && $effect['state']==='dispatching','valid campaign reserved before failed transport: '.$first);
check(reserve($db,$update)==='nonpaid_effect_trial_already_claimed','uncertain effect not reissued');
check((int)$db->query("SELECT COUNT(*) AS n FROM service_effects WHERE actor_userid=1001")->fetch_assoc()['n']===1,'one effect');
check((int)$db->query("SELECT ucount FROM server_info WHERE id=2")->fetch_assoc()['ucount']===9,'one capacity reservation');
$db->query("UPDATE users SET step='none',freetrial=NULL WHERE userid=9002");
$ordinary=reserve($db,null,7,9002);
check((int)$db->query("SELECT COUNT(*) AS n FROM service_effects WHERE actor_userid=9002")->fetch_assoc()['n']===1,
    'ordinary trial reserved: '.$ordinary);
check(reserve($db,null,7,9002)==='nonpaid_effect_trial_already_claimed','ordinary uncertain effect not reissued');
echo "PASS\n";
