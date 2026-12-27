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
try {
    $uid=$a['user']??1001;
    $quote=static fn()=>achbotTrialOfferEntryTransaction($db,static fn()=>achbotTrialOfferSelectLocked($db,$uid,time()));
    $r=match($a['action']) {
        'quote'=>$quote(),
        'campaign'=>achbotTrialOfferCampaignEntry($db,$uid,$a['offer'],$a['campaign']),
        'view'=>achbotTrialOfferEntryView($quote(),$uid,$a['campaign']??0),
        'claim'=>achbotTrialOfferEntryClaim($db,$uid,$a['offer'],$a['campaign'],$a['token']),
        'menu'=>json_decode(achbotMainMenuForContext($db,['isAdmin'=>false,'is_agent'=>0,'freetrial'=>$a['trial']],
            $uid,9001,['testAccount'=>$a['public'],'sellState'=>'on']),true),
        'callback'=>(function() use ($db,$uid,$a) {
            $GLOBALS['events']=[];$GLOBALS['botToken']='123:fixture';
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
                        ["php", "-r", PHP, str(ROOT), str(work / "mysql.sock"), db,
                         json.dumps(dict(action=action, **kwargs))],
                        cwd=ROOT, env=env, capture_output=True, text=True, timeout=30)
                    assert result.returncode == 0, result.stderr
                    assert not result.stderr, result.stderr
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
                            '{"routes":["standard"],"stack":false,"segments":[3]}','amount',10,0,20,-1)""")
                assert call('quote')['offer_id'] == 2
                assert call('quote', user=9002)['offer_id'] == 1
                assert call('quote', user=9001) is None
                assert 'unavailable' in call('campaign', user=9002, offer=1, campaign=1)['error']
                assert 'unavailable' in call('campaign', offer=1, campaign=1)['error']
                quote = call('campaign', offer=2, campaign=1)
                assert quote['volume_bytes'] == 2147483648
                body, keyboard = call('view')
                keyboard = json.loads(keyboard)
                assert '2' in body and '2 ساعت' in body
                assert len(keyboard['inline_keyboard'][0][0]['callback_data'].encode()) <= 64
                body_a, _ = call('view', user=9002)
                assert '500' in body_a and '12 ساعت' in body_a and '&lt;offer&gt;' in body_a
                def callbacks(menu):
                    return [b['callback_data'] for row in menu['inline_keyboard'] for b in row if 'callback_data' in b]
                assert 'trialOffer' in callbacks(call('menu', user=9002, trial='used', public='off'))
                assert 'trialOffer' not in callbacks(call('menu', user=9001, trial='used', public='off'))
                assert 'getTestAccount' in callbacks(call('menu', user=9001, trial='not_used', public='on'))
                event = call('callback', data='toE_2_1')
                assert event[0] and event[1][1][0] == 'send'
                assert call('callback', data='toE_2_1', chat=9002)[1] == []
                assert call('callback', data='toE_2_1', bot=456)[1] == []
                campaign_token = event[1][1][2]['inline_keyboard'][0][0]['callback_data'].split('_')[-1]
                direct_token = keyboard['inline_keyboard'][0][0]['callback_data'].split('_')[-1]
                assert 'terms_changed' in call('claim', user=9002, offer=2, campaign=0, token=direct_token)['error']
                sql("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[9002]}',revision=REPEAT('5',32) WHERE id=2")
                assert 'terms_changed' in call('claim', offer=2, campaign=0, token=direct_token)['error']
                sql("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[1001]}',revision=REPEAT('2',32) WHERE id=2")
                sql("UPDATE discounts SET is_active=0 WHERE id=1")
                assert 'campaign_unavailable' in call('claim', offer=2, campaign=1, token=campaign_token)['error']
                assert sql('SELECT COUNT(*) FROM trial_claims') == '0'
                sql("UPDATE discounts SET is_active=1 WHERE id=1")
                sql("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[9002]}',revision=REPEAT('4',32) WHERE id=3")
                assert 'campaign_unavailable' in call('claim', offer=2, campaign=1, token=campaign_token)['error']
                sql("UPDATE customer_segments SET definition='{\"kind\":\"users\",\"ids\":[1001]}',revision=REPEAT('3',32) WHERE id=3")
                with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
                    tasks = [(0, direct_token), (1, campaign_token)]
                    results = list(pool.map(lambda pair: call('claim', offer=2, campaign=pair[0], token=pair[1]), tasks))
                assert all('created' in r for r in results), results
                assert sorted(r['created'] for r in results) == [False, True], results
                assert results[0]['claim']['id'] == results[1]['claim']['id']
                sql("UPDATE trial_offers SET volume_bytes=1073741824,revision=REPEAT('c',32) WHERE id=2")
                assert 'terms_changed' in call('claim', offer=2, campaign=0, token=direct_token)['error']
                sql("UPDATE trial_offers SET status='paused' WHERE id=2")
                fallback = call('quote')
                assert 'pending' in fallback['error'], fallback
                sql("UPDATE server_plans SET active=0 WHERE id=7")
                assert 'plan_unavailable' in call('quote', user=9002)['error']
                assert sql('SELECT COUNT(*) FROM trial_claims') == '1'
        finally:
            tempfile.tempdir = previous
    print("trial offer entry: PASS")


if __name__ == '__main__':
    check()
