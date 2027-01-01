<?php
/** AChBot current payment route and shared receipt presentation. */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../../../messages/loader.php'; // ACHBOT_TEXT_CATALOG

require_once __DIR__ . '/../../Admin/Access.php';
if (!achbotAdminRequestAllowed(is_string($data??null)?$data:null,is_string($text??null)?$text:null,(string)($userInfo['step']??''))) {achbotAdminDeny();return;}


require_once __DIR__ . '/../PaymentLifecycle.php';
require_once __DIR__.'/../../Telegram/Conversation.php';
require_once __DIR__ . '/../../Purchase/AgentPricing.php';

if (preg_match('/\ArenewAccountAsk([1-9][0-9]{0,9})\z/D', $data, $match)) {
    $oid = (int)$match[1];
    $order=achbotProviderRow($connection,'SELECT * FROM orders_list WHERE id=? AND userid=?','ii',[$oid,(int)$from_id]);
    if (!$order || !achbotSupportsOrder($connection,$oid,(int)$order['fileid'],(int)$from_id) ||
        achbotManagedServicePlan($connection,$order,'RENEW',$botState)===null) {
        alert(achbotMessage('renewal.renewal_checkout.alert.6aa152a253'),true);
        return;
    }

    $keyboard = json_encode([
        'inline_keyboard' => [
            [
                ['text' => \achbotMessage('renewal.renewal_checkout.button.faa57a99b5'), 'callback_data' => "renewAccount{$oid}"]
            ],
            [
                ['text' => \achbotMessage('labels.dismiss'), 'callback_data' => "mySubscriptions"]
            ]
        ]
    ]);

    require_once __DIR__.'/../../Presentation/Commerce.php';
    $subject=\AchBot\Presentation\Commerce\subjectText(['order_id'=>$oid,'remark'=>$order['remark']??'']);
    $warning=achbotMessage('renewal.renewal_checkout.message.7159ade06f');
    if ($subject!=='') $warning=achbotCompose($subject,"\n\n",$warning);
    sendMessage($warning, $keyboard, 'HTML');
    exit();
}

if (
    preg_match('/\ArenewAccount([1-9][0-9]{0,9})\z/D', $data, $match) &&
    $text != \achbotMessage('legacy_buttons.cancel')
) {

    $oid=(int)$match[1];
    $order=achbotProviderRow($connection,'SELECT * FROM orders_list WHERE id=? AND userid=?','ii',[$oid,(int)$from_id]);
    if (!$order) {
        $promptReply=sendMessage(achbotMessage('legacy_messages.config_not_found'),getMainKeys(),'HTML');
        \AchBot\Telegram\Conversation\retireTransientAfterSend($promptReply,(int)$from_id,(int)$message_id);
        exit();
    }
    $fid=(int)$order['fileid'];
    if (!achbotSupportsOrder($connection, (int)$oid, (int)$fid, (int)$order['userid'])) {
        alert(\achbotMessage('renewal.renewal_checkout.alert.6aa152a253'), true);
        return;
    }
    if ($fid===0) {
        sendMessage(\achbotMessage('renewal.renewal_checkout.message.4c2448e6fa'), null, 'HTML');
        exit();
    }

    $serverId=(int)$order['server_id'];
    $plan=achbotManagedServicePlan($connection,$order,'RENEW',$botState);
    if ($plan===null) {
        alert(achbotMessage('renewal.renewal_checkout.alert.6aa152a253'),true);
        return;
    }
    $price=achbotExistingServicePrice($userInfo,$botState,$order,(int)$plan['price']);
    $hash_id=RandomString();$time=time();
    $stmt=$connection->prepare("INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,volume,day,price,request_date,state,order_id)
        VALUES (?,?,'RENEW_ACCOUNT',?,?,'0','0',?,?,'pending',?)");
    $stmt->bind_param("siiiiii",$hash_id,$from_id,$fid,$serverId,$price,$time,$oid);
    $rowId=achbotPayUxInsertDraft($connection,(int)$from_id,$stmt,achbotAgencyQuotePolicy($userInfo,$botState,$fid,$serverId),
        false,$plan,$botState,null,['route'=>'renew','order_id'=>$oid]);
    $stmt->close();
    require_once __DIR__.'/../../Purchase/CheckoutPresentation.php';
    if ($rowId<=0 || !achbotRenderNewCheckoutDraft($connection,$rowId,(int)$from_id,$botState,$botUrl,(int)$message_id)) {
        achbotPurchaseFailure(true);
        return;
    }
    return;
}
