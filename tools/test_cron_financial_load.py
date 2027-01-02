#!/usr/bin/env python3
"""Synthetic coordinator → broadcast, SMS settlement, automatic renewal and deletion.

The installation bootstrap and Telegram are fixtures. The four real CLI
jobs run in order on one socket-only database with local payment and Native
peers. Tick time advances in MariaDB, without forcing financial transitions.
"""
from __future__ import annotations

import argparse
import json
import shutil
import subprocess
import threading
import time
from collections import Counter
from datetime import datetime, timezone
from decimal import Decimal
from pathlib import Path

import native_identity_fixture as native
import payment_evidence_fixture as evidence
import provider_storage_fixture as storage
import test_post_v9_delete_recovery as deletion
import test_wallet_first_manual as manual
from operational_report_fixture import with_message_ack

ROOT = Path(__file__).resolve().parents[1]

CONFIG = with_message_ack(r"""<?php
define('ACHBOT_PG_TEST_LOOPBACK',true);
define('ACHBOT_PAYMENT_EVIDENCE_TEST_TRANSPORT',true);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$connection=new mysqli('localhost','root','',getenv('FIXTURE_DB'),0,getenv('FIXTURE_SOCKET'));
$connection->set_charset('utf8mb4');
$connection->query("SET time_zone='+00:00'");
$connection->query('SET timestamp='.(int)getenv('FIXTURE_TICK'));
$botState=json_decode($connection->query("SELECT value FROM setting WHERE type='BOT_STATES'")->fetch_row()[0],
    true,32,JSON_THROW_ON_ERROR);
$admin=9001;$botUsername='fixture_bot';$botUrl='https://fixture.invalid';
$telegramWebhookSecret='fixture-webhook-secret-32-bytes-123456';
require_once __DIR__.'/settings/jdf.php';
require_once __DIR__.'/src/Purchase/Core.php';
require_once __DIR__.'/src/Finance/ApiPayments.php';
function achbotSupportsPanel($type) {return $type==='pasarguard';}
function sendDatabaseBackup($channel) {throw new LogicException('unexpected_dump');}
function achbotNotifyAdmins(...$args) {return [];}
function sendMessage($text,$keys=null,$mode=null,$uid=null,...$args) {return fixtureMessageAck($uid);}
function sendPhoto($file,$caption=null,$keys=null,$mode=null,$uid=null) {return fixtureMessageAck($uid,222);}
function editText($mid,$text,$keys=null,$mode=null,$uid=null) {return fixtureMessageAck($uid,$mid);}
function editKeys($keys,$mid,$uid=null) {return fixtureMessageAck($uid,$mid);}
function bot($method,$payload) {
    $ctx=$GLOBALS['achbotTelegramDiagnosticContext']??[];
    $uid=(int)$payload['chat_id'];
    if (isset($ctx['broadcast_id'])) {
        $id=(int)$ctx['broadcast_id'];
        if ($method!=='sendMessage') throw new LogicException('unexpected_method');
        $tick=$GLOBALS['connection']->query('SELECT UNIX_TIMESTAMP()')->fetch_row()[0];
        file_put_contents(getenv('FIXTURE_TRACE'),"$tick $id $uid\n",FILE_APPEND|LOCK_EX);
        if ($id===8 && $uid===1001 && !file_exists(__DIR__.'/throttled')) {
            touch(__DIR__.'/throttled');
            return (object)['ok'=>false,'error_code'=>429,'description'=>'Too Many Requests',
                'parameters'=>(object)['retry_after'=>61]];
        }
        if ($id===9 && $uid===9002) return null; // no ACK, never automatically replay
        return fixtureMessageAck($uid,10000+$id);
    }
    return fixtureMessageAck($uid,$payload['message_id']??null);
}
""")


def prepare_payment(sql, run, server):
    """Issue and admit a bank transfer. Only Cron sees the matching SMS."""
    work = run.fixture_work
    driver = work / 'receipt.php'
    driver.write_text(manual.PHP)
    sql("INSERT INTO pays(hash_id,user_id,type,price,request_date,state) VALUES "
        "('fixture-load',1001,'INCREASE_WALLET',15000,UNIX_TIMESTAMP()-60,'pending')")
    pid = int(sql("SELECT id FROM pays WHERE hash_id='fixture-load'"))

    def invoke(op, **fields):
        command = dict(op=op, pay_id=pid, method='bank_transfer', api=True,
                       base=f'http://127.0.0.1:{server.server_port}', **fields)
        result = subprocess.run(['php', str(driver), str(ROOT / 'src/Finance/PaymentEvidence.php'),
                                 str(run.fixture_socket), native.DB, json.dumps(command), 'strict'],
                                cwd=work, env=run.fixture_env, text=True, capture_output=True, timeout=25)
        assert result.returncode == 0, result.stderr
        response = json.loads(result.stdout)
        assert response['ok'], response
        return response['result']

    invoice = invoke('issue')
    assert invoke('admit', file='synthetic-photo')
    now = datetime.now(timezone.utc)
    amount = Decimal(invoice['amount'])
    assert amount == int(amount)
    server.messages['102'] = dict(id=102, public_uid='UID102', provider='BANK_FIXTURE',
        provider_sms_id='sms102', sender='BANK', mobile_source='phone', bank_key='fixture',
        rule_id=7, amount=int(amount), display_unit='toman', status='ready',
        sms_date=now.strftime('%Y-%m-%d'), sms_time=now.strftime('%H:%M:%S'),
        created_at=now.strftime('%Y-%m-%d %H:%M:%S'))
    sql(f"UPDATE payment_attempts SET evidence_next_check_at=NOW()-INTERVAL 1 MINUTE WHERE pay_row_id={pid}")
    assert sql("SELECT COUNT(*) FROM wallet_entries WHERE source_kind='payment_credit'") == '0'


def prepare_orders(sql, renewal, epoch, expired, endpoint):
    deletion.setup(sql, sql("SELECT panel_url FROM server_config WHERE id=2"), epoch)
    renewal.user['used_traffic'] = renewal.user['data_limit'] - 1024
    sql("UPDATE orders_list SET date=1700000000,autoRenew='on',"
        "auto_renew_since_us=1700000000000000,auto_renew_start_known=1 WHERE id=41")
    # Separate physical target to be removed only while deletion is enabled.
    expired.user.update(username='ended', note='achbot:v1:'+'c'*32, status='expired',
                        expire='2025-01-01T00:00:00Z')
    sql(storage.connection(3, 2, endpoint))
    sql("""INSERT INTO server_info(id,title,ucount,remark,flag,active,state)
           VALUES (3,'Expired fixture','10','endedfixture','',1,1);
           INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,
             price,descr,active,date,provider_group_ids)
           VALUES (9,1,3,'Expired',2592000,2147483648,100,'fixture',1,'fixture','[2,5]');
           INSERT INTO orders_list(id,userid,token,fileid,server_id,remark,uuid,expire_date,
             link,amount,status,date,notif)
           VALUES (42,9002,'fixture-ended',9,3,'ended','fixture-ended-uuid',1735689600,
             '[]',100,1,1700000000,UNIX_TIMESTAMP()-1)""")
    sql(storage.identity(2, 42, 2, endpoint, 17, deletion.CREATED, 'ended', expired.user['note'],
                         dict(group_ids=[2, 5], data_limit=expired.user['data_limit'],
                              expire=1735689600, status='active'), server_id=3, plan_id=9))


def exercise(paused):
    with native.sandbox() as (sql, run, renewal, epoch), native.native_panel(lambda: False) as (expired, url):
        work = run.fixture_work
        app = work / 'app'
        for folder in ('src', 'settings', 'messages'):
            shutil.copytree(ROOT / folder, app / folder)
        (app / 'baseInfo.php').write_text('<?php /* synthetic bootstrap */')
        (app / 'config.php').write_text(CONFIG)
        settings = dict(renewAutoState='on', renewAccountState='on', sellState='on',
                        cartToCartState='on', cartToCartAutoAcceptState='on',
                        cartToCartAutoAcceptTime=5, cartToCartAutoAcceptType=2,
                        rewardChannel='@fixture_report')
        if paused:
            settings['autoDeleteEnabled'] = 'off'
        sql("INSERT INTO setting(type,value) VALUES ('BOT_STATES'," + storage.text(json.dumps(settings)) +
            "),('LAST_BACKUP_TIME',UNIX_TIMESTAMP()+86400);"
            "INSERT INTO send_list(id,type,state,text,text_html) VALUES "
            "(8,'text',1,'https://fixture.invalid','https://fixture.invalid'),"
            "(9,'text',1,'second','second'),(10,'text',1,'third','third')")
        prepare_orders(sql, renewal, epoch, expired, url)
        server = evidence.Server(lambda: sql("SET innodb_lock_wait_timeout=1;"
                                             "UPDATE payment_attempts SET last_checked_at=NOW()"))
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            prepare_payment(sql, run, server)
            trace = work / 'broadcast-wire'
            env = dict(run.fixture_env, FIXTURE_SOCKET=str(run.fixture_socket), FIXTURE_DB=native.DB,
                       ACHBOT_CRON_LOCK_DIR=str(work / 'locks'), FIXTURE_TRACE=str(trace))
            first = int(sql("SELECT UNIX_TIMESTAMP()")) + 1
            command = ['php', 'settings/cronRunner.php']
            # Confront the coordinator with a real overlapping invocation after
            # the peer consumed the SMS, before the original DB credit commits.
            overlaps = []

            def overlap():
                rival = subprocess.run(command, cwd=app, capture_output=True, text=True, timeout=10,
                                       env=dict(env, FIXTURE_TICK=str(first)))
                overlaps.append((rival.returncode, rival.stderr))

            server.after_commit = overlap
            for tick in range(8):
                # Simulate the emergency barrier after the normal SQL
                # deadline has elapsed. Renewal must still finalize.
                if tick == 2:
                    lock, = (work / 'locks').glob('achbot-cron-*.lock')
                    marker = lock.with_suffix('.lock.bulk-wait')
                    marker.touch(mode=0o600, exist_ok=False)
                    marker.write_text(str(time.time_ns() // 1000 + 120000000))
                elif tick == 3:
                    marker.write_text(str(time.time_ns() // 1000 - 1))
                result = subprocess.run(command, cwd=app, timeout=45, capture_output=True, text=True,
                                        env=dict(env, FIXTURE_TICK=str(first + 60 * tick)))
                assert result.returncode == 0, (result.returncode, result.stdout, result.stderr)
                events = [json.loads(line.removeprefix('[AChBot] ')) for line in result.stderr.splitlines()
                          if line.startswith('[AChBot] ')]
                assert [e['checked'] for e in events if e['event'] == 'achbot.finance.evidence_tick'] == [
                    int(tick == 0)], (tick, result.stderr)
                assert len(overlaps) == 1 and overlaps[0][0] == 0 and 'skipping this tick' in overlaps[0][1]
                assert server.consumes == {'102': 1} and len(server.posts) == 1
                assert sql("SELECT COUNT(*) FROM payment_transactions t "
                           "JOIN payment_attempts a ON a.id=t.attempt_id "
                           "JOIN wallet_entries e ON e.id=a.wallet_credit_entry_id "
                           "WHERE t.evidence_state='proven' AND t.evidence_proven_at IS NOT NULL "
                           "AND e.source_kind='payment_credit' AND e.source_ref=CAST(a.pay_row_id AS CHAR) "
                           "AND e.delta_toman=15000 AND e.userid=1001") == '1'
                assert sql("SELECT wallet FROM users WHERE userid=1001") == '64900'
                assert sql("SELECT source_kind,delta_toman FROM wallet_entries WHERE source_kind "
                           "IN ('payment_credit','service_debit') ORDER BY source_kind") == (
                               'payment_credit\t15000\nservice_debit\t-100')
                stage = sql("SELECT o.stage FROM service_operations o JOIN wallet_entries e ON e.id=o.debit_entry_id "
                            "WHERE o.command_kind='automatic_renewal' AND o.subject_order_id=41 "
                            "AND e.userid=1001 AND e.source_kind='service_debit' AND e.source_ref=CAST(o.id AS CHAR)")
                expected_stage = ('dispatching', 'applied', 'completed')[min(tick, 2)]
                assert stage == expected_stage, (tick, stage, result.stderr)
                assert renewal.write_count == min(tick + 1, 2)
                assert expired.write_count == int(not paused) and (expired.user is not None) == paused, (
                    tick, paused, expired.write_count)
                assert sql("SELECT COUNT(*) FROM orders_list WHERE id=42") == str(int(paused))
                if tick == 2:
                    assert marker.exists() and trace.read_text().splitlines() == [f'{first} 8 1001']
                if tick == 3:
                    assert not marker.exists() and lock.exists()
                if tick < 2:
                    # t+60 is still inside the authoritative 61-second wait.
                    assert trace.read_text().splitlines() == [f'{first} 8 1001']
                    assert sql("SELECT delivery_state,error_code FROM broadcast_recipients") == 'deferred\t429'
                    assert sql("SET time_zone='+00:00'; SELECT UNIX_TIMESTAMP(updated_at)>=" + str(first + 61) +
                               " FROM send_list WHERE id=8") == '1'

            writes = [(verb, path) for verb, path, _ in renewal.trace if verb != 'GET']
            assert writes == [('POST', '/api/user/by-id/17/reset'), ('PUT', '/api/user/by-id/17')], writes
            assert renewal.user['used_traffic'] == 0 and renewal.user['data_limit'] == 2147483648
            intent = json.loads(sql("SELECT intent_payload FROM service_mutations WHERE phase='completed' AND audit_id IS NOT NULL"))
            expiry = int(datetime.fromisoformat(renewal.user['expire'].replace('Z', '+00:00')).timestamp())
            assert expiry == intent['target']['expire'] == intent['anchor'] + 30 * 86400
            assert sql("SELECT expire_date FROM orders_list WHERE id=41") == str(expiry)
            assert sql("SELECT COUNT(*) FROM service_operations WHERE successful_at_us IS NOT NULL") == '1'
            assert sql("SELECT status,notif,autoRenew FROM orders_list WHERE id=41") == '1\t0\ton'
            assert sql("SELECT state,attempt_count FROM payment_delivery_intents") == 'acknowledged\t1'
            assert sql("SELECT COUNT(*) FROM payment_followup_intents WHERE stage='auto_renewal_report' "
                       "AND state='acknowledged' AND attempt_count=1") == '2'
            assert sql("SELECT COUNT(*) FROM payment_followup_intents WHERE stage='operational_report'") == (
                '0' if paused else '2')
            attempts = [tuple(map(int, row.split())) for row in trace.read_text().splitlines()]
            # Any ready order is acceptable after cooldown. Only the confirmed
            # rejection may appear twice, including across fresh PHP processes.
            expected = Counter((job, uid) for job in (8, 9, 10) for uid in (1001, 9001, 9002))
            expected[8, 1001] += 1
            assert Counter((job, uid) for _, job, uid in attempts) == expected, attempts
            assert all(stamp >= first + 61 for stamp, _, _ in attempts[1:])
            assert sql("SELECT COUNT(*) FROM send_list WHERE state=3") == '3'
            assert sql("SELECT COUNT(*) FROM bc_messages WHERE message_id>0") == '8'
            assert sql("SELECT broadcast_id,userid FROM broadcast_recipients WHERE delivery_state='unknown'") == '9\t9002'
        finally:
            server.shutdown()
            server.server_close()
            thread.join(timeout=5)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--run-disposable', required=True, action='store_true')
    parser.add_argument('--report', type=Path)
    args = parser.parse_args()
    scenarios = []
    for paused in (False, True):
        exercise(paused)
        scenarios.append('sms_credit_and_renewal_under_429_deletion_' + ('paused' if paused else 'enabled'))
    report = dict(complete=True, cases=len(scenarios), owned_socket_mariadb=True,
                  live_mutations=0, scenarios=scenarios, ticks_per_mode=8)
    if args.report:
        args.report.write_text(json.dumps(report, indent=2) + '\n')
    print(json.dumps(report))
