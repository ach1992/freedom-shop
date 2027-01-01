<?php
/** AChBot V7: immutable V6.1 purchase or plan route. */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
use AchBot\Telegram\Presentation\Authored;

use AchBot\Telegram\Presentation\CatalogOffsets;
require_once __DIR__.'/../Telegram/Presentation.php';
require_once __DIR__ . '/../../messages/loader.php'; // ACHBOT_TEXT_CATALOG


require_once __DIR__ . '/../Finance/PaymentLifecycle.php';
require_once __DIR__.'/../Telegram/Conversation.php';

if(preg_match('/\AselectServer(?<serverId>[1-9][0-9]*)_(?<buyType>none|one|much)\z/D',$data, $match) && achbotCustomerSaleAllowed($botState,(int)$from_id,(int)$admin) ) {
    if (!achbotPurchaseModeAllowed($userInfo,$botState,$match['buyType'])) return;
    $sid = $match['serverId'];
        
    $categories=[];
    foreach (achbotCustomerPurchasePlans($connection,$userInfo,$botState,$match['buyType'],(int)$from_id,(int)$admin,(int)$sid) as $plan)
        $categories[(int)$plan['catid']]=$plan['category_title'];
    if (!$categories) {
        alert(\achbotMessage('legacy_messages.category_not_avilable'));
    } else {
        ksort($categories);
        $keyboard=[];
        foreach ($categories as $id=>$name)
            $keyboard[]=Authored::label('category',(int)$id,$name)+['callback_data'=>"selectCategory{$id}_{$sid}_{$match['buyType']}"];
        alert(\achbotMessage('legacy_messages.receive_categories'));

        $keyboard[] = \achbotInlineButton(\achbotMessage('legacy_buttons.back_to_main'),($match['buyType'] == "one"?"agentOneBuy":($match['buyType'] == "much"?"agentMuchBuy":"buySubscription")));
        $keyboard = array_chunk($keyboard,1);
        editText($message_id,\achbotMessage('legacy_messages.buy_sub_select_category'), json_encode(['inline_keyboard'=>$keyboard]));
    }

}
if(preg_match('/\AselectCategory(?<categoryId>[1-9][0-9]*)_(?<serverId>[1-9][0-9]*)_(?<buyType>none|one|much)\z/D',$data,$match) && achbotCustomerSaleAllowed($botState,(int)$from_id,(int)$admin)) {
    if (!achbotPurchaseModeAllowed($userInfo,$botState,$match['buyType'])) return;
    $call_id = $match['categoryId'];
    $sid = $match['serverId'];
    $respd=achbotCustomerPurchasePlans($connection,$userInfo,$botState,$match['buyType'],(int)$from_id,(int)$admin,(int)$sid,(int)$call_id);
    $custom=$respd!==[] && achbotCustomPurchaseEnabled($botState,$match['buyType']);
    if(!$respd && !$custom){
        alert(\achbotMessage('legacy_messages.no_plan_available'));
    }else{
        alert(\achbotMessage('legacy_messages.receive_plans'));
        $keyboard = [achbotCatalogueContextRow($respd[0])];
        require_once __DIR__.'/../Finance/PromotionRules.php';
        // Project ordinary prices for the primary admin only on this list.
        // Campaign audience, history and availability still use the real actor.
        $actor=(int)$from_id;
        $prices=[];
        foreach ($respd as $plan) {
            $id=(int)$plan['id'];
            $prices[$id]=$actor===(int)$admin && $actor>0 ? (int)$plan['price'] :
                achbotStandardPurchasePrice($userInfo,$botState,$id,(int)$sid,(int)$plan['price'],1,$actor,(int)$admin);
        }
        $offers=achbotPromotionCatalogue($connection,$actor,(int)$admin,$userInfo,$botState,$respd,$match['buyType'],'standard',time(),$prices);
        foreach ($respd as $file) {
            $id=(int)$file['id'];
            if ($prices[$id]===null) continue;
            $view=achbotCataloguePlanPresentation($file,$prices[$id],$offers[$id]??null);
            $callback=$view['pages'] ?
                "catalogueDetail{$id}_{$call_id}_{$match['buyType']}_standard_0" :
                "selectPlan{$id}_{$call_id}_{$match['buyType']}";
            $keyboard[]=[Authored::label('plan',(int)$id,$file['title'],$view['prefix'],$view['suffix'])+['callback_data'=>$callback]];
        }
        if($custom){
	        $keyboard[] = [['text' => \achbotMessage('legacy_messages.buy_custom_plan'), 'callback_data' => "selectCustomPlan{$call_id}_{$sid}_{$match['buyType']}"]];
        }
        $keyboard[] = [\achbotInlineButton(\achbotMessage('legacy_buttons.back_to_main'),"selectServer{$sid}_{$match['buyType']}")];
        $keys=json_encode(['inline_keyboard'=>$keyboard]);
        $body=achbotMessage('legacy_messages.buy_sub_select_plan');
        if (!achbotPayUxNavigateBack($connection,(int)$from_id,(int)$message_id,$body,$keys))
            editText($message_id,$body,$keys);
    }

}
if(preg_match('/\AselectCustomPlan(?<categoryId>[1-9][0-9]*)_(?<serverId>[1-9][0-9]*)_(?<buyType>none|one)\z/D',$data,$match) && achbotCustomerSaleAllowed($botState,(int)$from_id,(int)$admin)) {
    if (!achbotPurchaseModeAllowed($userInfo,$botState,$match['buyType'])) return;
    $call_id = $match['categoryId'];
    $sid = $match['serverId'];
    $respd=achbotCustomerCustomPlans($connection,$userInfo,$botState,$match['buyType'],(int)$from_id,(int)$admin,(int)$sid,(int)$call_id);
    if (!$respd) {alert(achbotMessage('legacy_messages.no_plan_available'));return;}
    alert(\achbotMessage('legacy_messages.receive_plans'));
    $keyboard = [achbotCatalogueContextRow($respd[0])];
    require_once __DIR__.'/../Finance/PromotionRules.php';
    $offers=achbotPromotionCatalogue($connection,(int)$from_id,(int)$admin,$userInfo,$botState,$respd,$match['buyType'],'custom',time());
    foreach($respd as $file){
        $id = $file['id'];
        $rates=['volume'=>achbotAgencyPrice($userInfo,$botState,(int)$id,(int)$sid,(int)$botState['gbPrice'])[0],
                'days'=>achbotAgencyPrice($userInfo,$botState,(int)$id,(int)$sid,(int)$botState['dayPrice'])[0]];
        $view=achbotCataloguePlanPresentation($file,0,$offers[(int)$id]??null,$rates);
        $callback=$view['pages'] ?
            "catalogueDetail{$id}_{$call_id}_{$match['buyType']}_custom_0" :
            "selectCustomePlan{$id}_{$call_id}_{$match['buyType']}";
        $keyboard[]=[Authored::label('plan',(int)$id,$file['title'],$view['prefix'],$view['suffix'])+['callback_data'=>$callback]];
    }
    $keyboard[] = [\achbotInlineButton(\achbotMessage('legacy_buttons.back_to_main'),"selectServer{$sid}_{$match['buyType']}")];
    editText($message_id, \achbotMessage('legacy_messages.select_one_plan_to_edit'), json_encode(['inline_keyboard'=>$keyboard]));

}
if (preg_match('/\AcatalogueDetail([1-9][0-9]*)_([1-9][0-9]*)_(none|one|much)_(standard|custom)_([0-9]+)\z/D',(string)$data,$detail)) {
    $actor=(int)$from_id;$pid=(int)$detail[1];$cid=(int)$detail[2];$mode=$detail[3];$variant=$detail[4];
    if (!\AchBot\Telegram\Conversation\verifiedCallback($update,$actor,(int)$message_id)) return;
    $facts=achbotCatalogueDetailFacts($connection,$userInfo,$botState,$actor,(int)$admin,$pid,$cid,$mode,$variant,time());
    if (!$facts) {alert(achbotMessage('purchase.catalogue.alert.67fda139df'),true);return;}
    // A customer discount alone can open details from the primary admin's
    // list. Fall back to the current free plan if that offer does not apply.
    $adminPreview=$actor===(int)$admin && $variant==='standard';
    [$body,$keys,$rich]=achbotCatalogueDetailProjection($facts,$mode,$variant,(int)$detail[5],$adminPreview);
    if ($rich!==null && \AchBot\Presentation\Customer\deliver([$rich['blocks'],$keys,'skip_entity_detection'=>true],$actor,(int)$message_id,true)!==null) return;
    \AchBot\Telegram\Conversation\replaceTransient($actor,(int)$message_id,$body,$keys);
    return;
}
if(preg_match('/\AselectCustomePlan(?<planId>[1-9][0-9]*)_(?<categoryId>[1-9][0-9]*)_(?<buyType>none|one)\z/D',$data, $match) && achbotCustomerSaleAllowed($botState,(int)$from_id,(int)$admin)){
    $plan=achbotCustomerCustomPlan($connection,$userInfo,$botState,$match['buyType'],(int)$from_id,(int)$admin,
        (int)$match['categoryId'],(int)$match['planId']);
    if (!$plan) {
        alert(achbotMessage('purchase.catalogue.alert.67fda139df'), true);
        return;
    }
    if (!\AchBot\Telegram\Conversation\source($update,(int)$from_id,true) ||
        !\AchBot\Telegram\Conversation\transitionEditor($connection,(int)$from_id,$userInfo,
            "selectCustomPlanGB".$match[1]."_".$match[2]."_".$match['buyType'],update:$update)) return;
    [$price]=achbotAgencyPrice($userInfo,$botState,(int)$plan['id'],(int)$plan['server_id'],(int)$botState['gbPrice']);
    $prompt=sendMessage(CatalogOffsets::replace(\achbotMessage('legacy_messages.customer_custome_plan_volume'),['VOLUME-PRICE'=>$price]),$cancelKey, 'HTML');
    if (\AchBot\Telegram\Conversation\acknowledgedMessage($prompt,(int)$from_id)!==null)
        try {delMessage();}catch(Throwable $ignored) {}
    return;
}
if(isset($update->message->text) && \AchBot\Telegram\Conversation\source($update,(int)$from_id,false)!==null &&
    (($achbotCustomVolumeStep=preg_match('/\AselectCustomPlanGB(?<planId>[1-9][0-9]*)_(?<categoryId>[1-9][0-9]*)_(?<buyType>none|one)\z/D',$userInfo['step'],$match)===1) ||
        preg_match('/\AselectCustomPlanDay(?<planId>[1-9][0-9]*)_(?<categoryId>[1-9][0-9]*)_(?<accountCount>[1-9][0-9]*)_(?<buyType>none|one)\z/D',$userInfo['step'],$match)) &&
    achbotCustomerSaleAllowed($botState,(int)$from_id,(int)$admin) && $text != \achbotMessage('legacy_buttons.cancel')){
    $plan=achbotCustomerCustomPlan($connection,$userInfo,$botState,$match['buyType'],(int)$from_id,(int)$admin,
        (int)$match['categoryId'],(int)$match['planId']);
    if (!$plan) return;
    require_once __DIR__.'/../Presentation/Text.php';
    $text=\AchBot\Presentation\Text\decimalDigits($text);
    if(!is_numeric($text)){
        sendMessage(\achbotMessage('purchase.catalogue.message.ef774be0a5'), null, 'HTML');
        exit();
    }
    elseif($text <1){
        sendMessage(\achbotMessage('purchase.catalogue.message.05308dd049'), null, 'HTML');
        exit();
    }
    elseif(strstr($text,".")){
        sendMessage($achbotCustomVolumeStep?\achbotMessage('purchase.catalogue.message.bf8ff96ef3'):
            \achbotMessage('purchase.catalogue.message.3fbe481726'), null, 'HTML');
        exit();
    }
    elseif(substr($text, 0, 1) == '0'){
        sendMessage(\achbotMessage('purchase.catalogue.message.b989e71b4f'), null, 'HTML');
        exit();
    }
    $units=achbotWholeServiceUnits($text,$achbotCustomVolumeStep?achbotServiceVolumeMax():achbotServiceDaysMax());
    if ($units===null || !preg_match('/^[1-9][0-9]*$/D',(string)$text)) return;

    if ($achbotCustomVolumeStep) {
        $id=(int)$plan['id'];
        [$price]=achbotAgencyPrice($userInfo,$botState,$id,(int)$plan['server_id'],(int)$botState['dayPrice']);
        if (!\AchBot\Telegram\Conversation\transitionEditor($connection,(int)$from_id,$userInfo,
            "selectCustomPlanDay".$id."_".$match['categoryId']."_".$units."_".$match['buyType'])) return;
        sendMessage(CatalogOffsets::replace(\achbotMessage('legacy_messages.customer_custome_plan_day'),['DAY-PRICE'=>$price]), $cancelKey, 'HTML');
        return;
    }
    if (!\AchBot\Telegram\Conversation\transitionEditor($connection,(int)$from_id,$userInfo,
        "enterCustomPlanName".$match['planId']."_".$match['categoryId']."_".$match['accountCount']."_".$units."_".$match['buyType'])) return;
    sendMessage(\achbotMessage('legacy_messages.customer_custome_plan_name'), $cancelKey, 'HTML');
    return;
}

if(isset($update->message->text) && \AchBot\Telegram\Conversation\source($update,(int)$from_id,false)!==null && preg_match('/\AenterCustomPlanName([1-9][0-9]*)_([1-9][0-9]*)_([1-9][0-9]*)_([1-9][0-9]*)_(?<buyType>none|one)\z/D',$userInfo['step'],$match) &&
    achbotCustomerSaleAllowed($botState,(int)$from_id,(int)$admin) && $text!=achbotMessage('legacy_buttons.cancel')){
    if (!achbotSupportsPlan($connection,(int)$match[1])) {
        alert(achbotMessage('purchase.catalogue.alert.10fd7f4fa9'),true);return;
    }
        $id = $match[1]; 
    	$call_id = $match[2]; 
    	$volume = $match[3]; 
        $days = $match[4]; 
        // Single custom names become durable remote usernames; the
        // final admission independently checks persisted data.
        require_once __DIR__.'/../Finance/ServiceEffects.php';
        if (!achbotEffectValidUsername((string)$text) ||
            preg_match('/^[a-z]+[0-9]+$/D',(string)$text)!==1) {
            sendMessage(\achbotMessage('legacy_messages.incorrect_config_name'), null, 'HTML');
            exit();
        }
    $respd=achbotCustomerCustomPlan($connection,$userInfo,$botState,$match['buyType'],(int)$from_id,(int)$admin,(int)$call_id,(int)$id);
    if (!$respd) {
        alert(achbotMessage('purchase.catalogue.alert.10fd7f4fa9'),true);return;
    }
    $sid=$respd['server_id'];
    $volume=achbotWholeServiceUnits($volume,achbotServiceVolumeMax());
    $days=achbotWholeServiceUnits($days,achbotServiceDaysMax());
    $agentBought=$match['buyType']!=='none';
    $price=$volume===null || $days===null?null:achbotCustomPurchasePrice($userInfo,$botState,(int)$id,(int)$sid,$volume,$days);
    if ($price===null) {
        alert(achbotMessage('purchase.catalogue.alert.201380d8bf'),true);return;
    }
        $hash_id = RandomString(); 

         
        $time = time(); 
        $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `server_id`, `volume`, `day`, `price`, `request_date`, `state`, `agent_bought`) 
									VALUES (?, ?, ?, 'BUY_SUB', ?, ?, ?, ?, ?, ?, 'pending', ?)"); 
		$stmt->bind_param("ssiiiiiiii", $hash_id, $text, $from_id, $id, $sid, $volume, $days, $price, $time, $agentBought); 
        $rowId=achbotPayUxInsertDraft($connection,(int)$from_id,$stmt,achbotAgencyQuotePolicy($userInfo,$botState,(int)$id,(int)$sid),false,[],$botState,$userInfo);
        $stmt->close();
        if ($rowId<=0) {
            alert(\achbotMessage('purchase.catalogue.alert.201380d8bf'),true);
            return;
        }
    require_once __DIR__.'/CheckoutPresentation.php';
    \AchBot\Telegram\Conversation\removeReplyKeyboard(achbotMessage('legacy_messages.saved_successfuly'));
    if (!achbotRenderNewCheckoutDraft($connection,$rowId,(int)$from_id,$botState,$botUrl))
        sendMessage(achbotMessage('purchase.catalogue.alert.201380d8bf'),null,'HTML');
    return;
}
