<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
use AchBot\Presentation\Commerce;
use AchBot\Telegram\Presentation\Authored;
use AchBot\Telegram\Presentation\CatalogOffsets;
require_once __DIR__.'/TrialOffers.php';
require_once __DIR__.'/../Presentation/Home.php';
require_once __DIR__.'/../Presentation/Commerce.php';
require_once __DIR__.'/../Broadcast/TrialEntry.php';
require_once __DIR__.'/../Telegram/Conversation.php';
require_once __DIR__.'/../../messages/loader.php';

/** The caller owns the transaction, including campaign and offer checks. */
function achbotTrialOfferCampaignLocked(mysqli $db,int $userId,int $offerId,int $broadcastId,int $messageId,int $now): int {
    achbotTrialOfferOwnerLocked($db,$userId);
    $campaign=achbotBroadcastTrialGuard($db,$userId,$broadcastId,$messageId,$offerId,$now,true);
    if ($campaign===null) throw new DomainException('trial_campaign_unavailable');
    return $campaign;
}

/** Returns the winning offer, or null if no group offer applies.
 * Unexpected failures are not interpreted as permission to use another offer. */
function achbotTrialOfferSelectLocked(mysqli $db,int $userId,int $now): ?array {
    // Serialize both entry paths on the same customer before any audience locks.
    achbotTrialOfferOwnerLocked($db,$userId);
    achbotTrialOfferGuardLocked($db);
    foreach (achbotTrialOfferList($db) as $offer) {
        if ($offer['status']!=='open' || ($offer['starts_at']!==null && $now<(int)$offer['starts_at']) ||
            ($offer['ends_at']!==null && $now>=(int)$offer['ends_at'])) continue;
        // QuoteLocked can report a pending allowance before checking group
        // membership. Do not surface another group's pending state here.
        $group=achbotSegmentRead($db,(int)$offer['group_id'],$now,true);
        if (!$group) continue;
        $available=true;
        foreach ($group['dependencies']??[] as $dependency)
            if ($dependency['revision']===null) $available=false;
        if (!$available) continue;
        if (!achbotAudienceMatches($db,$userId,$group['definition'],$now,true)) continue;
        try {
            return achbotTrialOfferQuoteLocked($db,$userId,(int)$offer['id'],
                (int)$offer['current_round'],(string)$offer['revision'],$now);
        } catch (DomainException $e) {
            if (!in_array($e->getMessage(),['trial_claim_unavailable','trial_claim_not_member',
                'trial_claim_not_first','trial_claim_not_previous','trial_claim_plan_unavailable',
                'trial_claim_group_unavailable','trial_claim_higher_priority'],true)) throw $e;
        }
    }
    return null;
}

/** Execute a read or admission atomically without committing a caller's transaction. */
function achbotTrialOfferEntryTransaction(mysqli $db,callable $operation): mixed {
    // Cron freezes recipients after locking the campaign. Commercial edits
    // lock scoped plans before the campaign. Admission must never wait on
    // either while holding the customer. Use MariaDB's no-wait policy only
    // for this short DB-only operation, restoring it before any commit.
    $session=achbotProviderRow($db,'SELECT @@in_transaction AS active,@@session.innodb_lock_wait_timeout AS timeout_s');
    $owned=!(int)$session['active'];
    $timeout=(int)$session['timeout_s'];
    for ($attempt=0;;++$attempt) {
        if ($owned && !$db->begin_transaction()) throw new RuntimeException('trial_entry_begin');
        try {
            if (!$db->query('SET SESSION innodb_lock_wait_timeout=0')) throw new RuntimeException('trial_entry_nowait');
            try {$result=$operation();}
            finally {
                if (!$db->query('SET SESSION innodb_lock_wait_timeout='.$timeout)) throw new RuntimeException('trial_entry_restore');
            }
        } catch (Throwable $e) {
            if (!$owned || !$db->rollback()) throw $e;
            $errno=$e instanceof AchbotProviderStorageException?$e->sqlErrno:
                ($e instanceof mysqli_sql_exception?$e->getCode():0);
            if (!in_array($errno,[1205,1213],true) || $attempt>=7) throw $e;
            usleep(random_int(10000,20000)<<min($attempt,5));
            continue;
        }
        // Never replay a commit, an outer transaction or a Native call.
        if ($owned && !$db->commit()) throw new RuntimeException('trial_entry_commit_unknown');
        return $result;
    }
}

/** Broadcast entry requires original delivery evidence; it never grants membership. */
function achbotTrialOfferCampaignEntry(mysqli $db,int $userId,int $offerId,int $broadcastId,int $messageId,mixed $updateId=null): array {
    return achbotTrialOfferEntryTransaction($db,static function() use ($db,$userId,$offerId,$broadcastId,$messageId,$updateId): array {
        $now=time();
        $campaign=achbotTrialOfferCampaignLocked($db,$userId,$offerId,$broadcastId,$messageId,$now);
        $quote=achbotTrialOfferSelectLocked($db,$userId,$now);
        if (!$quote || $quote['offer_id']!==$offerId) throw new DomainException('trial_claim_unavailable');
        achbotTrialObserveEntry($db,$userId,$updateId,$quote,$broadcastId,$campaign);
        return ['quote'=>$quote,'campaign_id'=>$campaign];
    });
}

function achbotTrialOfferEntryToken(array $quote,int $userId,int $broadcastId,int $messageId,int $campaignId): string {
    return substr(hash('sha256',json_encode([$userId,$broadcastId,$messageId,$campaignId,$quote],
        JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)),0,32);
}

/** Match only the original displayed quote, never a mutable current offer.
 * Null context means the campaign recorded on the original claim; an explicit
 * context is allowed only after the current broadcast guard has passed. */
function achbotTrialOfferEntryExistingLocked(mysqli $db,array $user,int $offerId,int $broadcastId,int $messageId,?int $campaignId,string $token): ?array {
    $q=achbotProviderStatement($db,'SELECT * FROM trial_claims WHERE offer_id=? AND userid=? AND user_row_id=? FOR UPDATE',
        'iii',[$offerId,(int)$user['userid'],(int)$user['id']]);
    try {$claims=$q->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$q->close();}
    foreach ($claims as $claim) {
        $quote=json_decode((string)$claim['snapshot'],true,64,JSON_THROW_ON_ERROR);
        if (!is_array($quote) || ($quote['offer_id']??null)!==$offerId ||
            ($quote['round']??null)!==(int)$claim['round_no'])
            throw new RuntimeException('trial_claim_snapshot_invalid');
        $originalCampaign=array_key_exists('campaign_id',$quote)?$quote['campaign_id']:0;
        if (!is_int($originalCampaign) || $originalCampaign<0 ||
            (array_key_exists('campaign_id',$quote) && $originalCampaign===0) ||
            ($originalCampaign>0 && $broadcastId===0 && $campaignId===null))
            continue;
        unset($quote['campaign_id'],$quote['entry_origin']);
        if (hash_equals(achbotTrialOfferEntryToken($quote,(int)$user['userid'],$broadcastId,$messageId,$campaignId??$originalCampaign),$token))
            return ['created'=>false,'claim'=>$claim];
    }
    return null;
}

/** Existing claims are read back first; fresh admission rechecks mutable facts. */
function achbotTrialOfferEntryClaim(mysqli $db,int $userId,int $offerId,int $broadcastId,int $messageId,string $token): array {
    return achbotTrialOfferEntryTransaction($db,static function() use ($db,$userId,$offerId,$broadcastId,$messageId,$token): array {
        $now=time();
        if (($broadcastId===0)!==($messageId===0) || $broadcastId<0 || $messageId<0)
            throw new DomainException('trial_campaign_unavailable');
        $user=achbotTrialOfferOwnerLocked($db,$userId);
        // An original confirmation may reconcile its existing claim even
        // after the campaign or offer expires. It cannot admit new work.
        $existing=achbotTrialOfferEntryExistingLocked($db,$user,$offerId,$broadcastId,$messageId,null,$token);
        if ($existing!==null) return $existing;
        $campaignId=$broadcastId>0?achbotTrialOfferCampaignLocked($db,$userId,$offerId,$broadcastId,$messageId,$now):0;
        $quote=achbotTrialOfferSelectLocked($db,$userId,$now);
        if (!$quote || $quote['offer_id']!==$offerId ||
            !hash_equals(achbotTrialOfferEntryToken($quote,$userId,$broadcastId,$messageId,$campaignId),$token))
            throw new DomainException('trial_claim_terms_changed');
        // A concurrent claim from another entry point is readable only after
        // this entry's current authorization and original terms both match.
        $existing=achbotTrialOfferEntryExistingLocked($db,$user,$offerId,$broadcastId,$messageId,$campaignId,$token);
        if ($existing!==null) return $existing;
        // A new view of edited terms must not impersonate the original
        // confirmation of an already admitted round.
        if (achbotProviderRow($db,'SELECT id FROM trial_claims WHERE offer_id=? AND round_no=? AND userid=? FOR UPDATE',
            'iii',[$offerId,$quote['round'],$userId]))
            throw new DomainException('trial_claim_terms_changed');
        $origin=['kind'=>'direct'];
        if ($broadcastId>0) {
            // The locked guard above already bound this dispatch to the recipient and message.
            $source=achbotProviderRow($db,'SELECT s.automation_id,a.campaign_stage_key
                FROM send_list s LEFT JOIN broadcast_automations a ON a.id=s.automation_id WHERE s.id=?',
                'i',[$broadcastId]);
            if (!$source) throw new DomainException('trial_campaign_unavailable');
            $origin=['kind'=>$campaignId>0?'campaign':($source['automation_id']===null?'broadcast':'automation'),
                'broadcast_id'=>$broadcastId,'message_id'=>$messageId,
                'automation_id'=>$source['automation_id']===null?null:(int)$source['automation_id'],
                'stage_key'=>$source['campaign_stage_key']];
        }
        return achbotTrialOfferClaimLocked($db,$userId,$offerId,$quote['round'],$quote['offer_revision'],
            $quote['group']['revision'],$quote['duration_seconds'],$now,$campaignId,$origin);
    });
}

function achbotTrialOfferEntryView(array $quote,int $userId,int $broadcastId=0,int $messageId=0,int $campaignId=0,?array &$rich=null): array {
    $deadline=$quote['ends_at']===null?achbotMessage('trial_offer.no_deadline'):
        (new DateTimeImmutable('@'.$quote['ends_at']))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i:s');
    $name=Authored::html($quote['name'],Authored::get('trial',(int)$quote['offer_id'],'name'));
    // Drop only the template gift. An operator's own alternative and ID stay paired.
    $stock=!str_starts_with(ltrim($quote['name']),'🎁');
    $title=!$stock?CatalogOffsets::literal('<b>'.$name.'</b>'):
        achbotMessage('trial_offer.title',['name'=>$name]);
    $terms=achbotMessageHtml('trial_offer.terms',[
        'volume'=>achbotUnitLabel(achbotUnitEncode($quote['volume_bytes'],'volume'),'volume',true),
        'duration'=>achbotUnitLabel(achbotUnitEncode($quote['duration_seconds'],'days'),'days'),
        'deadline'=>$deadline]);
    $body=CatalogOffsets::join("\n",[$title,$terms]);
    $rich=Commerce\trial($title,$terms,$stock,$quote['ends_at']!==null);
    // These three identities are stored in signed INT columns; base36 keeps
    // their full range and the complete token within Telegram's 64-byte limit.
    $action='toC_'.base_convert((string)$quote['offer_id'],10,36).'_'.
        base_convert((string)$broadcastId,10,36).'_'.base_convert((string)$messageId,10,36).'_'.
        achbotTrialOfferEntryToken($quote,$userId,$broadcastId,$messageId,$campaignId);
    if (strlen($action)>64) throw new RuntimeException('trial_entry_callback_too_long');
    return [$body,json_encode(['inline_keyboard'=>[
        [['text'=>achbotMessage('trial_offer.confirm'),'callback_data'=>$action]],
        [['text'=>achbotMessage('legacy_buttons.back_to_main'),'callback_data'=>'navHome']]
    ]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
}

// Only authenticated, eligible entries reach this observer. Never retry a service for analytics.
function achbotTrialObserveEntry(mysqli $db,int $userId,mixed $updateId,array $quote,?int $broadcast=null,int $campaign=0): void {
    if (!is_int($updateId) || $updateId<=0) return;
    try {
        $q=achbotProviderStatement($db,"INSERT INTO trial_interactions
            (update_id,user_row_id,offer_id,round_no,broadcast_id,campaign_id,stage_key)
            SELECT ?,u.id,?,?,?,?,a.campaign_stage_key FROM users u
            LEFT JOIN send_list s ON s.id=? LEFT JOIN broadcast_automations a ON a.id=s.automation_id
            WHERE u.userid=? ON DUPLICATE KEY UPDATE update_id=VALUES(update_id)",
            'iiiiiii',[$updateId,$quote['offer_id'],$quote['round'],$broadcast,$campaign?:null,$broadcast,$userId]);
        $q->close();
    } catch (Throwable $error) {
        error_log('trial_interaction_unrecorded update='.$updateId.' class='.get_class($error));
    }
}

/** Customer callbacks, always authenticated against the actual bot message. */
function achbotTrialOfferHandle(mysqli $db,int $userId,$update,int $messageId): bool {
    $data=$update->callback_query->data??null;
    if (!is_string($data) || !($data==='trialOffer' ||
        preg_match('/\AtoE_[0-9]+_[0-9]+\z/D',$data) ||
        preg_match('/\AtoC_([1-9a-z][0-9a-z]{0,6})_(0|[1-9a-z][0-9a-z]{0,6})_(0|[1-9a-z][0-9a-z]{0,6})_([0-9a-f]{32})\z/D',$data,$confirm))) return false;
    if (!achbotWebhookIngressAuthenticated() ||
        !\AchBot\Telegram\Conversation\verifiedCallback($update,$userId,$messageId,
            $data==='trialOffer' && isset($update->callback_query->message->rich_message) &&
            isset(\AchBot\Presentation\Home\bodyActions($update->callback_query->message)['trialOffer']))) return true;
    $admitted=false;
    try {
        if (isset($confirm) && $confirm) {
            $claim=achbotTrialOfferEntryClaim($db,$userId,(int)base_convert($confirm[1],36,10),
                (int)base_convert($confirm[2],36,10),(int)base_convert($confirm[3],36,10),$confirm[4]);
            $admitted=true;
            require_once __DIR__.'/TrialOfferProvision.php';
            // Recovery observes the original effect and may finalize it; it
            // never reserves or dispatches when the effect is missing.
            $result=$claim['created']
                ?achbotTrialOfferProvision($db,$userId,(int)$claim['claim']['id'])
                :achbotTrialOfferRecover($db,$userId,(int)$claim['claim']['id']);
            alert(match($result['status']) {
                'completed'=>achbotMessage('trial_offer.completed'),
                'failed'=>achbotMessage('trial_offer.failed'),
                default=>achbotMessage('trial_offer.review')
            },true);
        } else {
            if ($data!=='trialOffer') throw new DomainException('trial_campaign_unavailable');
            $quote=achbotTrialOfferEntryTransaction($db,static function() use($db,$userId,$update): array {
                $quote=achbotTrialOfferSelectLocked($db,$userId,time());
                if (!$quote) throw new DomainException('trial_claim_unavailable');
                achbotTrialObserveEntry($db,$userId,$update->update_id??null,$quote);
                return $quote;
            });
            [$body,$keyboard]=achbotTrialOfferEntryView($quote,$userId,rich:$rich);
            alert(achbotMessage('legacy_messages.receving_information'));
            Commerce\transmit($rich,$body,static fn($text)=>editText($messageId,$text,$keyboard,'HTML'));
        }
    } catch (Throwable $e) {
        error_log('achbot_trial_entry user_id='.$userId.' class='.get_class($e).
            ($e instanceof DomainException?' reason='.preg_replace('/[^a-z0-9_]/','',strtolower($e->getMessage())):''));
        // An unexpected confirmation failure can include a lost commit ACK.
        // Do not present possible admission as a definite unavailability.
        alert($admitted || (isset($confirm) && $confirm && !($e instanceof DomainException)) ||
            ($e instanceof DomainException && $e->getMessage()==='trial_claim_pending')
            ?achbotMessage('trial_offer.review'):achbotMessage('trial_offer.unavailable'),true);
    }
    return true;
}
