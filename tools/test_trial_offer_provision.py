#!/usr/bin/env python3
"""Socket-only synthetic checks of offer effect admission and replay fencing."""
import json
import select
import shutil
import subprocess
import tempfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

import database_fixture as fixture
import test_trial_offer_recovery as recovery

ROOT = Path(__file__).resolve().parents[1]
DB = fixture.NAMES[1]
PHP_COMMAND = ["php", "-d", "allow_url_fopen=0", "-d",
               "disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client"]
PHP = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $argv[1].'/src/Purchase/TrialOfferProvision.php';
require $argv[1].'/src/Purchase/TrialOffers.php';
$db=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
$a=json_decode($argv[4],true,512,JSON_THROW_ON_ERROR);
try {
    if ($a['action']==='binding') {
        $db->begin_transaction();
        $r=achbotOfferEffectClaimLocked($db,$a['ref'],$a['actor'],
            ['id'=>$a['row']],$a['request']);
        $db->rollback();
        $r=['claim'=>(int)$r['id']];
    } elseif ($a['action']==='digest') {
        $db->begin_transaction();
        $claim=achbotProviderRow($db,'SELECT * FROM trial_claims WHERE id=? FOR UPDATE','i',[$a['claim']]);
        $e=achbotProviderRow($db,'SELECT * FROM service_effects WHERE id=? FOR UPDATE','i',[$a['effect']]);
        if ($a['seal']??false) {
            $digest=achbotOfferEffectDigest($claim,$e);
            $q=achbotProviderStatement($db,'UPDATE service_effects SET request_sha256=? WHERE id=?','si',[$digest,$a['effect']]);$q->close();
            $e['request_sha256']=$digest;
        }
        achbotOfferEffectAssertLocked($db,$claim,$e,$a['actor']);
        $db->commit();
        $r=['valid'=>true];
    } elseif ($a['action']==='registry') {
        $registry=achbotProviderRegistry()['pasarguard'];
        $valid=achbotProviderRegistryEntryValid('pasarguard',$registry);
        unset($registry['offer_recovery_apply']);
        $r=['valid'=>$valid,'partial'=>achbotProviderRegistryEntryValid('pasarguard',$registry)];
    } elseif ($a['action']==='source') {
        $r=achbotNonpaidDeliverySourceValid($a['actor'],1,$a['kind'],$a['ref']);
    } elseif ($a['action']==='history') {
        $db->begin_transaction();
        $user=achbotTrialOfferOwnerLocked($db,$a['actor']);
        $r=achbotTrialOfferHistoryLocked($db,$user);
        $db->commit();
    } elseif ($a['action']==='hold') {
        $lease=achbotDatabaseLockName($db,'trial-offer:'.$a['claim']);
        if ((int)achbotProviderRow($db,'SELECT GET_LOCK(?,0) AS acquired','s',[$lease])['acquired']!==1)
            throw new RuntimeException('fixture_lease_unavailable');
        echo "LOCKED\n";fflush(STDOUT);fgets(STDIN);
        achbotProviderRow($db,'SELECT RELEASE_LOCK(?) AS released','s',[$lease]);
        $r=true;
    } elseif ($a['action']==='recover') {
        $r=achbotTrialOfferRecover($db,$a['actor'],$a['claim']);
    } else {
        if ($a['presentation']??false) $GLOBALS['botState']=['remark'=>'digits'];
        $r=achbotTrialOfferProvision($db,$a['actor'],$a['claim']);
    }
    echo json_encode($r,JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    try {$db->rollback();} catch (Throwable $ignored) {}
    echo json_encode(['error'=>$e->getMessage()],JSON_THROW_ON_ERROR);
}
"""


def check():
    with tempfile.TemporaryDirectory(prefix="trial-", dir="/tmp") as temp:
        previous = tempfile.tempdir
        tempfile.tempdir = temp
        try:
            with fixture.owned_database(databases=(DB,)) as (work, env):
                def sql(q):
                    return fixture.sql_command(work, env, q, DB).strip()

                def run(**a):
                    p = subprocess.run(PHP_COMMAND + ["-r", PHP, str(ROOT), str(work / "mysql.sock"),
                                        DB, json.dumps(a)], cwd=ROOT, env=env, capture_output=True,
                                       text=True, check=True, timeout=30)
                    assert not p.stderr or all(line.startswith("achbot_trial_offer_")
                                               for line in p.stderr.splitlines()), p.stderr
                    return json.loads(p.stdout)

                sql("""UPDATE users SET freetrial='used' WHERE userid=1001;
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                        VALUES(1,'Fixture',1,7,2,524288000,86400,'regrant',0,'open',REPEAT('a',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(1,1,9001);
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 1,1,1,id,userid,'{"offer_id":1,"round":1,"plan_id":7,"server_id":2,"volume_bytes":524288000,"duration_seconds":86400}'
                        FROM users WHERE userid=1001""")
                row = int(sql("SELECT id FROM users WHERE userid=1001"))
                request = dict(plan_id=7, server_id=2, volume="b:524288000", days=1)
                args = dict(action="binding", actor=1001, row=row,
                            ref="trial_offer:1001:1", request=request)
                assert run(**args) == {"claim": 1}
                assert run(action="registry") == {"valid": True, "partial": False}
                for changed in (
                    dict(ref="trial_offer:9002:1"),
                    dict(row=row+1),
                    dict(request={**request, "volume": 2}),
                    dict(request={**request, "days": 2}),
                    dict(request={**request, "plan_id": 8}),
                    dict(ref="trial_offer:1001:01"),
                ):
                    assert "error" in run(**{**args, **changed}), changed
                sql("""INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                        VALUES(2,'Second',2,7,2,2147483648,43200,'both',0,'open',REPEAT('e',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(2,1,9001);
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 2,2,1,id,userid,'{"offer_id":2,"round":1,"plan_id":7,"server_id":2,"volume_bytes":2147483648,"duration_seconds":43200}'
                        FROM users WHERE userid=1001""")
                assert run(**{**args, "ref": "trial_offer:1001:2",
                              "request": {**request, "volume": 2, "days": "s:43200"}}) == {"claim": 2}
                assert run(action="source", actor=1001, kind="free_trial_offer",
                           ref="trial_offer:1001:1") is True
                assert run(action="source", actor=9002, kind="free_trial_offer",
                           ref="trial_offer:1001:1") is False
                assert run(action="source", actor=1001, kind="free_trial",
                           ref="trial:1001") is True
                assert "error" in run(action="provision", actor=9002, claim=1)
                assert "error" in run(action="recover", actor=9002, claim=1)
                sql("""INSERT INTO service_effects(source_kind,source_ref,actor_userid,ordinal,
                    operation_id,reserved_count,target_server_id,target_key,endpoint_sha256,plan_id,remote_username,
                    requested_expire,requested_bytes,request_sha256,state,provider_state)
                    VALUES('free_trial_offer','trial_offer:1001:1',1001,1,REPEAT('b',32),1,
                    2,'fixture',REPEAT('c',64),7,'fixture',1900000000,524288000,REPEAT('d',64),
                    'dispatching','dispatching')""")
                assert run(action="digest", actor=1001, claim=1, effect=1, seal=True)=={"valid": True}
                for column, bad, good in (
                    ("operation_id", "REPEAT('f',32)", "REPEAT('b',32)"),
                    ("requested_bytes", "42", "524288000"),
                    ("requested_expire", "1900000001", "1900000000"),
                    ("target_key", "'different'", "'fixture'"),
                ):
                    sql(f"UPDATE service_effects SET {column}={bad} WHERE id=1")
                    assert "error" in run(action="digest", actor=1001, claim=1, effect=1), column
                    sql(f"UPDATE service_effects SET {column}={good} WHERE id=1")
                sql("UPDATE trial_claims SET snapshot=CONCAT(snapshot,' ') WHERE id=1")
                assert "error" in run(action="digest", actor=1001, claim=1, effect=1)
                sql("UPDATE trial_claims SET snapshot=TRIM(snapshot) WHERE id=1")
                assert "error" in run(action="digest", actor=9002, claim=1, effect=1)
                result = run(action="provision", actor=1001, claim=1)
                assert result == {"status": "review", "effect_id": 1, "order_id": None}, result
                with ThreadPoolExecutor(max_workers=2) as pool:
                    results = list(pool.map(lambda _: run(action="provision", actor=1001, claim=1), range(2)))
                assert all(r["status"] == "review" for r in results), results
                assert sql("SELECT freetrial FROM users WHERE userid=1001") == "used"
                assert sql("SELECT COUNT(*) FROM service_effects") == "1"
                sql("UPDATE trial_claims SET dispatch_failed=1 WHERE id=1")
                assert run(action="history", actor=1001) == {"received": True, "pending": True}
                assert run(action="provision", actor=1001, claim=1)["status"] == "review"
                assert run(action="recover", actor=1001, claim=1) == {
                    "status": "review", "effect_id": 1, "order_id": None}
                sql("UPDATE trial_claims SET dispatch_failed=0 WHERE id=1")
                # A busy invocation must not infer failure from a missing effect.
                sql("""INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(2,2,9001),(2,3,9001);
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                    SELECT 3,2,2,id,userid,'{"offer_id":2,"round":2,"plan_id":7,"server_id":2,"volume_bytes":100,"duration_seconds":86400}'
                    FROM users WHERE userid=9002""")
                holder = subprocess.Popen(PHP_COMMAND + ["-r", PHP, str(ROOT), str(work / "mysql.sock"),
                                           DB, json.dumps(dict(action="hold", actor=9002, claim=3))],
                                          cwd=ROOT, env=env, stdin=subprocess.PIPE,
                                          stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
                try:
                    assert holder.stdout.readline().strip() == "LOCKED"
                    assert run(action="provision", actor=9002, claim=3)["status"] == "review"
                    assert run(action="recover", actor=9002, claim=3) == {
                        "status": "review", "effect_id": None, "order_id": None}
                    assert sql("SELECT dispatch_failed FROM trial_claims WHERE id=3") == "0"
                    assert run(action="history", actor=9002) == {"received": False, "pending": True}
                finally:
                    holder.stdin.write("\n")
                    holder.stdin.flush()
                    out, err = holder.communicate(timeout=10)
                    assert holder.returncode == 0 and not err, (out, err)
                # Missing server is a definite local preflight failure. It is
                # durable, terminal for this claim, and no longer first-history.
                sql("""CREATE TRIGGER fixture_reject_failure BEFORE UPDATE ON trial_claims
                    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture rejection'""")
                assert run(action="provision", actor=9002, claim=3)["status"] == "review"
                assert sql("SELECT dispatch_failed FROM trial_claims WHERE id=3") == "0"
                assert run(action="history", actor=9002)["pending"] is True
                sql("DROP TRIGGER fixture_reject_failure")
                failed = run(action="provision", actor=9002, claim=3)
                assert failed == {"status": "failed", "effect_id": None, "order_id": None}, failed
                assert sql("SELECT dispatch_failed FROM trial_claims WHERE id=3") == "1"
                assert run(action="history", actor=9002) == {"received": False, "pending": False}
                assert run(action="provision", actor=9002, claim=3) == failed
                assert run(action="recover", actor=9002, claim=3) == failed
                # A new round is independent; an unknown failure after entering
                # the common creator must remain pending, never be guessed failed.
                sql("""INSERT INTO server_info(id,title,ucount,remark,flag,active,state)
                        VALUES(2,'Fixture',10,'fixture','',1,1);
                    INSERT INTO server_config(id,panel_url,type,username,password)
                        VALUES(2,'https://fixture.invalid','pasarguard','fixture','fixture');
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 4,2,3,id,userid,'{"offer_id":2,"round":3,"plan_id":7,"server_id":2,"volume_bytes":100,"duration_seconds":86400}'
                        FROM users WHERE userid=9002""")
                unknown = run(action="provision", actor=9002, claim=4, presentation=True)
                assert unknown == {"status": "review", "effect_id": None, "order_id": None}, unknown
                assert sql("SELECT dispatch_failed FROM trial_claims WHERE id=4") == "0"
                assert run(action="history", actor=9002) == {"received": False, "pending": True}
                assert sql("SELECT COUNT(*) FROM service_effects") == "1"

                # Pause a real common-creator dispatch at a synthetic adapter.
                # A concurrent retry must return review without a second call,
                # then subsequent retries return the original completed order.
                source = work / "source"
                shutil.copytree(ROOT / "src", source / "src")
                shutil.copytree(ROOT / "messages", source / "messages")
                runtime = source / "src/Panel/ProviderRuntime.php"
                raw = runtime.read_text()
                needle = "function achbotProviderRegistry(): array {\n    return ["
                assert raw.count(needle) == 1
                adapter = recovery.ADAPTER.replace(
                    "    $q=achbotProviderStatement($db,\"UPDATE service_effects SET provider_state='dispatching'",
                    """    if (($GLOBALS['fixture_hold']??false)===true) {
        echo "DISPATCH\\n";fflush(STDOUT);fgets(STDIN);
    }
    $q=achbotProviderStatement($db,"UPDATE service_effects SET provider_state='dispatching'""", 1)
                runtime.write_text(raw.replace(needle, needle + """
        'fixture_native'=>[
            'label'=>'admin_settings.management.pasarguard',
            'username'=>'achbotLocalAccountUsernameValid','target'=>'fixtureTarget',
            'reserve'=>'fixtureReserve','dispatch'=>'fixtureDispatch','link'=>'fixtureLink',
            'original_delivery_guard'=>'fixtureGuard','service_account_lock'=>'fixtureAccountLock',
            'plan'=>'fixturePlan','offer_recovery_observe'=>'fixtureObserve','offer_recovery_apply'=>'fixtureApply'
        ]+array_fill_keys(achbotProviderRequiredOperations(),'fixtureUnexpected'),
""", 1) + adapter)
                driver = recovery.PHP.replace(
                    "$GLOBALS['fixture_lost']=$argv[5]==='lost';",
                    "$GLOBALS['fixture_hold']=$argv[5]==='hold';\n$GLOBALS['fixture_lost']=$argv[5]==='lost';"
                ).replace("achbotTrialOfferProvision($db,1001,(int)$argv[4])",
                          "achbotTrialOfferProvision($db,9001,(int)$argv[4])"
                ).replace("achbotTrialOfferRecover($db,1001,(int)$argv[4])",
                          "achbotTrialOfferRecover($db,9001,(int)$argv[4])")
                sql("""CREATE TABLE fixture_messages(id INT AUTO_INCREMENT PRIMARY KEY,user_id BIGINT);
                    CREATE TABLE fixture_native_accounts(effect_id BIGINT PRIMARY KEY,operation_id VARCHAR(32),
                        username VARCHAR(100),expire BIGINT,bytes BIGINT);
                    INSERT INTO server_config(id,panel_url,type,username,password)
                        VALUES(3,'https://fixture.invalid','fixture_native','fixture','fixture');
                    INSERT INTO server_info(id,title,ucount,remark,flag,active,state)
                        VALUES(3,'Fixture',10,'fixture','',1,1);
                    INSERT INTO server_categories(id,title,parent,active) VALUES(1,'Fixture',0,1)
                        ON DUPLICATE KEY UPDATE active=1,parent=0;
                    INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date)
                        VALUES(8,1,3,'Fixture',86400,100,0,'fixture',1,'fixture');
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                        VALUES(3,'Fixture',1,8,3,100,86400,'both',0,'open',REPEAT('a',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(3,1,9001);
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 5,3,1,id,userid,'{"offer_id":3,"round":1,"plan_id":8,"server_id":3,"volume_bytes":100,"duration_seconds":86400}'
                        FROM users WHERE userid=9001""")
                base = PHP_COMMAND + ["-r", driver, str(source), str(work / "mysql.sock"), DB, "5"]
                holder = subprocess.Popen(base + ["hold"], cwd=ROOT, env=env, stdin=subprocess.PIPE,
                                          stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
                try:
                    assert holder.stdout.readline().strip() == "DISPATCH"
                    retry = subprocess.run(base + ["ok"], cwd=ROOT, env=env, capture_output=True,
                                           text=True, check=True, timeout=30)
                    assert json.loads(retry.stdout)["status"] == "review", (retry.stdout, retry.stderr)
                    retry = subprocess.run(base + ["recover"], cwd=ROOT, env=env, capture_output=True,
                                           text=True, check=True, timeout=30)
                    assert json.loads(retry.stdout)["status"] == "review", (retry.stdout, retry.stderr)
                    assert sql("SELECT dispatch_failed FROM trial_claims WHERE id=5") == "0"
                    assert sql("SELECT COUNT(*) FROM fixture_native_accounts") == "0"
                finally:
                    holder.stdin.write("\n")
                    holder.stdin.flush()
                    out, err = holder.communicate(timeout=30)
                completed = json.loads(out)
                assert holder.returncode == 0 and completed["status"] == "completed", (out, err)
                retry = subprocess.run(base + ["ok"], cwd=ROOT, env=env, capture_output=True,
                                       text=True, check=True, timeout=30)
                assert json.loads(retry.stdout) == completed, (retry.stdout, retry.stderr)
                retry = subprocess.run(base + ["recover"], cwd=ROOT, env=env, capture_output=True,
                                       text=True, check=True, timeout=30)
                assert json.loads(retry.stdout) == completed, (retry.stdout, retry.stderr)
                assert sql("SELECT COUNT(*) FROM fixture_native_accounts") == "1"
                assert sql("SELECT COUNT(*) FROM service_effects WHERE source_ref='trial_offer:9001:5'") == "1"

                # A confirmed reservation refusal inside the common creator is
                # also predispatch; simultaneous retries cannot reserve later.
                sql("""INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(3,2,9001);
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 6,3,2,id,userid,'{"offer_id":3,"round":2,"plan_id":8,"server_id":3,"volume_bytes":100,"duration_seconds":86400}'
                        FROM users WHERE userid=9001;
                    UPDATE server_info SET ucount=0 WHERE id=3""")
                refused = base[:-1] + ["6", "ok"]
                def run_refused(_):
                    p = subprocess.run(refused, cwd=ROOT, env=env, capture_output=True,
                                       text=True, check=True, timeout=30)
                    return json.loads(p.stdout)
                with ThreadPoolExecutor(max_workers=2) as pool:
                    outcomes = list(pool.map(run_refused, range(2)))
                assert all(r["status"] in ("failed", "review") for r in outcomes), outcomes
                assert any(r["status"] == "failed" for r in outcomes), outcomes
                assert sql("SELECT dispatch_failed FROM trial_claims WHERE id=6") == "1"
                assert sql("SELECT COUNT(*) FROM service_effects WHERE source_ref='trial_offer:9001:6'") == "0"
                sql("UPDATE server_info SET ucount=10 WHERE id=3")
                assert run_refused(0)["status"] == "failed"
                assert sql("SELECT COUNT(*) FROM fixture_native_accounts") == "1"

                # First-time and former recipients can enter a later round after
                # a failed claim, without rewriting ordinary trial history.
                sql("""UPDATE trial_offers SET status='paused' WHERE id IN (1,2,3);
                    INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start,freetrial)
                        VALUES(9003,'First','first',0,'0',0,'sent',NULL),
                              (9004,'Former','former',0,'0',0,'sent','used');
                    INSERT INTO customer_segments(id,title,definition,revision) VALUES
                        (10,'First','{"kind":"users","ids":[9003]}',REPEAT('1',32)),
                        (11,'Former','{"kind":"users","ids":[9004]}',REPEAT('2',32));
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,current_round,revision)
                        VALUES(4,'First',10,8,3,100,86400,'first',0,'open',2,REPEAT('c',32)),
                              (5,'Former',11,8,3,100,86400,'regrant',0,'open',2,REPEAT('d',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by)
                        VALUES(4,1,9001),(4,2,9001),(5,1,9001),(5,2,9001);
                    INSERT INTO trial_claims(offer_id,round_no,user_row_id,userid,snapshot,dispatch_failed)
                        SELECT 4,1,id,userid,'{"offer_id":4,"round":1}',1 FROM users WHERE userid=9003;
                    INSERT INTO trial_claims(offer_id,round_no,user_row_id,userid,snapshot,dispatch_failed)
                        SELECT 5,1,id,userid,'{"offer_id":5,"round":1}',1 FROM users WHERE userid=9004""")
                quote_driver = r"""
                mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
                require $argv[1].'/src/Purchase/TrialOffers.php';
                $db=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
                $uid=(int)$argv[4];$offer=(int)$argv[5];$rev=$argv[6];
                try {
                    $db->begin_transaction();
                    $q=achbotTrialOfferQuoteLocked($db,$uid,$offer,2,$rev,time());
                    $c=achbotTrialOfferClaimLocked($db,$uid,$offer,2,$rev,$q['group']['revision'],86400,time());
                    $db->commit();echo json_encode(['created'=>$c['created'],'round'=>$q['round']]);
                } catch (Throwable $e) { $db->rollback();echo json_encode(['error'=>$e->getMessage()]); }
                """
                for uid, offer, revision in ((9003, 4, "c"*32), (9004, 5, "d"*32)):
                    p = subprocess.run(PHP_COMMAND + ["-r", quote_driver, str(source), str(work / "mysql.sock"),
                                        DB, str(uid), str(offer), revision], cwd=ROOT, env=env,
                                       capture_output=True, text=True, check=True, timeout=30)
                    assert json.loads(p.stdout) == {"created": True, "round": 2}, (p.stdout, p.stderr)
                assert sql("SELECT COALESCE(freetrial,'NULL') FROM users WHERE userid IN (9003,9004) ORDER BY userid") == "NULL\nused"

                # Recovery reaches its missing-effect decision first, but is
                # paused before returning while the original creator runs.
                # If recovery acquired the lease first, the creator returns
                # review instead of dispatching and this assertion fails.
                sql("""INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(3,3,9001);
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 100,3,3,id,userid,'{"offer_id":3,"round":3,"plan_id":8,"server_id":3,"volume_bytes":100,"duration_seconds":86400}'
                        FROM users WHERE userid=9001""")
                provision = source / "src/Purchase/TrialOfferProvision.php"
                raw = provision.read_text()
                pause = """if (($GLOBALS['fixture_hold_recovery']??false)===true) {
        echo "RECOVERY_PAUSED\\n";fflush(STDOUT);fgets(STDIN);
    }"""
                missing = """if (!$effect) return ['status'=>(int)$claim['dispatch_failed']===1?'failed':'review',
            'effect_id'=>null,'order_id'=>null];"""
                assert raw.count(missing) == 1
                raw = raw.replace(missing, """if (!$effect) {
            """ + pause + """
            return ['status'=>(int)$claim['dispatch_failed']===1?'failed':'review',
                'effect_id'=>null,'order_id'=>null];
        }""", 1)
                lease = "$held=achbotProviderRow($db,'SELECT GET_LOCK(?,0) AS acquired','s',[$lease]);"
                assert raw.count(lease) == 1
                provision.write_text(raw.replace(lease, lease + "\n    " + pause, 1))
                race_driver = driver.replace(
                    "$GLOBALS['fixture_hold']=$argv[5]==='hold';",
                    "$GLOBALS['fixture_hold_recovery']=$argv[5]==='recover_hold';\n"
                    "$GLOBALS['fixture_hold']=$argv[5]==='hold';"
                ).replace("$argv[5]==='recover'", "in_array($argv[5],['recover','recover_hold'],true)"
                ).replace("achbotTrialOfferRecover($db,1001,", "achbotTrialOfferRecover($db,9001,")
                race = PHP_COMMAND + ["-r", race_driver, str(source), str(work / "mysql.sock"), DB, "100"]
                before = int(sql("SELECT COUNT(*) FROM fixture_native_accounts"))
                holder = subprocess.Popen(race + ["recover_hold"], cwd=ROOT, env=env,
                                          stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                          stderr=subprocess.PIPE, text=True)
                try:
                    assert select.select([holder.stdout], [], [], 30)[0], "recovery did not reach pause"
                    assert holder.stdout.readline().strip() == "RECOVERY_PAUSED"
                    assert sql("SELECT COUNT(*) FROM service_effects WHERE source_ref='trial_offer:9001:100'") == "0"
                    created = subprocess.run(race + ["ok"], cwd=ROOT, env=env, capture_output=True,
                                             text=True, check=True, timeout=30)
                    created_result = json.loads(created.stdout)
                    assert created_result["status"] == "completed", (created.stdout, created.stderr)
                    assert sql("SELECT COUNT(*) FROM fixture_native_accounts") == str(before + 1)
                finally:
                    holder.stdin.write("\n")
                    holder.stdin.flush()
                    out, err = holder.communicate(timeout=30)
                assert holder.returncode == 0 and json.loads(out) == {
                    "status": "review", "effect_id": None, "order_id": None}, (out, err)
                assert sql("SELECT dispatch_failed FROM trial_claims WHERE id=100") == "0"
                assert sql("SELECT COUNT(*) FROM service_effects WHERE source_ref='trial_offer:9001:100'") == "1"
                retry = subprocess.run(race + ["recover"], cwd=ROOT, env=env, capture_output=True,
                                       text=True, check=True, timeout=30)
                assert json.loads(retry.stdout) == created_result, (retry.stdout, retry.stderr)
                assert sql("SELECT COUNT(*) FROM fixture_native_accounts") == str(before + 1)
        finally:
            tempfile.tempdir = previous
    print("PASS trial_offer_provision")


if __name__ == "__main__":
    check()
