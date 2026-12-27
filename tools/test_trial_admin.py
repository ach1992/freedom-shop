#!/usr/bin/env python3
"""Synthetic admin trial-offer screens and revision-bound pause."""
import json
import subprocess
import tempfile
from pathlib import Path

import database_fixture as fixture

ROOT = Path(__file__).resolve().parents[1]
DB = fixture.NAMES[1]
PHP = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $argv[1].'/src/Telegram/Conversation.php';
require $argv[1].'/src/Finance/CustomerGroupEditor.php';
require $argv[1].'/src/Finance/Routes/TrialOfferAdministration.php';
$connection=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
$connection->set_charset('utf8mb4');
$a=json_decode($argv[4],true,512,JSON_THROW_ON_ERROR);
$from_id=$a['actor']??9001;$admin=9001;$message_id=55;
$botToken='123:fixture';$events=[];
function editText($id,$body,$keys,$mode,$actor) {
    $GLOBALS['events'][]=['edit',$body,json_decode($keys,true)];
    return ['ok'=>true,'result'=>['message_id'=>$id,'chat'=>['id'=>$actor]]];
}
function sendMessage($body,$keys,$mode,$actor=null) {
    $GLOBALS['events'][]=['send',$body,json_decode($keys,true)];
}
try {
    $data=$a['data']??'';$text=$a['text']??'';
    $message=['message_id'=>55,'date'=>time(),'chat'=>['id'=>$from_id,'type'=>'private']];
    if ($data!=='') {
        $message['from']=['id'=>123,'is_bot'=>true];
        $message['reply_markup']=['inline_keyboard'=>[[['callback_data'=>$data]]]];
        $update=json_decode(json_encode(['update_id'=>$a['update'],'callback_query'=>[
            'data'=>$data,'from'=>['id'=>$from_id,'is_bot'=>false],'message'=>$message]]));
    } else {
        $message['from']=['id'=>$from_id,'is_bot'=>false];$message['text']=$text;
        $update=json_decode(json_encode(['update_id'=>$a['update'],'message'=>$message]));
    }
    $userInfo=achbotProviderRow($connection,'SELECT * FROM users WHERE userid=?','i',[$from_id]);
    $state=$userInfo['step']==='promoEdit'?json_decode($userInfo['temp'],true):null;
    if (!\AchBot\Telegram\Conversation\source($update,$from_id,$data!=='') ||
        ($data!=='' && !\AchBot\Telegram\Conversation\verifiedCallback($update,$from_id,55)) ||
        !achbotAdminCanFor($connection,$from_id,$admin,'operations')) throw new DomainException('denied');
    $handled=achbotTrialAdminRoute($userInfo,$state,$data!=='',$data,$text,1800000000);
    $current=achbotProviderRow($connection,'SELECT step,temp FROM users WHERE userid=?','i',[$from_id]);
    echo json_encode(['handled'=>$handled,'events'=>$events,'state'=>json_decode($current['temp']??'null',true)],JSON_THROW_ON_ERROR);
} catch (Throwable $e) {echo json_encode(['error'=>get_class($e).':'.$e->getMessage()]);}
"""


def check():
    with tempfile.TemporaryDirectory(prefix=".trial-admin-", dir=ROOT) as temp:
        previous = tempfile.tempdir
        tempfile.tempdir = temp
        try:
            with fixture.owned_database(databases=(DB,)) as (work, env):
                def sql(query):
                    return fixture.sql_command(work, env, query, DB).strip()

                def call(update, **kwargs):
                    proc = subprocess.run(
                        ["php", "-r", PHP, str(ROOT), str(work / "mysql.sock"), DB,
                         json.dumps(dict(update=update, **kwargs))],
                        cwd=ROOT, env=env, capture_output=True, text=True, timeout=30)
                    assert proc.returncode == 0 and not proc.stderr, (proc.stdout, proc.stderr)
                    return json.loads(proc.stdout)

                sql("""INSERT INTO customer_segments(id,title,definition,revision) VALUES
                    (1,'A','{"kind":"users","ids":[1001]}',REPEAT('1',32)),
                    (2,'B','{"kind":"users","ids":[1001,9002]}',REPEAT('2',32));
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                    VALUES (1,'A <offer>',1,7,2,524288000,43200,'both',10,'open',REPEAT('a',32)),
                           (2,'B',2,7,2,2147483648,86400,'first',20,'open',REPEAT('b',32))""")
                assert call(1, actor=1001, data="promoTrialList_0")["error"].endswith("denied")
                listing = call(2, data="promoTrialList_0")
                assert listing["handled"] and "promoTrialOpen_2" in str(listing["events"])
                detail = call(3, data="promoTrialOpen_1")
                assert "events" in detail, detail
                assert "A &lt;offer&gt;" in str(detail["events"])
                assert "500" in str(detail["events"]) and "12" in str(detail["events"]), detail
                token = detail["state"]["token"]
                prompt = call(4, data=f"promoTrial_{token}_preview")
                assert prompt["state"]["screen"] == "customer"
                overlap = call(5, text="1001")
                assert "#2" in str(overlap["events"]) and "#1" in str(overlap["events"])
                assert str(overlap["events"]).index("#2") < str(overlap["events"]).index("#1")
                detail = call(6, data="promoTrialOpen_1")
                pause = call(7, data=f"promoTrial_{detail['state']['token']}_pause")
                confirmation = f"promoTrial_{pause['state']['token']}_confirm"
                sql("UPDATE trial_offers SET revision=REPEAT('c',32) WHERE id=1")
                assert "stale" in call(8, data=confirmation)["error"]
                assert sql("SELECT status FROM trial_offers WHERE id=1") == "open"
                detail = call(9, data="promoTrialOpen_1")
                pause = call(10, data=f"promoTrial_{detail['state']['token']}_pause")
                done = call(11, data=f"promoTrial_{pause['state']['token']}_confirm")
                assert done["handled"], done
                assert sql("SELECT CONCAT(status,':',current_round) FROM trial_offers WHERE id=1") == "paused:1"
                assert "stale" in call(12, data=f"promoTrial_{pause['state']['token']}_confirm")["error"]
                assert sql("SELECT COUNT(*) FROM trial_claims") == "0"
                # A delegate losing operations permission cannot confirm an old screen.
                delegate = call(13, actor=9002, data="promoTrialOpen_2")
                pause = call(14, actor=9002, data=f"promoTrial_{delegate['state']['token']}_pause")
                sql("INSERT INTO setting(type,value) VALUES ('ADMIN_ROLE_9002','support')")
                assert call(15, actor=9002, data=f"promoTrial_{pause['state']['token']}_confirm")["error"].endswith("denied")
                assert sql("SELECT status FROM trial_offers WHERE id=2") == "open"
        finally:
            tempfile.tempdir = previous
    print("PASS trial_admin")


if __name__ == "__main__":
    check()
