<?php
/** Shared durable checkpoints for the two broadcast queues under the Cron lease. */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../Broadcast/Storage.php';

function safeClose($stmt) {
    if ($stmt) { try { $stmt->close(); } catch (Throwable $error) {} }
}

/** Last resort when even the guarded SQL retry failed after a 429.
 * Under the inherited exclusive lease only. No recipient or job data.
 * Absolute Unix microseconds survive child exit and host restart. */
function achbotBulkSaveEmergencyWait(int $seconds): void {
    if (!defined('ACHBOT_BULK_WAIT_FILE')) throw new RuntimeException('bulk_wait_path_missing');
    $path=ACHBOT_BULK_WAIT_FILE;
    $tmp=$path.'.'.bin2hex(random_bytes(8));
    $value=(string)((int)ceil(microtime(true)*1000000)+$seconds*1000000);
    $old=umask(0077);
    try {$file=@fopen($tmp,'xb');}
    finally {umask($old);}
    if (!$file) throw new RuntimeException('bulk_wait_create_failed');
    try {
        if (fwrite($file,$value)!==strlen($value) || !fsync($file) || !rename($tmp,$path))
            throw new RuntimeException('bulk_wait_write_failed');
    } finally {
        fclose($file);
        if (is_file($tmp)) @unlink($tmp);
    }
}

function achbotBulkEmergencyWaitUs(): int {
    if (!defined('ACHBOT_BULK_WAIT_FILE')) return 0;
    $path=ACHBOT_BULK_WAIT_FILE;
    clearstatcache(true,$path);
    $stat=@lstat($path);
    if (!$stat) return 0;
    if (($stat['mode']&0170077)!==0100000 || $stat['nlink']!==1 ||
        !preg_match('/\A[1-9][0-9]{0,17}\z/D',(string)@file_get_contents($path,false,null,0,19),$match))
        throw new RuntimeException('bulk_wait_unverified');
    $left=(int)$match[0]-(int)floor(microtime(true)*1000000);
    if ($left<=0 && !@unlink($path)) error_log('achbot_bulk_expired_wait_cleanup_failed');
    return max(0,$left);
}

/** Use the DB clock for both the durable due time and the wait. A
 * transport-local failure is scoped to its dispatch. A Telegram flood
 * response pauses both bulk lanes, including when its source is cancelled.
 * Future checkpoints survive history pruning or failed recipient
 * resolution. Only a proven local failure exempts a future checkpoint.
 * Interactive traffic never takes this lease or sleeps on this query. */
function achbotBulkCooldownUs(mysqli $db): int {
    $row=achbotProviderRow($db,"SELECT TIMESTAMPDIFF(MICROSECOND,NOW(6),MAX(due)) AS wait_us FROM (
        SELECT MAX(s.updated_at) AS due FROM send_list s
        WHERE s.state IN (1,4) AND s.updated_at>NOW(6) AND NOT EXISTS (
            SELECT 1 FROM broadcast_recipients r WHERE r.broadcast_id=s.id
            AND r.user_row_id=s.`offset` AND r.delivery_state='deferred' AND r.error_code IS NULL)
        UNION ALL
        SELECT MAX(updated_at) FROM bc_jobs WHERE state IN (1,4) AND updated_at>NOW(6)
    ) cooldowns");
    return max(achbotBulkEmergencyWaitUs(),(int)$row['wait_us']);
}

/** Take a bounded snapshot of identities, never cached authorization.
 * Oldest ready time wins, including a newly admitted job's original
 * creation time. Keep earlier occurrences and campaign stages in order.
 * Reclaim interrupted work first under the same exclusive lease. */
function achbotReadyBroadcasts(mysqli $db,int $limit): array {
    $q=achbotBroadcastQuery($db,"SELECT s.id,s.`offset` FROM send_list s
        LEFT JOIN broadcast_automations a ON a.id=s.automation_id
        WHERE s.state IN (1,2) AND (s.type='forwardall' OR s.text_html IS NOT NULL)
        AND (s.state=2 OR s.updated_at IS NULL OR s.updated_at<=NOW())
        AND (s.automation_id IS NULL OR NOT EXISTS (
            SELECT 1 FROM send_list p JOIN broadcast_automations b ON b.id=p.automation_id
            WHERE p.state IN (1,2) AND p.id<s.id AND
                (p.automation_id=s.automation_id OR b.campaign_id=a.campaign_id)))
        ORDER BY s.state DESC,COALESCE(s.updated_at,s.created_at),s.id LIMIT ?",[$limit]);
    return $q->fetch_all(MYSQLI_ASSOC);
}

/** Keep message actions FIFO on the same original. Historical raw edits
 * have no executable body and cannot become a dependency. */
function achbotNextMessageAction(mysqli $db): ?array {
    $q=achbotBroadcastQuery($db,"SELECT j.id,j.`offset` FROM bc_jobs j
        JOIN send_list s ON s.id=j.broadcast_id AND s.state=3
        WHERE j.state IN (1,2) AND (j.state=2 OR j.updated_at IS NULL OR j.updated_at<=NOW())
        AND j.action IN ('pin','unpin','delete','edit')
        AND (j.action<>'edit' OR (j.new_html IS NOT NULL AND s.type NOT IN ('forwardall','copyall')))
        AND NOT EXISTS (SELECT 1 FROM bc_jobs p WHERE p.broadcast_id=j.broadcast_id AND p.id<j.id
            AND p.state IN (1,2) AND (p.action<>'edit' OR (p.new_html IS NOT NULL AND s.type NOT IN ('forwardall','copyall'))))
        ORDER BY j.state DESC,COALESCE(j.updated_at,j.created_at),j.id LIMIT 1");
    return $q->fetch_assoc();
}

function achbotJobTake(mysqli $db,string $table,array $identity): ?array {
    $candidate=achbotProviderRow($db,"SELECT id,`offset`,state,updated_at FROM `$table`
        WHERE id=? AND `offset`=CAST(? AS UNSIGNED)
        AND (state=2 OR (state=1 AND (updated_at IS NULL OR updated_at<=NOW())))",
        'is',[(int)$identity['id'],(string)$identity['offset']]);
    if (!$candidate) return null;
    $id=(int)$candidate['id'];$offset=(string)$candidate['offset'];
    achbotBroadcastQuery($db,"UPDATE `$table` SET state=2,updated_at=NOW()
        WHERE id=? AND `offset`=CAST(? AS UNSIGNED)
        AND (state=2 OR (state=1 AND (updated_at IS NULL OR updated_at<=NOW())))",[$id,$offset]);
    // Recovered state=2 may already have the same timestamp. Read its
    // guarded state rather than treating zero changed rows as failure.
    $result=achbotBroadcastQuery($db,"SELECT * FROM `$table`
        WHERE id=? AND state=2 AND `offset`=CAST(? AS UNSIGNED)",[$id,$offset]);
    $job=$result->fetch_assoc();$result->free();
    if (!$job) return null;
    $job['first_state']=(int)$candidate['state'];
    $job['first_updated_at']=$candidate['updated_at'];
    return $job;
}

/** A durable compare-and-set claim is required before any external effect. */
function achbotJobClaimStatement(mysqli $db,string $table,int|string &$next,int $id,int|string &$offset): mysqli_stmt {
    $stmt=$db->prepare("UPDATE `$table` SET `offset`=CAST(? AS UNSIGNED),updated_at=NOW()
        WHERE id=? AND state=2 AND `offset`=CAST(? AS UNSIGNED)");
    if (!$stmt) throw new RuntimeException('job_claim_prepare_failed',$db->errno);
    if (!$stmt->bind_param('sis',$next,$id,$offset)) {
        $errno=$stmt->errno;safeClose($stmt);
        throw new RuntimeException('job_claim_bind_failed',$errno);
    }
    return $stmt;
}
function achbotJobClaim(mysqli $db,mysqli_stmt $stmt): bool {
    if (!$stmt->execute()) throw new RuntimeException('job_claim_write_failed',$stmt->errno);
    // Nonstrict SQL can report a successful UPDATE while narrowing its
    // value. Never authorize an external effect from a warned claim.
    if ($db->warning_count!==0) {
        $warning=$stmt->get_warnings();
        throw new RuntimeException('job_claim_write_warning',$warning?$warning->errno:0);
    }
    return $stmt->affected_rows===1;
}

// The claim is the sole cursor writer. State transitions preserve its
// exact persisted value rather than writing a process-local copy back.
function markPaused(mysqli $db,string $table,int $id,int $delaySeconds=0): void {
    achbotBroadcastQuery($db,"UPDATE `$table` SET state=IF(state=4,4,1),
        updated_at=DATE_ADD(NOW(),INTERVAL (?+IF(?>0 AND MICROSECOND(NOW(6))>0,1,0)) SECOND)
        WHERE id=? AND (state=2 OR (state=4 AND ?>0))",[$delaySeconds,$delaySeconds,$id,$delaySeconds]);
    if ($delaySeconds>0 && ($db->warning_count || $db->affected_rows!==1)) {
        // A lost acknowledgement may mean the first guarded write committed.
        $saved=achbotProviderRow($db,"SELECT id FROM `$table` WHERE id=? AND state IN (1,4)
            AND updated_at>NOW(6)",'i',[$id]);
        if (!$saved) throw new RuntimeException('job_cooldown_missing');
    }
}

function isCancelled(mysqli $db,string $table,int $id): bool {
    $result=achbotBroadcastQuery($db,"SELECT state FROM `$table` WHERE id=?",[$id]);
    $row=$result->fetch_assoc();$result->free();
    return $row && (int)$row['state']===4;
}

function markFinished(mysqli $db,string $table,int $id): bool {
    achbotBroadcastQuery($db,"UPDATE `$table` SET state=3,
        updated_at=NOW() WHERE id=? AND state=2",[$id]);
    return $db->affected_rows===1;
}

/** Reports are independent of the persisted processing state. */
function achbotJobNotice(string $kind,int $id,string $phase,string $text): void {
    try {
        achbotNotifyAdmins('sendMessage',['text'=>$text],
            ['report_channel'=>null,'report_ref'=>$kind.':'.$id.':'.$phase]);
    } catch (Throwable $error) {
        error_log('achbot_'.$kind.'_notice_failed '.$kind.'_id='.$id.' phase='.$phase.
            ' class='.get_class($error).' code='.(int)$error->getCode());
    }
}

/** Pause cannot rewind or revive cancelled/completed work. If persistence
 * fails, the running state is still recoverable under the next Cron lease. */
function achbotJobPause(mysqli $db,string $table,string $kind,int $id,int|string $offset,int $delay): void {
    try {
        try {
            markPaused($db,$table,$id,$delay);
        } catch (Throwable $failure) {
            if ($delay<=0) throw $failure;
            // Repeat only the guarded SQL, never the external action. An
            // already committed state=1 keeps the original due time.
            error_log('achbot_'.$kind.'_checkpoint_retry id='.$id);
            markPaused($db,$table,$id,$delay);
        }
    } catch (Throwable $error) {
        // The coordinator continues with the other lane after a worker
        // error. Keep admission closed if a known wait could not be saved.
        if ($delay>0) {
            if (!defined('ACHBOT_BULK_CHECKPOINT_LOST')) define('ACHBOT_BULK_CHECKPOINT_LOST',true);
            try {achbotBulkSaveEmergencyWait($delay);}
            catch (Throwable $write) {
                error_log('achbot_bulk_wait_storage_failed seconds='.$delay.' class='.get_class($write));
            }
        }
        error_log('achbot_'.$kind.'_checkpoint_deferred '.$kind.'_id='.$id.' offset='.$offset.
            ' class='.get_class($error).' code='.(int)$error->getCode());
        throw new RuntimeException($kind.'_checkpoint_deferred',(int)$error->getCode());
    }
}

/** Only the coordinator supplies the cross-process monotonic deadline.
 * Direct domain calls still share one bounded turn. */
function achbotBulkDeadline(): int {
    if (defined('ACHBOT_BULK_CHECKPOINT_LOST')) return 0;
    return defined('ACHBOT_BULK_UNTIL_NS')?ACHBOT_BULK_UNTIL_NS:hrtime(true)+11_000_000_000;
}
