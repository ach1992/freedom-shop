#!/usr/bin/env python3
"""Disposable socket-only DB and source-registered synthetic Native adapter."""
import json
import shutil
import subprocess
import tempfile
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor

import database_fixture as fixture

ROOT = Path(__file__).resolve().parents[1]
DB = fixture.NAMES[1]
ADAPTER = r"""
function fixtureUnexpected(...$args) { throw new RuntimeException('unexpected_fixture_operation'); }
function fixturePlan($db,$plan,$server=null,$lock=false,$allowInactive=false,$strictObservation=false): bool {
    $r=achbotProviderRow($db,'SELECT p.id FROM server_plans p JOIN server_config c ON c.id=p.server_id
        WHERE p.id=? AND p.server_id=? AND p.active=1 AND c.type=?'.($lock?' FOR UPDATE':''),
        'iis',[(int)$plan,(int)$server,'fixture_native']);
    return $r!==null;
}
function fixtureGuard(array $e): void {}
function fixtureAccountLock(mysqli $db,int $order): string { return 'fixture:'.$order; }
function fixtureTarget(mysqli $db,int $server,?int $plan,array $row): array {
    return ['group'=>null,'endpoint'=>hash('sha256','fixture-endpoint'),
        'credentials'=>hash('sha256','fixture-credential'),'key'=>'fixture:1','connection_id'=>1];
}
function fixtureReserve(mysqli $db,int $id,array $target,string $name,string $op,int $expire,int $bytes): void {
    $snap=json_encode(['provider'=>'fixture_native']);
    $q=achbotProviderStatement($db,"UPDATE service_effects SET provider_snapshot=?,provider_reference_id=id,
        provider_connection_id=1,provider_operation_marker=?,provider_state='reserved' WHERE id=?",
        'ssi',[$snap,'fixture:'.$op,$id]);$q->close();
}
function fixtureResponse(array $e): object {
    return (object)['success'=>true,'verified'=>true,'expire'=>(int)$e['requested_expire'],
        'subscription_url'=>'','links'=>[]];
}
function fixtureDispatch(mysqli $db,int $id,int $server,?int $group,string $endpoint,string $name,
    int|string $volume,int|string $days,int $plan,string $op,int $expire,int $bytes,array $p,string $cred): array {
    $q=achbotProviderStatement($db,"UPDATE service_effects SET provider_state='dispatching' WHERE id=? AND provider_state='reserved'",'i',[$id]);$q->close();
    $q=achbotProviderStatement($db,'INSERT INTO fixture_native_accounts(effect_id,operation_id,username,expire,bytes) VALUES (?,?,?,?,?)',
        'issii',[$id,$op,$name,$expire,$bytes]);$q->close();
    if (($GLOBALS['fixture_lost']??false)===true) throw new RuntimeException('fixture_lost_response');
    $e=achbotProviderRow($db,'SELECT * FROM service_effects WHERE id=?','i',[$id]);
    $db->begin_transaction();fixtureApply($db,$e,['id'=>$id]);$db->commit();
    if (($GLOBALS['fixture_verified_lost']??false)===true) throw new RuntimeException('fixture_lost_after_verify');
    return [fixtureResponse($e),$name,0,$id];
}
function fixtureObserve(mysqli $db,array $e): array {
    $GLOBALS['fixture_reads']=($GLOBALS['fixture_reads']??0)+1;
    $n=achbotProviderRow($db,'SELECT * FROM fixture_native_accounts WHERE effect_id=?','i',[(int)$e['id']]);
    if (!$n || $n['operation_id']!==$e['operation_id'] || $n['username']!==$e['remote_username'] ||
        (int)$n['expire']!==(int)$e['requested_expire'] || (int)$n['bytes']!==(int)$e['requested_bytes'])
        throw new RuntimeException('fixture_read_unverified');
    return ['id'=>(int)$e['id'],'response'=>fixtureResponse($e)];
}
function fixtureApply(mysqli $db,array $e,array $observation): void {
    if (($observation['id']??null)!==(int)$e['id']) throw new RuntimeException('fixture_observation_conflict');
    if ($e['state']==='verified') return;
    $q=achbotProviderStatement($db,"UPDATE service_effects SET state='verified',verified_at=NOW(),
        provider_state='verified',provider_remote_user_id=?,provider_remote_created_at='2026-01-01T00:00:00.000000Z',
        provider_verified_at=NOW() WHERE id=? AND state='dispatching'",'ii',[(int)$e['id']+100,(int)$e['id']]);
    if ($q->affected_rows!==1) throw new RuntimeException('fixture_apply_conflict');$q->close();
}
function fixtureLink(mysqli $db,int $id,int $order,bool $paid): void {
    $e=achbotProviderRow($db,'SELECT * FROM service_effects WHERE id=? FOR UPDATE','i',[$id]);
    if ($paid || $e['state']!=='verified') throw new RuntimeException('fixture_link_conflict');
    $q=achbotProviderStatement($db,"UPDATE orders_list SET provider_effect_id=?,provider_remote_user_id=?,
        provider_remote_created_at=? WHERE id=?",'iisi',[$id,(int)$e['provider_remote_user_id'],$e['provider_remote_created_at'],$order]);$q->close();
    $q=achbotProviderStatement($db,"UPDATE service_effects SET state='local_recorded',provider_state='linked',order_id=?
        WHERE id=? AND state='verified' AND order_id IS NULL",'ii',[$order,$id]);
    if ($q->affected_rows!==1) throw new RuntimeException('fixture_link_conflict');$q->close();
}
"""
PG_TRANSPORT = r"""
function achbotPgRequest(array $panel,string $method,string $path,?array $payload=null,bool $text=false): array {
    global $db;
    if ($method==='POST' && $path==='/api/user') {
        $u=['id'=>777,'username'=>$payload['username'],'created_at'=>'2026-01-01T00:00:00Z',
            'used_traffic'=>0,'expire'=>$payload['expire'],'data_limit'=>$payload['data_limit'],
            'group_ids'=>$payload['group_ids'],'proxy_settings'=>[],'status'=>'active',
            'note'=>$payload['note'],'data_limit_reset_strategy'=>'no_reset','next_plan'=>null,
            'subscription_url'=>'https://fixture.invalid/subscription'];
        $json=json_encode($u,JSON_THROW_ON_ERROR);
        $q=achbotProviderStatement($db,'INSERT INTO fixture_pg_user(id,username,body) VALUES (777,?,?)',
            'ss',[$u['username'],$json]);$q->close();
        return achbotPgFailure('pg_timeout',true);
    }
    if ($method!=='GET') throw new RuntimeException('fixture_pg_write_forbidden');
    if (str_contains($path,'/subscription/'))
        return ['success'=>true,'uncertain'=>false,'reason'=>'','http'=>200,'data'=>''];
    if (str_starts_with($path,'/api/user/by-username/')) {
        $name=rawurldecode(substr($path,strlen('/api/user/by-username/')));
        $r=achbotProviderRow($db,'SELECT body FROM fixture_pg_user WHERE username=?','s',[$name]);
    } elseif ($path==='/api/user/by-id/777') $r=achbotProviderRow($db,'SELECT body FROM fixture_pg_user WHERE id=777');
    else throw new RuntimeException('fixture_pg_unexpected_read');
    if (!$r) return achbotPgFailure('pg_not_found',false,404);
    return ['success'=>true,'uncertain'=>false,'reason'=>'','http'=>200,
        'data'=>json_decode($r['body'],true,64,JSON_THROW_ON_ERROR)];
}
"""
PHP = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $argv[1].'/src/Purchase/TrialOfferProvision.php';
function generateUID() {return bin2hex(random_bytes(10));}
$db=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
function sendMessage($text,$keys,$mode,$uid) {
    global $db;
    $q=achbotProviderStatement($db,'INSERT INTO fixture_messages(user_id) VALUES (?)','i',[(int)$uid]);$q->close();
    return (object)['ok'=>true,'result'=>(object)['message_id'=>1,'chat'=>(object)['id'=>(int)$uid]]];
}
$GLOBALS['telegramWebhookSecret']='SyntheticTrialOfferKey_2026';
$GLOBALS['botState']=['remark'=>'digits'];$GLOBALS['admin']=9001;
$GLOBALS['fixture_lost']=$argv[5]==='lost';
$GLOBALS['fixture_verified_lost']=$argv[5]==='verified_lost';
try {
    if ($argv[5]==='deliver') {
        $r=achbotProviderRow($db,'SELECT id FROM payment_delivery_intents WHERE effect_id=?','i',[(int)$argv[4]]);
        echo json_encode(achbotServiceDeliveryDispatch($db,(int)$r['id']),JSON_THROW_ON_ERROR);
    } elseif ($argv[5]==='recover') {
        echo json_encode(achbotTrialOfferRecover($db,1001,(int)$argv[4]),JSON_THROW_ON_ERROR);
    } else echo json_encode(achbotTrialOfferProvision($db,1001,(int)$argv[4]),JSON_THROW_ON_ERROR);
}
catch (Throwable $e) {echo json_encode(['error'=>$e->getMessage()],JSON_THROW_ON_ERROR);}
"""
INTEGRATION = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $argv[1].'/src/Purchase/TrialOfferEntry.php';
$db=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
$db->set_charset('utf8mb4');
$GLOBALS['botToken']='123:fixture';$GLOBALS['telegramWebhookSecret']='SyntheticTrialOfferKey_2026';
$GLOBALS['botState']=['testAccount'=>'off','remark'=>'digits'];$GLOBALS['admin']=9001;
$GLOBALS['from_id']=9002;$GLOBALS['screen']=null;$GLOBALS['alerts']=[];
function achbotWebhookIngressAuthenticated(): bool {return true;}
function generateUID() {return bin2hex(random_bytes(10));}
function alert($text,$modal=false) {$GLOBALS['alerts'][]=$text;}
function sendMessage($text,$keys=null,$mode=null,$uid=null) {
    if ($uid===null) $GLOBALS['screen']=['text'=>$text,'keyboard'=>json_decode($keys,true)];
    return (object)['ok'=>true,'result'=>(object)['message_id'=>888,'chat'=>(object)['id'=>$uid??9002]]];
}
function updateFor(string $data,int $message,array $keyboard): object {
    return json_decode(json_encode(['callback_query'=>['from'=>['id'=>9002,'is_bot'=>false],
        'data'=>$data,'message'=>['message_id'=>$message,'chat'=>['id'=>9002,'type'=>'private'],
        'from'=>['id'=>123,'is_bot'=>true],'reply_markup'=>$keyboard]]]));
}
function openOffer(mysqli $db): void {
    $connection=$db;$data='bcTrial_42_3';$from_id=9002;$message_id=777;
    $update=updateFor($data,777,['inline_keyboard'=>[[['text'=>'trial','callback_data'=>$data]]]]);
    $botState=$GLOBALS['botState'];$userInfo=['freetrial'=>'used'];$admin=9001;
    require $GLOBALS['argv'][1].'/src/Purchase/TrialCatalogue.php';
}
try {
    openOffer($db);
    $screen=$GLOBALS['screen'];
    if (!$screen || !str_contains($screen['text'],'500')) throw new RuntimeException('offer_not_rendered');
    if ((int)achbotProviderRow($db,'SELECT COUNT(*) AS n FROM trial_claims WHERE userid=9002')['n']!==0 ||
        (int)achbotProviderRow($db,'SELECT COUNT(*) AS n FROM service_effects')['n']!==4 ||
        (int)achbotProviderRow($db,'SELECT COUNT(*) AS n FROM fixture_native_accounts')['n']!==3 ||
        (int)achbotProviderRow($db,'SELECT COUNT(*) AS n FROM fixture_pg_user')['n']!==1)
        throw new RuntimeException('effect_on_first_click');
    $data=$screen['keyboard']['inline_keyboard'][0][0]['callback_data'];
    $update=updateFor($data,888,$screen['keyboard']);
    if (!achbotTrialOfferHandle($db,9002,$update,888)) throw new RuntimeException('confirmation_not_handled');
    if (!achbotTrialOfferHandle($db,9002,$update,888)) throw new RuntimeException('retry_not_handled');
    $claim=achbotProviderRow($db,'SELECT * FROM trial_claims WHERE userid=9002');
    $account=achbotProviderRow($db,"SELECT n.* FROM fixture_native_accounts n
        JOIN service_effects e ON e.id=n.effect_id
        WHERE e.source_kind='free_trial_offer' AND e.source_ref=?",
        's',['trial_offer:9002:'.$claim['id']]);
    require $argv[1].'/src/Purchase/TrialOfferReports.php';
    $report=achbotTrialOfferReport($db,3,1);
    echo json_encode(['claim'=>$claim,'account'=>$account,'alerts'=>$GLOBALS['alerts'],'report'=>$report],JSON_THROW_ON_ERROR);
} catch (Throwable $e) {echo json_encode(['error'=>$e->getMessage()],JSON_THROW_ON_ERROR);}
"""

RECOVERY_CALLBACK = INTEGRATION.split("function openOffer", 1)[0].replace("9002", "9003") + r"""
function editText($message,$text,$keys,$mode) {
    $GLOBALS['screen']=['text'=>$text,'keyboard'=>json_decode($keys,true)];
}
try {
    $GLOBALS['fixture_lost']=true;
    $update=updateFor('trialOffer',888,['inline_keyboard'=>[[['text'=>'trial','callback_data'=>'trialOffer']]]]);
    if (!achbotTrialOfferHandle($db,9003,$update,888)) throw new RuntimeException('open_not_handled');
    $screen=$GLOBALS['screen'];
    if (!$screen) throw new RuntimeException('open_not_rendered');
    $data=$screen['keyboard']['inline_keyboard'][0][0]['callback_data'];
    if (!str_starts_with($data,'toC_4_')) throw new RuntimeException('unavailable_priority_not_skipped');
    $update=updateFor($data,888,$screen['keyboard']);
    $db->query("UPDATE server_plans SET active=1 WHERE id=9");
    achbotTrialOfferHandle($db,9003,$update,888);
    if (achbotProviderRow($db,'SELECT id FROM trial_claims WHERE userid=9003'))
        throw new RuntimeException('priority_change_not_rechecked');
    $db->query("UPDATE server_plans SET active=0 WHERE id=9");
    if (!achbotTrialOfferHandle($db,9003,$update,888) ||
        end($GLOBALS['alerts'])!==achbotMessage('trial_offer.review'))
        throw new RuntimeException('lost_response_not_review');
    $claim=achbotProviderRow($db,'SELECT * FROM trial_claims WHERE userid=9003');
    $effect=achbotProviderRow($db,"SELECT * FROM service_effects WHERE source_kind='free_trial_offer' AND source_ref=?",
        's',['trial_offer:9003:'.$claim['id']]);
    if (!$effect || $effect['state']!=='dispatching') throw new RuntimeException('effect_not_pending');
    $db->query("UPDATE trial_offers SET status='paused',ends_at=1000000000 WHERE id=4");
    $db->query("UPDATE server_info SET ucount=0 WHERE id=2");
    $GLOBALS['fixture_lost']=false;
    $bad=substr($data,0,-1).(substr($data,-1)==='0'?'1':'0');
    $forged=updateFor($bad,888,['inline_keyboard'=>[[['text'=>'trial','callback_data'=>$bad]]]]);
    achbotTrialOfferHandle($db,9003,$forged,888);
    if (($GLOBALS['fixture_reads']??0)!==0) throw new RuntimeException('forged_callback_read');
    $foreign=updateFor($data,888,$screen['keyboard']);
    $foreign->callback_query->message->chat->id=9002;
    achbotTrialOfferHandle($db,9003,$foreign,888);
    if (($GLOBALS['fixture_reads']??0)!==0) throw new RuntimeException('foreign_callback_read');
    achbotTrialOfferHandle($db,9003,$update,888);
    if (($GLOBALS['fixture_reads']??0)!==1 ||
        end($GLOBALS['alerts'])!==achbotMessage('trial_offer.completed'))
        throw new RuntimeException('callback_recovery_not_completed');
    achbotTrialOfferHandle($db,9003,$update,888);
    if (($GLOBALS['fixture_reads']??0)!==1 ||
        end($GLOBALS['alerts'])!==achbotMessage('trial_offer.completed'))
        throw new RuntimeException('completed_retry_changed');
    echo json_encode(['ok'=>true]);
} catch (Throwable $e) {echo json_encode(['error'=>$e->getMessage()]);}
"""


def check():
    with tempfile.TemporaryDirectory(prefix=".offer-recovery-", dir=ROOT) as temp:
        old = tempfile.tempdir
        tempfile.tempdir = temp
        try:
            with fixture.owned_database(databases=(DB,)) as (work, env):
                source = work / "source"
                shutil.copytree(ROOT / "src", source / "src")
                shutil.copytree(ROOT / "messages", source / "messages")
                path = source / "src/Panel/ProviderRuntime.php"
                raw = path.read_text()
                needle = "function achbotProviderRegistry(): array {\n    return ["
                assert raw.count(needle) == 1
                path.write_text(raw.replace(needle, needle + """
        'fixture_native'=>[
            'label'=>'admin_settings.management.pasarguard',
            'username'=>'achbotLocalAccountUsernameValid','target'=>'fixtureTarget',
            'reserve'=>'fixtureReserve','dispatch'=>'fixtureDispatch','link'=>'fixtureLink',
            'original_delivery_guard'=>'fixtureGuard',
            'service_account_lock'=>'fixtureAccountLock',
            'plan'=>'fixturePlan',
            'offer_recovery_observe'=>'fixtureObserve','offer_recovery_apply'=>'fixtureApply'
        ]+array_fill_keys(achbotProviderRequiredOperations(),'fixtureUnexpected'),
""", 1) + ADAPTER)
                path = source / "src/Panel/PasarGuard.php"
                raw = path.read_text()
                start = raw.index("function achbotPgRequest(")
                end = raw.index("function achbotPgNormalizeUser(", start)
                path.write_text(raw[:start] + PG_TRANSPORT + raw[end:])

                def sql(query):
                    return fixture.sql_command(work, env, query, DB).strip()

                def run(claim, mode="ok"):
                    p = subprocess.run(["php", "-d", "allow_url_fopen=0",
                                        "-d", "disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client",
                                        "-r", PHP,
                                        str(source), str(work / "mysql.sock"), DB, str(claim), mode],
                                       cwd=ROOT, env=env, capture_output=True, text=True, timeout=30, check=True)
                    return json.loads(p.stdout), p.stderr

                sql("""CREATE TABLE fixture_messages(id INT AUTO_INCREMENT PRIMARY KEY,user_id BIGINT);
                    CREATE TABLE fixture_pg_user(id INT PRIMARY KEY,username VARCHAR(100),body LONGTEXT);
                    CREATE TABLE fixture_native_accounts(effect_id BIGINT PRIMARY KEY,operation_id VARCHAR(32),
                    username VARCHAR(100),expire BIGINT,bytes BIGINT);
                    INSERT INTO server_config(id,panel_url,type,username,password) VALUES(2,'https://fixture.invalid','fixture_native','fixture','fixture');
                    INSERT INTO server_config(id,panel_url,type,username,password,provider_connection_id,provider_instance_key,provider_version,provider_enabled)
                        VALUES(3,'https://fixture.invalid','pasarguard','fixture','fixture',3,REPEAT('a',32),'fixture',1);
                    INSERT INTO server_info(id,title,ucount,remark,flag,active,state) VALUES(2,'Fixture',10,'fixture','',1,1);
                    INSERT INTO server_info(id,title,ucount,remark,flag,active,state) VALUES(3,'Fixture PG',10,'pgfixture','',1,1);
                    INSERT INTO server_categories(id,title,parent,active) VALUES(1,'Fixture',0,1)
                        ON DUPLICATE KEY UPDATE active=1,parent=0;
                    INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date)
                        VALUES(7,1,2,'Fixture',86400,2147483648,0,'fixture',1,'fixture');
                    INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids)
                        VALUES(8,1,3,'Fixture PG',86400,2147483648,0,'fixture',1,'fixture','[1]');
                    INSERT INTO setting(type,value) VALUES('ACHBOT_SERVER_DISPLAY_3',
                        '{"version":1,"server_id":3,"provider":"pasarguard","updated_source":1,"display":{"mode":"native","policy":{"qr":"none"}}}');
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                        VALUES(1,'Fixture',1,7,2,524288000,86400,'both',0,'open',REPEAT('a',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(1,1,9001),(1,2,9001),(1,3,9001);
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                        VALUES(2,'Fixture PG',1,8,3,524288000,86400,'both',0,'open',REPEAT('b',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(2,1,9001);
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 1,1,1,id,userid,'{"offer_id":1,"round":1,"plan_id":7,"server_id":2,"volume_bytes":524288000,"duration_seconds":86400}' FROM users WHERE userid=1001;
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 2,1,2,id,userid,'{"offer_id":1,"round":2,"plan_id":7,"server_id":2,"volume_bytes":2147483648,"duration_seconds":86400}' FROM users WHERE userid=1001;
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 3,1,3,id,userid,'{"offer_id":1,"round":3,"plan_id":7,"server_id":2,"volume_bytes":524288000,"duration_seconds":86400}' FROM users WHERE userid=1001;
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 4,2,1,id,userid,'{"offer_id":2,"round":1,"plan_id":8,"server_id":3,"volume_bytes":524288000,"duration_seconds":86400}' FROM users WHERE userid=1001""")
                # Recovery must not treat a claim with no effect as permission
                # to reserve, dispatch, or record a failure.
                assert run(1, "recover")[0]["status"] == "review"
                assert sql("SELECT COUNT(*) FROM service_effects") == "0"
                assert sql("SELECT dispatch_failed FROM trial_claims WHERE id=1") == "0"
                first, log = run(1)
                assert first.get("status") == "completed", (first, log)
                assert first["delivery_state"] == "acknowledged", (first, log)
                assert run(1)[0] == first
                before = sql("SELECT COUNT(*) FROM fixture_messages WHERE user_id=1001")
                assert run(1, "deliver")[0] == "acknowledged"
                assert sql("SELECT COUNT(*) FROM fixture_messages WHERE user_id=1001") == before
                sql("UPDATE trial_claims SET snapshot=CONCAT(snapshot,' ') WHERE id=1")
                assert run(1)[0]["status"] == "review"
                sql("UPDATE trial_claims SET snapshot=TRIM(snapshot) WHERE id=1")
                sql("UPDATE payment_delivery_intents SET sealed_payload=CONCAT(sealed_payload,' ') WHERE effect_id=1")
                assert run(1)[0]["status"] == "review"
                sql("UPDATE payment_delivery_intents SET sealed_payload=TRIM(sealed_payload) WHERE effect_id=1")
                assert run(1)[0] == first
                lost, log = run(2, "lost")
                assert lost.get("status") == "review", (lost, log)
                sql("UPDATE fixture_native_accounts SET operation_id=REPEAT('f',32) WHERE effect_id=2")
                assert run(2, "recover")[0]["status"] == "review"
                sql("UPDATE fixture_native_accounts n JOIN service_effects e ON e.id=n.effect_id SET n.operation_id=e.operation_id WHERE n.effect_id=2")
                sql("UPDATE fixture_native_accounts SET bytes=1 WHERE effect_id=2")
                assert run(2, "recover")[0]["status"] == "review"
                sql("UPDATE fixture_native_accounts SET bytes=2147483648 WHERE effect_id=2")
                with ThreadPoolExecutor(max_workers=2) as pool:
                    recovered = list(pool.map(lambda _: run(2, "recover")[0], range(2)))
                assert all(r["status"] in ("completed", "review") for r in recovered), recovered
                completed, log = run(2, "recover")
                assert completed["status"] == "completed", (completed, log)
                assert completed["delivery_state"] == "acknowledged", (completed, log)
                assert run(2)[0] == completed
                interrupted, log = run(3, "verified_lost")
                assert interrupted["status"] == "review", (interrupted, log)
                assert sql("SELECT state FROM service_effects WHERE id=3") == "verified"
                assert run(3, "recover")[0]["status"] == "completed"
                assert sql("SELECT COUNT(*) FROM fixture_native_accounts") == "3"
                assert sql("SELECT COUNT(*) FROM service_effects") == "3"
                assert sql("SELECT COUNT(*) FROM orders_list") == "3"
                assert sql("SELECT COUNT(*) FROM payment_delivery_intents") == "3"
                assert sql("SELECT GROUP_CONCAT(bytes ORDER BY effect_id) FROM fixture_native_accounts") == "524288000,2147483648,524288000"
                pending, log = run(4)
                assert pending["status"] == "review", (pending, log)
                assert sql("SELECT COUNT(*) FROM fixture_pg_user") == "1"
                sql("UPDATE service_effects SET provider_snapshot=CONCAT(provider_snapshot,' ') WHERE id=4")
                assert run(4)[0]["status"] == "review"
                sql("UPDATE service_effects SET provider_snapshot=TRIM(provider_snapshot) WHERE id=4")
                sql("UPDATE service_effects SET provider_entitlement_snapshot=CONCAT(provider_entitlement_snapshot,' ') WHERE id=4")
                assert run(4)[0]["status"] == "review"
                sql("UPDATE service_effects SET provider_entitlement_snapshot=TRIM(provider_entitlement_snapshot) WHERE id=4")
                sql("UPDATE fixture_pg_user SET username='not-the-reserved-name'")
                assert run(4)[0]["status"] == "review"
                sql("UPDATE fixture_pg_user SET username=(SELECT remote_username FROM service_effects WHERE id=4)")
                sql("UPDATE fixture_pg_user SET body=JSON_SET(body,'$.note','different')")
                assert run(4)[0]["status"] == "review"
                sql("UPDATE fixture_pg_user SET body=JSON_SET(body,'$.note',CONCAT('achbot:v1:',(SELECT operation_id FROM service_effects WHERE id=4)))")
                sql("UPDATE fixture_pg_user SET body=JSON_SET(body,'$.data_limit',123)")
                assert run(4)[0]["status"] == "review"
                sql("UPDATE fixture_pg_user SET body=JSON_SET(body,'$.data_limit',524288000)")
                sql("UPDATE server_config SET panel_url='https://changed.invalid' WHERE id=3")
                assert run(4)[0]["status"] == "review"
                sql("UPDATE server_config SET panel_url='https://fixture.invalid' WHERE id=3")
                pg, log = run(4, "recover")
                assert pg["status"] == "completed", (pg, log)
                assert pg["delivery_state"] == "acknowledged", (pg, log)
                assert run(4)[0] == pg
                assert sql("SELECT COUNT(*) FROM fixture_pg_user") == "1"
                assert sql("SELECT COUNT(*) FROM orders_list") == "4"
                sql("""INSERT INTO customer_segments(id,title,definition,revision) VALUES
                        (1,'Selected','{"kind":"users","ids":[9002]}',REPEAT('1',32));
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                        VALUES(3,'Campaign offer',1,7,2,524288000,43200,'both',10,'open',REPEAT('c',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(3,1,9001);
                    INSERT INTO discounts(id,hash_id,type,amount,expire_date,expire_count,rule_mode,starts_at,ends_at,rule_config)
                        VALUES(31,'fixture','amount',1,0,-1,'campaign',100,2000000000,
                            '{"routes":["standard"],"stack":false,"segments":[1]}');
                    INSERT INTO send_list(id,type,state,title,text,text_html) VALUES(40,'text',5,'template','x','x');
                    INSERT INTO broadcast_automations(id,template_job_id,actor,actor_row_id,revision,approval_token,mode,start_at,period_seconds,grace_seconds,cooldown_seconds,next_due,campaign_id,campaign_stage_key,campaign_stage_position)
                        VALUES(41,40,9001,(SELECT id FROM users WHERE userid=9001),REPEAT('a',32),REPEAT('b',24),'schedule',100,0,300,0,100,31,REPEAT('c',32),0);
                    INSERT INTO send_list(id,type,state,audience_snapshot,audience_frozen_at,confirmed_by,delivery_purpose,automation_id,occurrence_at,automation_actor_row_id,button_definition)
                        VALUES(42,'text',3,'{"kind":"campaign_stage","campaign_id":31}',NOW(6),9001,'marketing',41,100,(SELECT id FROM users WHERE userid=9001),'[[{"kind":"trial","text":"trial","offer_id":3}]]');
                    INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at)
                        SELECT 42,id,userid,'acknowledged',NOW(6),NOW(6) FROM users WHERE userid=9002;
                    INSERT INTO bc_messages(broadcast_id,userid,message_id,reply_markup)
                        VALUES(42,9002,777,'{"inline_keyboard":[[{"text":"trial","callback_data":"bcTrial_42_3"}]]}')""")
                p = subprocess.run(["php", "-d", "allow_url_fopen=0", "-d",
                                    "disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client",
                                    "-r", INTEGRATION, str(source), str(work / "mysql.sock"), DB],
                                   cwd=ROOT, env=env, capture_output=True, text=True, timeout=30, check=True)
                actual = json.loads(p.stdout)
                assert 'error' not in actual, (actual, p.stderr)
                assert int(actual['claim']['offer_id']) == 3
                assert int(actual['claim']['round_no']) == 1
                assert json.loads(actual['claim']['snapshot'])['campaign_id'] == 31
                assert int(actual['account']['bytes']) == 524288000
                assert len(actual['alerts']) == 3
                assert actual['report']['campaigns'][0]['campaign_id'] == 31
                assert actual['report']['campaigns'][0]['claims'] == 1
                assert actual['report']['campaigns'][0]['provisioned'] == 1
                assert actual['report']['campaigns'][0]['paid_purchases'] == 0
                assert sql("SELECT COUNT(*) FROM trial_claims WHERE userid=9002") == "1"
                assert sql("SELECT COUNT(*) FROM fixture_native_accounts") == "4"
                assert sql("SELECT COUNT(*) FROM fixture_pg_user") == "1"
                assert sql("SELECT COUNT(*) FROM service_effects") == "5"
                assert sql("SELECT COUNT(*) FROM orders_list") == "5"
                sql("""INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start)
                        VALUES(9003,'Fixture recovery','fixture_recovery',0,'1700000000',0,'sent');
                    INSERT INTO customer_segments(id,title,definition,revision)
                        VALUES(2,'Recovery','{"kind":"users","ids":[9003]}',REPEAT('2',32));
                    INSERT INTO customer_segments(id,title,definition,revision,archived_at)
                        VALUES(3,'Unavailable','{"kind":"users","ids":[9003]}',REPEAT('3',32),NOW());
                    INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date)
                        VALUES(9,1,2,'Unavailable',86400,524288000,0,'fixture',0,'fixture');
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                        VALUES(4,'Recovery',2,7,2,524288000,43200,'both',20,'open',REPEAT('d',32)),
                              (5,'Archived',3,7,2,524288000,43200,'both',40,'open',REPEAT('e',32)),
                              (6,'Inactive plan',2,9,2,524288000,43200,'both',30,'open',REPEAT('f',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(4,1,9001),(5,1,9001),(6,1,9001)""")
                p = subprocess.run(["php", "-d", "allow_url_fopen=0", "-d",
                                    "disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client",
                                    "-r", RECOVERY_CALLBACK, str(source), str(work / "mysql.sock"), DB],
                                   cwd=ROOT, env=env, capture_output=True, text=True, timeout=30, check=True)
                actual = json.loads(p.stdout)
                assert actual == {'ok': True}, (actual, p.stderr)
                assert sql("SELECT COUNT(*) FROM fixture_native_accounts") == "5"
                assert sql("SELECT COUNT(*) FROM service_effects") == "6"
                assert sql("SELECT COUNT(*) FROM orders_list") == "6"
        finally:
            tempfile.tempdir = old


if __name__ == "__main__":
    check()
    print("PASS trial_offer_recovery")
