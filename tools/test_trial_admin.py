#!/usr/bin/env python3
"""Synthetic admin trial-offer screens and revision-bound administration."""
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
require $argv[1].'/src/Telegram/Conversation.php';
require $argv[1].'/src/Finance/CustomerGroupEditor.php';
require $argv[1].'/src/Finance/Routes/CustomerGroups.php';
require $argv[1].'/src/Finance/Routes/TrialOfferAdministration.php';
$connection=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
$connection->set_charset('utf8mb4');
$connection->query("SET time_zone='+00:00'");
$a=json_decode($argv[4],true,512,JSON_THROW_ON_ERROR);
$from_id=$a['actor']??9001;$admin=9001;$message_id=55;
$botToken='123:fixture';$events=[];
if (isset($a['render_bucket'])) {
    echo json_encode(achbotTrialAdminReportLines($a['render_bucket']),JSON_THROW_ON_ERROR);
    return;
}
if (isset($a['audience'])) {
    try {
        $before=(int)$connection->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch_assoc()['Value'];
        $preview=achbotTrialOfferAudiencePreview($connection,$a['audience'],1800000000);
        $after=(int)$connection->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch_assoc()['Value'];
        echo json_encode(['preview'=>$preview,'selects'=>$after-$before],JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {echo json_encode(['error'=>get_class($e).':'.$e->getMessage()]);}
    return;
}
if (isset($a['quote'])) {
    try {
        $connection->begin_transaction();
        $offer=achbotTrialAdminRecord($connection,$a['quote']['offer']);
        $quote=achbotTrialOfferQuoteLocked($connection,$a['quote']['user'],(int)$offer['id'],
            (int)$offer['current_round'],$offer['revision'],1800000000);
        echo json_encode(['offer_id'=>$quote['offer_id']],JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {echo json_encode(['error'=>get_class($e).':'.$e->getMessage()]);}
    finally {$connection->rollback();}
    return;
}
if (isset($a['write'])) {
    try {
        $connection->begin_transaction();
        $offer=achbotTrialAdminRecord($connection,$a['write']['offer']);
        $terms=achbotTrialAdminTerms($offer);
        foreach ($a['write']['changes'] as $key=>$value) $terms[$key]=$value;
        achbotTrialOfferWriteLocked($connection,$from_id,$admin,(int)$offer['id'],$offer['revision'],$terms,1800000000);
        echo json_encode(['written'=>true],JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {echo json_encode(['error'=>get_class($e).':'.$e->getMessage()]);}
    finally {$connection->rollback();}
    return;
}
function alert($message,$popup=false) {$GLOBALS['events'][]=['alert',$message,null];}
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
        $message['entities']=$a['entities']??[];
        $update=json_decode(json_encode(['update_id'=>$a['update'],'message'=>$message]));
    }
    $userInfo=achbotProviderRow($connection,'SELECT * FROM users WHERE userid=?','i',[$from_id]);
    $state=$userInfo['step']==='promoEdit'?json_decode($userInfo['temp'],true):null;
    if (!\AchBot\Telegram\Conversation\source($update,$from_id,$data!=='') ||
        ($data!=='' && !\AchBot\Telegram\Conversation\verifiedCallback($update,$from_id,55)) ||
        !achbotAdminCanFor($connection,$from_id,$admin,'operations')) throw new DomainException('denied');
    if (isset($a['resume_trial'])) {
        $saved=achbotPromotionDraftRead($connection,$from_id,$admin,$a['resume_trial']);
        achbotTrialAdminResumeDraft($userInfo,$saved);$handled=true;
    } else $handled=achbotTrialAdminRoute($userInfo,$state,$data!=='',$data,$text,1800000000);
    if (!$handled) $handled=achbotGroupRoute($userInfo,$state,$data!=='',$data,$text,1800000000);
    $current=achbotProviderRow($connection,'SELECT step,temp FROM users WHERE userid=?','i',[$from_id]);
    echo json_encode(['handled'=>$handled,'events'=>$events,'state'=>json_decode($current['temp']??'null',true)],JSON_THROW_ON_ERROR);
} catch (Throwable $e) {echo json_encode(['error'=>get_class($e).':'.$e->getMessage()]);}
"""


def check():
    with tempfile.TemporaryDirectory(prefix="trial-", dir="/tmp") as temp:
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

                # Exercise the actual actor-owned route from an empty catalogue.
                sql("""INSERT INTO customer_segments(id,title,definition,revision) VALUES
                    (10,'Group one','{"kind":"users","ids":[1001]}',REPEAT('1',32)),
                    (11,'Group two','{"kind":"users","ids":[1001]}',REPEAT('2',32));
                    INSERT INTO server_categories(id,title,parent,active) VALUES (10,'Trial',0,1);
                    INSERT INTO server_info(id,title,ucount,remark,flag,active,state) VALUES (20,'Fixture','10','fixture','',1,1);
                    INSERT INTO server_config(id,panel_url,type,username,password,provider_connection_id,provider_instance_key,provider_version,provider_enabled)
                        VALUES (20,'https://fixture.invalid','pasarguard','fixture','fixture',20,REPEAT('a',32),'5.5.1',1);
                    INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids)
                        VALUES (70,10,20,'Trial',86400,1073741824,0,'fixture',1,'fixture','[1]'),
                               (71,10,20,'Paid',86400,1073741824,10,'fixture',1,'fixture','[1]'),
                               (72,10,20,'Disabled',86400,1073741824,0,'fixture',0,'fixture','[1]')""")
                n = 100
                def route(**kwargs):
                    nonlocal n
                    n += 1
                    result = call(n, **kwargs)
                    assert "error" not in result, result
                    for event in result.get("events", []):
                        for row in (event[2] or {}).get("inline_keyboard", []):
                            for button in row:
                                assert len(button["callback_data"].encode()) <= 64
                    return result
                def action(state, name):
                    return route(data=f"promoTrial_{state['token']}_{name}")
                def wizard(start, name, group, volume, priority, save=True):
                    state = start["state"]
                    view = start
                    values = (("text", name), ("action", f"pick_{group}"), ("action", "pick_20"),
                              ("action", "pick_70"), ("text", volume), ("text", "12 h"),
                              ("action", "both"), ("text", str(priority)), ("action", "unbounded"),
                              ("action", "unbounded"))
                    prompts = ("نام پیشنهاد", "گروه مشتریان", "سرور فعال", "پلن تست",
                               "حجم را", "مدت را", "نوع دریافت", "اولویت عدد", "شروع به وقت", "پایان به وقت")
                    for (kind, value), prompt in zip(values, prompts, strict=True):
                        assert prompt in view["events"][0][1], view
                        view = route(text=value) if kind == "text" else action(state, value)
                        state = view["state"]
                    assert state["screen"] == "save"
                    return action(state, "save") if save else view
                route(data="promoTrialCreate")
                sql("UPDATE customer_segments SET archived_at=NOW()")
                empty = route(text="0")
                assert "بایگانی" in str(empty["events"])
                sql("UPDATE customer_segments SET archived_at=NULL")
                def group_action(view, name):
                    return route(data=f"promoSG_{view['state']['token']}_{name}")
                nested = action(empty["state"], "newgroup")
                returned = group_action(nested, "back")
                assert returned["state"]["terms"]["name"]=="0"
                restored = action(returned["state"], "refresh")
                action(restored["state"], "draft")
                key = sql("SELECT draft_key FROM promotion_admin_drafts WHERE mode='trial' AND state='open'")
                restored = route(resume_trial=key)
                assert restored["state"]["terms"]["name"]=="0" and restored["state"]["field"]=="group"
                action(restored["state"], "newgroup")
                created = group_action(group_action(route(text="Inline group"), "preview"), "confirm")
                assert created["state"]["field"]=="server" and created["state"]["terms"]["name"]=="0"
                assert str(created["state"]["terms"]["group_id"]) == sql("SELECT id FROM customer_segments WHERE title='Inline group'")
                sql("UPDATE customer_segments SET archived_at=NOW() WHERE title='Inline group'")
                assert "Group one" in str(restored["events"]) and restored["state"]["terms"]["name"]=="0"
                listing = route(data="promoTrialList_0")
                assert "promoTrialCreate" in str(listing["events"])
                sql("""INSERT INTO customer_segments(id,title,definition,revision)
                    SELECT 100+seq,CONCAT('Page ',seq),'{"kind":"everyone"}',REPEAT('a',32)
                    FROM seq_1_to_12""")
                route(data="promoTrialCreate")
                pick = route(text="Paging")
                token = pick["state"]["token"]
                assert "Group one" in str(pick["events"]) and "next" in str(pick["events"])
                assert "stale" in call(n + 1, data=f"promoTrial_{token}_pick_112")["error"]
                n += 1
                page = action(pick["state"], "next")
                assert "Page 12" in str(page["events"])
                assert "stale" in call(n + 1, data=f"promoTrial_{token}_pick_10")["error"]
                n += 1
                back = action(page["state"], "prev")
                assert "Group one" in str(back["events"])
                route(data="promoTrialList_0")
                sql("DELETE FROM customer_segments WHERE id BETWEEN 101 AND 112")
                # Picker callbacks are scoped to the current field and current data.
                route(data="promoTrialCreate")
                pick = route(text="Stale")
                sql("UPDATE customer_segments SET archived_at=NOW() WHERE id=10")
                assert "stale" in call(n + 1, data=f"promoTrial_{pick['state']['token']}_pick_10")["error"]
                n += 1
                sql("UPDATE customer_segments SET archived_at=NULL WHERE id=10")
                server = action(pick["state"], "pick_10")
                sql("""INSERT INTO server_info(id,title,ucount,remark,flag,active,state)
                    SELECT 20+seq,CONCAT('Server ',seq),'10','fixture','',1,1 FROM seq_1_to_12;
                    INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids)
                    SELECT 80+seq,10,20,CONCAT('Plan ',seq),86400,1073741824,0,'fixture',1,'fixture','[1]' FROM seq_1_to_12""")
                assert "stale" in call(n + 1, data=f"promoTrial_{server['state']['token']}_pick_70")["error"]
                n += 1
                server_page = action(server["state"], "next")
                assert "Server 12" in str(server_page["events"])
                server = action(server_page["state"], "prev")
                plan = action(server["state"], "pick_20")
                assert "Trial" in str(plan["events"]) and "Paid" not in str(plan["events"]) and "Disabled" not in str(plan["events"])
                assert "stale" in call(n + 1, data=f"promoTrial_{plan['state']['token']}_pick_71")["error"]
                n += 1
                plan_page = action(plan["state"], "next")
                assert "Plan 12" in str(plan_page["events"])
                plan = action(plan_page["state"], "prev")
                sql("UPDATE server_plans SET active=0 WHERE id=70")
                assert "stale" in call(n + 1, data=f"promoTrial_{plan['state']['token']}_pick_70")["error"]
                n += 1
                sql("UPDATE server_plans SET active=1 WHERE id=70")
                volume = action(plan["state"], "pick_70")
                duration = route(text="500 MB")
                eligibility = route(text="12 h")
                for key in ("first", "regrant", "both"):
                    assert f"_{key}" in str(eligibility["events"])
                priority = action(eligibility["state"], "first")
                start = route(text="1")
                end = route(text="2028-01-01 12:00")
                review = route(text="2028-01-02 12:00")
                group = action(review["state"], "change_group")
                action(group["state"], "newgroup")
                review = group_action(group_action(route(text="Initial review group"), "preview"), "confirm")
                assert review["state"]["screen"] == "save" and "نوبت: 1" in str(review["events"]), review
                sql("UPDATE customer_segments SET archived_at=NOW() WHERE title='Initial review group'")
                assert review["state"]["terms"]["eligibility"] == "first"
                assert review["state"]["terms"]["ends_at"] - review["state"]["terms"]["starts_at"] == 86400
                route(data="promoTrialList_0")
                route(data="promoTrialCreate")
                group = route(text="Regrant")
                server = action(group["state"], "pick_10")
                plan = action(server["state"], "pick_20")
                action(plan["state"], "pick_70")
                route(text="500 MB")
                eligibility = route(text="12 h")
                priority = action(eligibility["state"], "regrant")
                assert priority["state"]["terms"]["eligibility"] == "regrant"
                route(data="promoTrialList_0")
                sql("DELETE FROM server_plans WHERE id BETWEEN 81 AND 92; DELETE FROM server_info WHERE id BETWEEN 21 AND 32")
                first = wizard(route(data="promoTrialCreate"), "First", 10, "500 MB", 10)
                first_id = first["state"]["id"]
                assert sql(f"SELECT CONCAT(status,':',volume_bytes,':',current_round) FROM trial_offers WHERE id={first_id}") == "paused:524288000:1"
                # Use the rendered Back buttons against the actual route. Old
                # screens must not discard or replace the current editor.
                def back_button(view):
                    button = view["events"][0][2]["inline_keyboard"][-1][0]["callback_data"]
                    assert button == f"promoTrial_{view['state']['token']}_back", view
                    return button
                def rejected_back(button):
                    nonlocal n
                    before = sql("SELECT CONCAT(step,':',temp) FROM users WHERE userid=9001")
                    n += 1
                    result = call(n, data=button)
                    assert "stale" in result["error"] and "events" not in result, result
                    assert sql("SELECT CONCAT(step,':',temp) FROM users WHERE userid=9001") == before
                def start_wizard(edit):
                    if not edit:
                        return route(data="promoTrialCreate")
                    detail = route(data=f"promoTrialOpen_{first_id}")
                    return action(detail["state"], "edit")
                def check_destination(view, edit):
                    if edit:
                        assert view["state"]["screen"] == "detail" and view["state"]["id"] == first_id, view
                    else:
                        assert view["state"] is None and "promoTrialCreate" in str(view["events"]), view
                saved_back = back_button(first)
                saved_detail = route(data=saved_back)
                assert saved_detail["state"]["screen"] == "detail"
                detail_back = back_button(saved_detail)
                listing = route(data=detail_back)
                assert listing["state"] is None and "promoTrialCreate" in str(listing["events"])
                current = start_wizard(True)
                rejected_back(saved_back)
                rejected_back(detail_back)
                check_destination(route(data=back_button(current)), True)
                for edit in (False, True):
                    name = start_wizard(edit)
                    old_back = back_button(name)
                    picker = route(text="Back test")
                    rejected_back(old_back)
                    destination = route(data=back_button(picker))
                    assert destination['state']['field']=='name' and destination['state']['terms']['name']=='Back test'
                    warning = route(data=back_button(destination))
                    assert warning['state']['exit_confirm'] and warning['events'][0][0]=='alert'
                    check_destination(route(data=back_button(destination)), edit)
                    if edit:
                        rejected_back(old_back)

                    start = start_wizard(edit)
                    old_back = back_button(start)
                    review = wizard(start, "Back test", 10, "1 GB", 10, save=False)
                    rejected_back(old_back)
                    action(review['state'],'change_priority')
                    review = route(text='15')
                    assert review['state']['screen']=='save' and review['state']['terms']['priority']==15
                    review_back = back_button(review)
                    previous_field = route(data=review_back)
                    assert previous_field['state']['field']=='end'
                    assert previous_field['state']['terms']['name']=='Back test'
                    current = start_wizard(edit)
                    rejected_back(review_back)
                    check_destination(route(data=back_button(current)), edit)
                detail = route(data=f"promoTrialOpen_{first_id}")
                preview = action(detail["state"], "resume")
                assert "پیش‌نمایش مخاطبان" in preview["events"][0][1], preview
                assert "500" in str(preview["events"]) and "12" in str(preview["events"])
                resume_back = back_button(preview)
                detail = route(data=resume_back)
                rejected_back(resume_back)
                preview = action(detail["state"], "resume")
                opened = action(preview["state"], "confirm")
                opened_back = back_button(opened)
                detail = route(data=opened_back)
                rejected_back(opened_back)
                report = action(detail["state"], "report")
                report_back = back_button(report)
                detail = route(data=report_back)
                rejected_back(report_back)
                pause = action(detail["state"], "pause")
                pause_back = back_button(pause)
                detail = route(data=pause_back)
                rejected_back(pause_back)
                regrant = action(detail["state"], "regrant")
                regrant_back = back_button(regrant)
                detail = route(data=regrant_back)
                rejected_back(regrant_back)
                assert sql(f"SELECT status FROM trial_offers WHERE id={first_id}") == "open"
                second = wizard(route(data="promoTrialCreate"), "Second", 11, "2 GB", 20)
                second_id = second["state"]["id"]
                detail = route(data=f"promoTrialOpen_{second_id}")
                preview = action(detail["state"], "resume")
                assert "هم‌پوشانی" in preview["events"][0][1] and "2" in preview["events"][0][1]
                action(preview["state"], "confirm")
                assert sql(f"SELECT volume_bytes FROM trial_offers WHERE id={second_id}") == "2147483648"
                detail = route(data=f"promoTrialOpen_{first_id}")
                edit = action(detail["state"], "edit")
                group = route(text="Revision check")
                sql(f"UPDATE trial_offers SET revision=REPEAT('e',32) WHERE id={first_id}")
                assert "stale" in call(n + 1, data=f"promoTrial_{group['state']['token']}_pick_10")["error"]
                n += 1
                detail = route(data=f"promoTrialOpen_{first_id}")
                edit = action(detail["state"], "edit")
                review = wizard(edit, "Edited", 10, "1 GB", 30, save=False)
                name = "🎁 <&> 🎁"
                action(review["state"], "change_name")
                review = route(text=" "+name+" ", entities=[
                    dict(type="custom_emoji", offset=offset, length=2, custom_emoji_id=icon)
                    for offset, icon in [(1,"41"),(8,"42")]])
                selected = '<tg-emoji emoji-id="41">🎁</tg-emoji> &lt;&amp;&gt; <tg-emoji emoji-id="42">🎁</tg-emoji>'
                assert selected in review["events"][0][1] and "name_emoji" not in review["state"]["terms"]
                action(review["state"], "draft")
                draft = sql(f"SELECT draft_key FROM promotion_admin_drafts WHERE mode='trial' AND state='open' AND subject_id={first_id}")
                review = route(resume_trial=draft)
                assert selected in review["events"][0][1]
                saved = action(review["state"], "save")
                assert selected in saved["events"][0][1]
                assert sql(f"SELECT name FROM trial_offers WHERE id={first_id}")==name
                detail = route(data=f"promoTrialOpen_{first_id}")
                assert selected in detail["events"][0][1]
                plain = wizard(action(detail["state"], "edit"), name, 10, "1 GB", 30)
                assert "tg-emoji" not in plain["events"][0][1]
                assert not sql(f"SELECT value FROM setting WHERE type='emoji:trial:{first_id}:name'")
                detail = route(data=f"promoTrialOpen_{first_id}")
                wizard(action(detail["state"], "edit"), "Edited", 10, "1 GB", 30)
                assert sql(f"SELECT CONCAT(status,':',current_round,':',volume_bytes) FROM trial_offers WHERE id={first_id}") == "paused:1:1073741824"
                detail = route(data=f"promoTrialOpen_{first_id}")
                resume = action(detail["state"], "resume")
                sql(f"UPDATE trial_offers SET revision=REPEAT('c',32) WHERE id={first_id}")
                assert "stale" in call(n + 1, data=f"promoTrial_{resume['state']['token']}_confirm")["error"]
                n += 1
                detail = route(data=f"promoTrialOpen_{first_id}")
                resume = action(detail["state"], "resume")
                action(resume["state"], "confirm")
                detail = route(data=f"promoTrialOpen_{first_id}")
                regrant = action(detail["state"], "regrant")
                action(regrant["state"], "confirm")
                assert sql(f"SELECT CONCAT(status,':',current_round) FROM trial_offers WHERE id={first_id}") == "paused:2"
                assert "stale" in call(n + 1, data=f"promoTrial_{regrant['state']['token']}_confirm")["error"]
                n += 1
                detail = route(data=f"promoTrialOpen_{first_id}")
                review = wizard(action(detail["state"], "edit"), "Revision", 10, "1 GB", 30, save=False)
                group = action(review["state"], "change_group")
                action(group["state"], "newgroup")
                summary = group_action(group_action(route(text="Review group"), "preview"), "confirm")
                assert summary["state"]["screen"] == "save" and "نوبت: 2" in str(summary["events"]), summary
                assert str(summary["state"]["terms"]["group_id"]) == sql("SELECT id FROM customer_segments WHERE title='Review group'")
                sql("UPDATE customer_segments SET archived_at=NOW() WHERE title='Review group'")
                detail = route(data=f"promoTrialOpen_{first_id}")
                current_report = action(detail["state"], "report")
                past = action(current_report["state"], "older")
                assert past["state"]["report_round"] == 1 and "نوبت 1" in str(past["events"])
                latest = action(past["state"], "newer")
                assert latest["state"]["report_round"] == 2
                detail = action(latest["state"], "back")
                resume = action(detail["state"], "resume")
                action(resume["state"], "confirm")
                detail = route(data=f"promoTrialOpen_{first_id}")
                pause = action(detail["state"], "pause")
                action(pause["state"], "confirm")
                assert sql(f"SELECT CONCAT(status,':',current_round) FROM trial_offers WHERE id={first_id}") == "paused:2"
                assert sql("SELECT COUNT(*) FROM trial_claims") == "0"
                assert sql("SELECT volume_bytes FROM server_plans WHERE id=70") == "1073741824"
                route(data="promoTrialList_0")
                sql(f"""DELETE FROM trial_offer_rounds WHERE offer_id IN ({first_id},{second_id});
                    DELETE FROM trial_offers WHERE id IN ({first_id},{second_id});
                    DELETE FROM server_plans WHERE id IN (70,71,72);
                    DELETE FROM server_config WHERE id=20;
                    DELETE FROM server_info WHERE id=20;
                    DELETE FROM server_categories WHERE id=10;
                    DELETE FROM customer_segments WHERE id IN (10,11)""")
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
                # The prompt remains visible after the text reply sends a new
                # result. Its actual old button must not discard a later edit.
                detail = route(data="promoTrialOpen_1")
                prompt = action(detail["state"], "preview")
                prompt_back = back_button(prompt)
                overlap = route(text="1001")
                assert overlap["events"][0][0] == "send"
                result_back = back_button(overlap)
                rejected_back(prompt_back)
                destination = route(data=result_back)
                assert destination["state"]["screen"] == "detail" and destination["state"]["id"] == 1
                edit = action(destination["state"], "edit")
                rejected_back(prompt_back)
                rejected_back(result_back)
                assert edit["state"]["screen"] == "wizard"
                detail = route(data="promoTrialOpen_1")
                prompt = action(detail["state"], "preview")
                destination = route(data=back_button(prompt))
                assert destination["state"]["screen"] == "detail" and destination["state"]["id"] == 1
                route(data="promoTrialList_0")
                detail = call(3, data="promoTrialOpen_1")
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

                # Reports are current-round, actor-bound and read-only. The
                # backend supplies the cohort facts; exercise the actual UI.
                sql("""INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start)
                    VALUES (1002,'Synthetic','u2',0,'0',0,'sent');
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by)
                    VALUES (1,1,9001),(1,2,9001),(2,1,9001);
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot,created_at)
                    SELECT 1,1,1,id,userid,'{"offer_id":1,"round":1,"campaign_id":10}','2024-01-01' FROM users WHERE userid=1001;
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot,created_at)
                    SELECT 2,1,1,id,userid,'{"offer_id":1,"round":1,"campaign_id":20}','2024-01-01' FROM users WHERE userid=1002;
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot,created_at)
                    SELECT 3,1,1,id,userid,'{"offer_id":1,"round":2,"campaign_id":"bad"}','2024-01-01' FROM users WHERE userid=9002;
                    INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot,created_at)
                    SELECT 4,1,2,id,userid,'{"offer_id":1,"round":2}','2024-01-01' FROM users WHERE userid=1001""")
                owner = int(sql("SELECT id FROM users WHERE userid=1001"))
                quote = json.dumps(dict(request=dict(kind="BUY", quantity=1, price=1200,
                                                     server_id=2, order_id=0, plan_id=7),
                                        target=dict(provider="fixture", physical="fixture")),
                                   separators=(",", ":"))
                digest = hashlib.sha256(quote.encode()).hexdigest()
                sql(f"""INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,
                    delta_toman,balance_before,balance_after,actor_userid,created_at)
                    VALUES (1,'service_debit','1',0,{owner},1001,-1200,1200,0,1001,'2024-01-01');
                    INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,
                    quote_payload,quote_sha256,price_toman,stage,debit_entry_id,reserved_count,created_at,updated_at,successful_at_us)
                    VALUES (1,'checkout','1',{owner},1001,'BUY','{quote}','{digest}',1200,'completed',1,1,
                    '2024-01-01','2024-01-02',1704067200000001)""")
                owner2 = int(sql("SELECT id FROM users WHERE userid=1002"))
                sql(f"""INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,
                    delta_toman,balance_before,balance_after,actor_userid,created_at)
                    VALUES (2,'service_debit','2',0,{owner2},1002,-1200,1200,0,1002,'2024-01-01');
                    INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,
                    quote_payload,quote_sha256,price_toman,stage,debit_entry_id,reserved_count,created_at,updated_at,successful_at_us)
                    VALUES (2,'checkout','2',{owner2},1002,'BUY','{quote}','{digest}',1200,'completed',2,1,
                    '2024-01-01','2024-01-02',NULL)""")

                detail = call(16, data="promoTrialOpen_1")
                token = detail["state"]["token"]
                assert f"promoTrial_{token}_report" in str(detail["events"])
                assert call(17, actor=1001, data=f"promoTrial_{token}_report")["error"].endswith("denied")
                report = call(18, data=f"promoTrial_{token}_report")
                body = report["events"][0][1]
                assert "پیشنهاد #1" in body and "نوبت 1" in body
                assert "درخواست‌های ثبت‌شده: 3" in body and "در انتظار: 2" in body
                assert "وضعیت نامشخص: 1" in body and "انتساب نامعتبر: 1" in body
                assert "خریدهای پولی تکمیل‌شده بعدی: 1" in body and "1,200" in body
                assert "1/3" in body and "شواهد ناقص" in body and "اثبات اثر" in body
                assert "شواهد خرید پولی نامشخص: 1" in body
                assert "بدون انتساب به کمپین" in body
                assert "stale" in call(19, data=f"promoTrial_{token}_report")["error"]
                next_button = f"promoTrial_{report['state']['token']}_reportnext"
                first = call(20, data=next_button)
                assert "کمپین #10" in first["events"][0][1] and "1/1" in first["events"][0][1]
                second = call(21, data=f"promoTrial_{first['state']['token']}_reportnext")
                assert "کمپین #20" in second["events"][0][1] and "شواهد ناقص" in second["events"][0][1]
                assert "reportnext" not in str(second["events"])
                assert "stale" in call(22, data=f"promoTrial_{second['state']['token']}_reportnext")["error"]
                previous_page = call(23, data=f"promoTrial_{second['state']['token']}_reportprev")
                assert "کمپین #10" in previous_page["events"][0][1]

                # Losing permission or a changed revision rejects a previously
                # displayed report button rather than revealing a report.
                sql("DELETE FROM setting WHERE type='ADMIN_ROLE_9002'")
                other = call(24, actor=9002, data=f"promoTrial_{previous_page['state']['token']}_reportprev")
                assert "stale" in other["error"] and "events" not in other
                delegate = call(24, actor=9002, data="promoTrialOpen_2")
                sql("INSERT INTO setting(type,value) VALUES ('ADMIN_ROLE_9002','support')")
                assert call(25, actor=9002, data=f"promoTrial_{delegate['state']['token']}_report")["error"].endswith("denied")
                detail = call(26, data="promoTrialOpen_2")
                sql("UPDATE trial_offers SET revision=REPEAT('d',32) WHERE id=2")
                assert "stale" in call(27, data=f"promoTrial_{detail['state']['token']}_report")["error"]
                detail = call(28, data="promoTrialOpen_2")
                empty = call(29, data=f"promoTrial_{detail['state']['token']}_report")
                assert "بدون درخواست" in empty["events"][0][1]
                assert "reportnext" not in str(empty["events"])
                lines = call(30, render_bucket=dict(claims=5, provisioned=1, pending=1, failed=1,
                    unknown=2, paid_purchases=3, paid_customers=2, paid_amount=9223372036854775807,
                    paid_unknown=0, attribution_unknown=0,
                    conversion=dict(numerator=2, denominator=5, complete=True)))
                assert "سرویس ساخته‌شده: 1" in lines
                assert "ناموفق: 1" in lines and "وضعیت نامشخص: 2" in lines
                assert "مبلغ خریدهای پولی بعدی (تومان): 9,223,372,036,854,775,807" in lines
                detail = call(30, data="promoTrialOpen_2")
                sql("DELETE FROM trial_offer_rounds WHERE offer_id=2 AND round_no=1")
                missing = call(31, data=f"promoTrial_{detail['state']['token']}_report")
                assert "round_missing" in missing["error"] and "events" not in missing
                assert sql("SELECT COUNT(*) FROM trial_claims") == "4"
                assert sql("SELECT COUNT(*) FROM service_operations") == "2"

                # Hypothetical activation of a paused offer: exact membership,
                # eligibility, overlap, priority, prior claims and plan availability.
                sql("""INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start,freetrial,step) VALUES
                    (1003,'Synthetic','u3',0,'0',0,'sent',NULL,'none'),
                    (1004,'Synthetic','u4',0,'0',0,'sent','used','none'),
                    (1005,'Synthetic','u5',0,'0',0,'sent','reserved','none'),
                    (1006,'Synthetic','u6',0,'0',0,'sent',NULL,'banned'),
                    (1007,'Synthetic','u7',0,'0',0,'sent',NULL,'none'),
                    (1008,'Synthetic','u8',0,'0',0,'sent',NULL,'none');
                    INSERT INTO customer_segments(id,title,definition,revision) VALUES
                    (3,'Selected','{"kind":"users","ids":[1003,1004,1005,1006,1007,1008]}',REPEAT('3',32)),
                    (4,'Peer','{"kind":"users","ids":[1003,1004,1005,1006,1008]}',REPEAT('4',32));
                    INSERT INTO server_categories(id,title,parent,active) VALUES (1,'Trial',0,1);
                    INSERT INTO server_info(id,title,ucount,remark,flag,active,state) VALUES (2,'Fixture','10','fixture','',1,1);
                    INSERT INTO server_config(id,panel_url,type,username,password,provider_connection_id,provider_instance_key,provider_version,provider_enabled)
                        VALUES (2,'https://fixture.invalid','pasarguard','fixture','fixture',2,REPEAT('a',32),'5.5.1',1);
                    INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids)
                        VALUES (7,1,2,'Trial',86400,1073741824,0,'fixture',1,'fixture','[1]');
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                        VALUES (3,'Selected',3,7,2,524288000,43200,'both',10,'paused',REPEAT('e',32)),
                               (4,'Peer',4,7,2,2147483648,86400,'regrant',20,'open',REPEAT('f',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES (3,1,9001),(4,1,9001);
                    INSERT INTO trial_claims(offer_id,round_no,user_row_id,userid,snapshot)
                        SELECT 3,1,id,userid,'{}' FROM users WHERE userid=1008""")
                result = call(32, audience=3)
                assert result["preview"] == dict(unavailable=[], plan_available=True,
                    eligible=3, overlap=1, winner=2, unknown=0), result
                # Compare the aggregate winner with the real locked quote when
                # only the higher-priority offer's plan is unavailable.
                sql("""INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids)
                    VALUES (8,1,2,'Peer trial',86400,1073741824,0,'fixture',1,'fixture','[1]');
                    UPDATE trial_offers SET plan_id=8 WHERE id=4;
                    UPDATE trial_offers SET status='open' WHERE id=3""")
                assert call(32, audience=3)["preview"] == result["preview"]
                assert "higher_priority" in call(32, quote=dict(offer=3, user=1004))["error"]
                sql("UPDATE server_plans SET active=0 WHERE id=8")
                skipped = call(32, audience=3)["preview"]
                assert (skipped["eligible"], skipped["overlap"], skipped["winner"]) == (3, 1, 3), skipped
                assert call(32, quote=dict(offer=3, user=1004)) == {"offer_id": 3}
                sql("""UPDATE server_plans SET active=1 WHERE id=8;
                    UPDATE trial_offers SET duration_seconds=400000000 WHERE id=4""")
                assert call(32, audience=3)["preview"]["winner"] == 3
                assert call(32, quote=dict(offer=3, user=1004)) == {"offer_id": 3}
                sql("""UPDATE trial_offers SET duration_seconds=86400 WHERE id=4;
                    INSERT INTO trial_claims(offer_id,round_no,user_row_id,userid,snapshot)
                    SELECT 4,1,id,userid,'{}' FROM users WHERE userid=1004""")
                assert call(32, audience=3)["preview"]["winner"] == 2
                assert "higher_priority" in call(32, quote=dict(offer=3, user=1004))["error"]
                sql("""DELETE FROM trial_claims WHERE offer_id=4 AND userid=1004;
                    UPDATE trial_offers SET status='paused' WHERE id=3""")
                detail = call(33, data="promoTrialOpen_3")
                report = call(34, data=f"promoTrial_{detail['state']['token']}_report")
                body = report["events"][0][1]
                assert "پیش‌نمایش مخاطبان پیش از فعال‌سازی" in body
                assert "اعمال اولویت: 3" in body and "دیگر: 1" in body and "پلن فعلی: 2" in body
                assert sql("SELECT status FROM trial_offers WHERE id=3") == "paused"
                sql("UPDATE trial_offers SET priority=10 WHERE id=4")
                assert call(34, audience=3)["preview"]["winner"] == 3
                sql("""UPDATE trial_offers SET priority=20 WHERE id=4;
                    UPDATE customer_segments SET definition='{"kind":"all","conditions":[
                        {"kind":"users","ids":[1003,1004,1005,1006,1007,1008]},
                        {"kind":"subscription","status":"no_valid"}]}' WHERE id=3;
                    INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date)
                    VALUES (1003,'fixture',7,2,'fixture',2000000000,'fixture',0,1,'0')""")
                no_valid = call(34, audience=3)["preview"]
                assert (no_valid["eligible"], no_valid["overlap"], no_valid["winner"]) == (2, 1, 1), no_valid
                sql("""UPDATE customer_segments SET definition='{"kind":"users","ids":[1003,1004,1005,1006,1007,1008]}' WHERE id=3""")
                sql("UPDATE server_plans SET active=0 WHERE id=7")
                unavailable = call(35, audience=3)["preview"]
                assert not unavailable["plan_available"] and unavailable["eligible"] == 3 and unavailable["winner"] == 0
                sql("UPDATE server_plans SET active=1 WHERE id=7")
                detail = route(data="promoTrialOpen_3")
                resume = action(detail["state"], "resume")
                assert resume["state"]["screen"] == "resume", resume
                sql("UPDATE customer_segments SET archived_at=NOW() WHERE id=3")
                rejected = call(n + 1, data=f"promoTrial_{resume['state']['token']}_confirm")
                assert "stale" in rejected["error"], rejected
                assert "group_unavailable" in call(35, write=dict(offer=3, changes=dict(status="open")))["error"]
                n += 1
                assert sql("SELECT status FROM trial_offers WHERE id=3") == "paused"
                sql("""UPDATE customer_segments SET archived_at=NULL WHERE id=3;
                    UPDATE customer_segments SET archived_at=NOW() WHERE id=4""")
                # An archived higher-priority peer cannot prevent opening the
                # healthy offer, and claim-time selection must agree.
                skipped = call(36, audience=3)["preview"]
                assert skipped == dict(unavailable=[], plan_available=True,
                    eligible=3, overlap=0, winner=3, unknown=0), skipped
                assert call(36, audience=4)["preview"] == {"unavailable": [4]}
                assert "group_unavailable" in call(36, quote=dict(offer=4, user=1004))["error"]
                detail = route(data="promoTrialOpen_3")
                resume = action(detail["state"], "resume")
                assert resume["state"]["screen"] == "resume"
                action(resume["state"], "confirm")
                assert call(36, quote=dict(offer=3, user=1004)) == {"offer_id": 3}
                assert sql("SELECT status FROM trial_offers WHERE id=3") == "open"
                # The orphaned offer can be paused but not edited or opened.
                before = sql("""SELECT CONCAT_WS(':',name,group_id,plan_id,server_id,
                    volume_bytes,duration_seconds,eligibility,priority,current_round)
                    FROM trial_offers WHERE id=4""")
                assert "group_unavailable" in call(36, write=dict(offer=4,
                    changes=dict(name="changed", status="paused")))["error"]
                detail = route(data="promoTrialOpen_4")
                pause = action(detail["state"], "pause")
                sql("UPDATE trial_offers SET revision=REPEAT('9',32) WHERE id=4")
                assert "stale" in call(n + 1, data=f"promoTrial_{pause['state']['token']}_confirm")["error"]
                n += 1
                assert sql("SELECT status FROM trial_offers WHERE id=4") == "open"
                detail = route(data="promoTrialOpen_4")
                pause = action(detail["state"], "pause")
                action(pause["state"], "confirm")
                assert sql("SELECT status FROM trial_offers WHERE id=4") == "paused"
                assert sql("""SELECT CONCAT_WS(':',name,group_id,plan_id,server_id,
                    volume_bytes,duration_seconds,eligibility,priority,current_round)
                    FROM trial_offers WHERE id=4""") == before
                detail = route(data="promoTrialOpen_4")
                resume = action(detail["state"], "resume")
                assert resume["state"]["screen"] == "resume_unavailable"
                assert "_confirm" not in str(resume["events"])
                unavailable_back = back_button(resume)
                detail = route(data=unavailable_back)
                rejected_back(unavailable_back)
                for changes in (dict(name="changed"), dict(status="open")):
                    assert "group_unavailable" in call(36, write=dict(offer=4, changes=changes))["error"]
                # A live group with an archived referenced group is equally
                # unavailable for its own activation and skipped as a peer.
                sql("""INSERT INTO customer_segments(id,title,definition,revision,archived_at)
                    VALUES (5,'Archived dependency','{"kind":"users","ids":[1004]}',REPEAT('5',32),NOW());
                    UPDATE customer_segments SET archived_at=NULL,
                    definition='{"kind":"segment_ref","segments":[5]}' WHERE id=4;
                    UPDATE trial_offers SET status='open' WHERE id=4""")
                assert call(36, audience=3)["preview"]["winner"] == 3
                assert call(36, audience=4)["preview"] == {"unavailable": [4]}
                assert call(36, quote=dict(offer=3, user=1004)) == {"offer_id": 3}
                assert "group_unavailable" in call(36, quote=dict(offer=4, user=1004))["error"]
                sql("""UPDATE trial_offers SET status='paused' WHERE id=3;
                    UPDATE customer_segments SET definition='{"kind":"users","ids":[1003,1004,1005,1006,1008]}' WHERE id=4""")
                route(data="promoTrialList_0")
                sql("""UPDATE customer_segments SET definition='{"kind":"any","conditions":[
                    {"kind":"users","ids":[1003,1004,1005,1006,1007,1008]},
                    {"kind":"registered","operator":"at_least","days":1}]}' WHERE id=3;
                    INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start)
                    VALUES (1009,'Synthetic','u9',0,'0',0,'sent')""")
                uncertain = call(37, audience=3)["preview"]
                assert uncertain["unknown"] > 0 and uncertain["eligible"] >= 3, uncertain
                detail = call(38, data="promoTrialOpen_3")
                report = call(39, data=f"promoTrial_{detail['state']['token']}_report")
                assert "عضویت نامشخص" in report["events"][0][1] and "حداقل هستند" in report["events"][0][1]
                sql("""UPDATE customer_segments SET definition='{"kind":"users","ids":[1003,1004,1005,1006,1007,1008]}' WHERE id=3""")
                # SQL round trips stay page-bounded as customer count grows.
                baseline = call(40, audience=3)["selects"]
                sql("""INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start)
                    SELECT 11000+seq,'Synthetic','fixture',0,'0',0,'sent' FROM seq_1_to_100""")
                assert call(41, audience=3)["selects"] == baseline
                sql("""INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start)
                    SELECT 12000+seq,'Synthetic','fixture',0,'0',0,'sent' FROM seq_1_to_4100""")
                paged = call(42, audience=3)
                assert paged["preview"] == result["preview"] and paged["selects"] < baseline + 12, paged
                assert sql("SELECT COUNT(*) FROM trial_claims") == "5"
                assert sql("SELECT COUNT(*) FROM service_operations") == "2"
        finally:
            tempfile.tempdir = previous
    print("PASS trial_admin")


if __name__ == "__main__":
    check()
