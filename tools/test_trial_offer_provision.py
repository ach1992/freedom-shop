#!/usr/bin/env python3
"""Socket-only synthetic checks of offer effect admission and replay fencing."""
import json
import subprocess
import tempfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

import database_fixture as fixture

ROOT = Path(__file__).resolve().parents[1]
DB = fixture.NAMES[1]
PHP = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $argv[1].'/src/Purchase/TrialOfferProvision.php';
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
    } elseif ($a['action']==='source') {
        $r=achbotNonpaidDeliverySourceValid($a['actor'],1,$a['kind'],$a['ref']);
    } else {
        $r=achbotTrialOfferProvision($db,$a['actor'],$a['claim']);
    }
    echo json_encode($r,JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    try {$db->rollback();} catch (Throwable $ignored) {}
    echo json_encode(['error'=>$e->getMessage()],JSON_THROW_ON_ERROR);
}
"""


def check():
    with tempfile.TemporaryDirectory(prefix=".offer-provision-", dir=ROOT) as temp:
        previous = tempfile.tempdir
        tempfile.tempdir = temp
        try:
            with fixture.owned_database(databases=(DB,)) as (work, env):
                def sql(q):
                    return fixture.sql_command(work, env, q, DB).strip()

                def run(**a):
                    p = subprocess.run(["php", "-r", PHP, str(ROOT), str(work / "mysql.sock"),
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
                assert results == [result, result]
                assert sql("SELECT freetrial FROM users WHERE userid=1001") == "used"
                assert sql("SELECT COUNT(*) FROM service_effects") == "1"
        finally:
            tempfile.tempdir = previous
    print("PASS trial_offer_provision")


if __name__ == "__main__":
    check()
