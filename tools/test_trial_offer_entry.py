#!/usr/bin/env python3
"""Isolated trial entry, campaign recheck and simultaneous admission."""
import concurrent.futures
import json
import re
import subprocess
import tempfile
from pathlib import Path

import database_fixture as fixture
import test_trial_offer_recovery as recovery

ROOT = Path(__file__).resolve().parents[1]
PHP = r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require $argv[1].'/src/Purchase/TrialOfferEntry.php';
require $argv[1].'/src/Presentation/MainMenu.php';
$db=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
$connection=$db;
$db->set_charset('utf8mb4');
$db->query('SET SESSION innodb_lock_wait_timeout=10');
$a=json_decode($argv[4],true,512,JSON_THROW_ON_ERROR);
if (!empty($a['rich'])) $GLOBALS['achbotTelegramPresentation']=['rich_customer_enabled'=>true];
function alert($text,$modal=false) {$GLOBALS['events'][]=['alert',$text,$modal];}
function editText($id,$body,$keys,$mode) {$GLOBALS['events'][]=['edit',$body,json_decode($keys,true),$mode];}
function sendMessage($body,$keys,$mode) {
    $GLOBALS['events'][]=['send',$body,json_decode($keys,true),$mode];
    return (object)['ok'=>true,'result'=>(object)['message_id'=>888,'chat'=>(object)['id'=>$GLOBALS['recipient']]]];
}
function achbotWebhookIngressAuthenticated(): bool {return !($GLOBALS['unauthenticated']??false);}
try {
    $uid=$a['user']??1001;
    $quote=static fn()=>achbotTrialOfferEntryTransaction($db,static fn()=>achbotTrialOfferSelectLocked($db,$uid,time()));
    $r=match($a['action']) {
        'contention'=>(function() use ($db,$uid,$argv) {
            $other=new mysqli('localhost','root','',$argv[3],0,$argv[2]);
            $attempts=[];
            foreach (['server_info WHERE id=2','trial_offers WHERE id=2','discounts WHERE id=1'] as $index=>$target) {
                $other->begin_transaction();
                $other->query("SELECT id FROM $target FOR UPDATE");
                $n=0;
                $q=achbotTrialOfferEntryTransaction($db,static function() use ($db,$other,$uid,$index,&$n) {
                    if (++$n===2) {
                        // The first attempt must release the customer before Cron freezes it.
                        $other->query('SELECT id FROM users WHERE userid=1001 FOR UPDATE NOWAIT');
                        $other->rollback();
                    }
                    if ($index!==1) achbotTrialOfferCampaignLocked($db,$uid,2,42,777,time());
                    return achbotTrialOfferSelectLocked($db,$uid,time());
                });
                $attempts[]=[$n,$q['offer_id'],(int)$db->query('SELECT @@session.innodb_lock_wait_timeout')->fetch_row()[0]];
            }
            return $attempts;
        })(),
        'quote'=>$quote(),
        'campaign'=>achbotTrialOfferCampaignEntry($db,$uid,$a['offer'],$a['broadcast'],$a['message']),
        'wire'=>(function() use ($quote,$uid,$a) {
            $GLOBALS['achbotTelegramPresentation']=['premium_emoji_enabled'=>true,'premium_emoji_owner_id'=>9001,
                'catalog_emoji_enabled'=>true,'premium_emoji_ids'=>['🎁'=>'77','📦'=>'78','📅'=>'79','⏳'=>'80','👇'=>'81']];
            [$body,$keys]=achbotTrialOfferEntryView($quote(),$uid,$a['broadcast'],$a['message'],$a['campaign']);
            $packet=['text'=>$body,'parse_mode'=>'HTML','reply_markup'=>$keys];
            $sent=[];
            foreach ([true,false,true] as $premium)
                \AchBot\Telegram\Presentation\dispatch('sendMessage',$packet,
                    static function($p) use (&$sent) {$sent[]=$p;return null;},static fn()=>$premium);
            return $sent;
        })(),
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
            if (!empty($a['body'])) {
                $GLOBALS['achbotTelegramPresentation']=['rich_home_enabled'=>true];
                $markup=achbotMainMenuForContext($db,['isAdmin'=>false,'is_agent'=>0,'freetrial'=>'used'],
                    $uid,9001,['testAccount'=>'off','sellState'=>'on']);
                unset($u->callback_query->message->reply_markup);
                $doc=\AchBot\Presentation\Home\document('Home',$markup,$uid);
                $u->callback_query->message->rich_message=json_decode(json_encode($doc,JSON_THROW_ON_ERROR));
            }
            return [achbotTrialOfferHandle($db,$uid,$u,55),$GLOBALS['events']];
        })(),
        'broadcast_callback'=>(function() use ($db,$uid,$a,$argv) {
            $GLOBALS['events']=[];$GLOBALS['botToken']='123:fixture';$GLOBALS['recipient']=$uid;
            $GLOBALS['unauthenticated']=$a['unauthenticated']??false;
            $connection=$db;$from_id=$uid;$message_id=$a['message'];$data=$a['data'];
            $botState=['testAccount'=>'off'];$userInfo=['freetrial'=>'used'];$admin=9001;
            $update=json_decode(json_encode(['callback_query'=>['data'=>$data,'from'=>['id'=>$uid,'is_bot'=>false],
                'message'=>['message_id'=>$message_id,'chat'=>['id'=>$a['chat']??$uid,'type'=>'private'],
                'from'=>['id'=>123,'is_bot'=>true],
                'reply_markup'=>['inline_keyboard'=>[[['callback_data'=>$data]]]]]]]));
            require $argv[1].'/src/Purchase/TrialCatalogue.php';
            return $GLOBALS['events'];
        })()
    };
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {echo json_encode(['error'=>get_class($e).':'.$e->getMessage(),
    'errno'=>$e instanceof AchbotProviderStorageException?$e->sqlErrno:null]);}
"""


def check():
    with tempfile.TemporaryDirectory(prefix="trial-", dir="/tmp") as temp:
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
                                                                     "achbot_trial_menu_unavailable ",
                                                                     "achbot_trial_offer_provision claim_id="))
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
                assert call('contention') == [[2,2,10]]*3
                assert call('quote')['offer_id'] == 2
                assert call('quote', user=9002)['offer_id'] == 1
                assert call('quote', user=9001) is None
                assert 'unavailable' in call('campaign', user=9002, offer=2, broadcast=42, message=777)['error']
                assert 'unavailable' in call('campaign', offer=1, broadcast=42, message=777)['error']
                quote = call('campaign', offer=2, broadcast=42, message=777)
                assert quote['quote']['volume_bytes'] == 2147483648 and quote['campaign_id'] == 1
                sql("UPDATE trial_offers SET name='🎁 <&> 🎁' WHERE id=2")
                original = call('quote')
                binding = dict(broadcast=42, message=777, campaign=1)
                plain, actions = call('view', **binding)
                sql("""INSERT INTO setting(type,value) VALUES('emoji:trial:2:name',
                    JSON_OBJECT('hash',SHA2('🎁 <&> 🎁',256),'icons',JSON_OBJECT('0','41','9','42')))""")
                decorated, same_actions = call('view', **binding)
                assert original==call('quote') and actions==same_actions
                assert '<tg-emoji emoji-id="41">🎁</tg-emoji> &lt;&amp;&gt; <tg-emoji emoji-id="42">🎁</tg-emoji>' in decorated
                active, expired, restored = call('wire', **binding)
                assert active == restored and expired['text']==plain
                def ids(packet):
                    return re.findall(r'emoji-id="(\d+)"',packet['text'])
                assert ids(active)==['41','42','78','79','80','81']
                assert plain.splitlines()[0]=='<b>🎁 &lt;&amp;&gt; 🎁</b>'
                assert [line[0] for line in plain.splitlines()[1:] if line]==['📦','📅','⏳','👇']
                assert active['reply_markup']==expired['reply_markup']==actions
                sql("UPDATE trial_offers SET name='B 🎁' WHERE id=2")
                active, expired, restored = call('wire', **binding)
                # The stale explicit choice cannot follow a renamed offer.
                # Both the template gift and its managed Unicode gift map.
                assert ids(active)==['77','77','78','79','80','81'] and restored==active
                renamed_plain, renamed_actions = call('view', **binding)
                assert active['reply_markup']==expired['reply_markup']==renamed_actions
                assert expired['text']==renamed_plain
                assert expired['text'].splitlines()[0]=='<b>🎁 B 🎁</b>'
                sql("UPDATE trial_offers SET name='B' WHERE id=2")
                body, keyboard = call('view')
                assert 'tg-emoji' not in body
                keyboard = json.loads(keyboard)
                assert '2' in body and '2 ساعت' in body
                assert len(keyboard['inline_keyboard'][0][0]['callback_data'].encode()) <= 64
                body_a, keyboard_a = call('view', user=9002)
                assert '500' in body_a and '12 ساعت' in body_a and '&lt;offer&gt;' in body_a
                assert '2033-05-18 07:03:20' in body_a and 'Asia/Tehran' not in body_a
                assert 'بدون مهلت مشخص' in body and 'Asia/Tehran' not in body
                def callbacks(menu):
                    return [b['callback_data'] for row in menu['inline_keyboard'] for b in row if 'callback_data' in b]
                assert 'trialOffer' in callbacks(call('menu', user=9002, trial='used', public='off'))
                assert 'trialOffer' not in callbacks(call('menu', user=9001, trial='used', public='off'))
                assert 'getTestAccount' in callbacks(call('menu', user=9001, trial='not_used', public='on'))
                # An unavailable higher-priority group must not mask a
                # valid lower-priority offer for either matching customer.
                sql("UPDATE customer_segments SET archived_at=NOW() WHERE id=2")
                assert call('quote', user=9001) is None
                assert call('quote', user=9002)['offer_id'] == 1
                assert call('quote')['offer_id'] == 1
                assert 'trialOffer' in callbacks(call('menu', trial='not_used', public='on'))
                assert 'trialOffer' in callbacks(call('menu', trial='used', public='off'))
                sql("UPDATE customer_segments SET archived_at=NULL WHERE id=2")
                # Unexpected segment failure must not suppress ordinary trials.
                sql("UPDATE customer_segments SET definition='{}' WHERE id=2")
                assert 'getTestAccount' in callbacks(call('menu', trial='not_used', public='on'))
                assert 'trialOffer' not in callbacks(call('menu', trial='used', public='off'))
                sql("""UPDATE customer_segments SET definition='{"kind":"users","ids":[1001]}' WHERE id=2""")
                event = call('callback', data='trialOffer')
                assert event[0] and event[1][1][0] == 'edit'
                enhanced = call('callback', data='trialOffer', rich=True)[1][1]
                assert enhanced[2:] == event[1][1][2:]
                assert [b['type'] for b in enhanced[1]['blocks']] == ['table']*4
                assert [b['is_bordered'] for b in enhanced[1]['blocks']] == [False,True,True,False]
                assert call('callback', data='trialOffer', body=True)==event
                assert call('callback', data='trialOffer', body=True, bot=456)[1]==[]
                assert call('callback', data='trialOffer', body=True, unauthenticated=True)[1]==[]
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
                assert sql('SELECT dispatch_failed FROM trial_claims WHERE userid=1001') == '0'
                sql("UPDATE trial_offers SET volume_bytes=1073741824,revision=REPEAT('c',32) WHERE id=2")
                if snapshot.get('campaign_id') == 1:
                    assert call('claim', offer=2, broadcast=42, message=777, token=campaign_token)['created'] is False
                    assert 'error' in call('claim', offer=2, token=direct_token)
                else:
                    assert call('claim', offer=2, token=direct_token)['created'] is False
                    assert 'error' in call('claim', offer=2, broadcast=42, message=777, token=campaign_token)
                edited_view = json.loads(call('view')[1])
                edited_token = edited_view['inline_keyboard'][0][0]['callback_data'].split('_')[-1]
                assert 'terms_changed' in call('claim', offer=2, token=edited_token)['error']
                sql("UPDATE trial_offers SET status='paused' WHERE id=2")
                fallback = call('quote')
                assert 'pending' in fallback['error'], fallback
                sql("""UPDATE trial_offers SET current_round=2,ends_at=1000000000 WHERE id=2;
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(2,2,9001);
                    UPDATE customer_segments SET definition='{"kind":"users","ids":[9002]}',revision=REPEAT('d',32) WHERE id=2;
                    UPDATE server_info SET ucount=0 WHERE id=2""")
                assert 'getTestAccount' in callbacks(call('menu', trial='not_used', public='on'))
                if snapshot.get('campaign_id') is None:
                    assert call('callback', data=direct_callback)[1] == [['alert', review, True]]
                    assert call('claim', offer=2, token=direct_token)['created'] is False
                    assert 'error' in call('claim', offer=2, broadcast=42, message=777, token=campaign_token)
                else:
                    assert call('callback', data=campaign_callback)[1] == [['alert', review, True]]
                    assert call('claim', offer=2, broadcast=42, message=777, token=campaign_token)['created'] is False
                    assert 'error' in call('claim', offer=2, token=direct_token)
                sql("UPDATE trial_claims SET snapshot=JSON_SET(snapshot,'$.volume_bytes',1) WHERE userid=1001")
                assert 'error' in call('claim', offer=2, token=direct_token)
                sql("UPDATE trial_claims SET snapshot=JSON_SET(snapshot,'$.volume_bytes',2147483648) WHERE userid=1001")
                sql("UPDATE discounts SET is_active=0 WHERE id=1")
                if snapshot.get('campaign_id') == 1:
                    assert call('claim', offer=2, broadcast=42, message=777, token=campaign_token)['created'] is False
                    assert call('callback', data=campaign_callback)[1] == [['alert', review, True]]
                    assert 'campaign_unavailable' in call('claim', offer=2, broadcast=42, message=778, token=campaign_token)['error']
                else:
                    assert 'campaign_unavailable' in call('claim', offer=2, broadcast=42, message=777, token=campaign_token)['error']
                    assert call('callback', data=campaign_callback)[1][0][1] != review
                sql("UPDATE discounts SET is_active=1 WHERE id=1")
                # A malformed in-flight effect cannot be recovered or
                # dispatched by a repeated confirmation.
                sql("""INSERT INTO service_effects(source_kind,source_ref,actor_userid,ordinal,operation_id,
                    target_server_id,target_key,endpoint_sha256,plan_id,remote_username,requested_expire,
                    requested_bytes,request_sha256,state)
                    SELECT 'free_trial_offer',CONCAT('trial_offer:1001:',id),1001,1,REPEAT('a',32),
                    2,'fixture',REPEAT('b',64),7,'fixture',2000000000,2147483648,REPEAT('c',64),'dispatching'
                    FROM trial_claims WHERE userid=1001""")
                before = sql("SELECT CONCAT(state,':',COALESCE(provider_state,''),':',COALESCE(order_id,0)) FROM service_effects")
                original_callback = campaign_callback if snapshot.get('campaign_id') == 1 else direct_callback
                assert call('callback', data=original_callback)[1] == [['alert', review, True]]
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
                # A standalone delivered offer is still bound to the exact
                # recipient, button, and current offer membership.
                sql("""INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start)
                        VALUES(9003,'Fixture','fixture3',0,'1700000000',0,'sent');
                    INSERT INTO customer_segments(id,title,definition,revision)
                        VALUES(4,'Standalone','{"kind":"users","ids":[9003]}',REPEAT('4',32));
                    INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,priority,status,revision)
                        VALUES(3,'Standalone',4,7,2,524288000,43200,'both',30,'open',REPEAT('e',32));
                    INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(3,1,9001);
                    INSERT INTO send_list(id,type,state,audience_snapshot,audience_frozen_at,confirmed_by,delivery_purpose,button_definition)
                        VALUES(43,'text',3,'{"kind":"segment","id":4}',NOW(6),9001,'marketing',
                            '[[{"kind":"trial","text":"trial","offer_id":3}]]');
                    INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at)
                        SELECT 43,id,userid,'acknowledged',NOW(6),NOW(6) FROM users WHERE userid=9003;
                    INSERT INTO bc_messages(broadcast_id,userid,message_id,reply_markup)
                        VALUES(43,9003,779,'{"inline_keyboard":[[{"text":"trial","callback_data":"bcTrial_43_3"}]]}')""")
                assert 'unavailable' in call('campaign', user=9002, offer=3, broadcast=43, message=779)['error']
                assert 'unavailable' in call('campaign', user=9003, offer=3, broadcast=43, message=780)['error']
                assert 'unavailable' in call('campaign', user=9003, offer=2, broadcast=43, message=779)['error']
                standalone = call('campaign', user=9003, offer=3, broadcast=43, message=779)
                assert standalone['campaign_id'] == 0 and standalone['quote']['volume_bytes'] == 524288000
                events = call('broadcast_callback', user=9003, data='bcTrial_43_3', message=779)
                assert [event[0] for event in events] == ['send', 'alert'] and '500' in events[0][1], events
                assert call('broadcast_callback', user=9002, data='bcTrial_43_3', message=779)[0][0] == 'alert'
                assert call('broadcast_callback', user=9003, data='bcTrial_43_3', message=779, unauthenticated=True)[0][0] == 'alert'
                assert sql('SELECT COUNT(*) FROM trial_claims') == '2'
                standalone_view = json.loads(call('view', user=9003, broadcast=43, message=779)[1])
                standalone_token = standalone_view['inline_keyboard'][0][0]['callback_data'].split('_')[-1]
                sql("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[9002]}',revision=REPEAT('6',32) WHERE id=4")
                assert 'terms_changed' in call('claim', user=9003, offer=3, broadcast=43, message=779, token=standalone_token)['error']
                sql("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[9003]}',revision=REPEAT('4',32) WHERE id=4")
                sql("UPDATE bc_messages SET deleted=1 WHERE broadcast_id=43")
                assert 'campaign_unavailable' in call('claim', user=9003, offer=3, broadcast=43, message=779, token=standalone_token)['error']
                sql("UPDATE bc_messages SET deleted=0 WHERE broadcast_id=43")
                admitted = call('claim', user=9003, offer=3, broadcast=43, message=779, token=standalone_token)
                origin=json.loads(admitted['claim']['snapshot'])['entry_origin']
                assert origin['kind']=='broadcast' and origin['broadcast_id']==43 and origin['message_id']==779
                assert admitted['created'] is True and 'campaign_id' not in json.loads(admitted['claim']['snapshot'])
                sql("UPDATE trial_offers SET status='paused' WHERE id=3")
                assert call('claim', user=9003, offer=3, broadcast=43, message=779, token=standalone_token)['created'] is False
                assert 'error' in call('claim', user=9002, offer=3, broadcast=43, message=779, token=standalone_token)
        finally:
            tempfile.tempdir = previous


def check_completed_readback():
    # Reuse the source-real synthetic Native/delivery fixture, but assert
    # what the actual customer callback reports and that retry has no effects.
    first = "if (!achbotTrialOfferHandle($db,9002,$update,888)) throw new RuntimeException('confirmation_not_handled');"
    retry = "if (!achbotTrialOfferHandle($db,9002,$update,888)) throw new RuntimeException('retry_not_handled');"
    original = recovery.INTEGRATION
    assert original.count(first) == original.count(retry) == 1
    snapshot = """json_encode([
        achbotProviderRow($db,'SELECT COUNT(*) AS n FROM service_effects'),
        achbotProviderRow($db,'SELECT COUNT(*) AS n FROM orders_list'),
        achbotProviderRow($db,'SELECT COUNT(*) AS n FROM payment_delivery_intents'),
        achbotProviderRow($db,'SELECT COUNT(*) AS n FROM fixture_pg_user')])"""
    recovery.INTEGRATION = original.replace(first, first + """
    if (end($GLOBALS['alerts'])!==achbotMessage('trial_offer.completed'))
        throw new RuntimeException('first_completion_not_reported');
    $before=""" + snapshot + ";").replace(retry, retry + """
    if (end($GLOBALS['alerts'])!==achbotMessage('trial_offer.completed'))
        throw new RuntimeException('readback_completion_not_reported');
    if ($before!==""" + snapshot + """) throw new RuntimeException('readback_wrote_effect');""")
    try:
        recovery.check()
    finally:
        recovery.INTEGRATION = original


def check_expired_campaign_recovery():
    # Exercise the actual callback and synthetic Native adapter: the first
    # dispatch is uncertain, then only an authenticated read can reconcile it.
    first = "if (!achbotTrialOfferHandle($db,9002,$update,888)) throw new RuntimeException('confirmation_not_handled');"
    retry = "if (!achbotTrialOfferHandle($db,9002,$update,888)) throw new RuntimeException('retry_not_handled');"
    original = recovery.INTEGRATION
    assert original.count(first) == original.count(retry) == 1
    recovery.INTEGRATION = original.replace(first, """
    $GLOBALS['fixture_lost']=true;
    """ + first + """
    if (end($GLOBALS['alerts'])!==achbotMessage('trial_offer.review'))
        throw new RuntimeException('uncertain_not_reported');
    $before=(int)achbotProviderRow($db,'SELECT COUNT(*) AS n FROM fixture_native_accounts')['n'];
    $db->query("UPDATE discounts SET is_active=0 WHERE id=31");
    $db->query("UPDATE trial_offers SET status='paused',ends_at=1000000000 WHERE id=3");
    $db->query("UPDATE customer_segments SET definition='{\\"kind\\":\\"users\\",\\"ids\\":[9001]}' WHERE id=1");
    $GLOBALS['fixture_lost']=false;
    $bad=substr($data,0,-1).(substr($data,-1)==='0'?'1':'0');
    $forged=updateFor($bad,888,['inline_keyboard'=>[[['text'=>'trial','callback_data'=>$bad]]]]);
    achbotTrialOfferHandle($db,9002,$forged,888);
    if (($GLOBALS['fixture_reads']??0)!==0) throw new RuntimeException('forged_recovery_read');
    array_pop($GLOBALS['alerts']);
    """).replace(retry, retry + """
    if (($GLOBALS['fixture_reads']??0)!==1 ||
        end($GLOBALS['alerts'])!==achbotMessage('trial_offer.completed') ||
        (int)achbotProviderRow($db,'SELECT COUNT(*) AS n FROM fixture_native_accounts')['n']!==$before)
        throw new RuntimeException('expired_campaign_recovery_failed');
    """)
    try:
        recovery.check()
    finally:
        recovery.INTEGRATION = original


if __name__ == '__main__':
    check()
    check_completed_readback()
    check_expired_campaign_recovery()
    print("trial offer entry: PASS")
