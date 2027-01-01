#!/usr/bin/env python3
"""Six synthetic minutes. Run the coordinator and dispatch SQL on a private socket.
The fixture advances both clocks instead of sleeping. Provider latency and throttle
are inputs, never production estimates. Financial effects have a separate fixture.
"""
import argparse
import json
import shutil
import subprocess
from pathlib import Path

import database_fixture as db
import test_post_v9_cron_runner as cron

ROOT = Path(__file__).resolve().parents[1]
DB = db.NAMES[1]
CLOCK = r'''<?php
$clock=getenv('FIXTURE_CLOCK');
$ms=(int)file_get_contents($clock);
function fixtureTick(): int {return $GLOBALS['ms']*1000000;}
function advance(int $ms): void {
    $GLOBALS['ms']+=$ms;
    if (isset($GLOBALS['connection'])) $GLOBALS['connection']->query('SET timestamp='.(1800000000+$GLOBALS['ms']/1000));
    file_put_contents($GLOBALS['clock'],(string)$GLOBALS['ms']);
}
function traceEvent(string $kind,int $id=0,int $uid=0): void {
    file_put_contents($GLOBALS['clock'].'.log',json_encode([$GLOBALS['ms'],$kind,$id,$uid])."\n",FILE_APPEND);
}
'''
CONFIG = r'''<?php
require_once __DIR__.'/messages/loader.php';
$connection=new mysqli('localhost','root','',getenv('FIXTURE_DB'),0,getenv('FIXTURE_SOCKET'));
$connection->set_charset('utf8mb4');
$botUsername='fixture';$admin=9001;
advance(0);
function achbotNotifyAdmins(...$ignored) {}
function bot($method,$payload) {
    static $count=0;
    $id=$GLOBALS['achbotTelegramDiagnosticContext']['broadcast_id']??0;
    $uid=$payload['chat_id'];
    $off=(json_decode($payload['link_preview_options']??'{}',true)['is_disabled']??false)===true;
    $mode=getenv('FIXTURE_THROTTLE');
    advance(150);
    if ($id===8 && ($mode==='force'||($mode==='url'&&!$off)) && ++$count%11===0) {
        traceEvent('429',$id,$uid);
        return (object)['ok'=>false,'error_code'=>429,'description'=>'Too Many Requests','parameters'=>(object)['retry_after'=>3]];
    }
    traceEvent($id?'ack':'action',$id,$uid);
    return (object)['ok'=>true,'result'=>$id?(object)['chat'=>(object)['id'=>$uid],'message_id'=>$uid*10+$id]:true];
}
function deleteOne($uid,$mid){return bot('deleteMessage',['chat_id'=>$uid,'message_id'=>$mid]);}
'''


def stage(root):
    entry, _ = cron.setup(root)
    # Keep the actual process and lock protocol. Stand-ins only observe the
    # non-bulk boundaries and supply their controlled durations.
    for p in (ROOT/'src').iterdir():
        if p.is_dir():
            for src in p.rglob('*.php'):
                dst = root/src.relative_to(ROOT)
                if dst.exists() and p.name != 'Jobs':
                    continue
                dst.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(src, dst)
    for path in ['src/Broadcast/HistoryCleanup.php','src/Storage/Maintenance.php']:
        f=root/path
        f.write_text(f.read_text().replace(",'yes');", ",'yes',FILE_APPEND);").replace(',"yes");', ',"yes",FILE_APPEND);'))
    (root/'clock.php').write_text(CLOCK)
    (root/'config.php').write_text(CONFIG)
    for name in ['gift2all.php','rewardReport.php']:
        (root/'settings'/name).write_text("<?php require dirname(__DIR__).'/clock.php'; advance(400);")
    (root/'src/Notifications/Warnings.php').write_text("<?php traceEvent('services'); advance((int)getenv('FIXTURE_SERVICES'));")
    for p in [entry,root/'settings/CronExecution.php',*(root/'src/Jobs').glob('*.php')]:
        text=p.read_text().replace('hrtime(true)','fixtureTick()').replace('usleep($sleepUs)','advance(intdiv($sleepUs,1000))')
        text=text.replace('usleep($wait)','advance((int)ceil($wait/1000))')
        if p == entry:
            text=text.replace('<?php',"<?php require_once dirname(__DIR__).'/clock.php';",1)
        p.write_text(text)
    return entry


def measure(mode, actions):
    with db.owned_database(databases=(DB,)) as (work,env):
        def sql(q):
            return db.sql(work,env,q,DB).strip()
        root=work/'bot'
        root.mkdir()
        entry=stage(root)
        clock=work/'clock'
        trace=work/'trace'
        env.update(ACHBOT_CRON_LOCK_DIR=str(work/'locks'), ACHBOT_TEST_ONLY_TRACE=str(trace),
                   FIXTURE_CLOCK=str(clock), FIXTURE_DB=DB, FIXTURE_SOCKET=str(work/'mysql.sock'),
                   FIXTURE_THROTTLE=mode)
        sql("INSERT INTO users(userid,name,username,wallet,date,isAdmin,first_start) SELECT 20000+seq,'Fixture','fixture',0,1700000000,0,'sent' FROM seq_1_to_1500;"
            "INSERT INTO send_list(id,type,state,text,text_html) VALUES "
            "(8,'text',1,'url','https://example.test'),(9,'text',1,'plain','plain'),(10,'text',1,'html','<b>html</b>')")
        if actions:
            sql("INSERT INTO send_list(id,type,state,text_html) VALUES(7,'text',3,'done');"
                "INSERT INTO bc_messages(broadcast_id,userid,message_id) SELECT 7,userid,userid+10 FROM users;"
                "INSERT INTO bc_jobs(id,broadcast_id,action,state) VALUES(18,7,'delete',1)")
        end=0
        starts=[]
        for tick,seconds in enumerate([20,34,45,26,41,36]):
            start=tick*60000
            if end>start:
                continue  # model the nonblocking lock, also exercised by the real overlap test
            starts.append(start)
            clock.write_text(str(start))
            env['FIXTURE_SERVICES']=str(seconds*1000)
            run=subprocess.run(['php',entry],cwd=root,env=env,capture_output=True,text=True,timeout=45)
            assert not run.returncode and not any(x in run.stderr for x in ('Fatal','Warning','worker_failed','cleanup_deferred')),run.stderr
            end=int(clock.read_text())
        events=[json.loads(x) for x in (work/'clock.log').read_text().splitlines()]
        assert len(starts)==6 and end<=360000, (starts,end)
        times=[[t for t,k,n,_ in events if n==i and k=='ack' and t<360000] for i in [8,9,10]]
        assert all(times) and all(x[0]<60000 for x in times),times
        assert sum(k=='action' for _,k,_,_ in events)>0 if actions else all(k!='action' for _,k,_,_ in events)
        assert not sql("SELECT * FROM broadcast_recipients WHERE delivery_state IN ('unknown','sending') LIMIT 1")
        assert any(e[1]=='429' for e in events)==(mode=='force')
        acks=[(n,uid) for _,k,n,uid in events if k=='ack']
        assert len(set(acks))==len(acks)==int(sql('SELECT COUNT(*) FROM bc_messages WHERE broadcast_id>=8'))
        assert all((work/f'trace.{name}').read_text()=='yes'*len(starts) for name in ['cleanup-ran','storage-ran'])
        for i,(t,k,_,_) in enumerate(events):
            if k=='429':
                assert all(t2-t>=3000 for t2,k2,_,_ in events[i+1:] if k2!='services')
        delay=[(e[0]-s)/1000 for e,s in zip((e for e in events if e[1]=='services'),starts,strict=True)]
        # Ready until transport starts (clock immediately before the fake
        # 150 ms call). Include the idle end of the window. A shared 429
        # excludes its minimum server wait from every backlogged queue.
        waits=[]
        for queue in (8,9,10):
            since=longest=0
            for t,kind,dispatch,_ in events:
                if t>=360000:
                    break
                if kind=='429' or kind=='ack' and dispatch==queue:
                    longest=max(longest,t-(150 if dispatch==queue else 0)-since)
                    since=t+(3000 if kind=='429' else 0)
            waits.append(max(longest,360000-since)/1000)
        return dict(ready_wait=waits,mode=mode,actions=sum(e[1]=='action' for e in events),
                    ack=list(map(len,times)), first=[x[0]/1000 if x else None for x in times],
                    gap=[max(b-a for a,b in zip([0]+x,x+[360000]))/1000 for x in times],
                    rate=sum(e[1]=='429' for e in events), skipped=6-len(starts),
                    unknown=int(sql("SELECT COUNT(*) FROM broadcast_recipients WHERE delivery_state='unknown'")),
                    maintenance=len(starts), lateness=delay, end=end/1000)


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--run-disposable',action='store_true',required=True)
    parser.add_argument('--report',type=Path)
    args=parser.parse_args()
    measurements=[]
    for case in [('url',False),('force',False),('none',True)]:
        measurements.append(measure(*case))
    report=dict(complete=True, cases=len(measurements), measurements=measurements,
                scenarios=['preview_disabled','repeated_flood_control','competing_actions'])
    if args.report:
        args.report.write_text(json.dumps(report)+'\n')
    print(json.dumps(report))
