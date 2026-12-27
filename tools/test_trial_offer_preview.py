#!/usr/bin/env python3
"""Read-only group overlap preview against a disposable socket-only MariaDB."""
import json
import subprocess
import tempfile
from pathlib import Path

import database_fixture as fixture

ROOT = Path(__file__).resolve().parents[1]
DB = fixture.NAMES[1]
PHP = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $argv[1].'/src/Panel/ProviderStorage.php';
require $argv[1].'/src/Purchase/TrialOfferPreview.php';
$db=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
$db->set_charset('utf8mb4');
$in=json_decode($argv[4],true,512,JSON_THROW_ON_ERROR);
try {
    echo json_encode(achbotTrialOfferOverlapPreview($db,$in['user'],$in['offers'],1800000000),
        JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException|DomainException $e) {
    echo json_encode(['error'=>$e->getMessage()],JSON_THROW_ON_ERROR);
}
"""


def check():
    # Keep all transient fixture writes within the assigned checkout.
    with tempfile.TemporaryDirectory(prefix=".trial-preview-", dir=ROOT) as temp:
        previous = tempfile.tempdir
        tempfile.tempdir = temp
        try:
            with fixture.owned_database(databases=(DB,)) as (work, env):
                def sql(query):
                    return fixture.sql_command(work, env, query, DB).strip()

                def preview(user, offers):
                    result = subprocess.run(
                        ["php", "-r", PHP, str(ROOT), str(work / "mysql.sock"), DB,
                         json.dumps({"user": user, "offers": offers})],
                        cwd=ROOT, env=env, capture_output=True, text=True, check=True,
                        timeout=20,
                    )
                    assert not result.stderr, result.stderr
                    return json.loads(result.stdout)

                sql("""INSERT INTO customer_segments(id,title,definition,revision) VALUES
                    (1,'Former','{"kind":"subscription","status":"no_valid"}','11111111111111111111111111111111'),
                    (2,'Selected','{"kind":"users","ids":[1001]}','22222222222222222222222222222222'),
                    (3,'Other','{"kind":"users","ids":[9002]}','33333333333333333333333333333333'),
                    (4,'Missing dependency','{"kind":"segment_ref","segments":[98]}','44444444444444444444444444444444')""")
                offers = [
                    {"id": 20, "group_id": 1, "priority": 10},
                    {"id": 10, "group_id": 2, "priority": 10},
                    {"id": 30, "group_id": 3, "priority": 20},
                    {"id": 40, "group_id": 99, "priority": 0},
                    {"id": 50, "group_id": 4, "priority": -1},
                ]
                before = preview(1001, offers)
                assert [x["id"] for x in before["matched"]] == [10, 20], before
                assert before["unavailable"] == [40, 50], before
                assert all(len(x["group_revision"]) == 64 for x in before["matched"])
                assert preview(9001, offers)["matched"][0]["id"] == 20
                assert preview(9999, offers)["error"] == "trial_preview_owner_ambiguous"
                assert preview(1001, offers + [offers[0]])["error"] == "trial_preview_input"

                # Current subscription invalidates only the corresponding group.
                sql("""INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,
                    link,amount,status,date) VALUES (1001,'',1,1,'fixture',1800001000,'',100,1,'fixture')""")
                after = preview(1001, offers)
                assert [x["id"] for x in after["matched"]] == [10], after
                sql("UPDATE customer_segments SET title='Changed' WHERE id=2")
                changed = preview(1001, offers)
                assert changed["matched"][0]["group_revision"] != after["matched"][0]["group_revision"]
                sql("UPDATE customer_segments SET archived_at=NOW(6) WHERE id=2")
                archived = preview(1001, offers)
                assert archived == {"matched": [], "unavailable": [10, 40, 50]}, archived
                assert sql("SELECT freetrial FROM users WHERE userid=1001") == "NULL"
                assert sql("SELECT COUNT(*) FROM service_effects") == "0"
        finally:
            tempfile.tempdir = previous
    print("PASS trial_offer_overlap_preview")


if __name__ == "__main__":
    check()
