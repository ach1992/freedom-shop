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
    } else echo json_encode(achbotTrialOfferProvision($db,1001,(int)$argv[4]),JSON_THROW_ON_ERROR);
}
catch (Throwable $e) {echo json_encode(['error'=>$e->getMessage()],JSON_THROW_ON_ERROR);}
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
            'offer_recovery_observe'=>'fixtureObserve','offer_recovery_apply'=>'fixtureApply'
        ]+array_fill_keys(achbotProviderRequiredOperations(),'fixtureUnexpected'),
""", 1) + ADAPTER)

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
                    CREATE TABLE fixture_native_accounts(effect_id BIGINT PRIMARY KEY,operation_id VARCHAR(32),
                    username VARCHAR(100),expire BIGINT,bytes BIGINT);
                    INSERT INTO server_config(id,panel_url,type,username,password) VALUES(2,'https://fixture.invalid','fixture_native','fixture','fixture');
                    INSERT INTO server_info(id,title,ucount,remark,flag,active,state) VALUES(2,'Fixture',10,'fixture','',1,1);
                    INSERT INTO server_categories(id,title,parent,active) VALUES(1,'Fixture',0,1)
                        ON DUPLICATE KEY UPDATE active=1,parent=0;
                    INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date)
                        VALUES(7,1,2,'Fixture',86400,2147483648,0,'fixture',1,'fixture');
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                        VALUES(1,'Fixture',1,7,2,524288000,86400,'both',0,'open',REPEAT('a',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(1,1,9001),(1,2,9001),(1,3,9001);
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 1,1,1,id,userid,'{"offer_id":1,"round":1,"plan_id":7,"server_id":2,"volume_bytes":524288000,"duration_seconds":86400}' FROM users WHERE userid=1001;
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 2,1,2,id,userid,'{"offer_id":1,"round":2,"plan_id":7,"server_id":2,"volume_bytes":2147483648,"duration_seconds":86400}' FROM users WHERE userid=1001;
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 3,1,3,id,userid,'{"offer_id":1,"round":3,"plan_id":7,"server_id":2,"volume_bytes":524288000,"duration_seconds":86400}' FROM users WHERE userid=1001""")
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
                assert run(2)[0]["status"] == "review"
                sql("UPDATE fixture_native_accounts n JOIN service_effects e ON e.id=n.effect_id SET n.operation_id=e.operation_id WHERE n.effect_id=2")
                sql("UPDATE fixture_native_accounts SET bytes=1 WHERE effect_id=2")
                assert run(2)[0]["status"] == "review"
                sql("UPDATE fixture_native_accounts SET bytes=2147483648 WHERE effect_id=2")
                with ThreadPoolExecutor(max_workers=2) as pool:
                    recovered = list(pool.map(lambda _: run(2)[0], range(2)))
                assert all(r["status"] in ("completed", "review") for r in recovered), recovered
                completed, log = run(2)
                assert completed["status"] == "completed", (completed, log)
                assert completed["delivery_state"] == "acknowledged", (completed, log)
                assert run(2)[0] == completed
                interrupted, log = run(3, "verified_lost")
                assert interrupted["status"] == "review", (interrupted, log)
                assert sql("SELECT state FROM service_effects WHERE id=3") == "verified"
                assert run(3)[0]["status"] == "completed"
                assert sql("SELECT COUNT(*) FROM fixture_native_accounts") == "3"
                assert sql("SELECT COUNT(*) FROM service_effects") == "3"
                assert sql("SELECT COUNT(*) FROM orders_list") == "3"
                assert sql("SELECT COUNT(*) FROM payment_delivery_intents") == "3"
                assert sql("SELECT GROUP_CONCAT(bytes ORDER BY effect_id) FROM fixture_native_accounts") == "524288000,2147483648,524288000"
        finally:
            tempfile.tempdir = old
    print("PASS trial_offer_recovery")


if __name__ == "__main__":
    check()
