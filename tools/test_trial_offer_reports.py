#!/usr/bin/env python3
"""Synthetic socket-only trial report checks against the current schema."""
import hashlib
import json
import subprocess
import tempfile
from pathlib import Path

import database_fixture as fixture

ROOT = Path(__file__).resolve().parents[1]
DB = fixture.NAMES[1]
PHP = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $argv[1].'/src/Purchase/TrialOfferReports.php';
require_once $argv[1].'/src/Customers/Audience.php';
$db=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
$db->query("SET time_zone='+00:00'");
$a=json_decode($argv[4],true,512,JSON_THROW_ON_ERROR);
if ($a['nonthrowing']??false) mysqli_report(MYSQLI_REPORT_OFF);
try {
    if ($a['action']==='audience') {
        $result=achbotAudienceMatches($db,1001,$a['node'],time());
    } elseif ($a['action']==='seal') {
        $claim=achbotProviderRow($db,'SELECT * FROM trial_claims WHERE id=?','i',[$a['id']]);
        $e=achbotProviderRow($db,'SELECT * FROM service_effects WHERE id=?','i',[$a['id']]);
        $s=achbotProviderStatement($db,'UPDATE service_effects SET request_sha256=? WHERE id=?','si',
            [achbotOfferEffectDigest($claim,$e),$a['id']]);$s->close();
        $result=true;
    } else {
        if ($a['action']==='transaction') $db->begin_transaction();
        $result=achbotTrialOfferReport($db,$a['offer'],$a['round']);
    }
    echo json_encode($result,JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    echo json_encode(['error'=>get_class($e).':'.$e->getMessage()]);
}
"""


def check():
    # Fixture server and all transient files remain inside this checkout.
    with tempfile.TemporaryDirectory(prefix="trial-", dir="/tmp") as temp:
        previous = tempfile.tempdir
        tempfile.tempdir = temp
        try:
            with fixture.owned_database(databases=(DB,)) as (work, env):
                def sql(query):
                    return fixture.sql_command(work, env, query, DB).strip()

                def call(action="report", **args):
                    result = subprocess.run(
                        ["php", "-r", PHP, str(ROOT), str(work / "mysql.sock"), DB,
                         json.dumps(dict(action=action, **args))],
                        cwd=ROOT, env=env, capture_output=True, text=True, check=True, timeout=30)
                    assert not result.stderr, result.stderr
                    return json.loads(result.stdout)

                sql("""INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start)
                    VALUES (1002,'Synthetic','u2',0,'0',0,'sent'),
                           (1003,'Synthetic','u3',0,'0',0,'sent'),
                           (1004,'Synthetic','u4',0,'0',0,'sent'),
                           (1005,'Synthetic','u5',0,'0',0,'sent');
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,
                        duration_seconds,eligibility,priority,status,revision)
                    VALUES(1,'Synthetic',1,7,2,100,86400,'both',0,'open',REPEAT('a',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(1,1,9001),(1,2,9001);
                """)
                for cid, uid, campaign in [(1, 1001, 10), (2, 1002, 10), (3, 1003, 20),
                                            (4, 1004, None), (5, 1005, "bad")]:
                    snapshot = dict(offer_id=1, round=1, plan_id=7, server_id=2,
                                    volume_bytes=100, duration_seconds=86400)
                    if campaign is not None:
                        snapshot["campaign_id"] = campaign
                    raw = json.dumps(snapshot, separators=(",", ":"))
                    sql(f"""INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot,created_at)
                        SELECT {cid},1,1,id,userid,'{raw}','2024-01-01 00:00:00.000000'
                        FROM users WHERE userid={uid}""")
                # Additional round must never leak into this report.
                sql("""INSERT INTO trial_claims(offer_id,round_no,user_row_id,userid,snapshot,created_at)
                    SELECT 1,2,id,userid,'{"offer_id":1,"round":2}','2024-01-01' FROM users WHERE userid=1001""")
                for cid, uid, state, provider in [(1, 1001, "local_recorded", "linked"),
                                                  (2, 1002, "dispatching", "dispatching"),
                                                  (3, 1003, "cancelled", "cancelled"),
                                                  (5, 1005, "local_recorded", "linked")]:
                    sql(f"""INSERT INTO service_effects(id,source_kind,source_ref,actor_userid,ordinal,operation_id,
                        reserved_count,effect_kind,target_server_id,target_key,endpoint_sha256,plan_id,
                        remote_username,requested_expire,requested_bytes,request_sha256,state,provider_state)
                        VALUES({cid},'free_trial_offer','trial_offer:{uid}:{cid}',{uid},1,LPAD('{cid}',32,'0'),
                        1,'create',2,'fixture',REPEAT('b',64),7,'fixture{cid}',1900000000,100,
                        REPEAT('c',64),'{state}','{provider}')""")
                    assert call("seal", id=cid) is True
                sql("""INSERT INTO orders_list(id,userid,token,fileid,server_id,remark,expire_date,link,amount,status,date,provider_effect_id)
                    VALUES(1,1001,'',7,2,'fixture1',1900000000,'',0,1,'0',1),
                          (5,1005,'',7,2,'fixture5',1900000000,'',0,1,'0',5);
                    UPDATE service_effects SET order_id=id WHERE id IN (1,5);
                    UPDATE service_effects SET request_sha256=REPEAT('f',64) WHERE id=5""")

                node=dict(kind="trial_offer_received",offer_id=1,round=1)
                assert call("audience",node=node) is False
                sql("""INSERT INTO payment_delivery_intents(ordinal,effect_id,order_id,user_id,source_digest,sealed_payload,payload_sha256,state,part_count)
                    VALUES(1,1,1,1001,REPEAT('e',64),'fixture',REPEAT('c',64),'acknowledged',1)""")
                assert call("audience",node=node) is True
                assert call("audience",node=dict(node,round=2)) is False
                assert call("audience",node=dict(kind="trial_received")) is False

                def operation(oid, uid, amount, instant, *, corrupt=False, stage="completed"):
                    owner = int(sql(f"SELECT id FROM users WHERE userid={uid}"))
                    quote = json.dumps(dict(request=dict(kind="BUY", quantity=1, price=amount,
                                                         server_id=2, order_id=0, plan_id=7),
                                            target=dict(provider="fixture", physical="fixture")),
                                       separators=(",", ":"))
                    digest = hashlib.sha256(quote.encode()).hexdigest() if not corrupt else "f"*64
                    if amount:
                        sql(f"""INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,
                            delta_toman,balance_before,balance_after,actor_userid,created_at)
                            VALUES({oid},'service_debit','{oid}',0,{owner},{uid},-{amount},{amount},0,{uid},'2024-01-01')""")
                    debit = str(oid) if amount else "NULL"
                    success = str(instant) if instant is not None else "NULL"
                    sql(f"""INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,
                        quote_payload,quote_sha256,price_toman,stage,debit_entry_id,reserved_count,created_at,updated_at,successful_at_us)
                        VALUES({oid},'checkout','{oid}',{owner},{uid},'BUY','{quote}','{digest}',
                        {amount},'{stage}',{debit},1,'2024-01-01','2024-01-02',{success})""")

                # Same customer makes two later purchases; before, same instant,
                # free, unresolved, missing clock and bad evidence are controls.
                anchor = 1704067200000000
                operation(1, 1001, 100, anchor + 1)
                operation(2, 1001, 200, anchor + 100)
                operation(3, 1001, 300, anchor - 1)
                operation(4, 1001, 400, anchor)
                operation(5, 1001, 0, anchor + 2)
                operation(6, 1002, 500, None)
                operation(7, 1002, 600, anchor + 2, corrupt=True)
                operation(8, 1002, 700, None, stage="funded")
                operation(9, 1003, 800, anchor + 2)
                operation(10, 1001, 900, None, stage="funded")
                owner = int(sql("SELECT id FROM users WHERE userid=1001"))
                sql(f"""INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,
                    delta_toman,balance_before,balance_after,actor_userid,created_at)
                    VALUES(110,'service_refund','10',0,{owner},1001,900,0,900,9001,'2024-01-02');
                    UPDATE service_operations SET stage='completed',resolution_kind='refunded',
                        resolved_by=9001,resolved_at='2024-01-02',refund_entry_id=110,cancelled_count=1
                    WHERE id=10""")
                report = call(offer=1, round=1)
                assert report["offer_id"] == 1 and report["round"] == 1
                expected = dict(claims=5, provisioned=1, pending=2, failed=1, unknown=1,
                                paid_purchases=3, paid_customers=2, paid_amount=1100,
                                paid_unknown=2, attribution_unknown=1,
                                conversion=dict(numerator=2, denominator=5, complete=False))
                assert report["claim_sources"]["unknown"] == 5
                assert report["total"] == expected, report
                assert report['after_provision']['missing_clock']==1
                assert call(offer=1, round=1, nonthrowing=True) == report
                a, b = report["campaigns"]
                assert (a["campaign_id"], a["claims"], a["paid_purchases"],
                        a["paid_customers"], a["paid_amount"], a["paid_unknown"]) == (10, 2, 2, 1, 300, 2)
                assert (b["campaign_id"], b["failed"], b["paid_amount"]) == (20, 1, 800)
                assert report["unattributed"]["claims"] == 2
                assert report["unattributed"]["attribution_unknown"] == 1
                # Definitive predispatch failure changes only its own bucket.
                sql("UPDATE trial_claims SET dispatch_failed=1 WHERE id=4")
                failed_report = call(offer=1, round=1)
                assert (failed_report["total"]["pending"], failed_report["total"]["failed"],
                        failed_report["total"]["unknown"]) == (1, 2, 1), failed_report
                assert (failed_report["unattributed"]["pending"], failed_report["unattributed"]["failed"]) == (0, 1)
                # Contradictory durable effect wins over a failure assertion:
                # report it unknown, never a confirmed failure or success.
                sql("UPDATE trial_claims SET dispatch_failed=1 WHERE id=1")
                conflict = call(offer=1, round=1)
                assert (conflict["total"]["provisioned"], conflict["total"]["failed"],
                        conflict["total"]["unknown"]) == (0, 2, 2), conflict
                second_round = call(offer=1, round=2)
                assert second_round["total"]["claims"] == 1
                assert second_round["total"]["paid_customers"] == 1
                assert second_round["total"]["conversion"]["complete"] is True
                assert "round_missing" in call(offer=1, round=3)["error"]
                assert "report_input" in call(offer=0, round=1)["error"]
                assert "requires_read_snapshot" in call("transaction", offer=1, round=1)["error"]
                # Reporting is read-only, including experiment assignments.
                assert sql("SELECT COUNT(*) FROM trial_claims") == "6"
                assert sql("SELECT COUNT(*) FROM service_operations") == "10"
                sql("UPDATE trial_claims SET dispatch_failed=0 WHERE id=1")
                sql("UPDATE service_effects SET verified_at='2024-01-01' WHERE id=1")
                before=call(offer=1,round=1)['after_provision']['windows']['1']['unknown']
                operation(11,1001,350,anchor+86400000001)
                after=call(offer=1,round=1)['after_provision']
                assert after['windows']['1']['unknown']==before+1,after
                assert after['denominator']==1 and after['missing_clock']==0,after
                assert after['windows']['1']['amount']==0 and after['windows']['3']['amount']==350,after
                assert after['windows']['3']['attributed']==350,after
                operation(12,1001,100,anchor+86400000000)
                operation(13,1001,200,anchor+86401000000)
                edge=call(offer=1,round=1)['after_provision']['windows']['1']
                assert edge['amount']==100 and edge['unknown']==before+1,edge
                # A later linked order with conflicting evidence is not a known winner.
                sql("""UPDATE trial_claims SET snapshot=JSON_SET((SELECT snapshot FROM
                    (SELECT snapshot FROM trial_claims WHERE id=1) first_claim),'$.round',2) WHERE id=6;
                    INSERT INTO service_effects(id,source_kind,source_ref,actor_userid,ordinal,operation_id,
                        reserved_count,effect_kind,target_server_id,target_key,endpoint_sha256,plan_id,
                        remote_username,requested_expire,requested_bytes,request_sha256,state,provider_state,verified_at)
                        VALUES(6,'free_trial_offer','trial_offer:1001:6',1001,1,LPAD('6',32,'0'),
                        1,'create',2,'fixture',REPEAT('b',64),7,'fixture6',1900000000,100,
                        REPEAT('c',64),'local_recorded','linked','2024-01-01 00:01:00');
                    INSERT INTO orders_list(id,userid,token,fileid,server_id,remark,expire_date,link,amount,status,date,provider_effect_id)
                        VALUES(6,1001,'',7,2,'fixture6',1900000000,'',0,1,'0',6);
                    UPDATE service_effects SET order_id=6 WHERE id=6""")
                def ambiguous():
                    return call(offer=1,round=1)['after_provision']['windows']['3']['attribution_unknown']
                assert ambiguous()==3
                assert call("seal",id=6) is True and ambiguous()==0
                sql("UPDATE service_effects SET verified_at='1960-01-01' WHERE id=6")
                assert ambiguous()==3
                sql("UPDATE service_effects SET verified_at='2024-01-01 00:01:00' WHERE id=6; UPDATE orders_list SET provider_effect_id=NULL WHERE id=6")
                assert ambiguous()==3
                sql("UPDATE orders_list SET provider_effect_id=6 WHERE id=6; UPDATE service_effects SET actor_userid=1002 WHERE id=6")
                assert ambiguous()==3
                sql("UPDATE service_effects SET actor_userid=1001 WHERE id=6; UPDATE trial_claims SET dispatch_failed=1 WHERE id=6")
                assert ambiguous()==3
                sql("UPDATE trial_claims SET dispatch_failed=0,created_at='2024-01-01 00:02:00' WHERE id=6")
                assert ambiguous()==3
                assert after['windows']['7']['customers']==1 and after['windows']['7']['unknown']>=2,after
        finally:
            tempfile.tempdir = previous
    print("PASS trial_offer_reports")


if __name__ == "__main__":
    check()
