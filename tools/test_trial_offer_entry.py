#!/usr/bin/env python3
"""Isolated trial entry, campaign recheck and simultaneous admission."""
import concurrent.futures
import json
import subprocess
import tempfile
from pathlib import Path

import database_fixture as fixture

ROOT = Path(__file__).resolve().parents[1]
PHP = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $argv[1].'/src/Purchase/TrialOfferEntry.php';
require $argv[1].'/src/Presentation/MainMenu.php';
$db=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
$db->set_charset('utf8mb4');
$db->query('SET SESSION innodb_lock_wait_timeout=10');
$a=json_decode($argv[4],true,512,JSON_THROW_ON_ERROR);
function alert($text,$modal=false) {$GLOBALS['events'][]=['alert',$text,$modal];}
function editText($id,$body,$keys,$mode) {$GLOBALS['events'][]=['edit',$body,json_decode($keys,true),$mode];}
function sendMessage($body,$keys,$mode) {$GLOBALS['events'][]=['send',$body,json_decode($keys,true),$mode];}
function achbotWebhookIngressAuthenticated(): bool {return !($GLOBALS['unauthenticated']??false);}
try {
    $uid=$a['user']??1001;
    $quote=static fn()=>achbotTrialOfferEntryTransaction($db,static fn()=>achbotTrialOfferSelectLocked($db,$uid,time()));
    $r=match($a['action']) {
        'quote'=>$quote(),
        'campaign'=>achbotTrialOfferCampaignEntry($db,$uid,$a['offer'],$a['broadcast'],$a['message']),
        'view'=>achbotTrialOfferEntryView($quote(),$uid,$a['broadcast']??0,$a['message']??0,$a['campaign']??0),
        'claim'=>achbotTrialOfferEntryClaim($db,$uid,$a['offer'],$a['broadcast']??0,$a['message']??0,$a['token']),
        'menu'=>json_decode(achbotMainMenuForContext($db,['isAdmin'=>false,'is_agent'=>0,'freetrial'=>$a['trial']],
            $uid,9001,['testAccount'=>$a['public'],'sellState'=>'on']),true),
        'callback'=>(function() use ($db,$uid,$a) {
            $GLOBALS['events']=[];$GLOBALS['botToken']='123:fixture';
            $GLOBALS['unauthenticated']=$a['unauthenticated']??false;
            if ($a['autocommit_off']??false) $db->query('SET autocommit=0');
            $data=$a['data'];
            $u=json_decode(json_encode(['callback_query'=>['data'=>$data,'from'=>['id'=>$uid,'is_bot'=>false],
                'message'=>['message_id'=>55,'chat'=>['id'=>$a['chat']??$uid,'type'=>'private'],
                'from'=>['id'=>$a['bot']??123,'is_bot'=>true],
                'reply_markup'=>['inline_keyboard'=>[[['callback_data'=>$data]]]]]]]));
            return [achbotTrialOfferHandle($db,$uid,$u,55),$GLOBALS['events']];
        })()
    };
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {echo json_encode(['error'=>get_class($e).':'.$e->getMessage(),
    'errno'=>$e instanceof AchbotProviderStorageException?$e->sqlErrno:null]);}
"""


def check():
    with tempfile.TemporaryDirectory(prefix=".t", dir=ROOT) as temp:
        previous = tempfile.tempdir
        tempfile.tempdir = temp
        try:
            with fixture.owned_database(databases=(fixture.NAMES[1],)) as (work, env):
                db = fixture.NAMES[1]

                def sql(query):
                    return fixture.sql_command(work, env, query, db).strip()

                def call(action, **kwargs):
                    result = subprocess.run(
                        ["php", "-d", "allow_url_fopen=0", "-d",
                         "disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client",
                         "-r", PHP, str(ROOT), str(work / "mysql.sock"), db,
                         json.dumps(dict(action=action, **kwargs))],
                        cwd=ROOT, env=env, capture_output=True, text=True, timeout=30)
                    assert result.returncode == 0, result.stderr
                    assert not result.stderr or all(line.startswith(("achbot_trial_entry user_id=",
                                                                     "achbot_trial_menu_unavailable "))
                                                     for line in result.stderr.splitlines()), result.stderr
                    return json.loads(result.stdout)

                sql("""INSERT INTO customer_segments(id,title,definition,revision) VALUES
                    (1,'Group A','{"kind":"users","ids":[1001,9002]}',REPEAT('1',32)),
                    (2,'Group B','{"kind":"users","ids":[1001]}',REPEAT('2',32)),
                    (3,'Campaign','{"kind":"users","ids":[1001]}',REPEAT('3',32));
                    INSERT INTO server_categories(id,title,parent,active) VALUES (1,'Trial',0,1);
                    INSERT INTO server_info(id,title,ucount,remark,flag,active,state)
                        VALUES (2,'Fixture','10','fixture','',1,1);
                    INSERT INTO server_config(id,panel_url,type,username,password,provider_connection_id,provider_instance_key,provider_version,provider_enabled)
                        VALUES (2,'https://fixture.invalid','pasarguard','fixture','fixture',2,REPEAT('a',32),'5.5.1',1);
                    INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids)
                        VALUES (7,1,2,'Trial',86400,1073741824,0,'fixture',1,'fixture','[1]');
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,ends_at,revision)
                        VALUES (1,'A <offer>',1,7,2,524288000,43200,'both',10,'open',2000000000,REPEAT('a',32)),
                               (2,'B',2,7,2,2147483648,7200,'both',20,'open',NULL,REPEAT('b',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES (1,1,9001),(2,1,9001);
                    INSERT INTO discounts(id,hash_id,rule_mode,title,rule_config,type,amount,expire_date,expire_count,can_use)
                        VALUES (1,'fixture','campaign','Fixture',
                            '{"routes":["standard"],"stack":false,"segments":[3]}','amount',10,0,20,-1);
                    INSERT INTO send_list(id,type,state,title,text,text_html) VALUES(40,'text',5,'template','x','x');
                    INSERT INTO broadcast_automations(id,template_job_id,actor,actor_row_id,revision,approval_token,mode,start_at,period_seconds,grace_seconds,cooldown_seconds,next_due,campaign_id,campaign_stage_key,campaign_stage_position)
                        VALUES(41,40,9001,(SELECT id FROM users WHERE userid=9001),REPEAT('a',32),REPEAT('b',24),'schedule',100,0,300,0,100,1,REPEAT('c',32),0);
                    INSERT INTO send_list(id,type,state,audience_snapshot,audience_frozen_at,confirmed_by,delivery_purpose,automation_id,occurrence_at,automation_actor_row_id,button_definition)
                        VALUES(42,'text',3,'{"kind":"campaign_stage","campaign_id":1}',NOW(6),9001,'marketing',41,100,(SELECT id FROM users WHERE userid=9001),'[[{"kind":"trial","text":"trial","offer_id":2}]]');
                    INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at)
                        SELECT 42,id,userid,'acknowledged',NOW(6),NOW(6) FROM users WHERE userid=1001;
                    INSERT INTO bc_messages(broadcast_id,userid,message_id,reply_markup)
                        VALUES(42,1001,777,'{"inline_keyboard":[[{"text":"trial","callback_data":"bcTrial_42_2"}]]}')""")
                assert call('quote')['offer_id'] == 2
                assert call('quote', user=9002)['offer_id'] == 1
                assert call('quote', user=9001) is None
                assert 'unavailable' in call('campaign', user=9002, offer=2, broadcast=42, message=777)['error']
                assert 'unavailable' in call('campaign', offer=1, broadcast=42, message=777)['error']
                quote = call('campaign', offer=2, broadcast=42, message=777)
                assert quote['quote']['volume_bytes'] == 2147483648 and quote['campaign_id'] == 1
                body, keyboard = call('view')
                keyboard = json.loads(keyboard)
                assert '2' in body and '2 ساعت' in body
                assert len(keyboard['inline_keyboard'][0][0]['callback_data'].encode()) <= 64
                body_a, keyboard_a = call('view', user=9002)
                assert '500' in body_a and '12 ساعت' in body_a and '&lt;offer&gt;' in body_a
                def callbacks(menu):
                    return [b['callback_data'] for row in menu['inline_keyboard'] for b in row if 'callback_data' in b]
                assert 'trialOffer' in callbacks(call('menu', user=9002, trial='used', public='off'))
                assert 'trialOffer' not in callbacks(call('menu', user=9001, trial='used', public='off'))
                assert 'getTestAccount' in callbacks(call('menu', user=9001, trial='not_used', public='on'))
                # An unavailable higher-priority group is skipped, without
                # bypassing the domain's own priority/authorization checks.
                sql("UPDATE customer_segments SET archived_at=NOW() WHERE id=2")
                assert call('quote', user=9001) is None
                # The shared evaluator still blocks this lower candidate.
                assert call('quote', user=9002) is None
                assert 'getTestAccount' in callbacks(call('menu', trial='not_used', public='on'))
                assert 'trialOffer' not in callbacks(call('menu', trial='used', public='off'))
                sql("UPDATE customer_segments SET archived_at=NULL WHERE id=2")
                # Unexpected segment failure must not suppress ordinary trials.
                sql("UPDATE customer_segments SET definition='{}' WHERE id=2")
                assert 'getTestAccount' in callbacks(call('menu', trial='not_used', public='on'))
                assert 'trialOffer' not in callbacks(call('menu', trial='used', public='off'))
                sql("""UPDATE customer_segments SET definition='{"kind":"users","ids":[1001]}' WHERE id=2""")
                event = call('callback', data='trialOffer')
                assert event[0] and event[1][1][0] == 'edit'
                assert call('callback', data='trialOffer', chat=9002)[1] == []
                assert call('callback', data='trialOffer', bot=456)[1] == []
                assert call('callback', data='trialOffer', unauthenticated=True)[1] == []
                forged = call('callback', data='toE_2_1')
                assert forged[0] and [event[0] for event in forged[1]] == ['alert']
                campaign_view = json.loads(call('view', broadcast=42, message=777, campaign=1)[1])
                campaign_token = campaign_view['inline_keyboard'][0][0]['callback_data'].split('_')[-1]
                direct_token = keyboard['inline_keyboard'][0][0]['callback_data'].split('_')[-1]
                assert 'terms_changed' in call('claim', offer=2, token=campaign_token)['error']
                assert 'campaign_unavailable' in call('claim', offer=2, broadcast=42, message=778, token=campaign_token)['error']
                assert 'terms_changed' in call('claim', user=9002, offer=2, token=direct_token)['error']
                sql("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[9002]}',revision=REPEAT('5',32) WHERE id=2")
                assert 'terms_changed' in call('claim', offer=2, token=direct_token)['error']
                sql("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[1001]}',revision=REPEAT('2',32) WHERE id=2")
                sql("UPDATE discounts SET is_active=0 WHERE id=1")
                assert 'campaign_unavailable' in call('claim', offer=2, broadcast=42, message=777, token=campaign_token)['error']
                assert sql('SELECT COUNT(*) FROM trial_claims') == '0'
                sql("UPDATE discounts SET is_active=1 WHERE id=1")
                sql("UPDATE bc_messages SET deleted=1 WHERE broadcast_id=42")
                assert 'campaign_unavailable' in call('claim', offer=2, broadcast=42, message=777, token=campaign_token)['error']
                sql("UPDATE bc_messages SET deleted=0 WHERE broadcast_id=42")
                with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
                    tasks = [(0, 0, direct_token), (42, 777, campaign_token)]
                    results = list(pool.map(lambda pair: call('claim', offer=2, broadcast=pair[0], message=pair[1], token=pair[2]), tasks))
                assert all('created' in r for r in results), results
                assert sorted(r['created'] for r in results) == [False, True], results
                assert results[0]['claim']['id'] == results[1]['claim']['id']
                snapshot = json.loads(results[0]['claim']['snapshot'])
                assert snapshot.get('campaign_id') == (1 if results[1]['created'] else None)
                direct_callback = keyboard['inline_keyboard'][0][0]['callback_data']
                campaign_callback = campaign_view['inline_keyboard'][0][0]['callback_data']
                review = '⚠️ درخواست شما در حال بررسی است؛ دوباره سرویس ساخته نمی‌شود.'
                assert call('callback', data=direct_callback)[1] == [['alert', review, True]]
                assert call('callback', data=campaign_callback)[1] == [['alert', review, True]]
                assert call('callback', data=direct_callback, chat=9002)[1] == []
                assert call('callback', data=direct_callback, unauthenticated=True)[1] == []
                assert 'error' in call('claim', user=9002, offer=2, token=direct_token)
                assert 'error' in call('claim', offer=2, token='0' * 32)
                assert sql('SELECT COUNT(*) FROM service_effects') == '0'
                sql("UPDATE trial_offers SET volume_bytes=1073741824,revision=REPEAT('c',32) WHERE id=2")
                assert call('claim', offer=2, token=direct_token)['created'] is False
                edited_view = json.loads(call('view')[1])
                edited_token = edited_view['inline_keyboard'][0][0]['callback_data'].split('_')[-1]
                assert 'terms_changed' in call('claim', offer=2, token=edited_token)['error']
                sql("UPDATE trial_offers SET status='paused' WHERE id=2")
                fallback = call('quote')
                assert 'pending' in fallback['error'], fallback
                sql("""UPDATE trial_offers SET current_round=2,ends_at=1000000000 WHERE id=2;
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(2,2,9001);
                    UPDATE server_info SET ucount=0 WHERE id=2""")
                assert 'getTestAccount' in callbacks(call('menu', trial='not_used', public='on'))
                assert call('callback', data=direct_callback)[1] == [['alert', review, True]]
                assert call('callback', data=campaign_callback)[1] == [['alert', review, True]]
                assert call('claim', offer=2, token=direct_token)['created'] is False
                sql("UPDATE discounts SET is_active=0 WHERE id=1")
                assert 'campaign_unavailable' in call('claim', offer=2, broadcast=42, message=777, token=campaign_token)['error']
                assert call('callback', data=campaign_callback)[1][0][1] != review
                sql("UPDATE discounts SET is_active=1 WHERE id=1")
                # A durable in-flight effect is also read-only, never recovered
                # or dispatched by a repeated confirmation.
                sql("""INSERT INTO service_effects(source_kind,source_ref,actor_userid,ordinal,operation_id,
                    target_server_id,target_key,endpoint_sha256,plan_id,remote_username,requested_expire,
                    requested_bytes,request_sha256,state)
                    SELECT 'free_trial_offer',CONCAT('trial_offer:1001:',id),1001,1,REPEAT('a',32),
                    2,'fixture',REPEAT('b',64),7,'fixture',2000000000,2147483648,REPEAT('c',64),'dispatching'
                    FROM trial_claims WHERE userid=1001""")
                before = sql("SELECT CONCAT(state,':',COALESCE(provider_state,''),':',COALESCE(order_id,0)) FROM service_effects")
                assert call('callback', data=direct_callback)[1] == [['alert', review, True]]
                assert sql("SELECT CONCAT(state,':',COALESCE(provider_state,''),':',COALESCE(order_id,0)) FROM service_effects") == before
                assert sql('SELECT COUNT(*) FROM service_effects') == '1'
                sql("UPDATE server_plans SET active=0 WHERE id=7")
                assert call('quote', user=9002) is None
                assert 'getTestAccount' in callbacks(call('menu', user=9002, trial='not_used', public='on'))
                assert call('callback', user=9002, data='trialOffer')[1][0][1] != review
                assert sql('SELECT COUNT(*) FROM trial_claims') == '1'
                # The claim is committed, but provisioning's autocommit
                # precondition raises: report review, not unavailable.
                sql("UPDATE server_plans SET active=1 WHERE id=7; UPDATE server_info SET ucount=10 WHERE id=2")
                callback_a = json.loads(keyboard_a)['inline_keyboard'][0][0]['callback_data']
                assert call('callback', user=9002, data=callback_a, autocommit_off=True)[1] == [['alert', review, True]]
                assert sql('SELECT COUNT(*) FROM trial_claims') == '2'
                assert sql('SELECT COUNT(*) FROM service_effects') == '1'
        finally:
            tempfile.tempdir = previous
    print("trial offer entry: PASS")


if __name__ == '__main__':
    check()
