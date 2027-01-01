<?php
/** Standard plan selection and typed name or quantity. */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../../messages/loader.php'; // ACHBOT_TEXT_CATALOG


require_once __DIR__ . '/../Finance/PaymentLifecycle.php';
require_once __DIR__.'/../Telegram/Conversation.php';

$typedPlanInput=isset($update->message->text) && \AchBot\Telegram\Conversation\source($update,(int)$from_id,false)!==null;
$planSelectionCallback=preg_match('/\AselectPlan([1-9][0-9]*)_([1-9][0-9]*)_(?<buyType>none|one|much)\z/D',(string)$data,$match)===1;
if(($planSelectionCallback ||
    ($typedPlanInput && preg_match('/\A(?:selectPlan|enterAccountName)([1-9][0-9]*)_([1-9][0-9]*)_(?<buyType>none|one|much)\z/D',$userInfo['step'],$match))) &&
    achbotCustomerSaleAllowed($botState,(int)$from_id,(int)$admin) &&
    $text != \achbotMessage('legacy_buttons.cancel')){
    if (!achbotPurchaseModeAllowed($userInfo,$botState,$match['buyType'])) return;
    require_once __DIR__.'/CheckoutPresentation.php';
    if (!achbotSupportsPlan($connection, (int)($match[1] ?? 0))) {
        achbotPurchaseFailure($planSelectionCallback,achbotMessage('purchase.entry_and_bulk.create_multiple_accounts.alert.d3fb64c4d9'));
        return;
    }
    $respd=null;
    foreach (achbotCustomerPurchasePlans($connection,$userInfo,$botState,$match['buyType'],(int)$from_id,(int)$admin,null,(int)$match[2]) as $candidate)
        if ((int)$candidate['id']===(int)$match[1]) {$respd=$candidate;break;}
    if (!$respd) {
        achbotPurchaseFailure($planSelectionCallback,achbotMessage('purchase.select_plan.alert.789af84a82'));return;
    }
    if ($planSelectionCallback && !\AchBot\Telegram\Conversation\source($update,(int)$from_id,true)) return;

    if ($planSelectionCallback && ($botState['remark']??'')==='manual' && $match['buyType']!=='much') {
        if (!\AchBot\Telegram\Conversation\transitionEditor($connection,(int)$from_id,$userInfo,
            'enterAccountName'.$match[1].'_'.$match[2].'_'.$match['buyType'],update:$update)) return;
        $promptReply=sendMessage(\achbotMessage('legacy_messages.customer_custome_plan_name'),$cancelKey,'HTML');
        \AchBot\Telegram\Conversation\retireTransientAfterSend($promptReply,(int)$from_id,(int)$message_id);
        exit();
    }

    $remark='';
    $accountCount=null;
    if ($planSelectionCallback && $match['buyType']==='much') {
        if (!\AchBot\Telegram\Conversation\transitionEditor($connection,(int)$from_id,$userInfo,$data,update:$update)) return;
        $promptReply=sendMessage(achbotMessage('legacy_messages.enter_account_amount'),$cancelKey,'HTML');
        \AchBot\Telegram\Conversation\retireTransientAfterSend($promptReply,(int)$from_id,(int)$message_id);
        exit();
    }
    if (!$planSelectionCallback && str_starts_with($userInfo['step'],'enterAccountName')) {
        require_once __DIR__.'/../Panel/AccountNaming.php';
        if (!is_string($text) || !achbotEffectValidUsername($text,'pasarguard') || !preg_match('/^[a-z]+[0-9]+$/D',$text)) {
            sendMessage(achbotMessage('legacy_messages.incorrect_config_name'),null,'HTML');
            exit();
        }
        $remark=$text;
    } elseif (!$planSelectionCallback && $match['buyType']==='much') {
        require_once __DIR__.'/../Presentation/Text.php';
        if (is_string($text)) $text=\AchBot\Presentation\Text\decimalDigits($text);
        // Validate before conversion so PHP cannot silently coerce the quantity.
        if (!is_string($text) || preg_match('/^0*[1-9][0-9]*$/D',$text)!==1 ||
            filter_var(ltrim($text,'0'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2147483647]])===false) {
            sendMessage(achbotMessage('legacy_messages.positive_account_quantity'),null,'HTML');
            exit();
        }
        $accountCount=(int)$text;
    }

    $id=(int)$match[1];
    $sid=(int)$respd['server_id'];
    $price=achbotStandardPurchasePrice($userInfo,$botState,(int)$id,$sid,(int)$respd['price'],
        $accountCount??1,(int)$from_id,(int)$admin);
    $agentBought=$match['buyType']!=='none';
    if ($price===null) {achbotPurchaseFailure($planSelectionCallback);return;}
    $hash_id=RandomString();$time=time();
    if (isset($accountCount)) {
        $stmt=$connection->prepare("INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,volume,day,price,request_date,state,agent_bought,agent_count)
            VALUES (?,?,'BUY_SUB',?,?,'0','0',?,?,'pending',?,?)");
        $stmt->bind_param("siiiiiii",$hash_id,$from_id,$id,$sid,$price,$time,$agentBought,$accountCount);
    } else {
        $stmt=$connection->prepare("INSERT INTO pays(hash_id,description,user_id,type,plan_id,server_id,volume,day,price,request_date,state,agent_bought)
            VALUES (?,?,?,'BUY_SUB',?,?,'0','0',?,?,'pending',?)");
        $stmt->bind_param("ssiiiiii",$hash_id,$remark,$from_id,$id,$sid,$price,$time,$agentBought);
    }
    $rowId=achbotPayUxInsertDraft($connection,(int)$from_id,$stmt,achbotAgencyQuotePolicy($userInfo,$botState,(int)$id,$sid),false,$respd,$botState,$planSelectionCallback?null:$userInfo);
    $stmt->close();
    achbotPresentPurchaseDraft($connection,$rowId,(int)$from_id,$botState,$botUrl,$planSelectionCallback?(int)$message_id:null);
    return;
}
