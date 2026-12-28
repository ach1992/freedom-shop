#!/usr/bin/env python3
"""Exact adjacent trial-schema transition in private, socket-only databases."""
import hashlib
import json
from pathlib import Path
import subprocess
import tempfile

import database_fixture as owned

ROOT = Path(__file__).resolve().parents[1]
TAG = 'v0.20.0'
TABLES = ('trial_offer_guard', 'trial_offers', 'trial_offer_rounds', 'trial_claims')
PHP = r'''
mysqli_report($argv[4]==='strict' ? MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT : MYSQLI_REPORT_OFF);
$db=new mysqli('localhost','root','',$argv[2],0,$argv[1]);
$db->set_charset('utf8mb4');
if ($argv[5]==='updater_apply') {
    $root=dirname(dirname($argv[3]));
    require $argv[6].'/src/Updater/Package.php';
    require $argv[6].'/src/Updater/Migration.php';
    $m=new AchBot\Updater\Migration($root,[
        'files'=>['update/migration.php'=>['sha256'=>hash_file('sha256',$argv[3])]]]);
    try { $m->apply($db); echo 'applied'; }
    catch (Throwable $e) { echo 'rejected:'.$e->getMessage(); }
    exit;
}
$m=require $argv[3];
if ($argv[5]==='inspect') { echo ($m['inspect'])($db); exit; }
try { ($m['apply'])($db); echo 'applied'; }
catch (Throwable $e) { echo 'rejected:'.$e->getMessage(); }
'''


def run_mode(baseline, mode):
    with owned.owned_database(baseline, databases=owned.NAMES,
                              seed_sql=owned.seed_at_revision(TAG)) as (work, env):
        historical = owned.trial_migration_fixture(work)
        old, fresh = owned.NAMES
        owned.restore_empty_fixture(work, env, fresh)

        def sql(statement, db=old):
            return owned.sql_command(work, env, statement, db).strip()

        def migration(action, db=old):
            result = subprocess.run(
                ['php', '-r', PHP, str(work/'mysql.sock'), db,
                 str(historical), mode, action, str(ROOT)],
                env=env, capture_output=True, text=True, timeout=30, check=True)
            assert not result.stderr, result.stderr
            return result.stdout

        sql("""UPDATE users SET freetrial='used',wallet=12345 WHERE userid=1001;
            INSERT INTO service_effects
            (source_kind,source_ref,actor_userid,ordinal,operation_id,target_server_id,
             target_key,endpoint_sha256,plan_id,remote_username,requested_expire,
             requested_bytes,request_sha256,state)
            VALUES ('trial','trial:1001',1001,1,REPEAT('a',32),1,'fixture',
                    REPEAT('b',64),1,'fixture-user',1800000000,524288000,
                    REPEAT('c',64),'completed')""")
        originals = {}
        for table in ('users', 'service_effects', 'setting', 'pays', 'payment_attempts'):
            columns = owned.surviving_table_columns(work, env, old, table, set())
            originals[table] = (columns, owned.table_value_projection(work, env, old, table, columns))

        dump = subprocess.run(
            ['mariadb-dump', '--no-defaults', '--protocol=SOCKET',
             '--socket='+str(work/'mysql.sock'), '-uroot', '--single-transaction',
             '--skip-lock-tables', old],
            env=env, capture_output=True, check=True, timeout=30).stdout
        assert migration('inspect') == 'before'
        assert migration('updater_apply') == 'applied'
        assert migration('inspect') == 'after'
        assert migration('updater_apply') == 'rejected:migration_before_state_unproven'
        assert migration('apply') == 'applied'
        assert migration('inspect') == 'after'
        assert migration('inspect', fresh) == 'after'
        for table, (columns, values) in originals.items():
            assert owned.table_value_projection(work, env, old, table, columns) == values, table

        # Compare every upgraded table against a fresh install.
        names = sql("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME").splitlines()
        assert names == sql("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME", fresh).splitlines()
        for table in names:
            upgraded = owned.normalized_create_table(sql('SHOW CREATE TABLE `'+table+'`'))
            canonical = owned.normalized_create_table(sql('SHOW CREATE TABLE `'+table+'`', fresh))
            assert upgraded == canonical, table
        assert sql('SELECT id FROM trial_offer_guard') == '1'
        assert sql("SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trial_claims' AND COLUMN_NAME='dispatch_failed'") == 'tinyint(1)\tNO\t0'
        sql('ALTER TABLE trial_claims DROP CONSTRAINT ck_trial_claim_dispatch_failed', fresh)
        assert migration('inspect', fresh) == 'incompatible'
        assert migration('apply', fresh).startswith('rejected:')

        sql("""INSERT INTO trial_offers
            (id,name,group_id,plan_id,server_id,volume_bytes,duration_seconds,eligibility,revision)
            VALUES (1,'fixture',1,1,1,524288000,3600,'both',REPEAT('a',32));
            INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES (1,1,9001);
            INSERT INTO trial_claims(offer_id,round_no,user_row_id,userid,snapshot)
            VALUES (1,1,1,1001,'{}')""")
        assert sql('SELECT dispatch_failed FROM trial_claims') == '0'
        assert migration('inspect') == 'after'
        assert migration('apply') == 'applied'
        assert sql('SELECT COUNT(*) FROM trial_claims') == '1'
        for bad in (
            "INSERT INTO trial_claims(offer_id,round_no,user_row_id,userid,snapshot) VALUES (1,1,1,1001,'{}')",
            "INSERT INTO trial_claims(offer_id,round_no,user_row_id,userid,snapshot) VALUES (1,2,1,1002,'{}')",
            "UPDATE trial_claims SET dispatch_failed=2",
        ):
            try:
                sql(bad)
            except RuntimeError:
                pass
            else:
                raise AssertionError('invalid claim accepted: '+bad)
        sql('UPDATE trial_claims SET dispatch_failed=1')
        assert sql('SELECT dispatch_failed FROM trial_claims') == '1'

        # Corrupt or interrupted DDL must never be replayed as a fresh upgrade.
        sql('DELETE FROM trial_offer_guard')
        assert migration('inspect') == 'incompatible'
        assert migration('apply').startswith('rejected:')
        assert sql('SELECT COUNT(*) FROM trial_claims') == '1'
        sql('INSERT INTO trial_offer_guard(id) VALUES (1)')
        sql('UPDATE trial_offers SET current_round=2')
        assert migration('inspect') == 'incompatible'
        assert migration('apply').startswith('rejected:')
        sql('UPDATE trial_offers SET current_round=1')
        sql('DROP TABLE trial_interactions')
        assert migration('inspect') == 'partial'
        assert migration('apply').startswith('rejected:')

        # Restore the pre-migration snapshot only to the owned fixture.
        owned.sql(work, env, 'DROP DATABASE '+old+'; CREATE DATABASE '+old+
                  ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
        subprocess.run(['mariadb', '--no-defaults', '--protocol=SOCKET',
                        '--socket='+str(work/'mysql.sock'), '-uroot', old],
                       input=dump, env=env, capture_output=True, check=True, timeout=30)
        assert migration('inspect') == 'before'
        for table, (columns, values) in originals.items():
            assert owned.table_value_projection(work, env, old, table, columns) == values, table


def run():
    transition = json.loads(subprocess.check_output(['git','show','v0.21.0:update/transition.json'],cwd=ROOT))
    baseline_bytes = subprocess.check_output(
        ['git', 'show', TAG+':database/current-schema.sql'], cwd=ROOT)
    assert transition == {
        'predecessor': TAG,
        'predecessor_schema_sha256': hashlib.sha256(baseline_bytes).hexdigest(),
        'migration': 'update/migration.php',
        'rollback_compatible': False,
    }
    with tempfile.TemporaryDirectory(prefix='trial-', dir='/tmp') as temp:
        baseline = Path(temp)/'stable.sql'
        baseline.write_bytes(baseline_bytes)
        previous = tempfile.tempdir
        tempfile.tempdir = temp
        try:
            for mode in ('strict', 'off'):
                run_mode(baseline, mode)
        finally:
            tempfile.tempdir = previous
    return {'status': 'PASS', 'checks': [
        'exact_adjacent_tag_and_digest', 'strict_and_nonthrowing',
        'fresh_schema_parity', 'repeat_safe_and_existing_evidence_preserved',
        'claim_constraints', 'partial_and_incompatible_rejected', 'snapshot_restore']}


if __name__ == '__main__':
    print(json.dumps(run()))
