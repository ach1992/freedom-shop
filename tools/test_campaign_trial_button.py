#!/usr/bin/env python3
"""Synthetic, private-socket coverage for campaign trial button evidence."""
import subprocess
import database_fixture as owned

def verify_campaign_trial_button():
    with owned.owned_database(databases=(owned.NAMES[1],)) as (work, env):
        for fixture in ('campaign_trial_button.php', 'campaign_trial_routes.php'):
            result = subprocess.run(
                ['php', '-d', 'allow_url_fopen=0', '-d',
                 'disable_functions=curl_exec,fsockopen,pfsockopen,stream_socket_client,mail,exec,shell_exec,system,passthru,popen,proc_open',
                 str(owned.ROOT/'tools/fixtures'/fixture), str(work/'mysql.sock'), owned.NAMES[1]],
                env=env, text=True, capture_output=True, timeout=45,
            )
            assert result.returncode == 0 and result.stdout == 'PASS\n' and not result.stderr, (result.stdout, result.stderr)

if __name__ == '__main__':
    verify_campaign_trial_button()
    print('campaign trial button: PASS')
