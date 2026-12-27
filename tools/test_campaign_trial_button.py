#!/usr/bin/env python3
"""Synthetic, private-socket coverage for campaign trial button evidence."""
import subprocess
import database_fixture as owned

def verify_campaign_trial_button():
    with owned.owned_database(databases=(owned.NAMES[1],)) as (work, env):
        for fixture in ('campaign_trial_button.php', 'campaign_trial_composer_routes.php', 'campaign_trial_routes.php',
                        'campaign_trial_public_reservation.php'):
            result = subprocess.run(
                ['php', '-d', 'allow_url_fopen=0', '-d',
                 'disable_functions=curl_exec,fsockopen,pfsockopen,stream_socket_client,mail,exec,shell_exec,system,passthru,popen,proc_open',
                 str(owned.ROOT/'tools/fixtures'/fixture), str(work/'mysql.sock'), owned.NAMES[1]],
                env=env, text=True, capture_output=True, timeout=45,
            )
            expected = ('achbot_trial_entry user_id=1001 class=DomainException '
                        'reason=trial_campaign_unavailable\n') if fixture == 'campaign_trial_routes.php' else ''
            log = work/'public-trial-test.log'
            assert result.returncode == 0 and result.stdout == 'PASS\n' and result.stderr == expected, (
                fixture, result.stdout, result.stderr, log.read_text() if log.exists() else '')

if __name__ == '__main__':
    verify_campaign_trial_button()
    print('campaign trial button: PASS')
