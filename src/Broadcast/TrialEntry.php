<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/Buttons.php';
require_once __DIR__.'/../Panel/ProviderStorage.php';
require_once __DIR__.'/../Telegram/Conversation.php';
require_once __DIR__.'/../Finance/PromotionRules.php';

/** Reusable campaign-origin check. A transactional caller can lock the
 * original evidence and campaign for the duration of claim admission.
 * Returns the campaign ID (zero for a non-campaign broadcast), or null.
 * An unavailable/cleaned-up original is not evidence of authorization. */
function achbotBroadcastTrialGuard(mysqli $db,int $actor,int $broadcast,int $message,int $offer,int $now,bool $lock=false): ?int {
    $expectedRound=null;
    if ($actor<=0 || $broadcast<=0 || $message<=0 || $offer<0 || $now<=0) return null;
    // Stage edits lock the campaign before the template and delivery rows.
    // This initial lookup is only a lock hint. Check the actual parent again below.
    if ($lock) {
        $hint=achbotProviderRow($db,'SELECT a.campaign_id FROM send_list s
            JOIN broadcast_automations a ON a.id=s.automation_id WHERE s.id=?','i',[$broadcast]);
        $parent=(int)($hint['campaign_id']??0);
        if ($parent) achbotProviderRow($db,'SELECT id FROM discounts WHERE id=? FOR UPDATE','i',[$parent]);
    }
    $row=achbotProviderRow($db,"SELECT s.*,a.campaign_id AS parent_campaign,m.reply_markup
        FROM send_list s JOIN broadcast_recipients r ON r.broadcast_id=s.id AND r.userid=?
        JOIN users u ON u.id=r.user_row_id AND u.userid=r.userid
        JOIN bc_messages m ON m.broadcast_id=s.id AND m.userid=r.userid AND m.message_id=? AND m.deleted=0
        LEFT JOIN broadcast_automations a ON a.id=s.automation_id
        WHERE s.id=? AND s.state IN (2,3) AND s.audience_frozen_at IS NOT NULL
          AND r.delivery_state='acknowledged' AND (u.step IS NULL OR u.step NOT IN ('banned','Bot_Blocked'))".
          ($lock?' FOR UPDATE':''),
        'iii',[$actor,$message,$broadcast]);
    if (!$row || ($lock && $parent!==(int)$row['parent_campaign'])) return null;
    if ($lock && $offer>0) {
        require_once __DIR__.'/../Purchase/TrialOffers.php';
        achbotTrialOfferGuardLocked($db);
    }
    $action='bcTrial_'.$broadcast.'_'.$offer;
    $markup=achbotBroadcastKnownMarkup($row['reply_markup']);
    if ($markup===null) return null;
    $found=false;
    foreach (json_decode($markup,true,32,JSON_THROW_ON_ERROR)['inline_keyboard'] as $buttons)
        foreach ($buttons as $button) if (($button['callback_data']??null)===$action) $found=true;
    if (!$found) return null;
    $found=false;
    foreach (achbotBroadcastButtonRows($row) as $buttons) foreach ($buttons as $button)
        if ($button['kind']==='trial' && ($button['offer_id']??0)===$offer) {
            // Identical callbacks cannot distinguish duplicate buttons. All pinned rounds must agree.
            if (isset($button['offer_round'])) {
                if ($expectedRound!==null && $expectedRound!==$button['offer_round']) return null;
                $expectedRound=$button['offer_round'];
            }
            $found=true;
        }
    if (!$found) return null;
    if ($expectedRound!==null) {
        $current=achbotProviderRow($db,'SELECT current_round FROM trial_offers WHERE id=?'.($lock?' FOR UPDATE':''),'i',[$offer]);
        if (!$current || (int)$current['current_round']!==$expectedRound) return null;
    }
    $snapshot=json_decode((string)$row['audience_snapshot'],true,32,JSON_THROW_ON_ERROR);
    $campaign=0;
    if (($snapshot['kind']??null)==='campaign_stage') {
        $campaign=$snapshot['campaign_id']??null;
        if (!is_int($campaign) || $campaign<=0 || (int)$row['parent_campaign']!==$campaign) return null;
        $rule=achbotProviderRow($db,"SELECT * FROM discounts WHERE id=? AND rule_mode='campaign'
            AND is_active=1 AND archived_at IS NULL AND ended_at IS NULL
              AND starts_at<=? AND (ends_at IS NULL OR ends_at>?)
              AND (expire_date=0 OR expire_date>?)".($lock?' FOR UPDATE':''),'iiii',[$campaign,$now,$now,$now]);
        if (!$rule) return null;
        // Delivery evidence is not a continuing grant. Resolve the current
        // campaign policy, including exclusions and referenced group revisions,
        // at each entry and again under the claim transaction's locks.
        $config=achbotPromotionRuleConfig($rule,$now);
        $audience=achbotPromotionAudienceDefinition($db,$rule,$config,$now,$lock);
        if ($audience===null || $audience['definition']===null ||
            !achbotAudienceMatches($db,$actor,$audience['definition'],$now,$lock)) return null;
    } elseif ($row['parent_campaign']!==null) return null;
    return $campaign;
}
