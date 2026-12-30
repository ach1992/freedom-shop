<?php
/** AChBot V7: immutable V6.1 purchase or plan route. */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../../messages/loader.php'; // ACHBOT_TEXT_CATALOG
require_once __DIR__.'/../Telegram/Presentation.php';

$campaignTrial=null;
if (preg_match('/\AbcTrial_([1-9][0-9]*)_(0|[1-9][0-9]*)\z/D',(string)$data,$parts)) {
    require_once __DIR__.'/../Broadcast/TrialEntry.php';
    try {
        $campaignTrial=achbotWebhookIngressAuthenticated() &&
            \AchBot\Telegram\Conversation\verifiedCallback($update,(int)$from_id,(int)$message_id)
            ? achbotBroadcastTrialGuard($connection,(int)$from_id,(int)$parts[1],(int)$message_id,(int)$parts[2],time()) : null;
        if ($campaignTrial===null) {
            alert(achbotMessage('purchase.trial_catalogue.get_test_account.alert.d1ae7ac011'),true);return;
        }
        if ((int)$parts[2]>0) {
            if (!function_exists('achbotTrialOfferCampaignEntry')) {
                alert(achbotMessage('purchase.trial_catalogue.get_test_account.alert.d1ae7ac011'),true);return;
            }
            $entry=achbotTrialOfferCampaignEntry($connection,(int)$from_id,(int)$parts[2],(int)$parts[1],(int)$message_id,$update->update_id??null);
            [$body,$keyboard]=achbotTrialOfferEntryView($entry['quote'],(int)$from_id,(int)$parts[1],(int)$message_id,$entry['campaign_id'],$rich);
            $sent=\AchBot\Presentation\Commerce\transmit($rich,$body,static fn($text)=>sendMessage($text,$keyboard,'HTML'));
            if (\AchBot\Telegram\Conversation\acknowledgedMessage($sent,(int)$from_id)===null)
                throw new RuntimeException('trial_offer_message_unconfirmed');
            alert(achbotMessage('legacy_messages.receving_information'));
            return;
        }
    } catch (Throwable $error) {
        error_log('achbot_campaign_trial_entry_failed broadcast_id='.(int)$parts[1].' class='.get_class($error));
        alert(achbotMessage('purchase.trial_catalogue.get_test_account.alert.d1ae7ac011'),true);return;
    }
}

if ($data==="getTestAccount" || $campaignTrial!==null) {
    if (($botState['testAccount']??'off')!=='on') {
        if ($campaignTrial!==null) alert(achbotMessage('purchase.trial_catalogue.get_test_account.alert.d1ae7ac011'),true);
        return;
    }
    if (in_array($userInfo['freetrial']??null,['used','reserved'],true) && $from_id!=$admin) {
        alert(achbotMessage('purchase.trial_catalogue.get_test_account.alert.0143c681c4'));
        return;
    }
    $plans=achbotAvailablePlans($connection,null,null,'trial');
    if (!$plans) {
        alert(achbotMessage('purchase.trial_catalogue.get_test_account.alert.d1ae7ac011'));
        return;
    }
    alert(achbotMessage('legacy_messages.receving_information'));
    $keyboard=[];
    foreach ($plans as $row) {
        $keyboard[]=[\AchBot\Telegram\Presentation\Authored::label('category',(int)$row['catid'],$row['category_title'],'',' '.$row['title'])+
            ['callback_data'=>$campaignTrial===null?'freeTrial'.$row['id'].'_normal':
                'bcTrialPlan_'.$parts[1].'_'.$message_id.'_'.$row['id']]];
    }
    $keyboard[]=[['text'=>achbotMessage('legacy_buttons.back_to_main'),'callback_data'=>'navHome']];
    if ($campaignTrial===null) editText($message_id,achbotMessage('labels.select_option'),json_encode(['inline_keyboard'=>$keyboard]),"HTML");
    else sendMessage(achbotMessage('labels.select_option'),json_encode(['inline_keyboard'=>$keyboard]),"HTML");
}
