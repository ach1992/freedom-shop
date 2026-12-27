<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/TrialOffers.php';
require_once __DIR__.'/../Finance/PromotionRules.php';
require_once __DIR__.'/../Telegram/Conversation.php';
require_once __DIR__.'/../../messages/loader.php';

/** The caller owns the transaction, including campaign and offer checks. */
function achbotTrialOfferCampaignLocked(mysqli $db,int $userId,int $campaignId,int $now): void {
    if ($campaignId<=0) throw new InvalidArgumentException('trial_campaign_input');
    achbotTrialOfferOwnerLocked($db,$userId);
    achbotTrialOfferGuardLocked($db);
    $rule=achbotProviderRow($db,"SELECT * FROM discounts WHERE id=? AND rule_mode='campaign' FOR UPDATE",'i',[$campaignId]);
    $terms=$rule?achbotPromotionTerms($rule,$now):null;
    if (!$terms || !achbotPromotionRuleActive($rule,$terms,$now) ||
        achbotPromotionAudienceLocked($db,$rule,$terms['config'],$userId,$now)===null)
        throw new DomainException('trial_campaign_unavailable');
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
        if (!$group) throw new DomainException('trial_claim_group_unavailable');
        foreach ($group['dependencies']??[] as $dependency)
            if ($dependency['revision']===null) throw new DomainException('trial_claim_group_unavailable');
        if (!achbotAudienceMatches($db,$userId,$group['definition'],$now,true)) continue;
        try {
            return achbotTrialOfferQuoteLocked($db,$userId,(int)$offer['id'],
                (int)$offer['current_round'],(string)$offer['revision'],$now);
        } catch (DomainException $e) {
            if (!in_array($e->getMessage(),['trial_claim_unavailable','trial_claim_not_member',
                'trial_claim_not_first','trial_claim_not_previous'],true)) throw $e;
        }
    }
    return null;
}

/** Execute a read or admission atomically without committing a caller's transaction. */
function achbotTrialOfferEntryTransaction(mysqli $db,callable $operation): mixed {
    $active=(int)achbotProviderRow($db,'SELECT @@in_transaction AS active')['active']===1;
    if (!$active && !$db->begin_transaction()) throw new RuntimeException('trial_entry_begin');
    try {
        $result=$operation();
        if (!$active && !$db->commit()) throw new RuntimeException('trial_entry_commit_unknown');
        return $result;
    } catch (Throwable $e) {
        if (!$active) try {$db->rollback();} catch (Throwable $ignored) {}
        throw $e;
    }
}

/** Entry point for campaign integrations. A campaign never grants membership. */
function achbotTrialOfferCampaignEntry(mysqli $db,int $userId,int $offerId,int $campaignId): array {
    return achbotTrialOfferEntryTransaction($db,static function() use ($db,$userId,$offerId,$campaignId): array {
        $now=time();
        achbotTrialOfferCampaignLocked($db,$userId,$campaignId,$now);
        $quote=achbotTrialOfferSelectLocked($db,$userId,$now);
        if (!$quote || $quote['offer_id']!==$offerId) throw new DomainException('trial_claim_unavailable');
        return $quote;
    });
}

function achbotTrialOfferEntryToken(array $quote,int $userId,int $campaignId): string {
    return substr(hash('sha256',json_encode([$userId,$campaignId,$quote],
        JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)),0,32);
}

/** Recheck every mutable fact before calling ClaimLocked, including on retries. */
function achbotTrialOfferEntryClaim(mysqli $db,int $userId,int $offerId,int $campaignId,string $token): array {
    return achbotTrialOfferEntryTransaction($db,static function() use ($db,$userId,$offerId,$campaignId,$token): array {
        $now=time();
        if ($campaignId>0) achbotTrialOfferCampaignLocked($db,$userId,$campaignId,$now);
        $quote=achbotTrialOfferSelectLocked($db,$userId,$now);
        if (!$quote || $quote['offer_id']!==$offerId ||
            !hash_equals(achbotTrialOfferEntryToken($quote,$userId,$campaignId),$token))
            throw new DomainException('trial_claim_terms_changed');
        return achbotTrialOfferClaimLocked($db,$userId,$offerId,$quote['round'],$quote['offer_revision'],
            $quote['group']['revision'],$quote['duration_seconds'],$now);
    });
}

function achbotTrialOfferEntryView(array $quote,int $userId,int $campaignId): array {
    $deadline=$quote['ends_at']===null?achbotMessage('trial_offer.no_deadline'):
        (new DateTimeImmutable('@'.$quote['ends_at']))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i:s').' (Asia/Tehran)';
    $body=achbotMessageHtml('trial_offer.terms',[
        'name'=>$quote['name'],
        'volume'=>achbotUnitLabel(achbotUnitEncode($quote['volume_bytes'],'volume'),'volume',true),
        'duration'=>achbotUnitLabel(achbotUnitEncode($quote['duration_seconds'],'days'),'days'),
        'deadline'=>$deadline]);
    $action='toC_'.$quote['offer_id'].'_'.$campaignId.'_'.achbotTrialOfferEntryToken($quote,$userId,$campaignId);
    if (strlen($action)>64) throw new RuntimeException('trial_entry_callback_too_long');
    return [$body,json_encode(['inline_keyboard'=>[
        [['text'=>achbotMessage('trial_offer.confirm'),'callback_data'=>$action]],
        [['text'=>achbotMessage('legacy_buttons.back_to_main'),'callback_data'=>'navHome']]
    ]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
}

/** Customer callbacks, always authenticated against the actual bot message. */
function achbotTrialOfferHandle(mysqli $db,int $userId,$update,int $messageId): bool {
    $data=$update->callback_query->data??null;
    if (!is_string($data) || !($data==='trialOffer' ||
        preg_match('/\AtoE_([1-9][0-9]{0,9})_([1-9][0-9]{0,9})\z/D',$data,$entry) ||
        preg_match('/\AtoC_([1-9][0-9]{0,9})_(0|[1-9][0-9]{0,9})_([0-9a-f]{32})\z/D',$data,$confirm))) return false;
    if (!\AchBot\Telegram\Conversation\verifiedCallback($update,$userId,$messageId)) return true;
    try {
        if (isset($confirm) && $confirm) {
            $claim=achbotTrialOfferEntryClaim($db,$userId,(int)$confirm[1],(int)$confirm[2],$confirm[3]);
            require_once __DIR__.'/TrialOfferProvision.php';
            $result=achbotTrialOfferProvision($db,$userId,(int)$claim['claim']['id']);
            alert(match($result['status']) {
                'completed'=>achbotMessage('trial_offer.completed'),
                'review'=>achbotMessage('trial_offer.review'),
                default=>achbotMessage('trial_offer.failed')
            },true);
        } else {
            $campaignId=isset($entry) && $entry?(int)$entry[2]:0;
            $quote=$campaignId?achbotTrialOfferCampaignEntry($db,$userId,(int)$entry[1],$campaignId):
                achbotTrialOfferEntryTransaction($db,static fn()=>achbotTrialOfferSelectLocked($db,$userId,time()));
            if (!$quote) throw new DomainException('trial_claim_unavailable');
            [$body,$keyboard]=achbotTrialOfferEntryView($quote,$userId,$campaignId);
            alert(achbotMessage('legacy_messages.receving_information'));
            if ($campaignId) sendMessage($body,$keyboard,'HTML');
            else editText($messageId,$body,$keyboard,'HTML');
        }
    } catch (Throwable $e) {
        error_log('achbot_trial_entry user_id='.$userId.' class='.get_class($e).
            ($e instanceof DomainException?' reason='.preg_replace('/[^a-z0-9_]/','',strtolower($e->getMessage())):''));
        alert($e instanceof DomainException && $e->getMessage()==='trial_claim_pending'
            ?achbotMessage('trial_offer.review'):achbotMessage('trial_offer.unavailable'),true);
    }
    return true;
}
