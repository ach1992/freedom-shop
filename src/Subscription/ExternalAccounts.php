<?php
/** AChBot V6: original Telegram account/subscription routes; keep caller scope. */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../../messages/loader.php'; // ACHBOT_TEXT_CATALOG
require_once __DIR__.'/../Telegram/Conversation.php';



require_once __DIR__.'/ImportPreview.php';

function achbotExternalImportProof(array $server,object $remote,string $input): ?array {
    if (!is_string($remote->username??null)) return null;
    require_once __DIR__.'/../Panel/ServiceLifecycle.php';
    $observation=achbotServiceObservation($remote,$remote->username);
    $supplied=achbotExternalSubscriptionParts($input);
    if (!$observation['verified'] || !$supplied) return null;
    // Optional provider adapters supply an already verified native bearer
    // proof. Rotating native tokens must never be compared to a newly issued URL.
    $proof=$remote->provider_import_proof??null;
    if (is_array($proof)) {
        if (($proof['verified']??false)!==true ||
            ($proof['provider']??null)!==($server['type']??null) ||
            (int)($proof['server_id']??0)!==(int)($server['id']??0) ||
            !is_string($proof['input_sha256']??null) ||
            !hash_equals($proof['input_sha256'],hash('sha256',$input)) ||
            !is_string($proof['token']??null) ||
            !hash_equals($proof['token'],$supplied['token']) ||
            !array_key_exists('expiry',$proof) || $proof['expiry']!==$observation['expire'] ||
            ($proof['status']??null)!==$observation['status']) return null;
        $proof['observation']=$observation;
        return $proof;
    }
    return null;
}
function achbotExternalImportFrame($update,int $actor,string $callback): bool {
    $q=$update->callback_query??null;$m=$q->message??null;
    return is_object($update) && is_int($update->update_id??null) && $update->update_id>0 &&
        is_object($q) && ($q->data??null)===$callback &&
        (int)($q->from->id??0)===$actor && is_object($m) &&
        ($m->chat->type??null)==='private' && (int)($m->chat->id??0)===$actor;
}

// BEGIN Edit by ACh
if ($data==='showUUIDLeft') {
    $actor=(int)$from_id;
    if (!achbotExternalImportFrame($update,$actor,$data)) return;
    try {
        if (!$connection->begin_transaction()) throw new RuntimeException('import_entry_begin');
        $q=$connection->prepare('SELECT id,step,temp,isAdmin FROM users WHERE userid=? LIMIT 2 FOR UPDATE');
        $q->bind_param('i',$actor);$q->execute();$rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
        if (count($rows)!==1 || $rows[0]['step']==='banned' ||
            $rows[0]['step']!==($userInfo['step']??null) || $rows[0]['temp']!==($userInfo['temp']??null) ||
            !\AchBot\Telegram\Conversation\editorAcceptsUpdate($rows[0],$actor,$update) ||
            str_starts_with((string)$rows[0]['step'],'achbotDirectGift') ||
            str_starts_with((string)$rows[0]['step'],'achbotExempt:') ||
            (($botState['searchState']??'off')!=='on' && $actor!==(int)$admin && (int)$rows[0]['isAdmin']!==1)) {
            $connection->rollback();return;
        }
        $id=(int)$rows[0]['id'];
        achbotImportPreviewClearLocked($connection,$actor);
        $q=achbotProviderStatement($connection,"UPDATE users SET step='showAccount',temp=NULL WHERE id=? AND userid=?",'ii',[$id,$actor]);
        // Re-entering an already empty wizard is a legitimate no-op.
        $changed=$q->affected_rows;$q->close();
        if ($connection->warning_count!==0 || ($changed!==1 &&
            ($rows[0]['step']!=='showAccount' || $rows[0]['temp']!==null)))
            throw new RuntimeException('import_entry_write');
        if (!$connection->commit()) throw new RuntimeException('import_entry_commit_unknown');
    } catch (Throwable $error) {
        try {$connection->rollback();} catch (Throwable $ignored) {}
        error_log('achbot_existing_subscription_entry_deferred');return;
    }
    $promptReply=sendMessage(\achbotCurrentMessage('send_config_uuid'), $cancelKey,'HTML');
    \AchBot\Telegram\Conversation\retireTransientAfterSend($promptReply,(int)$from_id,(int)$message_id);
    return;
}

function extractUsernameFromLink($text) {
    $text = trim($text);

    $parts=achbotExternalSubscriptionParts($text);
    if (!$parts) return null;
    $token=$parts['token'];
    $token = strtr($token, '-_', '+/');
    $token = preg_replace('/\s+/', '', $token);

    for ($cut = 0; $cut <= 4; $cut++) {
        $candidate = $cut > 0 ? substr($token, 0, -$cut) : $token;
        if ($candidate === '') {
            continue;
        }

        $mod = strlen($candidate) % 4;

        if ($mod == 1) {
            continue;
        }

        if ($mod > 0) {
            $candidate .= str_repeat('=', 4 - $mod);
        }

        $decoded = base64_decode($candidate, true);
        if ($decoded === false || $decoded === '') {
            continue;
        }

        if (strpos($decoded, ',') !== false) {
            $parts = explode(',', $decoded, 2);
            $username = trim($parts[0]);

            if ($username !== '') {
                return $username;
            }
        }

        // fallback
        $decoded = preg_replace('/[^\x20-\x7E]/', '', $decoded);
        if ($decoded !== '' && strpos($decoded, ',') !== false) {
            $parts = explode(',', $decoded, 2);
            $username = trim($parts[0]);

            if ($username !== '') {
                return $username;
            }
        }
    }

    return null;
}

if ($userInfo['step'] == "showAccount" && $text != \achbotMessage('legacy_buttons.cancel')) {
    // Let the confirmation route answer stale clicks while a new link is awaited.
    if (achbotImportCallback((string)$data)!==null) return 1;
    try {require_once __DIR__.'/GiftBatch.php';achbotGiftTelegramSource($update,$from_id,$chat_id,$message_id,$text);}
    catch (Throwable $error) {return;}
    date_default_timezone_set('Asia/Tehran');

    $originalLink = trim($text);
    $username = extractUsernameFromLink($originalLink);
    $parts=achbotExternalSubscriptionParts($originalLink);
    if (!$parts) {
        sendMessage(\achbotMessage('subscription.external_accounts.extract_username_from_link.message.02e023c2c2'), $cancelKey, 'HTML');
        return;
    }
    sendMessage(\achbotMessage('subscription.external_accounts.extract_username_from_link.message.4c80cbd8b8'), $removeKeyboard, 'HTML');
    $stmt = $connection->prepare("SELECT c.* FROM server_config c JOIN server_info i ON i.id=c.id WHERE i.active=1 AND c.type IN (".achbotProviderSqlTypes().") ORDER BY c.id");
    $stmt->execute();$serversList=$stmt->get_result();$stmt->close();
    $matches=[];
    while ($row=$serversList->fetch_assoc()) {
        try {
            $currentServerId=(int)$row['id'];
            $userData=achbotProviderExistingUser($connection,$currentServerId,$originalLink,$username);
            $proof=achbotExternalImportProof($row,$userData,$originalLink);
            if ($proof!==null) {
                // The backend may prove multiple logical entries are one
                // physical account. Distinct or unproved targets stay ambiguous.
                $identity=is_string($proof['identity_key']??null)?$proof['identity_key']:'server:'.$currentServerId;
                $matches[$identity]??=['server'=>$currentServerId,'remote'=>$userData,'proof'=>$proof,'type'=>$row['type']];
            }
        } catch (Throwable $error) {
            error_log('achbot_existing_subscription_lookup_deferred');
        }
    }
    $found=count($matches)===1;$config=null;$serverId=0;
    if ($found) {
        $match=array_values($matches)[0];$serverId=$match['server'];$config=$match['remote'];$proof=$match['proof'];
    }
    if (!$found || empty($config)) {
        sendMessage(\achbotMessage('subscription.manual_accounts.import_unverified'), $cancelKey, 'HTML');
        exit();
    }

    $remark=$config->username;
    $token=$proof['token'];$observation=$proof['observation'];
    require_once __DIR__.'/AccountDetails.php';
    $staffPreview=$from_id == $admin || $userInfo['isAdmin'] == true;
    $observation+=['found'=>true,'uncertain'=>false];
    $state=\AchBot\Subscription\AccountDetails\getOrderStatusText($observation,$match['type']);
    $unlimited=\achbotMessage('subscription.account_deletion.no_dont_delete.text.5e6ee5eaa1');
    $total=$observation['quota']===null?$unlimited:sumerize($observation['quota']);
    $totalUsed=sumerize($observation['used']);
    $leftMb=$observation['remaining']===null?$unlimited:sumerize($observation['remaining']);
    $expire=$observation['expire'];
    $expiryTime=$expire===null?$unlimited:jdate('Y-m-d H:i:s',$expire,'','Asia/Tehran','en');
    $remainingTime=$staffPreview?($expire===null?$unlimited:max(0,(int)floor(($expire-time())/86400)))
        :\AchBot\Subscription\AccountDetails\remainingTimeLabel($observation,time());
    $timeLabel=$staffPreview?\achbotMessage('subscription.external_accounts.extract_username_from_link.button.f5f1dcdabf')
        :\achbotMessage('subscription.account_details.remaining_time');
    $configLocation=[
        'remark'=>$remark,'username'=>$remark,'server_id'=>$serverId,
        'import_url'=>$originalLink,'provider'=>$match['type']
    ];

    $keyboard = [
        [
            \achbotInlineButton($state ?? " ","wizwizch"),
            \achbotInlineButton(\achbotMessage('subscription.external_accounts.extract_username_from_link.button.e2fee6e8d7'),"wizwizch"),
        ],
        [
            ['text' => $remark ?? " ", 'callback_data' => "wizwizch"],
            \achbotInlineButton(\achbotMessage('subscription.external_accounts.extract_username_from_link.button.da22eb1607'),"wizwizch"),
        ],
        [
            ['text' => $totalUsed ?? " ", 'callback_data' => "wizwizch"],
            \achbotInlineButton(\achbotMessage('subscription.external_accounts.extract_username_from_link.button.ba58ec87db'),"wizwizch"),
        ],
        [
            ['text' => $total ?? " ", 'callback_data' => "wizwizch"],
            \achbotInlineButton(\achbotMessage('subscription.external_accounts.extract_username_from_link.button.4ab7460a09'),"wizwizch"),
        ],
        [
            ['text' => $leftMb ?? " ", 'callback_data' => "wizwizch"],
            \achbotInlineButton(\achbotMessage('subscription.external_accounts.extract_username_from_link.button.ae4f062fc5'),"wizwizch"),
        ],
        [
            ['text' => $expiryTime ?? " ", 'callback_data' => "wizwizch"],
            \achbotInlineButton(\achbotMessage('subscription.external_accounts.extract_username_from_link.button.b7fed20dcb'),"wizwizch"),
        ],
        [
            ['text' => $remainingTime, 'callback_data' => "wizwizch"],
            \achbotInlineButton($timeLabel,"wizwizch"),
        ],
    ];

    $configLocation['import_action']=achbotImportAction($serverId,$staffPreview);
    if ($staffPreview) {
        if (empty($userInfo['addToCustomerClicked']) || $userInfo['addToCustomerClicked'] != true) {
            $keyboard[] = [['text' => \achbotMessage('subscription.external_accounts.extract_username_from_link.button.8ce785e9a5'), 'callback_data' => $configLocation['import_action']]];
        }
    } else {
        $keyboard[] = [['text' => \achbotMessage('subscription.external_accounts.extract_username_from_link.button.387c334ec1'), 'callback_data' => $configLocation['import_action']]];
    }

    $keyboard[] = [['text' => \achbotMessage('subscription.external_accounts.extract_username_from_link.button.a4ebab2a7b'), 'callback_data' => "mainMenu"]];
    $keys = json_encode(['inline_keyboard' => $keyboard]);

    try {
        if (!achbotExternalImportStorePreview($connection,(int)$from_id,$userInfo,$configLocation,$token)) return;
    } catch (Throwable $error) {
        error_log('achbot_existing_subscription_preview_deferred');
        sendMessage(\achbotMessage('subscription.manual_accounts.import_under_review'), null, 'HTML');
        return;
    }
    $userInfo['step']='none';$userInfo['temp']=json_encode($configLocation,JSON_UNESCAPED_UNICODE);

    $copy=$staffPreview?\achbotMessage('subscription.external_accounts.extract_username_from_link.message.b2f5ea228c')
        :\achbotMessage('subscription.external_accounts.customer_preview');
    if (!$staffPreview && ($GLOBALS['achbotTelegramPresentation']['rich_customer_enabled']??false)===true) {
        require_once __DIR__.'/../Presentation/Previews.php';
        $view=\AchBot\Presentation\Previews\subscription($copy,$keyboard);
        if (\AchBot\Presentation\Customer\deliver($view,(int)$from_id,null)!==null) return;
    }
    sendMessage($copy,$keys,'HTML');
}

