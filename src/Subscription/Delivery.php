<?php
/** AChBot shared native purchase delivery and QR transport. */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }
use AchBot\Telegram\Presentation\CatalogOffsets;

require_once __DIR__.'/Presentation.php';
require_once __DIR__.'/../Plans/Units.php';


function achbotDeliveryGuidance(bool $backup): string {
    $hint=achbotMessage('subscription.buy_helpers.build_links_and_send_qr.acc_text.a2bb8da6b7');
    return $backup?achbotCompose($hint,' ',achbotMessage('subscription.buy_helpers.build_links_and_send_qr.acc_text.d5f471a600')):$hint;
}

/** Only text-visible selections enter the authenticated view. Never use
 * the independent QR list to restore a hidden credential. */
function achbotDeliveryView(array $presentation,string $login,string $volume,string $days): array {
    $names=[];
    foreach ($presentation['config_names']??[] as $name) {
        // A percent-encoded fragment may contain invalid UTF-8 or controls.
        // Keep the native URI intact even when the optional label is unusable.
        $names[]=preg_match('/\A[^\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]*\z/u',$name)===1
            ?trim($name):'';
    }
    return ['login'=>$login,'volume'=>$volume,'days'=>$days,
        'primary'=>$presentation['subscription_url'],'backups'=>$presentation['visible_backups']??[],
        'configs'=>$presentation['links'],'names'=>$names,'notice'=>$presentation['notice_html']];
}

function achbotDeliveryViewValid(mixed $view): bool {
    if (!is_array($view) || array_keys($view)!==['login','volume','days','primary','backups','configs','names','notice'])
        return false;
    foreach (['login','volume','days','primary','notice'] as $field) if (!is_string($view[$field])) return false;
    foreach (['backups','configs','names'] as $field) {
        if (!is_array($view[$field]) || !array_is_list($view[$field])) return false;
        foreach ($view[$field] as $item) if (!is_string($item) || ($field!=='names' && $item==='')) return false;
    }
    return count($view['configs'])===count($view['names']);
}

/** Shared pure purchase rendering, without Telegram or a payment attempt. */
function achbotPurchaseRenderPacket(string $provider,array $native,array $botState,array $options,
    string $botUsername,string $remark,$volume,$days): array {
    $presentation = \AchBot\Subscription\Presentation\present(
        $provider, $native, $botState, $options, 'delivery'
    );
    $qrLink = $presentation['qr_link'];
    $safeRemark = \AchBot\Subscription\Presentation\escape($remark);
    $safeVolume = \AchBot\Subscription\Presentation\escape(achbotUnitLabel($volume,'volume',true));
    $dayLabel=achbotUnitLabel($days,'days');
    $safeDays = \AchBot\Subscription\Presentation\escape($dayLabel);
    $compose = static function(array $presentation) use ($safeRemark, $safeVolume, $safeDays): string {
        $chunks[] = \achbotMessage('subscription.buy_helpers.build_links_and_send_qr.acc_text.698f512161', ['safeRemark' => $safeRemark, 'safeVolume' => $safeVolume, 'safeDays' => $safeDays]);
        if ($presentation['config_html'] !== '') {
            $chunks[] = \achbotMessage('subscription.buy_helpers.build_links_and_send_qr.acc_text.2f530a8e37');
            $chunks[] = $presentation['config_html'] . "\n\n";
        }
        if ($presentation['subscription_html'] !== '') {
            $chunks[] = \achbotMessage('subscription.buy_helpers.build_links_and_send_qr.acc_text.8eb803f6b0');
            $chunks[] = $presentation['subscription_html'];
        }
        if ($presentation['backup_html'] !== '') {
            $chunks[] = \achbotCompose("\n", $presentation['backup_html']);
        }
        if ($presentation['subscription_url'] !== '')
            $chunks[]=achbotCompose("\n\n",achbotDeliveryGuidance($presentation['backup_html']!==''));
        if ($presentation['notice_html'] !== '') {
            $chunks[] = \achbotCompose("\n\n", $presentation['notice_html']);
        }

        return CatalogOffsets::join('',$chunks);
    };
    $extra=[];
    if (($GLOBALS['achbotTelegramPresentation']['rich_customer_enabled']??false)===true) {
        // Snapshot before the ordinary text budget removes trailing configs.
        $extra['purchase']=achbotDeliveryView($presentation,$remark,achbotUnitLabel($volume,'volume'),$dayLabel);
        if ($qrLink!=='') $extra['qr_caption']=$presentation['qr_mode']==='first_config'
            ?achbotMessage('delivery.qr_config'):achbotMessage('delivery.qr_subscription');
    }
    $acc_text = \AchBot\Subscription\Presentation\fitMessage($presentation, $compose, delivery:true);

    $btnText = \achbotMessage('legacy_buttons.start_bot');
    $u = $botUsername;

    if ($u !== '') {
        $keys = json_encode([
            'inline_keyboard' => [
                [\achbotInlineButton($btnText,"https://t.me/{$u}?start=mainMenu",url:true)]
            ]
        ], JSON_UNESCAPED_UNICODE);
    } else {
        $keys = json_encode([
            'inline_keyboard' => [
                [[
                    'text' => $btnText,
                    'callback_data' => "mySubscriptions"
                ]]
            ]
        ], JSON_UNESCAPED_UNICODE);
    }

    return ['caption'=>$acc_text,'keys'=>$keys,'qr'=>$qrLink]+$extra;
}

/** Render verified native credentials once, without performing delivery. */
function achbotNonpaidPurchasePacket(mysqli $db,string $provider,int $serverId,array $serverConfig,
    array $botState,string $botUsername,string $botUrl,string $remark,object $response,
    $volume,$days,int $uid): array {
    if (!achbotSupportsProviderType($provider)) throw new UnexpectedValueException('unsupported_panel');
    $subscription=(string)($response->subscription_url??'');
    $links=$response->links??[];
    $native=['links'=>$links,'subscription_url'=>$subscription,
        'backup_urls'=>\AchBot\Subscription\Presentation\subscriptionAliases($subscription,
            $serverConfig['sub_links']??'')];
    require_once __DIR__.'/ServerDisplaySettings.php';
    $options=achbotServerDisplayOptions($db,$serverId,$provider);
    return ['link'=>json_encode($links,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),
        'packet'=>['kind'=>'qr','uid'=>$uid,'bot_url'=>$botUrl]+
            achbotPurchaseRenderPacket($provider,$native,$botState,$options,$botUsername,$remark,$volume,$days)];
}

/** Freeze the real Telegram message boundaries before the completion commit.
 * No QR for an empty link; the original keyboard belongs to the last text. */
function achbotSubscriptionDeliveryParts(array $packet): array {
    if ($packet['kind']==='text') {
        return [CatalogOffsets::freeze(['kind'=>'text','text'=>$packet['text'],'keys'=>$packet['keys']??null,
            'mode'=>$packet['mode']==='plain'?null:'HTML'])];
    }
    if ($packet['kind']!=='qr') throw new InvalidArgumentException('delivery_packet_kind');
    $parts=[];
    if ($packet['qr']!=='') {
        $caption=$packet['qr_caption']??null;
        $photo=['kind'=>'qr','qr'=>$packet['qr'],'caption'=>$caption];
        if ($caption!==null && ($offsets=CatalogOffsets::snapshot(['text'=>$caption])))
            $photo['catalog_offsets']=$offsets;
        $parts[]=$photo;
    }
    $text=\AchBot\Subscription\Presentation\messageParts($packet['caption']);
    foreach ($text as $index=>$part) {
        $body=['kind'=>'text','text'=>$part,'keys'=>$index===count($text)-1?$packet['keys']:null,'mode'=>'HTML'];
        if (count($text)===1 && isset($packet['purchase'])) $body['purchase']=$packet['purchase'];
        $parts[]=CatalogOffsets::freeze($body);
    }
    return $parts;
}

/** Verify a real sent Message, using the same identity contract as reports.
 * Local pre-request failure remains distinct from remote rejection. */
function achbotSubscriptionDeliveryOutcome($response,int $uid): array {
    require_once __DIR__.'/../Telegram/Response.php';
    if ($response instanceof \AchBot\Telegram\Response\PreSendFailure)
        return \AchBot\Telegram\Response\deliveryOutcome($response);
    return \AchBot\Telegram\Response\messageDeliveryOutcome($response,(string)$uid);
}

/** One message effect. Only preparation errors before calling Telegram
 * may be reported as local_failed. Transport exceptions are uncertain. */
function achbotSubscriptionSendQrPart(array $part,int $uid,?string $qrFsDir=null): array {
    require_once __DIR__.'/../Telegram/Response.php';
    if ($part['kind']!=='qr') throw new InvalidArgumentException('delivery_part_kind');
    $fsPath=null;
    try {
        try {
            if (!class_exists('QRcode')) require_once dirname(__DIR__,2).'/phpqrcode/qrlib.php';
            if (!class_exists('QRcode')) throw new RuntimeException('delivery_qr_encoder_missing');
            $dir=$qrFsDir??sys_get_temp_dir();
            $fsPath=@tempnam($dir,'achqr-');
            if ($fsPath===false) throw new RuntimeException('delivery_qr_tempfile_failed');
            QRcode::png($part['qr'],$fsPath,'L',11,4);
            if (!is_file($fsPath) || filesize($fsPath)<=0)
                throw new RuntimeException('delivery_qr_image_missing');
            $file=basename($fsPath).'.png';
            $photo=class_exists('CURLFile')?new CURLFile($fsPath,'image/png',$file):$fsPath;
        } catch (Throwable $error) {
            error_log('achbot_qr_prepare_failed class='.get_class($error));
            // No transport call occurred. Use the existing maintenance
            // deferral interval; do not invent a Telegram rejection code.
            return ['result'=>'local_failed','code'=>null,'retry_after'=>120];
        }
        $photoCaption=$part['caption'];
        $resPhoto=CatalogOffsets::duringDelivery($part,static fn()=>
            sendPhoto($photo,$photoCaption,null,$photoCaption===null?null:'HTML',$uid));
        return achbotSubscriptionDeliveryOutcome($resPhoto,$uid);
    } finally {
        if (is_string($fsPath)) @unlink($fsPath);
    }
}

function achbotSubscriptionSendPart(array $part,int $uid,?string $qrFsDir=null,?array $rich=null): array {
    if ($part['kind']==='qr') return achbotSubscriptionSendQrPart($part,$uid,$qrFsDir);
    if ($part['kind']!=='text') throw new InvalidArgumentException('delivery_part_kind');
    require_once __DIR__.'/../Telegram/Response.php';
    if (isset($part['purchase']) && ($GLOBALS['achbotTelegramPresentation']['rich_customer_enabled']??false)===true) {
        require_once __DIR__.'/../Presentation/Payment.php';
        $rich=\AchBot\Presentation\Payment\purchase($part['purchase']);
    }
    $text=$part['text'];$keys=$part['keys'];$mode=$part['mode'];
    $res=CatalogOffsets::duringDelivery($part,static fn()=>$rich===null?sendMessage($text,$keys,$mode,$uid):
        \AchBot\Presentation\Payment\send($text,$keys,$uid,$rich,$mode));
    return achbotSubscriptionDeliveryOutcome($res,$uid);
}

if (!function_exists('sendQrFromLink')) {
    function sendQrFromLink(
        string $qrLink,
        string $acc_text,
        string $keys,
        string $botUrl,
        int $uid,
        string $qrPublicPrefix = '',
        ?string $qrFsDir = null,
        ?string $photoCaption = null
    ): bool {
        // Retain the historical whole-packet caller's UX and bool contract.
        // Only new journaled service delivery owns individual durable parts.
        $photoConfirmed=$qrLink==='';
        if ($qrLink!=='') {
            try {
                $photoConfirmed=achbotSubscriptionSendPart(
                    ['kind'=>'qr','qr'=>$qrLink,'caption'=>$photoCaption],$uid,
                    empty($qrFsDir)?getcwd():$qrFsDir)['result']==='acknowledged';
            } catch (Throwable $error) {
                error_log('achbot_qr_photo_unconfirmed class='.get_class($error));
            }
        }
        $textConfirmed=false;
        try {
            $textConfirmed=true;
            foreach (achbotSubscriptionDeliveryParts(['kind'=>'qr','qr'=>'',
                'caption'=>$acc_text,'keys'=>$keys]) as $part) {
                if (achbotSubscriptionSendPart($part,$uid)['result']!=='acknowledged')
                    $textConfirmed=false;
            }
        } catch (Throwable $error) {
            $textConfirmed=false;
            error_log('achbot_account_text_unconfirmed class='.get_class($error));
        }
        return $photoConfirmed && $textConfirmed;
    }
}
