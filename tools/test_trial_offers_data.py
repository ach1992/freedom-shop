#!/usr/bin/env python3
"""Synthetic current/upgrade schema and concurrent trial-claim tests."""
import concurrent.futures
import json
import subprocess
import tempfile
from pathlib import Path

import database_fixture as fixture

ROOT = Path(__file__).resolve().parents[1]
OLD, FRESH = fixture.NAMES
PHP = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $argv[1].'/src/Purchase/TrialOffers.php';
$db=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
$db->set_charset('utf8mb4');
$db->query('SET SESSION innodb_lock_wait_timeout=5');
$db->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$a=json_decode($argv[4],true,512,JSON_THROW_ON_ERROR);
try {
    $db->begin_transaction();
    $r=match($a['action']) {
        'write'=>achbotTrialOfferWriteLocked($db,9001,9001,$a['id'],$a['expected'],$a['terms'],1800000000),
        'regrant'=>achbotTrialOfferRegrantLocked($db,9001,9001,$a['id'],$a['expected']),
        'quote'=>achbotTrialOfferQuoteLocked($db,$a['user'],$a['id'],$a['round'],$a['revision'],1800000000),
        'claim'=>achbotTrialOfferClaimLocked($db,$a['user'],$a['id'],$a['round'],$a['revision'],
            $a['group_revision'],$a['duration'],1800000000)
    };
    if ($a['hold']??false) {echo "LOCKED\n";fflush(STDOUT);fgets(STDIN);}
    $db->commit();echo json_encode($r,JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    $db->rollback();echo json_encode(['error'=>get_class($e).':'.$e->getMessage()]);
}
"""
MIGRATE = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
$m=require $argv[1].'/update/migration.php';
$before=($m['inspect'])($db);
if ($argv[4]==='apply') ($m['apply'])($db);
echo json_encode([$before,($m['inspect'])($db),($m['rollbackCompatible'])($db)]);
"""


def check():
    with tempfile.TemporaryDirectory(prefix="trial-", dir="/tmp") as temp:
        old_temp = tempfile.tempdir
        tempfile.tempdir = temp
        try:
            with fixture.owned_database() as (work, env):
                fixture.trial_migration_fixture(work)
                def sql(q, db=FRESH):
                    return fixture.sql_command(work, env, q, db).strip()

                def run(code, arg, db=FRESH):
                    p = subprocess.run(["php", "-r", code, str(work if code == MIGRATE else ROOT), str(work / "mysql.sock"),
                                        db, arg], cwd=ROOT, env=env, capture_output=True,
                                       text=True, check=True, timeout=30)
                    assert not p.stderr, p.stderr
                    return json.loads(p.stdout)

                def call(action, **kwargs):
                    return run(PHP, json.dumps(dict(action=action, **kwargs)))

                # Recreate the two v0.20.0 differences in this disposable database.
                sql("UPDATE users SET freetrial='used' WHERE userid=1001", OLD)
                original = sql("SELECT id,userid,freetrial,wallet FROM users ORDER BY id", OLD)
                previous = subprocess.check_output(["git","show","v0.20.0:database/current-schema.sql"],cwd=ROOT,text=True)
                identity = next(line.strip().rstrip(",") for line in previous.splitlines()
                                if "CONSTRAINT `ck_promotion_drafts_identity`" in line)
                sql("DROP TABLE trial_interactions; ALTER TABLE promotion_admin_drafts DROP CONSTRAINT ck_promotion_drafts_identity, ADD "+identity, OLD)
                assert run(MIGRATE, "inspect", OLD) == ["before", "before", False]
                assert run(MIGRATE, "apply", OLD) == ["before", "after", False]
                assert original == sql("SELECT id,userid,freetrial,wallet FROM users ORDER BY id", OLD)
                for table in ("trial_offer_guard", "trial_offers", "trial_offer_rounds", "trial_claims", "promotion_admin_drafts", "trial_interactions"):
                    assert fixture.normalized_create_table(sql("SHOW CREATE TABLE " + table, OLD)) == \
                        fixture.normalized_create_table(sql("SHOW CREATE TABLE " + table, FRESH))
                assert run(MIGRATE, "inspect") == ["after", "after", False]

                sql("""INSERT INTO customer_segments(id,title,definition,revision) VALUES
                    (1,'Former','{"kind":"subscription","status":"no_valid"}',REPEAT('1',32)),
                    (2,'Selected','{"kind":"users","ids":[1001]}',REPEAT('2',32))""")
                sql("""INSERT INTO server_categories(id,title,parent,active) VALUES (1,'Trial',0,1);
                    INSERT INTO server_info(id,title,ucount,remark,flag,active,state)
                        VALUES (2,'Fixture','10','fixture','',1,1);
                    INSERT INTO server_config(id,panel_url,type,username,password,provider_connection_id,provider_instance_key,provider_version,provider_enabled)
                        VALUES (2,'https://fixture.invalid','pasarguard','fixture','fixture',2,REPEAT('a',32),'5.5.1',1);
                    INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids)
                        VALUES (7,1,2,'Trial',86400,1073741824,0,'fixture',1,'fixture','[1]')""")
                terms = dict(name="Former offer", group_id=1, plan_id=7, server_id=2, volume_bytes=524288000,
                             duration_seconds=43200,
                             eligibility="regrant", priority=10, status="open",
                             starts_at=None, ends_at=None)
                for key, value in (("name", " "), ("name", "x" * 256),
                                   ("duration_seconds", 0), ("duration_seconds", 999999999),
                                   ("eligibility", "any")):
                    assert "trial_offer_terms" in call("write", id=None, expected=None,
                                                       terms={**terms, key: value})["error"]
                offer = call("write", id=None, expected=None, terms=terms)
                assert "error" not in offer, offer
                oid, rev = int(offer["id"]), offer["revision"]
                assert int(offer["current_round"]) == 1
                assert "stale" in call("write", id=oid, expected="bad", terms=terms)["error"]
                assert "not_previous" in call("quote", user=1001, id=oid, round=1, revision=rev)["error"]
                sql("UPDATE users SET freetrial='used' WHERE userid=1001")
                quote = call("quote", user=1001, id=oid, round=1, revision=rev)
                assert "error" not in quote, quote
                assert quote["name"] == "Former offer" and quote["duration_seconds"] == 43200
                request = dict(user=1001, id=oid, round=1, revision=rev,
                               group_revision=quote["group"]["revision"], duration=quote["duration_seconds"])
                assert "terms_changed" in call("claim", **{**request, "duration": 42})["error"]
                with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
                    results = list(pool.map(lambda _: call("claim", **request), range(2)))
                assert sorted(x["created"] for x in results) == [False, True], results
                assert results[0]["claim"]["id"] == results[1]["claim"]["id"]
                snap = json.loads(results[0]["claim"]["snapshot"])
                assert snap["name"] == "Former offer" and snap["volume_bytes"] == 524288000 and snap["duration_seconds"] == 43200
                assert sql("SELECT COUNT(*) FROM trial_claims") == "1"
                terms["volume_bytes"] = 2147483648
                terms["duration_seconds"] = 7200
                terms["name"] = "Renewed offer"
                terms["status"] = "paused"
                edited = call("write", id=oid, expected=rev, terms=terms)
                assert int(edited["current_round"]) == 1
                assert call("claim", **request)["created"] is False
                assert "stale" in call("claim", **{**request, "user": 9002})["error"]
                terms["status"] = "open"
                reopened = call("write", id=oid, expected=edited["revision"], terms=terms)
                renewed = call("regrant", id=oid, expected=reopened["revision"])
                assert int(renewed["current_round"]) == 2 and renewed["eligibility"] == "regrant"
                quote2 = call("quote", user=1001, id=oid, round=2, revision=renewed["revision"])
                request2 = dict(user=1001, id=oid, round=2, revision=renewed["revision"],
                                group_revision=quote2["group"]["revision"], duration=quote2["duration_seconds"])
                second = call("claim", **request2)
                second_snap = json.loads(second["claim"]["snapshot"])
                assert second["created"] and (second_snap["name"], second_snap["volume_bytes"],
                                              second_snap["duration_seconds"]) == ("Renewed offer", 2147483648, 7200)
                assert sql("SELECT volume_bytes,duration_seconds FROM server_plans WHERE id=7") == "1073741824\t86400"
                terms.update(group_id=2, eligibility="first", priority=20)
                first = call("write", id=None, expected=None, terms=terms)
                assert "not_first" in call("claim", user=1001, id=int(first["id"]), round=1,
                                            revision=first["revision"], group_revision="", duration=86400)["error"]
                assert "not_member" in call("claim", user=9002, id=int(first["id"]), round=1,
                                             revision=first["revision"], group_revision="", duration=86400)["error"]
                sql("INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start,freetrial) "
                    "VALUES (9003,'Fixture','fixture_new',0,'1700000000',0,'sent','used')")
                old_base = dict(user=9003, id=oid, round=2, revision=renewed["revision"])
                old_quote = call("quote", **old_base)
                both_terms = {**terms, "name": "Both", "group_id": 1, "eligibility": "both", "priority": 30}
                both = call("write", id=None, expected=None, terms=both_terms)
                both_base = dict(id=int(both["id"]), round=1, revision=both["revision"])
                assert "higher_priority" in call("claim", **old_base, group_revision=old_quote["group"]["revision"],
                                                 duration=7200)["error"]
                # Quote holds the same serialization row as catalogue writers,
                # even when the database uses READ COMMITTED.
                holder_arg = json.dumps(dict(action="quote", user=9003, hold=True, **both_base))
                holder = subprocess.Popen(["php", "-r", PHP, str(ROOT), str(work / "mysql.sock"),
                                           FRESH, holder_arg], cwd=ROOT, env=env, stdin=subprocess.PIPE,
                                          stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
                try:
                    assert holder.stdout.readline().strip() == "LOCKED"
                    try:
                        sql("START TRANSACTION; SELECT id FROM trial_offer_guard WHERE id=1 FOR UPDATE NOWAIT")
                        raise AssertionError("quote did not lock catalogue guard")
                    except RuntimeError as error:
                        assert "Lock wait timeout" in str(error), error
                finally:
                    out, err = holder.communicate(input="\n", timeout=10)
                assert holder.returncode == 0 and not err and json.loads(out)["offer_id"] == int(both["id"])
                assert "higher_priority" in call("quote", user=1001, id=oid, round=2, revision=renewed["revision"])["error"]
                for user in (1001, 9002):
                    assert "error" not in call("quote", user=user, **both_base)
                sql("INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start,freetrial) "
                    "VALUES (9004,'Fixture','fixture_pending',0,'1700000000',0,'sent','reserved')")
                assert "pending" in call("quote", user=9004, **both_base)["error"]
                bq = call("quote", user=1001, **both_base)
                assert call("claim", user=1001, **both_base, group_revision=bq["group"]["revision"],
                            duration=7200)["created"]
                assert "higher_priority" in call("quote", user=1001, id=oid, round=2, revision=renewed["revision"])["error"]
                equal = call("write", id=None, expected=None, terms={**both_terms, "name": "Tie"})
                eqbase = dict(user=9002, id=int(equal["id"]), round=1, revision=equal["revision"])
                assert "higher_priority" in call("quote", **eqbase)["error"]
                paused = call("write", id=int(both["id"]), expected=both["revision"],
                              terms={**both_terms, "status": "paused"})
                assert "error" not in call("quote", **eqbase)
                assert paused["status"] == "paused"
                equal_paused = call("write", id=int(equal["id"]), expected=equal["revision"],
                                    terms={**both_terms, "name": "Tie", "status": "paused"})
                # Keep the earlier nonmember check, then include this user so
                # the reserved-trial check reaches first-time eligibility.
                sql("""UPDATE customer_segments SET definition='{"kind":"users","ids":[1001,9002]}',
                    revision=REPEAT('4',32) WHERE id=2""")
                sql("UPDATE users SET freetrial='reserved' WHERE userid=9002")
                assert "not_first" in call("quote", user=9002, id=int(first["id"]), round=1,
                                           revision=first["revision"])["error"]
                sql("UPDATE users SET freetrial=NULL WHERE userid=9002")
                equal = call("write", id=int(equal["id"]), expected=equal_paused["revision"],
                             terms={**both_terms, "name": "Tie"})
                eqbase["revision"] = equal["revision"]
                qb = call("quote", **eqbase)
                assert call("claim", **eqbase, group_revision=qb["group"]["revision"], duration=7200)["created"]
                equal_paused = call("write", id=int(equal["id"]), expected=equal["revision"],
                                    terms={**both_terms, "name": "Tie", "status": "paused"})
                assert "not_previous" in call("quote", user=9002, id=oid, round=2,
                                               revision=renewed["revision"])["error"]
                equal = call("write", id=int(equal["id"]), expected=equal_paused["revision"],
                             terms={**both_terms, "name": "Tie"})
                eqbase["revision"] = equal["revision"]
                # Membership is rechecked between quote and claim, including
                # a newly valid paid subscription.
                sql("UPDATE users SET freetrial=NULL WHERE userid=9003")
                fresh = {**eqbase, "user": 9003}
                fq = call("quote", **fresh)
                sql("""INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date)
                    VALUES (9003,'fixture',7,2,'fixture-paid',1800001000,'fixture',100,1,'fixture')""")
                assert "not_member" in call("claim", **fresh, group_revision=fq["group"]["revision"],
                                             duration=7200)["error"]
                sql("UPDATE server_plans SET active=0 WHERE id=7")
                assert "plan_unavailable" in call("quote", **eqbase)["error"]
                # An unavailable higher-priority offer cannot mask the
                # requested offer's own unavailable plan.
                assert "plan_unavailable" in call("quote", **{**eqbase, "user": 1001})["error"]
                assert "plan_unavailable" in call("quote", user=1001, id=oid, round=2,
                                                  revision=renewed["revision"])["error"]
                assert sql("SELECT freetrial FROM users WHERE userid=1001") == "used"
                assert sql("SELECT COUNT(*) FROM service_effects") == "0"
                # A verified group-offer effect is prior receipt even when the
                # ordinary trial flag remains NULL; a mere claim was not.
                sql("UPDATE server_plans SET active=1 WHERE id=7")
                equal_paused = call("write", id=int(equal["id"]), expected=equal["revision"],
                                    terms={**both_terms, "name": "Tie", "status": "paused"})
                sql("""INSERT INTO service_effects(source_kind,source_ref,actor_userid,ordinal,operation_id,
                    effect_kind,target_server_id,target_key,endpoint_sha256,plan_id,remote_username,
                    requested_expire,requested_bytes,request_sha256,state)
                    VALUES ('free_trial_offer','trial_offer:9002:1',9002,1,REPEAT('a',32),
                    'create',2,'fixture',REPEAT('b',64),7,'fixture-trial',1800001000,
                    7200,REPEAT('c',64),'verified')""")
                assert "error" not in call("quote", user=9002, id=oid, round=2, revision=renewed["revision"])
                sql("""INSERT INTO customer_segments(id,title,definition,revision) VALUES
                    (3,'New','{"kind":"users","ids":[9004]}',REPEAT('3',32))""")
                sql("UPDATE users SET freetrial=NULL WHERE userid=9004")
                first_new = call("write", id=None, expected=None,
                                 terms={**terms, "name": "First", "group_id": 3, "priority": 40})
                first_base = dict(user=9004, id=int(first_new["id"]), round=1, revision=first_new["revision"])
                first_quote = call("quote", **first_base)
                assert "error" not in first_quote, first_quote
                assert call("claim", **first_base, group_revision=first_quote["group"]["revision"],
                            duration=7200)["created"]
                renewed_both = call("regrant", id=int(both["id"]), expected=paused["revision"])
                assert renewed_both["eligibility"] == "both" and int(renewed_both["current_round"]) == 2
        finally:
            tempfile.tempdir = old_temp
    print("PASS trial_offers_data")


if __name__ == "__main__":
    check()
