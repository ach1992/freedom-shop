<?php
/**
 * Current-source, network-free acceptance for opt-in Telegram presentation.
 * No production token, account, database or Telegram API operation is used.
 */
require_once __DIR__ . '/../src/Telegram/Presentation.php';

use function AchBot\Telegram\Presentation\prepare;
use function AchBot\Telegram\Presentation\dispatch;
use function AchBot\Telegram\Presentation\decoratedMarkup;

use AchBot\Telegram\Presentation\RichLabel;
use AchBot\Telegram\Presentation\Authored;
use function AchBot\Telegram\Presentation\richButtonRows;
use AchBot\Presentation\AdminRich;
use function AchBot\Telegram\Transport\richWirePayload;

$cases = 0;
function requireSame($expected, $actual, string $why): void {
    global $cases;
    $cases++;
    if ($expected !== $actual) {
        throw new RuntimeException($why . ' expected=' .
            json_encode($expected,JSON_UNESCAPED_UNICODE) . ' actual=' .
            json_encode($actual,JSON_UNESCAPED_UNICODE));
    }
}
function presentationPolicy(bool $premium=true, bool $style=true): array {
    return [
        'premium_emoji_enabled' => $premium,
        'premium_emoji_ids' => [
            '✅' => '1234567890123456789',
            '🧑‍💻' => '9876543210123456789',
            '❌' => '1234567890',
        ],
        'button_styles_enabled' => $style,
        'button_styles' => [
            'callback_data' => ['confirm'=>'success','delete'=>'danger'],
            'reply_text' => ['📞 ارسال شماره'=>'primary'],
        ],
    ];
}

$keys = json_encode([
    'inline_keyboard' => [[
        ['text'=>'✅ تأیید','callback_data'=>'confirm'],
        ['text'=>'🧑‍💻 ارتباط','callback_data'=>'contact'],
        ['text'=>'❌ حذف','callback_data'=>'delete'],
    ]],
], JSON_UNESCAPED_UNICODE);
$base = [
    'chat_id'=>123,'text'=>'✅ <b>انجام شد</b>','parse_mode'=>'HTML',
    'reply_markup'=>$keys
];

unset($GLOBALS['achbotTelegramPresentation']);
requireSame($base, prepare('sendMessage',$base),'default identity for message');
requireSame(['reply_markup'=>$keys],prepare('editMessageReplyMarkup',['reply_markup'=>$keys]),
    'default identity for keyboard edit');
requireSame(['text'=>'*✅ bold*','parse_mode'=>'Markdown'],prepare('sendMessage',
    ['text'=>'*✅ bold*','parse_mode'=>'Markdown']),'old Markdown remains unchanged');
$wire = [];
$ok = (object)['ok'=>true,'result'=>(object)['message_id'=>100]];
requireSame($ok, dispatch('sendMessage',$base,static function ($value) use (&$wire,$ok) {
    $wire[]=$value;
    return $ok;
}),'disabled output unchanged');
requireSame([$base],$wire,'disabled exactly one unchanged wire call');

$GLOBALS['achbotTelegramPresentation']=presentationPolicy();
$expected = $base;
$expected['text']='<tg-emoji emoji-id="1234567890123456789">✅</tg-emoji> <b>انجام شد</b>';
$expectedKeys=json_decode($keys,true);
$expectedKeys['inline_keyboard'][0][0]['text']='تأیید';
$expectedKeys['inline_keyboard'][0][0]['style']='success';
$expectedKeys['inline_keyboard'][0][0]['icon_custom_emoji_id']='1234567890123456789';
$expectedKeys['inline_keyboard'][0][1]['text']='ارتباط';
$expectedKeys['inline_keyboard'][0][1]['icon_custom_emoji_id']='9876543210123456789';
$expectedKeys['inline_keyboard'][0][2]['text']='حذف';
$expectedKeys['inline_keyboard'][0][2]['style']='danger';
$expectedKeys['inline_keyboard'][0][2]['icon_custom_emoji_id']='1234567890';
$decorated=prepare('sendMessage',$base);
requireSame($expected['text'],$decorated['text'],'HTML mapped by grapheme');
requireSame($expectedKeys,json_decode($decorated['reply_markup'],true),'inline actions/style/id');
requireSame($base['chat_id'],$decorated['chat_id'],'recipient unchanged');

$complex='✅ <code>✅</code> <pre>✅</pre> <a href="https://example.invalid/?x=✅&amp;y=3">✅</a> <tg-emoji emoji-id="9">✅</tg-emoji> <i>🧑‍💻</i> &amp; &#9989;';
$converted=prepare('sendMessage',['text'=>$complex,'parse_mode'=>'HTML'])['text'];
requireSame(
    '<tg-emoji emoji-id="1234567890123456789">✅</tg-emoji> '.
    '<code>✅</code> <pre>✅</pre> <a href="https://example.invalid/?x=✅&amp;y=3">✅</a> '.
    '<tg-emoji emoji-id="9">✅</tg-emoji> '.
    '<i><tg-emoji emoji-id="9876543210123456789">🧑‍💻</tg-emoji></i> &amp; &#9989;',
    $converted,'preserve code, pre, link, existing custom emoji and entities');
// Do not turn a literal, automatically linked URL into custom emoji tags.
// This also covers URL query strings with encoded ampersands, Telegram links,
// and an emoji adjacent to (but outside) the URL.
$urlInput='✅ https://example.invalid/sub/✅?x=1&amp;y=🧑‍💻 ✅';
requireSame(
    '<tg-emoji emoji-id="1234567890123456789">✅</tg-emoji> '.
    'https://example.invalid/sub/✅?x=1&amp;y=🧑‍💻 '.
    '<tg-emoji emoji-id="1234567890123456789">✅</tg-emoji>',
    prepare('sendMessage',['text'=>$urlInput,'parse_mode'=>'HTML'])['text'],
    'bare URL with encoded query and Unicode glyphs untouched');
requireSame(
    ['text'=>'https://example.invalid/✅','parse_mode'=>'HTML'],
    prepare('sendMessage',['text'=>'https://example.invalid/✅','parse_mode'=>'HTML']),
    'no decoration-only URL should leave payload byte-identical');
requireSame(
    'tg://resolve?domain=✅ <tg-emoji emoji-id="1234567890123456789">✅</tg-emoji>',
    prepare('sendMessage',['text'=>'tg://resolve?domain=✅ ✅','parse_mode'=>'HTML'])['text'],
    'Telegram URL untouched, following emoji converted');
requireSame(
    'vless://user@server.invalid:443?security=tls#✅ '.
    '<tg-emoji emoji-id="1234567890123456789">✅</tg-emoji>',
    prepare('sendMessage',['text'=>'vless://user@server.invalid:443?security=tls#✅ ✅',
        'parse_mode'=>'HTML'])['text'],
    'VPN configuration URI and fragment emoji remain copyable');
requireSame(
    'ss://secret@server.invalid:443#🧑‍💻 '.
    '<tg-emoji emoji-id="1234567890123456789">✅</tg-emoji>',
    prepare('sendMessage',['text'=>'ss://secret@server.invalid:443#🧑‍💻 ✅',
        'parse_mode'=>'HTML'])['text'],
    'generic scheme URI not rewritten');
requireSame(
    'www.example.invalid/✅ <tg-emoji emoji-id="1234567890123456789">✅</tg-emoji>',
    prepare('sendMessage',['text'=>'www.example.invalid/✅ ✅','parse_mode'=>'HTML'])['text'],
    'bare www URL untouched');
requireSame(
    '<tg-emoji emoji-id="1234567890123456789">✅</tg-emoji> '.
    'https://example.invalid/?x=✅&amp;y=🧑‍💻 '.
    '<tg-emoji emoji-id="1234567890123456789">✅</tg-emoji>',
    prepare('sendMessage',['text'=>'✅ https://example.invalid/?x=✅&y=🧑‍💻 ✅'])['text'],
    'plain input URL remains copyable after HTML escaping');

$literal='A < B & C ✅ "quoted"';
requireSame([
    'text'=>'A &lt; B &amp; C <tg-emoji emoji-id="1234567890123456789">✅</tg-emoji> &quot;quoted&quot;',
    'parse_mode'=>'HTML'
],prepare('sendMessage',['text'=>$literal]),'plain to safely escaped HTML');
requireSame([
    'caption'=>'&lt;x&gt; <tg-emoji emoji-id="1234567890123456789">✅</tg-emoji>',
    'parse_mode'=>'HTML'
],prepare('sendPhoto',['caption'=>'<x> ✅']),'plain media caption safety');
foreach (['sendPhoto','sendDocument','sendVideo','sendAudio','sendVoice',
          'sendAnimation','editMessageCaption'] as $method) {
    requireSame('<tg-emoji emoji-id="1234567890123456789">✅</tg-emoji>',
        prepare($method,['caption'=>'✅','parse_mode'=>'HTML'])['caption'],
        'caption method: '.$method);
}
requireSame(['text'=>'*✅*','parse_mode'=>'Markdown'],prepare('sendMessage',
    ['text'=>'*✅*','parse_mode'=>'Markdown']),'legacy Markdown untouched');
requireSame(['text'=>'*✅*','parse_mode'=>'MarkdownV2'],prepare('sendMessage',
    ['text'=>'*✅*','parse_mode'=>'MarkdownV2']),'MarkdownV2 untouched');
requireSame(['text'=>'✅','entities'=>[]],prepare('sendMessage',
    ['text'=>'✅','entities'=>[]]),'explicit entities untouched');
requireSame(['text'=>'✅'],prepare('answerCallbackQuery',
    ['text'=>'✅']),'callback alert remains literal');

$reply = ['keyboard'=>[[['text'=>'📞 ارسال شماره','request_contact'=>true]],
                        [['text'=>'✅ انجام']]],'resize_keyboard'=>true];
$decoratedReply=prepare('sendMessage',['text'=>'Hello',
    'reply_markup'=>json_encode($reply,JSON_UNESCAPED_UNICODE)])['reply_markup'];
$actualReply=json_decode($decoratedReply,true);
requireSame('📞 ارسال شماره',$actualReply['keyboard'][0][0]['text'],
    'reply message text stable for input routing');
requireSame(true,$actualReply['keyboard'][0][0]['request_contact'],
    'reply special action stable');
requireSame('primary',$actualReply['keyboard'][0][0]['style'],
    'reply style configured');
requireSame(false,isset($actualReply['keyboard'][1][0]['icon_custom_emoji_id']),
    'reply input never substituted automatically');
requireSame($reply['resize_keyboard'],$actualReply['resize_keyboard'],'reply layout');
requireSame(['remove_keyboard'=>true],decoratedMarkup(['remove_keyboard'=>true],
    presentationPolicy(),presentationPolicy()['premium_emoji_ids']),
    'remove keyboard unchanged');

$GLOBALS['achbotTelegramPresentation']=presentationPolicy(false,false);
requireSame($base,prepare('sendMessage',$base),'explicit inactive identity');
$GLOBALS['achbotTelegramPresentation']=presentationPolicy(true,false);
requireSame(true,prepare('sendMessage',$base)['text'] !== $base['text'],
    'premium independent of style switch');

$GLOBALS['achbotTelegramPresentation']=presentationPolicy();
$GLOBALS['achbotTelegramPresentation']['premium_emoji_ids']['✅']='invalid';
$invalid=prepare('sendMessage',['text'=>'✅','parse_mode'=>'HTML']);
requireSame(['text'=>'✅','parse_mode'=>'HTML'],$invalid,'reject invalid custom emoji id');

$GLOBALS['achbotTelegramPresentation']=presentationPolicy();
$sent=[];
$rejected=(object)['ok'=>false,'error_code'=>400,
    'description'=>'Bad Request: cannot use custom emoji'];
$send = static function (array $payload) use (&$sent,$rejected,$ok) {
    $sent[]=$payload;
    return count($sent)===1 ? $rejected : $ok;
};
requireSame($ok,dispatch('sendMessage',$base,$send),'known 400 recovered');
requireSame(2,count($sent),'one rejection => one fallback send');
requireSame($base,$sent[1],'retry uses exact original payload');
foreach ([
    null,
    (object)['ok'=>false,'error_code'=>429,'description'=>'Too Many Requests'],
    (object)['ok'=>false,'error_code'=>500,'description'=>'Server Error'],
    (object)['ok'=>false,'error_code'=>400,'description'=>'chat not found'],
    (object)['ok'=>true,'result'=>(object)['message_id'=>11]],
] as $response) {
    $calls=0;
    $returned=dispatch('sendMessage',$base,static function ($payload) use (&$calls,$response) {
        $calls++;return $response;
    });
    requireSame($response,$returned,'preserve ambiguous/ordinary response');
    requireSame(1,$calls,'do not duplicate ambiguous send');
}
$objects=[(object)['ok'=>false,'error_code'=>400,'description'=>"can't parse entities"],
          ['ok'=>false,'error_code'=>400,'description'=>'CUSTOM_EMOJI_INVALID']];
foreach($objects as $response) {
    $calls=0;
    dispatch('sendMessage',$base,static function ($payload) use (&$calls,$response,$ok) {
        $calls++;return $calls===1?$response:$ok;
    });
    requireSame(2,$calls,'known formatting rejection original retry');
}
// Generic message and media helpers share the same explicit rejection proof.
require_once dirname(__DIR__).'/src/Telegram/Messages.php';
foreach ([null,(object)['ok'=>false,'description'=>"can't parse entities"],
    (object)['ok'=>false,'error_code'=>'400','description'=>"can't parse entities"],
    (object)['ok'=>false,'error_code'=>500,'description'=>"can't parse entities"]] as $unknown) {
    foreach (['sendMessage','sendPhoto'] as $method) {
        $calls=0;$send=static function ($name,$payload) use (&$calls,$unknown) {$calls++;return $unknown;};
        $fn='\\AchBot\\Telegram\\Messages\\'.$method;
        $result=$method==='sendMessage'?$fn($send,1001,'<b>hello</b>'):$fn($send,1001,'photo','<b>hello</b>');
        requireSame($unknown,$result,'unknown response preserved');
        requireSame(1,$calls,'unknown text/media response never retried');
    }
    requireSame(false,\AchBot\Telegram\Presentation\rejectedDecoration($unknown),'unknown presentation rejection not certified');
}
foreach (['sendMessage','sendPhoto'] as $method) {
    $wire=[];$send=static function ($name,$payload) use (&$wire,$ok) {
        $wire[]=$payload;return count($wire)===1?(object)['ok'=>false,'error_code'=>400,'description'=>"can't parse entities"]:$ok;
    };
    $fn='\\AchBot\\Telegram\\Messages\\'.$method;
    requireSame($ok,$method==='sendMessage'?$fn($send,1001,'<b>hello</b>'):$fn($send,1001,'photo','<b>hello</b>'),'known rejection permits one original fallback');
    requireSame(2,count($wire),'one fallback only');
    requireSame(false,isset($wire[1]['parse_mode']),'known rejection fallback literal');
}
// The two migrated fixed Markdown-code prompts have identical visible text,
// line breaks, and literal copyable code contents in HTML. Message catalog
// keys remain stable; no dynamic input or callback text is involved.
require_once __DIR__ . '/../messages/loader.php';
$legacyCodePrompts = [
    'subscription.order_management.manageorderdatabase.message.e16b131103' => [
        'markdown'=>'✏️ لطفا `remark` مربوط به سفارش را وارد کنید:',
        'html'=>'✏️ لطفا <code>remark</code> مربوط به سفارش را وارد کنید:',
    ],
    'subscription.sub_link_settings.message.9f2715dc7c' => [
        'markdown'=>"🔗 لطفاً لینک‌های کمکی اشتراک سرور را وارد کنید.\n".
            "📌 لینک‌ها را با کاما (,) از هم جدا کنید.\n\n".
            "مثال:\n`https://sub1.domain.com,https://sub2.domain.com`",
        'html'=>"🔗 لطفاً لینک‌های کمکی اشتراک سرور را وارد کنید.\n".
            "📌 لینک‌ها را با کاما (,) از هم جدا کنید.\n\n".
            "مثال:\n<code>https://sub1.domain.com,https://sub2.domain.com</code>",
    ],
];
foreach ($legacyCodePrompts as $key=>$pair) {
    $candidate = achbotMessage($key);
    requireSame($pair['html'],$candidate,'exact migrated HTML template: '.$key);
    requireSame(str_replace('`','',$pair['markdown']),strip_tags($candidate),
        'identical visible text and copyable content: '.$key);
}
// The new durable manifest is the existing renderer's real message
// boundaries, including the last-text-only keyboard and original mode.
require_once dirname(__DIR__).'/src/Subscription/Delivery.php';
require_once dirname(__DIR__).'/src/Telegram/Response.php';
$caption=str_repeat('<code>'.str_repeat('x',1200).'</code> &amp; ',6);
$oldParts=\AchBot\Subscription\Presentation\messageParts($caption);
requireSame(true,count($oldParts)>1,'multipart fixture is actually split');
$keys='{"inline_keyboard":[]}';
$packet=['kind'=>'qr','qr'=>'https://fixture.invalid/sub/1','caption'=>$caption,'keys'=>$keys];
$parts=achbotSubscriptionDeliveryParts($packet);
requireSame(['kind'=>'qr','qr'=>$packet['qr'],'caption'=>null],array_shift($parts),'QR original payload');
requireSame($oldParts,array_column($parts,'text'),'frozen HTML parts preserve exact prior boundaries');
foreach ($parts as $i=>$part) {
    requireSame('HTML',$part['mode'],'original parse mode');
    requireSame($i===count($parts)-1?$keys:null,$part['keys'],'last text keyboard only');
}
$packet['qr']='';
requireSame($parts,achbotSubscriptionDeliveryParts($packet),'no QR if no link');
requireSame([['kind'=>'text','text'=>'a < b','keys'=>null,'mode'=>null]],
    achbotSubscriptionDeliveryParts(['kind'=>'text','text'=>'a < b','mode'=>'plain']),'plain historical notice');
requireSame([['kind'=>'text','text'=>'<b>a</b>','keys'=>null,'mode'=>'HTML']],
    achbotSubscriptionDeliveryParts(['kind'=>'text','text'=>'<b>a</b>','mode'=>'HTML']),'HTML historical notice');
$rate=(object)['ok'=>false,'error_code'=>429,'description'=>'Too Many Requests','parameters'=>(object)['retry_after'=>35]];
requireSame($rate,\AchBot\Telegram\Response\deliveryTransportResponse($rate,429,0),'matching HTTP/API rate limit');
foreach ([$rate,(object)['ok'=>true],(object)['ok'=>false,'error_code'=>400,'description'=>"can't parse entities"]] as $response) {
    requireSame(null,\AchBot\Telegram\Response\deliveryTransportResponse($response,500,0),'5xx is always uncertain');
    requireSame(null,\AchBot\Telegram\Response\deliveryTransportResponse($response,429,28),'transport error is uncertain');
}

// Canonical HTML admission from actual Telegram UTF-16 entities; raw values
// remain copyable and invalid entity metadata falls back to literal input.
use function AchBot\Telegram\Presentation\inputHtml;
use function AchBot\Telegram\Presentation\incomingHtml;
requireSame('🔥 <b>سلام</b> &amp; &lt;tag&gt;', inputHtml('🔥 سلام & <tag>',
    [['type'=>'bold','offset'=>3,'length'=>4]]),'UTF16 RTL entity and raw escape');
requireSame('<b><i>سلام</i></b>',inputHtml('سلام',[
    ['type'=>'bold','offset'=>0,'length'=>4],['type'=>'italic','offset'=>0,'length'=>4]]),'nested entities');
requireSame(null,inputHtml('🔥x',[['type'=>'bold','offset'=>1,'length'=>1]]),'invalid surrogate offset');
requireSame(null,inputHtml('abc',[['type'=>'text_link','offset'=>0,'length'=>3,'url'=>'javascript:alert(1)']]),'unsafe link');
requireSame('abc',incomingHtml('abc',[['type'=>'text_link','offset'=>0,'length'=>3,'url'=>'javascript:alert(1)']]),'literal fallback');
requireSame('<a href="https://example.invalid/?x=1&amp;y=2">link</a>',inputHtml('link',[
    ['type'=>'text_link','offset'=>0,'length'=>4,'url'=>'https://example.invalid/?x=1&y=2']]),'link attributes');
requireSame('<pre><code class="language-php">a &lt; b</code></pre>',inputHtml('a < b',[
    ['type'=>'pre','offset'=>0,'length'=>5,'language'=>'php']]),'code language');
requireSame('<blockquote expandable>abc</blockquote>',inputHtml('abc',[
    ['type'=>'expandable_blockquote','offset'=>0,'length'=>3]]),'expandable quote');
requireSame('<a href="tg://user?id=123">name</a>',inputHtml('name',[
    ['type'=>'text_mention','offset'=>0,'length'=>4,'user'=>(object)['id'=>123]]]),'mention');
requireSame('<tg-emoji emoji-id="123456789">🔥</tg-emoji>',inputHtml('🔥',[
    ['type'=>'custom_emoji','offset'=>0,'length'=>2,'custom_emoji_id'=>'123456789']]),'custom emoji');
requireSame(str_repeat('&lt;',4096),inputHtml(str_repeat('<',4096)),'no arbitrary template limit in shared renderer');
requireSame('',inputHtml(''),'empty media caption');
requireSame('&lt;b&gt;raw&lt;/b&gt; _ * &#039;',incomingHtml("<b>raw</b> _ * '"),'free text is not markup');

// Rich Messages share the actual transport and explicit recipient/target
// helpers. Ordinary messages keep their legacy payload and fallback rules.
$rich=['html'=>'<table><tr><td>✅ &lt;آمار&gt;</td></tr></table>','is_rtl'=>true];
$richKeys=['inline_keyboard'=>[[['text'=>'✅ تأیید','callback_data'=>'confirm']]]];
$nativeWire=[];
$nativeRequest=static function($method,$data)use(&$nativeWire,$ok){
    $nativeWire[]=[$method,\AchBot\Telegram\Transport\richWirePayload($data)];
    return $ok;
};
requireSame($ok,\AchBot\Telegram\Messages\sendRichMessage($nativeRequest,1001,$rich,$richKeys,1002,
    ['reply_parameters'=>['message_id'=>88],'chat_id'=>9999]),'rich send returns original ACK');
[$method,$payload]=$nativeWire[0];
requireSame('sendRichMessage',$method,'native method');
requireSame(1002,$payload['chat_id'],'explicit recipient cannot be overridden');
requireSame($rich,json_decode($payload['rich_message'],true),'native rich JSON preserves table and RTL');
requireSame($richKeys,json_decode($payload['reply_markup'],true),'native keyboard');
requireSame(['message_id'=>88],json_decode($payload['reply_parameters'],true),'native reply parameters');
parse_str(http_build_query($payload,'','&'),$form);
requireSame($rich,json_decode($form['rich_message'],true),'form contains one JSON parameter');
requireSame(false,array_key_exists('text',$payload)||array_key_exists('parse_mode',$payload),'not ordinary text');
$markdown=['markdown'=>'## Summary','is_rtl'=>false];
requireSame($ok,\AchBot\Telegram\Messages\editRichMessage($nativeRequest,1001,77,$markdown,$richKeys,1002,
    ['message_id'=>999]),'rich edit returns original ACK');
[$method,$payload]=$nativeWire[1];
requireSame('editMessageText',$method,'native rich edit method');
requireSame(77,$payload['message_id'],'exact edit target');
requireSame(1002,$payload['chat_id'],'exact edit recipient');
requireSame($markdown,json_decode($payload['rich_message'],true),'markdown survives unchanged');
$blocks=['blocks'=>[['type'=>'divider']]];
$draft=\AchBot\Telegram\Transport\richWirePayload(['chat_id'=>1002,'draft_id'=>1,'rich_message'=>$blocks]);
requireSame($blocks,json_decode($draft['rich_message'],true),'explicit blocks and draft');
$encoded=json_encode($rich,JSON_THROW_ON_ERROR);
requireSame($encoded,\AchBot\Telegram\Transport\richWirePayload(['rich_message'=>$encoded])['rich_message'],'already serialized JSON unchanged');
foreach ([[],['html'=>'a','markdown'=>'b']] as $invalid) {
    $rejected=false;
    try {\AchBot\Telegram\Transport\richWirePayload(['rich_message'=>$invalid]);}
    catch (InvalidArgumentException $e) {$rejected=$e->getMessage()==='telegram_rich_content_requires_one_format';}
    requireSame(true,$rejected,'native exclusive format contract');
}
if (class_exists(CURLFile::class)) {
    $upload=new CURLFile(__FILE__);
    $withMedia=['html'=>'<img src="tg://photo?id=fixture">','media'=>[['id'=>'fixture','media'=>['type'=>'photo','media'=>'attach://photo']]]];
    $multipart=\AchBot\Telegram\Transport\richWirePayload(['rich_message'=>$withMedia,'photo'=>$upload]);
    requireSame($upload,$multipart['photo'],'multipart attachment preserved');
    requireSame($withMedia,json_decode($multipart['rich_message'],true),'media reference preserved');
}

$optional=\AchBot\Telegram\Transport\richWirePayload([
    'rich_message'=>['html'=>'<p>fixture</p>','is_rtl'=>false],
    'reply_markup'=>null,'protect_content'=>true,'disable_notification'=>false,
    'message_thread_id'=>0,
]);
requireSame(false,array_key_exists('reply_markup',$optional),'omit unspecified native optional field');
requireSame(0,$optional['disable_notification'],'preserve explicit false on both wire paths');
requireSame(1,$optional['protect_content'],'preserve explicit true');
requireSame(0,$optional['message_thread_id'],'explicit zero is not omitted');
requireSame(false,json_decode($optional['rich_message'],true)['is_rtl'],'native inner JSON boolean unchanged');
$ordinary=['text'=>'plain','reply_markup'=>$richKeys];
requireSame($ordinary,\AchBot\Telegram\Transport\richWirePayload($ordinary),'ordinary serialization unchanged');

// Existing general callers can opt into the native array format without
// another message pipeline; reply/recipient/edit ownership is unchanged.
$nativeWire=[];
requireSame($ok,\AchBot\Telegram\Messages\sendMessage($nativeRequest,1001,$rich,$richKeys,'HTML',1002,88),'general send accepts rich content');
requireSame('sendRichMessage',$nativeWire[0][0],'general native dispatch');
requireSame($rich,json_decode($nativeWire[0][1]['rich_message'],true),'general rich body');
requireSame(['message_id'=>88],json_decode($nativeWire[0][1]['reply_parameters'],true),'general rich reply');
requireSame(false,array_key_exists('parse_mode',$nativeWire[0][1]),'legacy parse mode does not leak');
requireSame($ok,\AchBot\Telegram\Messages\editText($nativeRequest,1001,77,$rich,$richKeys,'HTML',1002),'general edit accepts rich content');
requireSame('editMessageText',$nativeWire[1][0],'general rich edit method');
requireSame(77,$nativeWire[1][1]['message_id'],'general exact target');
requireSame(false,array_key_exists('text',$nativeWire[1][1]),'rich edit has no competing ordinary body');
requireSame($ok,\AchBot\Telegram\Messages\sendRichMessageDraft($nativeRequest,1001,71,$blocks,1002,
    ['can_stop'=>true,'draft_id'=>99]),'native draft wrapper');
requireSame('sendRichMessageDraft',$nativeWire[2][0],'native draft method');
requireSame(71,$nativeWire[2][1]['draft_id'],'native draft identity');
requireSame(1,$nativeWire[2][1]['can_stop'],'native optional draft controls');
if (class_exists(CURLStringFile::class)) {
    $memoryUpload=new CURLStringFile('synthetic bytes','fixture.txt','text/plain');
    $payload=\AchBot\Telegram\Transport\richWirePayload(['rich_message'=>$rich,'file'=>$memoryUpload]);
    requireSame($memoryUpload,$payload['file'],'native in-memory attachment remains an upload');
    requireSame(true,\AchBot\Telegram\Transport\isUpload($memoryUpload),'native in-memory attachment selects multipart');
}

// Verify actual structured body locations, not lookalike callback_data keys
// or strings. Existing markup-only callers retain their retirement contract.
require_once dirname(__DIR__).'/src/Telegram/Conversation.php';
$button=['type'=>'button','button'=>['text'=>'QA','callback_data'=>'qa-action']];
$bodyCases=[
    [['type'=>'buttons','buttons'=>[$button['button']]]],
    [['type'=>'paragraph','text'=>['literal',['type'=>'bold','text'=>[$button]]]]],
    [['type'=>'table','cells'=>[[['text'=>$button]]]]],
    [['type'=>'details','summary'=>'Summary','blocks'=>[['type'=>'list','items'=>[
        ['label'=>'1','blocks'=>[['type'=>'blockquote','blocks'=>[['type'=>'paragraph','text'=>$button]]]]]
    ]]]]],
    [['type'=>'photo','caption'=>['text'=>$button]]],
    [['type'=>'table','cells'=>[],'caption'=>$button]],
    [['type'=>'pullquote','text'=>'Quote','credit'=>$button]],
    [['type'=>'expandable_blockquote','blocks'=>[],'credit'=>$button]],
    [['type'=>'collage','blocks'=>[],'caption'=>['text'=>'Caption','credit'=>$button]]],
    [['type'=>'details','summary'=>$button,'blocks'=>[]]],
];
$oldToken=$GLOBALS['botToken']??null;$GLOBALS['botToken']='7000000001:synthetic-only';
$baseUpdate=['callback_query'=>['data'=>'qa-action','from'=>['id'=>1001,'is_bot'=>false],
    'message'=>['message_id'=>77,'from'=>['id'=>7000000001,'is_bot'=>true],
        'chat'=>['id'=>1001,'type'=>'private']]]];
foreach ($bodyCases as $body) {
    $frame=$baseUpdate;
    $frame['callback_query']['message']['rich_message']=['blocks'=>$body,'is_rtl'=>true];
    $frame=json_decode(json_encode($frame,JSON_THROW_ON_ERROR));
    requireSame(true,\AchBot\Telegram\Conversation\verifiedCallback($frame,1001,77,true),'actual typed rich callback');
    requireSame(false,\AchBot\Telegram\Conversation\verifiedCallback($frame,1001,77),'existing markup-only proof unchanged');
    requireSame(false,\AchBot\Telegram\Conversation\verifiedCallback($frame,1002,77,true),'foreign rich actor denied');
    requireSame(false,\AchBot\Telegram\Conversation\verifiedCallback($frame,1001,78,true),'foreign rich message denied');
    $frame->callback_query->message->from->id=9999;
    requireSame(false,\AchBot\Telegram\Conversation\verifiedCallback($frame,1001,77,true),'foreign rich bot denied');
}
foreach ([
    [['type'=>'paragraph','text'=>'qa-action','callback_data'=>'qa-action']],
    [['type'=>'unknown','text'=>$button]],
    [['type'=>'paragraph','text'=>['type'=>'bold','callback_data'=>'qa-action']]],
    [['type'=>'buttons','buttons'=>[['text'=>'QA','disabled'=>[],'callback_data'=>'qa-action']]]],
    [['type'=>'photo','photo'=>['callback_data'=>'qa-action']]],
    [['type'=>'table','cells'=>[[['text'=>'qa-action','callback_data'=>'qa-action']]]]],
    [['type'=>'paragraph','text'=>'Text','credit'=>$button]],
    [['type'=>'details','summary'=>'Summary','blocks'=>[],'credit'=>$button]],
    [['type'=>'collage','blocks'=>[],'credit'=>$button]],
    [['type'=>'paragraph','text'=>['type'=>'custom_emoji','custom_emoji_id'=>'123','alternative_text'=>'X','text'=>$button]]],
    [['type'=>'buttons','buttons'=>[['text'=>'QA','url'=>'https://example.invalid','callback_data'=>'qa-action']]]],
] as $invalid) {
    $frame=$baseUpdate;
    $frame['callback_query']['message']['rich_message']=['blocks'=>$invalid];
    $frame=json_decode(json_encode($frame,JSON_THROW_ON_ERROR));
    requireSame(false,\AchBot\Telegram\Conversation\verifiedCallback($frame,1001,77,true),'lookalike body data never proves callback');
}
$frame=$baseUpdate;
$frame['callback_query']['message']['reply_markup']=['inline_keyboard'=>[[$button['button']]]];
$frame=json_decode(json_encode($frame,JSON_THROW_ON_ERROR));
requireSame(true,\AchBot\Telegram\Conversation\verifiedCallback($frame,1001,77),'ordinary inline ownership remains valid');
if ($oldToken===null) unset($GLOBALS['botToken']); else $GLOBALS['botToken']=$oldToken;
requireSame('🎁 ورود کد هدیه',achbotMessage('wallet_promotion.gift_menu'),'Owner-approved wallet gift entry label');
$previousPolicy=$GLOBALS['achbotTelegramPresentation']??null;
$GLOBALS['achbotTelegramPresentation']=presentationPolicy();
$payload=['chat_id'=>1002,'rich_message'=>$encoded,'reply_markup'=>json_encode($richKeys,JSON_THROW_ON_ERROR)];
$richDecorated=prepare('sendRichMessage',$payload);
requireSame($encoded,$richDecorated['rich_message'],'rich content not rewritten by regular HTML decoration');
requireSame('success',json_decode($richDecorated['reply_markup'],true)['inline_keyboard'][0][0]['style'],'shared keyboard decoration');
foreach ([null,(object)['ok'=>false,'error_code'=>429,'description'=>'Too Many Requests'],
          (object)['ok'=>false,'error_code'=>500,'description'=>'unknown']] as $unknown) {
    $calls=[];
    requireSame($unknown,dispatch('sendRichMessage',$payload,static function($value)use(&$calls,$unknown){
        $calls[]=$value;return $unknown;
    }),'rich uncertain response unchanged');
    requireSame(1,count($calls),'rich uncertainty never repeats');
}
$calls=[];
requireSame($ok,dispatch('sendRichMessage',$payload,static function($value)use(&$calls,$ok){
    $calls[]=$value;
    return count($calls)===1?(object)['ok'=>false,'error_code'=>400,'description'=>'button style invalid']:$ok;
}),'known optional decoration rejection');
requireSame([$richDecorated,$payload],$calls,'only original rich payload can be retried');

require_once __DIR__.'/../src/Presentation/AdminRich.php';
$action=['text'=>'✅ تأیید','callback_data'=>'confirm'];
$link=['text'=>'🧑‍💻 ارتباط','url'=>'https://example.invalid/✅'];
$rows=[[$action,$link],[['text'=>'❌ حذف','callback_data'=>'delete','style'=>'primary']]];
$nativeRows=richButtonRows($rows);
$literal=static fn($data)=>json_decode(json_encode($data,JSON_THROW_ON_ERROR),true);
requireSame($rows,$literal(array_column($nativeRows,'buttons')),'all source labels and actions retained');
foreach ([[],array_fill(0,9,$action),[$action+['pay'=>true]],[$action+['url'=>$link['url']]],
          [['text'=>'X','callback_data'=>str_repeat('آ',33)]],[$action+['icon_custom_emoji_id'=>'9']],
          [['text'=>'Y','web_app'=>['url'=>$link['url']]]]] as $badRow)
    requireSame(null,richButtonRows([[$link],$badRow]),'unsupported menu stays wholly inline');
requireSame(8,count(richButtonRows([array_fill(0,8,$action)])[0]['buttons']),'eight actions fit');
requireSame(str_repeat('آ',32),richButtonRows([[['text'=>'X','callback_data'=>str_repeat('آ',32)]]])[0]['buttons'][0]['callback_data'],'callback byte boundary');

$label=new RichLabel('✅ 🧑‍💻 & <test> vless://host#✅');
$existing=['type'=>'custom_emoji','alternative_text'=>'✅','custom_emoji_id'=>'99'];
$doc=AdminRich\document([
    AdminRich\heading($label),
    AdminRich\paragraph(['✅ untouched',['type'=>'code','text'=>'✅'],$existing]),
    ['type'=>'details','summary'=>new RichLabel('✅'),'blocks'=>[
        AdminRich\table(['A','B'],[['✅ stored name',new RichLabel('🧑‍💻')]])]],
    AdminRich\paragraph(['type'=>'button','button'=>$nativeRows[0]['buttons'][0]]),
    ...$nativeRows,
]);
$paged=AdminRich\tablePages($label,[$label],[[$label]]);
requireSame([3*AdminRich\length($label->text),4],AdminRich\cost($paged[0]['blocks']),'paged labels preserve budgets');
requireSame($label,AdminRich\facts([[$label,'123']])['cells'][1][1]['text'],'fact label opt-in');
$plain=$literal($doc);
$icon=['type'=>'custom_emoji','custom_emoji_id'=>'1234567890123456789','alternative_text'=>'✅'];
$joined=['type'=>'custom_emoji','custom_emoji_id'=>'9876543210123456789','alternative_text'=>'🧑‍💻'];
$input=['chat_id'=>1002,'rich_message'=>$doc,'reply_markup'=>$richKeys];
foreach (['sendRichMessage'=>[],'editMessageText'=>['message_id'=>77],'sendRichMessageDraft'=>['draft_id'=>9]] as $method=>$identity) {
    $packet=$identity+$input;
    $decorated=prepare($method,$packet);
    $actual=json_decode(richWirePayload($decorated)['rich_message'],true);
    $out=$actual['blocks'];
    requireSame([$icon,' ',$joined,' & <test> vless://host#✅'],$out[0]['text'],'native label preserves literal URI and ZWJ');
    requireSame($plain['blocks'][1],$out[1],'unmarked data, code and native entities untouched');
    requireSame([$icon],$out[2]['summary'],'details summary');
    requireSame('✅ stored name',$out[2]['blocks'][0]['cells'][1][0]['text'],'literal table data');
    requireSame([$joined],$out[2]['blocks'][0]['cells'][1][1]['text'],'nested label');
    requireSame(['text'=>[$icon,' تأیید'],'callback_data'=>'confirm','style'=>'success'],$out[4]['buttons'][0],'body button');
    requireSame($out[4]['buttons'][0],$out[3]['text']['button'],'text button matches row button');
    requireSame(['text'=>[$joined,' ارتباط'],'url'=>$link['url']],$out[4]['buttons'][1],'URL action preserved');
    requireSame('primary',$out[5]['buttons'][0]['style'],'caller style wins');
    requireSame([AdminRich\length($label->text),1],AdminRich\cost([$out[0]]),'alternative text code point budget');
    requireSame(AdminRich\cost($doc['blocks']),AdminRich\cost($out),'equal budget before and after');
    requireSame($plain,$literal($doc),'source document immutable');
    requireSame($actual,$literal(prepare($method,$decorated)['rich_message']),'projection idempotent');
    $calls=[];
    dispatch($method,$packet,static function($value)use(&$calls){
        $calls[]=richWirePayload($value);
        return ['ok'=>false,'error_code'=>400,'description'=>'CUSTOM_EMOJI_INVALID'];
    });
    requireSame([richWirePayload($decorated),richWirePayload($packet)],$calls,'one exact original after definite rejection');
    foreach ([false,null,['ok'=>false,'error_code'=>400],['ok'=>false,'error_code'=>400,'description'=>'message not found'],
              ['ok'=>false,'error_code'=>429,'description'=>'custom emoji'],['ok'=>false,'error_code'=>500,'description'=>'custom emoji'],$ok] as $answer) {
        $count=0;
        dispatch($method,$packet,static function($value)use(&$count,$answer){$count++;return $answer;});
        requireSame(1,$count,'no replay on other replies');
    }
}
$proof=$baseUpdate;
$proof['callback_query']['data']='confirm';
$proof['callback_query']['message']['rich_message']=$actual;
$token=$GLOBALS['botToken']??null;$GLOBALS['botToken']='7000000001:synthetic-only';
$callbackProof=static fn($frame,$allow)=>\AchBot\Telegram\Conversation\verifiedCallback(
    json_decode(json_encode($frame)),1001,77,$allow);
requireSame(false,$callbackProof($proof,false),'body buttons need a qualified route');
requireSame(true,$callbackProof($proof,true),'projected callback proves action');
$proof['callback_query']['message']['rich_message']['blocks']=array_slice($out,0,3);
requireSame(false,$callbackProof($proof,true),'body replacement removes old action proof');
if ($token===null) unset($GLOBALS['botToken']); else $GLOBALS['botToken']=$token;
$GLOBALS['achbotTelegramDiagnosticContext']=['exact_markup'=>true];
requireSame($input,prepare('sendRichMessage',$input),'exact presentation protected');
unset($GLOBALS['achbotTelegramDiagnosticContext']);
foreach ([[false,false],[false,true],[true,false]] as [$icons,$colors]) {
    $GLOBALS['achbotTelegramPresentation']=presentationPolicy($icons,$colors);
    $first=$literal(prepare('sendRichMessage',$input)['rich_message'])['blocks'][4]['buttons'][0];
    requireSame($icons?[$icon,' تأیید']:$action['text'],$first['text'],'independent icon switch');
    requireSame($colors?'success':null,$first['style']??null,'independent color switch');
}
$GLOBALS['achbotTelegramPresentation']=presentationPolicy();
$untagged=['rich_message'=>$plain];
requireSame($untagged,prepare('sendRichMessage',$untagged),'unmarked structured documents unchanged');
requireSame($input,prepare('otherMethod',$input),'unknown methods unchanged');
requireSame([32768,1],AdminRich\cost([AdminRich\paragraph([str_repeat('x',32767),$icon])]),'full native text boundary');
requireSame(false,AdminRich\fits(...AdminRich\cost([AdminRich\paragraph([str_repeat('x',32768),$icon])])),'alternative counts against native maximum');

// Only the explicitly configured owner can qualify optional pack decoration.
$GLOBALS['achbotTelegramPresentation']=presentationPolicy()+['premium_emoji_owner_id'=>8001];
foreach (['sendMessage'=>$base,'editMessageText'=>['message_id'=>55]+$base,
          'sendPhoto'=>['chat_id'=>123,'photo'=>'file','caption'=>'✅ نمونه','reply_markup'=>$base["reply_markup"]],
          'editMessageReplyMarkup'=>['message_id'=>55,'chat_id'=>123,'reply_markup'=>$base["reply_markup"]],
          'sendRichMessage'=>$input,'sendRichMessageDraft'=>['draft_id'=>1]+$input] as $method=>$packet) {
    $ordinary=prepare($method,$packet,false);
    foreach ([true,false,null,true] as $premium) {
        $sent=[];$owners=[];
        $reply=dispatch($method,$packet,static function($v)use(&$sent,$ok){$sent[]=$v;return $ok;},
            static function($id)use(&$owners,$premium){$owners[]=$id;return $premium;});
        requireSame([8001],$owners,'look up configured owner, never recipient '.$method);
        requireSame($ok,$reply,'original response survives eligibility changes');
        requireSame([$premium?prepare($method,$packet):$ordinary],$sent,'single send across expiry/outage/renewal');
    }
}
$sent=[];
dispatch('sendMessage',$base,static function($p)use(&$sent,$ok){$sent[]=$p;return $ok;},static fn()=>false);
$fallbackKeys=json_decode($sent[0]['reply_markup'],true)['inline_keyboard'][0];
requireSame('✅ تأیید',$fallbackKeys[0]['text'],'expired owner retains original leading glyph');
requireSame('success',$fallbackKeys[0]['style'],'style is independent of Premium');
requireSame('confirm',$fallbackKeys[0]['callback_data'],'original action unchanged');
requireSame($base['text'],$sent[0]['text'],'Unicode and HTML unchanged');
$normalBlocks=$literal(prepare('sendRichMessage',$input,false)['rich_message'])['blocks'];
requireSame($label->text,$normalBlocks[0]['text'],'original rich heading without Premium');
requireSame('✅ تأیید',$normalBlocks[4]['buttons'][0]['text'],'original rich button without Premium');
requireSame('success',$normalBlocks[4]['buttons'][0]['style'],'original rich button keeps style');
foreach ([[400,'PREMIUM_ACCOUNT_REQUIRED',2],[403,'PREMIUM_REQUIRED',2],[403,'Forbidden: bot was blocked by the user',1],
          [429,'PREMIUM_REQUIRED',1],[500,'CUSTOM_EMOJI_INVALID',1]] as [$code,$error,$count]) {
    $sent=[];
    dispatch('sendMessage',$base,static function($p)use(&$sent,$code,$error){
        $sent[]=$p;return ['ok'=>false,'error_code'=>$code,'description'=>$error];
    },static fn()=>true);
    requireSame($count,count($sent),'only definitive emoji-specific rejection retries');
    if ($count===2) requireSame($base,$sent[1],'exact original once');
}
$sent=[];
dispatch('sendMessage',$base,static function($p)use(&$sent){
    $sent[]=$p;return ['ok'=>false,'error_code'=>403,'description'=>'PREMIUM_REQUIRED'];
},static fn()=>false);
requireSame(1,count($sent),'style-only payload does not retry premium failures');
$checks=0;
dispatch('sendMessage',['text'=>'hello'],static fn($p)=>true,static function()use(&$checks){$checks++;return false;});
requireSame(0,$checks,'no lookup without mapped glyphs');
if ($previousPolicy===null) unset($GLOBALS['achbotTelegramPresentation']);
else $GLOBALS['achbotTelegramPresentation']=$previousPolicy;

// Exercise the actual staff projections without an installed bot or database.
require_once __DIR__.'/../src/Finance/PaymentPolicyEditor.php';
require_once __DIR__.'/../src/Broadcast/Storage.php';

$headers=['Value','Metric'];
foreach ([array_map(static fn($n)=>[(string)$n,'row-'.$n],range(1,510)),
    array_map(static fn($n)=>[(string)$n,str_repeat('آ',320).'<b>&-'.$n],range(1,130))] as $facts) {
    $pages=\AchBot\Presentation\AdminRich\tablePages('Fixture',$headers,$facts);
    requireSame(true,count($pages)>1,'staff list crosses native page boundary');
    $actual=[];
    foreach ($pages as $page) {
        requireSame(true,$page['is_rtl'],'staff list RTL');
        requireSame(true,$page['skip_entity_detection'],'staff list literal content');
        requireSame('Fixture',$page['blocks'][0]['text'],'staff list repeated heading');
        $rows=$page['blocks'][1]['cells'];
        requireSame($headers,array_column(array_shift($rows),'text'),'staff list repeated header');
        foreach ($rows as $row) {
            $actual[]=array_column($row,'text');
        }
    }
    requireSame($facts,$actual,'staff list pagination retains every ordered literal fact');
}
$ids=[8001,8013,8002,8004,8003,8005,8006,8007,8008,8009,8010,8011];
$leaf=['kind'=>'customer','args'=>['kind'=>'users','ids'=>$ids]];
$entries=[];
foreach (range(1,140) as $n) {
    $entries[]=['enabled'=>$n%2===1,'name'=>'Path-'.$n.' <b>& '.str_repeat('آ',170),'expression'=>$leaf];
}
$draft=['mandatory'=>[],'access'=>$entries];
$before=$draft;
$pages=achbotMethodPolicyEditorPreview(new mysqli(),$draft,[]);
requireSame(true,count($pages)>1,'payment policy preview crosses native page boundary');
requireSame($before,$draft,'payment projection never changes stored draft');
$actual=[];$names=[];$statuses=[];$summaries=[];
foreach ($pages as $page) {
    requireSame(true,\AchBot\Presentation\AdminRich\fits(...\AchBot\Presentation\AdminRich\cost($page)),'policy native budget');
    foreach ($page as $block) {
        if ($block['type']==='heading' && $block['size']===4) $statuses[$block['text']]=true;
        if ($block['type']!=='paragraph') continue;
        if (str_starts_with($block['text'],'Path-')) $names[]=$block['text'];
        if ($block['text']===achbotPaymentSelectedUserSummary($ids)) $summaries[]=$block['text'];
    }
}
requireSame(array_column($entries,'name'),$names,'all names retained in order and literal');
requireSame(count($entries),count($summaries),'all selected-ID summaries retained');
foreach ($entries as $i=>$entry)
    requireSame(true,isset($statuses[($i+1).' — '.achbotMessage($entry['enabled']?'method_policy.enabled':'method_policy.paused')]),'path identity and status retained');
// A complete multi-path exemption delta can exceed one native page.
$baseline=['mandatory'=>[],'access'=>[]];$after=[];$expectedRuns=[];
$separator=achbotMessage('payment.promotions.guide_separator');
foreach (range(1,140) as $n) {
    $oldIds=range(100000+$n*100,100011+$n*100);
    $newIds=range(200000+$n*100,200011+$n*100);
    $path=['id'=>'delta-'.$n,'name'=>'Delta-'.$n,'enabled'=>$n%2===0,
        'expression'=>['kind'=>'customer','args'=>['kind'=>'users','ids'=>$oldIds]]];
    $baseline['access'][]=$path;
    $path['enabled']=!$path['enabled'];$path['expression']['args']['ids']=$newIds;
    $after[]=$path;
    foreach ([$newIds,$oldIds] as $set) foreach (array_chunk($set,10) as $chunk)
        $expectedRuns[]=\AchBot\Presentation\Text\isolateLtr(implode($separator,$chunk));
}
$exemption=achbotMethodPolicyExemptionNew('wallet',$baseline,'list');
$exemption['draft']['access']=$after;
$unchanged=$exemption;
$changes=achbotMethodPolicyExemptionDeltas($exemption);
requireSame(140,count($changes),'complete delta keyed by path identity');
$frame=[\AchBot\Presentation\AdminRich\heading('Fixture')];
$deltaPages=achbotMethodPolicyExemptionDeltaPages($exemption,$frame,[]);
requireSame(true,count($deltaPages)>1,'multi-path delta paginates');
$actualRuns=[];$contexts=[];
foreach ($deltaPages as $page) {
    requireSame(true,\AchBot\Presentation\AdminRich\fits(...\AchBot\Presentation\AdminRich\cost([...$frame,...$page])),'delta page budget');
    foreach ($page as $block) {
        if ($block['type']!=='paragraph') continue;
        $text=$block['text'];
        if (str_starts_with($text,"\u{2066}")) $actualRuns[]=$text;
        if (str_contains($text,'Delta-')) $contexts[$text]=true;
    }
}
requireSame($expectedRuns,$actualRuns,'all added and removed IDs retained in complete delta');
requireSame(140,count($contexts),'each changed path has distinct before/after context');
requireSame($unchanged,$exemption,'delta projection never mutates editor');
$tree=['kind'=>'all','conditions'=>[$leaf,['kind'=>'any','conditions'=>[$leaf,$leaf]]]];
requireSame(array_replace($tree,['kind'=>'any']),achbotConditionTreeToggleCombination($tree),'shared group toggle preserves all children');
requireSame($tree,achbotConditionTreeToggleCombination(achbotConditionTreeToggleCombination($tree)),'shared group toggle round trip');
requireSame(achbotMessage('payment.customer_groups.group_all'),achbotConditionTreeCombinationLabel($tree),'shared current group label');
requireSame(achbotMessage('payment.customer_groups.group_any'),achbotConditionTreeCombinationLabel(achbotConditionTreeToggleCombination($tree)),'shared alternate group label');
foreach (['all','any'] as $kind) {
    requireSame(['kind'=>$kind,'conditions'=>[$leaf]],achbotConditionTreeMakeGroup($leaf,$kind),'explicit leaf conversion preserves existing condition');
    requireSame(['kind'=>$kind,'conditions'=>[]],achbotConditionTreeMakeGroup(['kind'=>'everyone'],$kind,true),'promotion placeholder group retains domain semantics');
}
requireSame(['all','any'],array_keys(achbotConditionTreeGroupChoices()),'both initial group choices exist');
$lines=achbotMethodPolicyEditorLines(new mysqli(),$tree,[]);
requireSame(achbotMessage('payment.promotions.group_all_help'),$lines[0],'root AND');
requireSame("\u{2066}2\u{2069} — ".achbotMessage('payment.promotions.group_any_help'),$lines[3],'nested OR');
requireSame("\u{2002}\u{2066}2.1\u{2069} — ".achbotMessage('payment.promotions.guide_users'),$lines[4],'nested stable coordinate and indent');
requireSame(achbotPaymentSelectedUserSummary($ids),$lines[5],'nested compact selected IDs');
$literalRun="\u{2066}8013، 8002\u{2069}";
requireSame($literalRun,\AchBot\Presentation\Text\isolateLtr('8013، 8002'),'complete numeric run is isolated');
requireSame("8013، 8002\n8001",\AchBot\Presentation\Text\copiedNumericRuns($literalRun."\n8001"),'copied ID run preserves order');
foreach (["12\u{2066}34\u{2069}56","\u{2066}12\u{2069}34","12\u{2066}34\u{2069}","\u{2066}12"] as $bad)
    requireSame($bad,\AchBot\Presentation\Text\copiedNumericRuns($bad),'malformed directional control does not concatenate IDs');

foreach ([0,1,15,16,49,50,497,498] as $n) {
    $rows=array_fill(0,$n,['12','ID']);
    $p=\AchBot\Presentation\AdminRich\tablePages('Fixture',$headers,$rows);
    requireSame($n===0?0:($n<=497?1:2),count($p),'native table row boundary '.$n);
    foreach ($p as $v) requireSame(true,\AchBot\Presentation\AdminRich\fits(...\AchBot\Presentation\AdminRich\cost($v['blocks'])),'table native budget');
}
// Mixed structured facts and paragraphs share the same budget and
// continuation heading; the table is not repeated or silently split.
$fact=\AchBot\Presentation\AdminRich\facts([['Fact','<literal> &']],'right');
$section=\AchBot\Presentation\AdminRich\heading('Mixed section');
$frame=[\AchBot\Presentation\AdminRich\pageIndicatorReserve()];
$mixed=\AchBot\Presentation\AdminRich\textPages([['intro'=>[$section],
    'items'=>[['intro'=>[],'lines'=>array_fill(0,497,'line')],
        ['intro'=>[],'blocks'=>[$fact]],['intro'=>[],'lines'=>['after']]]]],$frame);
requireSame(2,count($mixed),'mixed pagination respects reserved units');
requireSame([$section,$fact,\AchBot\Presentation\AdminRich\paragraph('after')],$mixed[1],'mixed continuation preserves native table and text order');
foreach ($mixed as $page) requireSame(true,\AchBot\Presentation\AdminRich\fits(...\AchBot\Presentation\AdminRich\cost([...$page,...$frame])),'mixed page budget');
$literal=str_repeat('آ🧪<>&',10000);
$pages=\AchBot\Presentation\AdminRich\textPages([['intro'=>[\AchBot\Presentation\AdminRich\heading('Section')],
    'items'=>[['intro'=>[\AchBot\Presentation\AdminRich\heading('Item')],'lines'=>[$literal]]]]]);
$joined='';
foreach ($pages as $p) {
    requireSame(true,\AchBot\Presentation\AdminRich\fits(...\AchBot\Presentation\AdminRich\cost($p)),'text native budget');
    requireSame('Section',$p[0]['text'],'continuation section');
    requireSame('Item',$p[1]['text'],'continuation item');
    foreach (array_slice($p,2) as $block) $joined.=$block['text'];
}
requireSame($literal,$joined,'native continuation retains every code point');
requireSame("2026-12-07\n03:40:12",\AchBot\Presentation\AdminRich\dateTime('2026-12-07 03:40:12'),'date and clock stable');
requireSame('—',\AchBot\Presentation\AdminRich\dateTime('—'),'unknown date stays unknown');

$guide=achbotPromotionReportFilterGuide();
requireSame(true,$guide['is_rtl'],'filter guide RTL');
requireSame(true,$guide['skip_entity_detection'],'filter guide literal content');
requireSame(['type'=>'code','text'=>'last=30'],$guide['blocks'][3]['cells'][1][1]['text'],'filter guide native code cell');
$report=achbotBroadcastOutcomeBlocks(['total'=>null,'downgraded'=>2,'counts'=>[
    'acknowledged'=>12,'pending'=>3,'sending'=>1,'deferred'=>2,'rejected'=>4,
    'unknown'=>5,'skipped'=>6,'cancelled'=>7]]);
requireSame(achbotMessage('broadcast.routes.outcome_total_unknown'),$report[1]['cells'][1][0]['text'],'legacy delivery total not invented');
requireSame(achbotMessage('broadcast.routes.outcome_legacy_note'),$report[3]['text'],'legacy uncertainty retained');
requireSame(achbotMessage('broadcast.routes.outcome_downgraded',['count'=>'2']),$report[4]['text'],'downgraded evidence retained');

require_once __DIR__.'/../src/Presentation/Customer.php';
use AchBot\Presentation\Customer;
use AchBot\Presentation\CustomerLayout as Layout;
$literal="نام USDT\n\n2026 تومان";
$runs=Layout\persian(['type'=>'bold','text'=>$literal]);
requireSame(["\u{200E}\u{2067}\u{200F}",['type'=>'bold','text'=>'نام USDT'],"\u{200F}\u{2069}",
    "\n","\u{200E}\u{2067}\u{200F}",'',"\u{200F}\u{2069}","\n","\u{200E}\u{2067}\u{200F}",
    ['type'=>'bold','text'=>'2026 تومان'],"\u{200F}\u{2069}"],$runs,'independent styled lines and literal numbers');
requireSame("-1,000.50\u{00A0}تومان (2026 تومان)",Layout\quantity('-1,000.50 تومان (2026 تومان)'),'only generated leading quantity');
$linkLabel=new RichLabel('https://t.me/example');
$linkCell=Layout\line($linkLabel)['cells'][0][0];
requireSame(['left',["\u{200E}",$linkLabel]],[$linkCell['align'],$linkCell['text']],'deferred standalone URL');
$prose=Layout\line(['type'=>'bold','text'=>$literal]);
requireSame([false,true,[1,1,1]],[$prose['is_bordered'],$prose['is_compact'],array_map('count',$prose['cells'])],'one compact row per line including blank lines');
foreach (['نام USDT','','2026 تومان'] as $i=>$text) {
    $expected=$text===''?'':['type'=>'bold','text'=>$text];
    requireSame(['right',Layout\persian($expected)],[$prose['cells'][$i][0]['align'],$prose['cells'][$i][0]['text']],'independent right-aligned styled line');
}
$code=['type'=>'code','text'=>"token-1\n\ntoken-2"];
$copy=AdminRich\copyValue("literal\ncopy");
$wrapped=Layout\line(["توضیح\n",$code,"\n",$copy]);
requireSame([[Layout\cell('توضیح')],[Layout\literalCell($code)],[Layout\literalCell($copy)]],$wrapped['cells'],'code and copy stay atomic');
$scoped=new RichLabel("✅\n✅ ✅",positions:[strlen("✅\n")=>true]);
$scopedRows=Layout\line($scoped)['cells'];
requireSame('✅',$scopedRows[0][0]['text'][1]->decorated(['✅'=>'27']),'literal label unaffected by splitting');
requireSame([['type'=>'custom_emoji','custom_emoji_id'=>'27','alternative_text'=>'✅'],' ✅'],
    $scopedRows[1][0]['text'][1]->decorated(['✅'=>'27']),'trusted emoji offsets follow the line');
$latin=['type'=>'bold','text'=>"1\u{00A0}GB"];
requireSame(["\u{200E}",$latin],Layout\cell($latin,true)['text'],'bold Latin quantity stays LTR');
requireSame([32768,2],AdminRich\cost([Layout\line(str_repeat('a',32763))]),'include marks and row cost');
requireSame(false,AdminRich\fits(...AdminRich\cost([Layout\line(str_repeat('a',32764))])),'count directional overhead');
$achbotTelegramPresentation=['rich_customer_enabled'=>true,'premium_emoji_enabled'=>true,
    'premium_emoji_owner_id'=>9001,'rich_label_icons'=>['💰'=>['id'=>'17','emoji'=>'💳']],
    'inline_emoji_ids'=>['↪️'=>'18']];
$back=[['text'=>achbotMessage('legacy_buttons.back_button'),'callback_data'=>'mainMenu']];
$guideRows=[[['text'=>'A & B','url'=>'https://example.org/guide?a=1&b=2']],$back];
$guide=Customer\guides($guideRows,'@support');
requireSame($guideRows[0],$guide[0][2]['buttons'],'guide label and URL');
requireSame([$back],json_decode($guide[1],true)['inline_keyboard'],'guide back');
requireSame(null,Customer\guides([$back],''),'no links preserve ordinary guidance');
requireSame(null,Customer\guides([[['text'=>'broken','url'=>'javascript:bad']],$back],''),'unsupported guide');
$account=Customer\account(1024,'💰 &lt;A&gt;','name','-1,000',3,achbotMessage('phone_assurance.status_none'));
requireSame(2,count($account),'no separate phone paragraph');
requireSame(achbotMessage('phone_assurance.status_none'),$account[1]['cells'][5][0]['text'][1],'phone row missing');
require_once __DIR__.'/../src/Finance/PhoneCheckout.php';
require_once __DIR__.'/../src/Customers/PhoneIdentity.php';
foreach ([false,true] as $verified) {
    $row=['phone'=>'+12025550198'];
    if ($verified) $row+=['phone_verification_source'=>'telegram_contact','phone_verified_at'=>'2026-01-01 00:00:00'];
    $status=achbotMessage($verified?'phone_assurance.status_verified':'phone_assurance.status_unknown');
    $test=Customer\account(1024,'x','user','0',0,achbotPhoneProfileLine($row,true));
    requireSame('••••0198 ('.$status.')',$test[1]['cells'][5][0]['text'][1],'masked phone status');
    requireSame(false,str_contains(json_encode($test),'1202555'),'no raw phone');
}
$absent=Customer\account(1024,'A',' ندارد ','0',0,'');
requireSame(1,substr_count(json_encode($absent),'copy_text'),'missing username');
$channel=achbotMessage('instance_content.help_button');
$links=[[['text'=>$channel,'url'=>'https://example.org/app']],[['text'=>$channel,'url'=>'https://example.org/help']],$back];
$both=Customer\guides($links,'',true);
requireSame($channel,$both[0][2]['buttons'][0]['text'],'configured guide title is literal even on exact match');
requireSame(true,$both[0][3]['buttons'][0]['text'] instanceof RichLabel,'explicit help channel label');
$achbotTelegramPresentation['inline_emoji_ids']+=['💰'=>'19','📚'=>'20'];
$custom=[
    ['text'=>'💰 guide','url'=>'https://example.org/guide'],
    ['text'=>'💰 category','callback_data'=>'selectCategory1_1_none'],
    ['text'=>'💰 ticket','callback_data'=>'wizwizch'],
    ['text'=>$back[0]['text'],'callback_data'=>'showMainButtonAns77'],
];
$mixed=['reply_markup'=>json_encode(['inline_keyboard'=>[$custom,$back]])];
$changed=json_decode(prepare('editMessageText',$mixed)['reply_markup'],true)['inline_keyboard'];
requireSame($custom,$changed[0],'literal names and destinations');
requireSame('mainMenu',$changed[1][0]['callback_data'],'back action preserved');
requireSame('18',$changed[1][0]['icon_custom_emoji_id'],'only owned button decorated');
$fallback=['reply_markup'=>json_encode(['inline_keyboard'=>$links])];
requireSame($links[0],json_decode(prepare('sendMessage',$fallback)['reply_markup'],true)['inline_keyboard'][0],'ordinary fallback title preserved');
dispatch('sendMessage',$mixed,static function($actual)use($mixed){
    requireSame($mixed,$actual,'unknown Premium leaves mixed keyboard unchanged');
    return (object)['ok'=>true];
});
require_once __DIR__.'/../src/Broadcast/Content.php';
function bot($method,$payload) {
    $GLOBALS['broadcastPackets'][]=prepare($method,$payload);
    if ($GLOBALS['failBroadcast']) throw new RuntimeException('fixture');
    return count($GLOBALS['broadcastPackets'])===1
        ?(object)['ok'=>false,'error_code'=>400,'description'=>"can't parse entities"]
        :(object)['ok'=>true];
}
$achbotTelegramPresentation['premium_emoji_ids']=['💰'=>'23'];
requireSame($custom,json_decode(prepare('editMessageText',$mixed)['reply_markup'],true)['inline_keyboard'][0],'no overlap on literal titles');
$wallet=['callback_data'=>'increaseMyWallet'];
$walletKeys=json_encode(['inline_keyboard'=>[[['text'=>achbotMessage('bot.bot.my_info.button.3d0ddff816')]+$wallet]]]);
$operatorKeys=json_encode(['inline_keyboard'=>[[['text'=>'💰 fixture']+$wallet]]]);
$customJob=['type'=>'text','text_html'=>'<b>fixture</b>','text'=>'fixture'];
foreach ([true,false] as $failBroadcast) {
    $broadcastPackets=[];
    $achbotTelegramDiagnosticContext=['broadcast_id'=>55];
    try {achbotBroadcastSendContent($customJob,1024,$operatorKeys);}
    catch (RuntimeException $e) {if (!$failBroadcast || $e->getMessage()!=='fixture') throw $e;}
    requireSame($failBroadcast?1:2,count($broadcastPackets),'broadcast path');
    foreach ($broadcastPackets as $v) requireSame($operatorKeys,$v['reply_markup'],'exact operator keys');
    requireSame(['broadcast_id'=>55],$achbotTelegramDiagnosticContext,'restore context');
    $decorated=prepare('sendMessage',['reply_markup'=>$walletKeys]);
    requireSame('19',json_decode($decorated['reply_markup'],true)['inline_keyboard'][0][0]['icon_custom_emoji_id'],'account still decorated');
}
unset($achbotTelegramDiagnosticContext,$achbotTelegramPresentation['premium_emoji_ids']);
$ordinary=['text'=>$back[0]['text'],'parse_mode'=>'HTML','reply_markup'=>$guide[1]];
foreach (['sendMessage','editMessageText','editMessageReplyMarkup','sendPhoto'] as $method) {
    $out=prepare($method,$ordinary);
    requireSame($ordinary['text'],$out['text'],'inline override never decorates body');
    requireSame('18',json_decode($out['reply_markup'],true)['inline_keyboard'][0][0]['icon_custom_emoji_id'],'outline for inline');
    requireSame($ordinary,prepare($method,$ordinary,false),'inline Unicode fallback');
}
$reply=['reply_markup'=>json_encode(['keyboard'=>[$back]])];
requireSame($reply,prepare('sendMessage',$reply),'reply text stays intact');
$packet=['rich_message'=>['is_rtl'=>false,'blocks'=>$account],'reply_markup'=>$guide[1]];
$plain=json_encode($packet,JSON_THROW_ON_ERROR);
foreach ([true,false] as $eligible) {
    $seen=[];
    dispatch('editMessageText',$packet,static function($p)use(&$seen){$seen[]=$p;return (object)['ok'=>true];},static fn()=>$eligible);
    requireSame(1,count($seen),'one account request');
    $cells=$seen[0]['rich_message']['blocks'][1]['cells'];
    requireSame('1024',$cells[1][0]['text'][1]['button']['copy_text']['text'],'account ID copy');
    requireSame('name',$cells[4][0]['text'][1]['button']['copy_text']['text'],'username copy');
    requireSame('@name',$cells[4][0]['text'][1]['button']['text'],'username display');
    foreach ($cells as $i=>[$value,$label]) {
        requireSame('right',$label['align'],'stable label');
        requireSame('center',$value['align'],'short profile values');
    }
    requireSame('💰 <A>',$cells[3][0]['text'][1],'untrusted display name');
    requireSame('-1,000',$cells[0][0]['text'][1]['text'],'debt retained');
    if (!$eligible) requireSame($plain,json_encode($seen[0],JSON_THROW_ON_ERROR),'ordinary account and buttons');
    else {
        requireSame('💳',$cells[0][1]['text'][1][0]['alternative_text'],'verified pack alternative');
        requireSame('18',json_decode($seen[0]['reply_markup'],true)['inline_keyboard'][0][0]['icon_custom_emoji_id'],'inline icon');
    }
}
$meta=static fn($v,$k)=>[['text'=>$v,'callback_data'=>'wizwizch'],['text'=>$k,'callback_data'=>'wizwizch']];
$rows=[$meta('3 روز','time'),$meta('1 GB','left'),$back];
$uri='vless://fixture?id=1&x=2#💰';
$view=['status'=>'active','login'=>'a_1','service'=>'A <&','category'=>'B','plan'=>'C',
    'primary'=>'https://example.org/main?a=1&b=2','backups'=>['https://example.org/b'],
    'configs'=>[$uri],'notice'=>'','plan_warning'=>false,'change_hint'=>false];
$sub=Customer\subscription($view,$rows);
requireSame(array_fill(0,7,'center'),
    array_column(array_column($sub[0][0]['cells'],0),'align'),'subscription value alignment');
requireSame("3\u{00A0}روز",$sub[0][0]['cells'][3][0]['text'][1]->text,'remaining time');
requireSame("1\u{00A0}GB",$sub[0][0]['cells'][2][0]['text'][1]->text,'remaining volume');
requireSame("\u{200E}",$sub[0][0]['cells'][2][0]['text'][0],'Latin units retain LTR order');
requireSame('a_1',$sub[0][0]['cells'][1][0]['text'][1]['button']['copy_text']['text'],'login copy');
requireSame('A <&',$sub[0][0]['cells'][4][0]['text'][1],'literal service');
requireSame([$back],json_decode($sub[1],true)['inline_keyboard'],'only real actions');
requireSame(null,Customer\subscription($view,[$back]),'staff unchanged');
$wide=Customer\subscription(['service'=>[new RichLabel('✅')," A\nB"],'plan'=>str_repeat('name',30),
    'category'=>[new RichLabel('✅'),' Europe'],'status'=>achbotMessage('subscription.account_details.get_order_status_text.label.ff02acf7a2')]+$view,$rows);
requireSame(['right','center','center','center','right','center','right'],
    array_column(array_column($wide[0][0]['cells'],0),'align'),'retain long text alignment through managed spans');
requireSame(array_fill(0,7,'right'),array_column(array_column($wide[0][0]['cells'],1),'align'),'detail labels stay right');
foreach ([0,1,2,10,17] as $n) foreach (['',$view['primary']] as $main) foreach ([[],$view['backups'],['one','two']] as $aux) {
    $configs=[];
    for ($j=0;$j<$n;$j++) $configs[]=$uri.$j;
    $blocks=Customer\credentialBlocks($main,$aux,$configs);
    $quick=$blocks[0]['buttons']??[];
    $values=array_merge($main!==''?[$main]:[],$aux,$configs);
    requireSame((int)($main!=='')+(int)(count($aux)===1),count($quick),'only direct subscription copies');
    if ($quick) {
        requireSame(['buttons','details'],array_column($blocks,'type'),'one shortcut row and disclosure');
        $inside=$blocks[1]['blocks'];
    } else {
        requireSame(array_fill(0,(int)(bool)$aux+(int)(bool)$configs,'table'),array_column($blocks,'type'),
            'direct values without shortcuts');
        $inside=$blocks;
    }
    $copied=[];
    foreach ($inside as $part) {
        requireSame(false,$part['is_bordered'],'full width link group');
        requireSame('right',$part['cells'][0][0]['align'],'group heading');
        foreach (array_slice($part['cells'],1) as [$cell]) {
            requireSame('left',$cell['align'],'literal alignment');
            requireSame("\u{200E}",$cell['text'][0],'LTR outside button');
            $copied[]=$cell['text'][1]['button']['copy_text']['text'];
        }
    }
    requireSame($values,$copied,'copy exact content in source order');
}
$long=str_repeat('a',257);
$overflow=Customer\credentialBlocks($long,[],[substr($long,1)]);
requireSame(['table','table'],array_column($overflow,'type'),'no shortcut or disclosure for long URL');
requireSame(['type'=>'code','text'=>$long],$overflow[0]['cells'][1][0]['text'][1],'long code intact');
requireSame(substr($long,1),$overflow[1]['cells'][1][0]['text'][1]['button']['copy_text']['text'],'256 copy');
foreach ([true,false] as $autoRenew) foreach (['toggleAutoRenew1'=>$autoRenew?'success':'danger',
        'renewAccountAsk1'=>'primary','deleteMyConfig1'=>'danger'] as $action=>$color) {
    $row=['text'=>'original','callback_data'=>$action];
    $styled=Customer\subscription(['auto_renew'=>$autoRenew]+$view,array_merge($rows,[[$row]]));
    requireSame($row+['style'=>$color],json_decode($styled[1],true)['inline_keyboard'][1][0],'preserve callback and title');
}
// Rich must preserve the actual eligible pairing, including when an
// optional action disappears and the producer repacks all following rows.
foreach (['changePlan_1','showQrSub1','increaseADay1',null] as $omit) {
    $flat=[];
    foreach (['increaseAVolume1','increaseADay1','changAccountConnectionLink1','updateConfigConnectionLink1',
        'changePlan_1','showQrConfig1','showQrSub1','agentChangeUserConfigState1'] as $action)
        if ($action!==$omit) $flat[]=['text'=>'original '.$action,'callback_data'=>$action];
    $eligible=array_merge(array_chunk($flat,2),[$back]);
    $copy=Customer\subscription($view,array_merge(array_slice($rows,0,2),$eligible));
    requireSame($eligible,json_decode($copy[1],true)['inline_keyboard'],'exact original pairings');
}
function editText(...$args) { $GLOBALS['customerCalls']++;return $GLOBALS['customerResponse']; }
foreach ([400,404,403,429,500,null] as $code) {
    $customerCalls=0;
    $customerResponse=$code===null?null:(object)['ok'=>false,'error_code'=>$code,'description'=>'fixture'];
    requireSame(in_array($code,[400,404],true)?null:false,Customer\deliver($sub,1024,31),'customer fallback boundary');
    requireSame(1,$customerCalls,'no replay inside presenter');
}
$customerResponse=(object)['ok'=>true,'result'=>(object)['chat'=>(object)['id'=>1024],'message_id'=>31]];
requireSame(true,Customer\deliver($sub,1024,31),'exact target');
requireSame(false,Customer\deliver($sub,1024,32),'wrong target');

foreach (['message to edit not found','message can not be edited'] as $reason) {
    $customerResponse=(object)['ok'=>false,'error_code'=>400,'description'=>$reason];
    requireSame(false,Customer\deliver($sub,1024,31),'do not retry a missing target in another format');
}

// Full stock coverage is distinct from a Telegram installation's private IDs.
$map=json_decode(file_get_contents(__DIR__.'/solar_glyphs.json'),true,flags:JSON_THROW_ON_ERROR);
$line=$outline=$richIcons=$seenGlyphs=[];
foreach (array_keys($map) as $i=>$glyph) {
    requireSame(1,preg_match('/\A\X\z/u',$glyph),'whole grapheme');
    $line[$glyph]=(string)($i+1000);$outline[$glyph]=(string)($i+2000);
    $richIcons[$glyph]=['id'=>$line[$glyph],'emoji'=>$glyph];
}
$achbotTelegramPresentation=['catalog_emoji_enabled'=>true,'premium_emoji_enabled'=>true,
    'premium_emoji_owner_id'=>9001,'premium_emoji_ids'=>$line,'inline_emoji_ids'=>$outline,'rich_label_icons'=>$richIcons];
foreach (achbotMessageCatalog() as $topic=>$entries) foreach ($entries as $key=>$entry) {
    $literal=is_string($entry)?$entry:$entry['text'];
    preg_match_all('/\X/u',$literal,$glyphs);
    foreach ($glyphs[0] as $glyph) if (preg_match('/\p{Extended_Pictographic}|\p{Regional_Indicator}|\x{20E3}/u',$glyph))
        $seenGlyphs[$glyph]=true;
    if (!preg_match('/\p{Extended_Pictographic}|\p{Regional_Indicator}|\x{20E3}/u',$literal)) continue;
    $slots=is_string($entry)?[]:$entry['parameters'];
    $stock=achbotMessage($topic.'.'.$key,array_fill_keys($slots,'fixture'));
    $expected=\AchBot\Telegram\Presentation\htmlEmoji($stock,$line);
    foreach (['sendMessage'=>'text','sendPhoto'=>'caption'] as $method=>$field) {
        $raw=[$field=>$stock,'parse_mode'=>'HTML'];
        requireSame($expected,prepare($method,$raw)[$field],'authored '.$field.' '.$topic.'.'.$key);
        requireSame($raw,prepare($method,$raw,false),'Unicode '.$field.' '.$topic.'.'.$key);
    }
}
requireSame([],array_diff_key($seenGlyphs,$map),'unmapped catalogue emoji');
foreach ($line as $glyph=>$id) {
    $text=$glyph.' label';
    \AchBot\Telegram\Presentation\CatalogOffsets::record($text,[],$text);
    $message=['text'=>$text,'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>$text,'callback_data'=>'myInfo']]]])];
    $out=prepare('sendMessage',$message);
    requireSame('<tg-emoji emoji-id="'.$id.'">'.$glyph.'</tg-emoji> label',$out['text'],'colored body');
    $button=json_decode($out['reply_markup'],true)['inline_keyboard'][0][0];
    requireSame(['text'=>'label','callback_data'=>'myInfo','icon_custom_emoji_id'=>$outline[$glyph]],$button,'Outline action');
    requireSame($message,prepare('sendMessage',$message,false),'full fallback');
}
// Managed glyphs outside the stock catalogs, including selector variants.
foreach (['☀️'=>'sun','☀'=>'sun','🔥'=>'fire','⚡️'=>'flash','⚡'=>'flash','📶'=>'signal',
          '🌹'=>'heart-hand','🏳️‍🌈'=>'world'] as $token=>$icon) {
    requireSame($icon,$map[$token]??null,'managed glyph equivalence');
    $service=$token.' sample 123';
    $control=Authored::label('server',0,$service)+['callback_data'=>'selectService_1'];
    $request=['reply_markup'=>['inline_keyboard'=>[[$control]]]];
    requireSame(['text'=>'sample 123','callback_data'=>'selectService_1','icon_custom_emoji_id'=>$outline[$token]],
        prepare('sendMessage',$request)['reply_markup']['inline_keyboard'][0][0],'managed service Outline');
    requireSame($service,prepare('sendMessage',$request,false)['reply_markup']['inline_keyboard'][0][0]['text'],'service fallback');
}
$aliases='🌹🏳️‍🌈';
requireSame('<tg-emoji emoji-id="'.$line['🌹'].'">🌹</tg-emoji><tg-emoji emoji-id="'.$line['🏳️‍🌈'].'">🏳️‍🌈</tg-emoji>',
    Authored::html($aliases,[]),'managed aliases preserve the complete original graphemes');
requireSame($aliases,Authored::html($aliases,[],automatic:false),'no alias outside managed fields');
requireSame('0123456789 🏳️‍⚧️',Authored::html('0123456789 🏳️‍⚧️',[]),'keycaps and flags never consume shorter literals');
// Fixed captions on mixed callbacks and hosted URLs must be marked at the
// producer. An unmarked sibling with identical bytes is still literal.
require_once __DIR__.'/../src/Purchase/CheckoutPresentation.php';
require_once __DIR__.'/../src/Finance/ReceiptMethods.php';
require_once __DIR__.'/../src/Finance/PaymentLifecycle.php';
$methods=array_keys(achbotCheckoutMenuMethods());
$assertButtons=static function(array $rows,string $why) use($outline) {
    $packet=['reply_markup'=>json_encode(['inline_keyboard'=>$rows],JSON_THROW_ON_ERROR)];
    $original=json_decode(prepare('sendMessage',$packet,false)['reply_markup'],true)['inline_keyboard'];
    foreach (['sendMessage','sendRichMessage','editMessageText','editMessageCaption','editMessageReplyMarkup'] as $method) {
        $wire=json_decode(prepare($method,$packet)['reply_markup'],true)['inline_keyboard'];
        foreach ($rows as $i=>$row) foreach ($row as $j=>$button) {
            unset($button['_ach_icon']);
            requireSame($button,$original[$i][$j],$why.' exact Unicode');
            if (preg_match('/\A *(\X) *(.*)\z/us',$button['text'],$m) && isset($outline[$m[1]]) && trim($m[2])!=='') {
                $button['text']=$m[2];
                $button['icon_custom_emoji_id']=$outline[$m[1]];
            }
            requireSame($button,$wire[$i][$j],$why.' '.$method);
        }
    }
};
foreach ([[],array_fill_keys($methods,true)] as $needed) {
    $rows=achbotCheckoutPaymentKeyboard('standard','fixture',100,$methods,'https://test.invalid',$needed);
    requireSame(7,count($rows),'registered checkout methods');
    $assertButtons($rows,'checkout');
    foreach (achbotCheckoutMenuMethods() as $definition) foreach ($definition['choices'] as $tag=>$choice) {
        $assertButtons([[achbotPhoneCheckoutButton($tag,'fixture','https://test.invalid',$needed)]],'network');
    }
}
$assertButtons(achbotCheckoutPaymentKeyboard('standard','fixture',100,['wallet'],'https://test.invalid',[],null,
    ['W'=>['price'=>0]]),'discounted wallet');
[, $detailKeys]=achbotCatalogueDetailProjection(['plan'=>['id'=>5,'catid'=>12,'server_id'=>30],
    'view'=>['pages'=>['one','two','three']]],'none','standard',1);
$assertButtons(json_decode($detailKeys,true)['inline_keyboard'],'plan navigation');
require_once __DIR__.'/../src/Support/QueueAndHistory.php';
require_once __DIR__.'/../src/Finance/PromotionEditor.php';
require_once __DIR__.'/../src/Storage/Routes.php';
require_once __DIR__.'/../src/Admin/ManagementFlow.php';
require_once __DIR__.'/source_scan.php';
eval(str_replace('__DIR__',var_export(dirname(__DIR__),true),achbotExtractFunction(__DIR__.'/../config.php','getBotReportKeys')));
$assertButtons(json_decode(getBotReportKeys(),true)['inline_keyboard'],'staff report menu');
foreach ([true,false] as $staff)
    $assertButtons(json_decode(achbotTicketListKeys(['id'=>15,'state'=>1],$staff),true)['inline_keyboard'],'ticket');
foreach (['📃','◻️','⬜','✅'] as $icon) {
    requireSame(true,isset($outline[$icon]),'selection mapping '.$icon);
    $assertButtons([[achbotPromotionButton($icon.' label','promoG_token_toggle_5')]],'selection state');
}
$assertButtons([achbotStorageBack(),achbotStorageButton(achbotMessage('storage.inventory'),'st|i|0')],'storage');
$assertButtons(achbotManagementChoices(['nonce'=>'a','rev'=>2,'choices'=>[['id'=>1,'name'=>'test']]], [1]),'selected target');
$assertButtons([[achbotInlineButton(achbotMessage('purchase.catalogue.button.05c3a1e3f4'),'dsc_fixture')]],'padded coupon');
$control=achbotMessage('labels.delete');
$fixed=achbotInlineButton($control,'wizwizch');
$raw=['text'=>$control,'callback_data'=>'wizwizch'];
$rows=[[$raw,$fixed,achbotInlineButton('✅','wizwizch'),achbotInlineButton('🧑‍💻 label','wizwizch')]];
$wire=['reply_markup'=>json_encode(['inline_keyboard'=>$rows])];
$expected=$rows;
$expected[0][1]=$raw;
$read=static fn($packet)=>json_decode($packet['reply_markup'],true)['inline_keyboard'];
requireSame($expected,$read(prepare('sendMessage',$wire,false)),'all marker-free originals');
$expected[0][1]=['text'=>substr($control,strlen('🗑 ')),'callback_data'=>'wizwizch','icon_custom_emoji_id'=>$outline['🗑']];
requireSame($expected,$read(prepare('sendMessage',$wire)),'identical caption/action, distinct provenance');
$achbotTelegramPresentation['inline_emoji_ids']['🗑']='987';
$expected[0][1]['icon_custom_emoji_id']='987';
requireSame($expected,$read(\AchBot\Telegram\Presentation\CatalogOffsets::duringDelivery([],
    static fn()=>prepare('sendPhoto',$wire))),'current Outline palette on delayed controls');
$achbotTelegramPresentation['inline_emoji_ids']=$outline;
$achbotTelegramDiagnosticContext=['exact_markup'=>true];
requireSame($raw,$read(prepare('editMessageText',$wire))[0][1],'exact markup has no automatic rewrite');
unset($achbotTelegramDiagnosticContext);
$seen=[];
dispatch('sendMessage',$wire,static function($packet)use(&$seen) {
    $seen[]=$packet;
    return ['ok'=>false,'error_code'=>400,'description'=>'Bad Request: custom emoji invalid'];
},static fn()=>true);
requireSame(2,count($seen),'one definite button fallback');
requireSame($raw,$read($seen[1])[0][1],'ordinary retry retains Unicode');
$seen=[];
dispatch('sendMessage',$wire,static function($packet)use(&$seen){$seen[]=$packet;return null;},static fn()=>true);
requireSame(1,count($seen),'ambiguous button send never repeated');
$cancel=achbotMessage('legacy_buttons.cancel');
$short=preg_replace('/^\X +/u','',$cancel);
$phone=achbotMessage('phone_assurance.contact_button');
$reply=['keyboard'=>[[['text'=>$phone,'request_contact'=>true]],[['text'=>$cancel]]],'resize_keyboard'=>true];
$input=['text'=>$cancel,'reply_markup'=>json_encode($reply)];
$replyOut=json_decode(prepare('sendMessage',$input)['reply_markup'],true);
requireSame($reply['keyboard'][0],$replyOut['keyboard'][0],'contact unchanged');
requireSame(['text'=>$short,'icon_custom_emoji_id'=>$line['❌']],$replyOut['keyboard'][1][0],'cancel color');
$bind=static function(string $input,array $extra=[]): array {
    $raw=$update=(object)['message'=>(object)($extra+['from'=>(object)['id'=>1],'chat'=>(object)['id'=>1],
        'message_id'=>55,'text'=>$input])];
    require __DIR__.'/../src/Telegram/UpdateBindings.php';
    return [$text,$update->message->text,$raw->message->text];
};
foreach ([$short,$cancel] as $command)
    requireSame([$cancel,$cancel,$command],$bind($command),'cancel command, bound message and original');
foreach ([$short.' ', 'x'.$short] as $other) requireSame([$other,$other,$other],$bind($other),'no substring command');
requireSame([$short,$short,$short],$bind($short,['forward_origin'=>(object)[]]),'forward unchanged');
foreach ([true,false] as $premium) {
    $sent=[];
    dispatch('sendMessage',$input,static function($v) use(&$sent,$ok){$sent[]=$v;return $ok;},static fn()=>$premium);
    requireSame([$premium?prepare('sendMessage',$input):$input],$sent,'reply owner path');
}
$pay=achbotMessage('legacy_buttons.pay_with_wallet');
$custom=['text'=>$pay,'callback_data'=>'showMainButtonAns13'];
$testRows=[[['text'=>$pay,'callback_data'=>'pw_7'],$custom,['text'=>'💰 free','callback_data'=>'other']]];
$k=['reply_markup'=>json_encode(['inline_keyboard'=>$testRows])];
$testRows[0][0]=['text'=>substr($pay,strlen('💰 ')),'callback_data'=>'pw_7','icon_custom_emoji_id'=>$outline['💰']];
requireSame($testRows,json_decode(prepare('editMessageReplyMarkup',$k)['reply_markup'],true)['inline_keyboard'],'fixed vs custom labels');
$achbotTelegramDiagnosticContext=['exact_markup'=>true];
requireSame($input,prepare('sendMessage',$input),'manual text and markup exact');
unset($achbotTelegramDiagnosticContext);
$title=AdminRich\reportHeading(AdminRich\label('wallet_report_title'),' — 💰 test');
$report=prepare('sendRichMessage',['rich_message'=>['blocks'=>[$title]]]);
requireSame(' — 💰 test',$report['rich_message']['blocks'][0]['text'][1],'literal report name');
requireSame('custom_emoji',$report['rich_message']['blocks'][0]['text'][0][0]['type'],'staff report title');
foreach (['renewAccount8','rcg_generation','ps_123','ph_123','selectCustomPlan1_2_none','returnToPanel_12','changePlanBack_3_4',
          'gatewayReview_A_123','agencyApprove33_44','attentionServicePage_1_10','broadcastHistory_0',
          'newPlanForServer8','editCustomPlan','serverDisplaySelectD7','replySupport_1'] as $fixed) {
    $row=['text'=>$cancel,'callback_data'=>$fixed];
    $packet=['reply_markup'=>json_encode(['inline_keyboard'=>[[$row]]])];
    $result=prepare('editMessageReplyMarkup',$packet);
    requireSame(['text'=>$short,'callback_data'=>$fixed,'icon_custom_emoji_id'=>$outline['❌']],
        json_decode($result['reply_markup'],true)['inline_keyboard'][0][0],'fixed action '.$fixed);
    requireSame($packet,prepare('editMessageReplyMarkup',$packet,false),'literal action '.$fixed);
}
foreach (['createAccPlan1','createAccCategory1_1','supportCat7','other','wizwizch','selectServer2_3',
          'createAccServer4','orderDetails1','renewAccount8x','serverDisplaySelectD7_suffix'] as $unowned) {
    $packet=['reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>$pay,'callback_data'=>$unowned]]]])];
    requireSame($packet,prepare('sendMessage',$packet),'catalog collision');
}
$serverTitle=achbotMessage('admin_settings.management.add_server');
$server=['text'=>$serverTitle,'callback_data'=>'showServerSettings1_0'];
$add=['text'=>$serverTitle,'callback_data'=>'addManagedServer'];
$packet=['reply_markup'=>json_encode(['inline_keyboard'=>[[$server],[$add]]])];
$rows=json_decode(prepare('editMessageReplyMarkup',$packet)['reply_markup'],true)['inline_keyboard'];
requireSame($server,$rows[0][0],'literal server name equals static label');
requireSame($outline['➕'],$rows[1][0]['icon_custom_emoji_id'],'only authored add icon');
$back=achbotMessage('legacy_buttons.back_to_main');
$answer=\AchBot\Telegram\Presentation\CatalogOffsets::literal($back);
$customAnswer=prepare('editMessageText',['text'=>$answer,'parse_mode'=>'HTML',
    'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>$back,'callback_data'=>'mainMenu']]]])]);
requireSame($back,$customAnswer['text'],'custom Home answer equals current Back label');
requireSame(true,isset(json_decode($customAnswer['reply_markup'],true)['inline_keyboard'][0][0]['icon_custom_emoji_id']),
    'stock Back icon remains available');
$name='💰 Ali 👤';
$welcome=achbotMessage('bot.bot.manage_panel.msg.5db5d59c90',['first_name'=>$name]);
foreach (['HTML',null] as $mode) {
    $out=prepare('sendMessage',['text'=>$welcome,'parse_mode'=>$mode]);
    requireSame(2,substr_count($out['text'],'<tg-emoji'),'only two template icons');
    requireSame(true,str_contains($out['text'],$name),'literal profile');
}
require_once __DIR__.'/../src/Support/Presentation.php';
foreach ([true,false] as $newTicket) {
    $ticket=achbotTicketMessageBody(['title'=>'🧭 title','category'=>'💰 group','user_id'=>111],
        ['kind'=>'photo','html'=>'🎫 incoming'],['name'=>$name,'username'=>'demo'],false,$newTicket);
    $caption=prepare('sendPhoto',['caption'=>$ticket,'parse_mode'=>'HTML'])['caption'];
    requireSame(1,substr_count($caption,'<tg-emoji'),'only authored ticket marker');
    foreach (['🧭 title','💰 group','🎫 incoming',$name] as $literal)
        requireSame(true,str_contains($caption,$literal),'ticket content unchanged');
}
$achbotTelegramPresentation['catalog_emoji_enabled']=false;
requireSame([$short,$short,$short],$bind($short),'disabled input unchanged');
// Same Unicode fallback, two operator-selected IDs, separated by a ZWJ
// sequence. The stored identifier must never drift onto another title.
use \AchBot\Telegram\Presentation\CatalogOffsets;
$achbotTelegramPresentation=presentationPolicy()+['catalog_emoji_enabled'=>true,'premium_emoji_owner_id'=>9001,
    'rich_home_enabled'=>false,'rich_customer_enabled'=>true];
// Exercise a missing automatic equivalent between two explicit choices.
unset($achbotTelegramPresentation['premium_emoji_ids']['🧑‍💻']);
$literal='✅ 🧑‍💻 ✅ <&>';
$entities=[
    ['type'=>'custom_emoji','offset'=>1,'length'=>1,'custom_emoji_id'=>'11'],
    ['type'=>'custom_emoji','offset'=>9,'length'=>1,'custom_emoji_id'=>'22']
];
$frame=(object)['text'=>' '.$literal.' ','entities'=>$entities];
$meta=Authored::capture($frame,$literal);
$html=Authored::html($literal,$meta);
requireSame('<tg-emoji emoji-id="11">✅</tg-emoji> 🧑‍💻 <tg-emoji emoji-id="22">✅</tg-emoji> &lt;&amp;&gt;',$html,'bound UTF16');
requireSame('changed',Authored::html('changed',$meta),'stale metadata');
requireSame([],Authored::capture($frame,'another'),'mismatched source');
requireSame(['text'=>'✅'],Authored::button('✅',$meta,$literal),'icon only label');
$blocks=[['type'=>'paragraph','text'=>Authored::rich($literal,$meta)]];
$rich=prepare('sendRichMessage',['rich_message'=>['blocks'=>$blocks]]);
requireSame('22',$rich['rich_message']['blocks'][0]['text'][2]['custom_emoji_id'],'explicit Rich ID');
$savedPolicy=$achbotTelegramPresentation;
unset($achbotTelegramPresentation['premium_emoji_ids']);
foreach ([true,false] as $active) {
    $observed=[];
    dispatch('sendRichMessage',['rich_message'=>['blocks'=>$blocks]],static function($p)use(&$observed){
        $observed[]=json_encode($p);
        return (object)['ok'=>true];
    },static fn()=>$active);
    requireSame($active?2:0,substr_count($observed[0],'custom_emoji_id'),'explicit Rich without either palette');
}
$achbotTelegramPresentation=$savedPolicy;
$custom=Authored::button($literal,$meta)+['callback_data'=>'no_action'];
$packet=['caption'=>'<b>'.$html.'</b>','parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>[[$custom]]])];
$GLOBALS['achbotTelegramDiagnosticContext']=['exact_markup'=>true];
foreach ([true,false] as $eligible) {
    $record=[];
    dispatch('sendPhoto',$packet,static function($p)use(&$record){$record[]=$p;return null;},static fn()=>$eligible);
    requireSame(1,count($record),'never replay unknown');
    $key=json_decode($record[0]['reply_markup'],true)['inline_keyboard'][0][0];
    requireSame($eligible?'11':null,$key['icon_custom_emoji_id']??null,'explicit Inline choice');
    requireSame($eligible?'🧑‍💻 ✅ <&>':$literal,$key['text'],'original alternative');
    requireSame(false,isset($key['_ach_icon']),'wire marker removed');
    requireSame('no_action',$key['callback_data'],'same action');
    requireSame($eligible?'<b>'.$html.'</b>':'<b>✅ 🧑‍💻 ✅ &lt;&amp;&gt;</b>',$record[0]['caption'],'exact caption');
}
unset($GLOBALS['achbotTelegramDiagnosticContext']);
$achbotTelegramPresentation['catalog_emoji_enabled']=false;
requireSame('✅ 🧑‍💻 ✅ &lt;&amp;&gt;',prepare('sendMessage',['text'=>$html,'parse_mode'=>'HTML'],false)['text'],'managed saved copy without catalog mapping');
$achbotTelegramPresentation['catalog_emoji_enabled']=true;
[$merged,$combined]=Authored::combine([[$literal,$meta],[' / ',[]],[$literal,$meta]]);
requireSame($html.' / '.$html,Authored::html($merged,$combined),'combine explicit fields');
requireSame('<tg-emoji emoji-id="11">✅</tg-emoji>…',Authored::html($literal,$meta,'✅…'),'shortened title');
require_once __DIR__.'/../src/Purchase/CheckoutPresentation.php';
foreach ([[63,'✅',1],[62,'🧑‍💻',5]] as [$width,$glyph,$units]) {
    $prefix=str_repeat('a',$width);
    $title=$prefix.$glyph.'b';
    $icons=Authored::capture((object)['text'=>$title,'entities'=>[
        ['type'=>'custom_emoji','offset'=>$width,'length'=>$units,'custom_emoji_id'=>'11']]],$title);
    requireSame($prefix.'…',Authored::html($title,$icons,achbotCheckoutRewardTitle($title)),'cut before complete glyph, never decorate ellipsis');
}
$sent=[];
dispatch('sendMessage',['text'=>$html,'parse_mode'=>'HTML'],static function($p)use(&$sent) {
    $sent[]=$p;
    return (object)['ok'=>false,'error_code'=>400,'description'=>'Bad Request: CUSTOM_EMOJI_INVALID'];
},static fn()=>true);
requireSame(2,count($sent),'one known rejected saved emoji');
requireSame('✅ 🧑‍💻 ✅ &lt;&amp;&gt;',$sent[1]['text'],'strip only authored tags');
require_once __DIR__.'/../src/Subscription/Delivery.php';
CatalogOffsets::record('✅ NAME ❌',[],'✅ NAME ❌');
$text=CatalogOffsets::replace('✅ NAME ❌',['NAME'=>'✅ literal']);
$text=CatalogOffsets::join("\n",[$text,$html]);
$stored=achbotSubscriptionDeliveryParts(['kind'=>'text','text'=>$text,'mode'=>'HTML'])[0];
$stored=json_decode(json_encode($stored,JSON_THROW_ON_ERROR),true);
CatalogOffsets::literal($text);
$project=static fn()=>prepare('sendMessage',['text'=>$text,'parse_mode'=>'HTML'])['text'];
requireSame(4,substr_count(CatalogOffsets::duringDelivery($stored,$project),'<tg-emoji'),'queue snapshot + literal + authored choices');
requireSame(2,substr_count($project(),'<tg-emoji'),'worker scope restored');
requireSame(false,CatalogOffsets::validSnapshot(['bad'=>['0']]),'invalid snapshot');
$split=\AchBot\Subscription\Presentation\messageParts('abc<tg-emoji emoji-id="33">🧑‍💻</tg-emoji>',5);
requireSame(['abc','<tg-emoji emoji-id="33">🧑‍💻</tg-emoji>'],$split,'avoid partial emoji');

// Isolated projections use the same quote, escaped names and action bytes.
use AchBot\Presentation\Commerce;
require_once __DIR__.'/../src/Purchase/CheckoutPresentation.php';
require_once __DIR__.'/../src/Purchase/TrialOfferEntry.php';
require_once __DIR__.'/../src/Finance/PromotionRules.php';
$achbotTelegramPresentation=['rich_customer_enabled'=>true,'premium_emoji_enabled'=>true];
$plan=['id'=>7,'catid'=>1,'server_id'=>2,'title'=>'پلاس & <x>','server_title'=>'سرویس نمونه','category_title'=>'ماهانه','descr'=>'یک نمونهٔ آزمایشی','volume_bytes'=>42949672960,'duration_seconds'=>2592000];
$detail=achbotCataloguePlanPresentation($plan,150000,['conditional'=>true],null,true);
$quote=['name'=>'🎁 پیشنهاد نمونه','ends_at'=>2000000000,'volume_bytes'=>2147483648,'duration_seconds'=>86400,'offer_id'=>7];
[$html,$keys]=achbotTrialOfferEntryView($quote,42,rich:$trial);
$view=['plan'=>$plan,'mode'=>'standard','server_title'=>'سرویس نمونه','category'=>['title'=>'ماهانه'],'payment_networks'=>[],
'quote'=>['quantity'=>1,'volume'=>40,'days'=>30,'policy'=>[],'order_id'=>0],
'pay'=>['id'=>1,'plan_id'=>7,'price'=>100000,'user_id'=>42,'checkout_draft_context'=>'{}'],
'context'=>['campaign'=>['id'=>1,'route'=>'standard','segments'=>[],'base'=>150000,'saving'=>30000,'base_days'=>30,'days'=>30,'base_volume'=>40,'volume'=>40,'terms'=>['mode'=>'campaign','config'=>['public_title'=>'فروش ویژه']]],'discounts'=>[['id'=>2,'saving'=>20000,'terms'=>['code'=>'SALE','config'=>[]]]]]];
$body=achbotCheckoutBenefitCard($view,false,false,null,$order);

$wire=static fn($doc)=>json_encode($doc,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
// Rich checkout uses its own document budget, including full authored
// descriptions even when the ordinary selector has to shorten them.
$longCheckout=$view;
$longCheckout['plan']['descr']=str_repeat('پ',1000);
$longCheckout['context']['campaign']['terms']['config']['public_description']=str_repeat('ت',3999).' END-CAMPAIGN';
$longCheckout['context']['discounts'][0]['terms']['config']['public_description']=str_repeat('ک',3999).' END-COUPON';
$longFallback=achbotCheckoutBenefitCard($longCheckout,false,false,null,$longCard);
requireSame(true,\AchBot\Subscription\Presentation\textLength($longFallback)<=4096 &&
    !str_contains($longFallback,'END-COUPON'),'ordinary selector fits its own budget');
requireSame(true,$longCard!==null && str_contains($wire($longCard),'END-CAMPAIGN') &&
    str_contains($wire($longCard),'END-COUPON'),'Rich checkout keeps both long descriptions');
[$chars,$blockCount]=AdminRich\cost($longCard['blocks']);
requireSame(true,$chars>4096 && AdminRich\fits($chars,$blockCount),'native Rich bounds');
$achbotTelegramPresentation['rich_customer_enabled']=false;
requireSame($longFallback,achbotCheckoutBenefitCard($longCheckout,false,false,null,$disabledCard),'same standalone HTML');
requireSame(null,$disabledCard,'never enable Rich on behalf of the operator');
$achbotTelegramPresentation['rich_customer_enabled']=true;
$rewardView=$view;
$rewardView['context']['service_reward']=['id'=>23,'reward'=>1000,'terms'=>['config'=>['public_title'=>'هدیه 2026 تومان']]];
$rewardHtml=achbotCheckoutBenefitCard($rewardView,false,false,null,$rewardCard);
requireSame(true,str_contains($rewardHtml,'1,000 تومان') && !str_contains($rewardHtml,"\u{00A0}"),'ordinary reward spacing');
requireSame(true,str_contains($wire($rewardCard),"1,000\u{00A0}تومان"),'generated reward unit');
requireSame(true,str_contains($wire($rewardCard),'هدیه 2026 تومان'),'operator title remains literal');
requireSame(['table','table','table','details'],array_column($detail['rich']['blocks'],'type'),'visible condition then optional description');
requireSame(true,str_contains($wire($detail['rich']),'پلاس & <x>'),'literal name');
requireSame(false,$order['is_rtl'],'physical column order');
requireSame(true,$order['skip_entity_detection'],'literal dynamic values');
requireSame(['table','table','details','table','table'],array_column($order['blocks'],'type'),'no extra headings');
$multiline=$view;
$multiline['plan']['descr']="شرایط\n\nhttps://example.org/info?a=1&b=2\nتوضیح";
achbotCheckoutBenefitCard($multiline,false,false,null,$multiOrder);
$description=$multiOrder['blocks'][2];
requireSame($wire($order['blocks'][2]['summary']),$wire($description['summary']),'native checkout summary unchanged');
requireSame(1,count($description['blocks']),'one table for the whole description');
requireSame([[Layout\cell('شرایط')],[Layout\cell('')],[Layout\literalCell('https://example.org/info?a=1&b=2')],[Layout\cell('توضیح')]],
    $description['blocks'][0]['cells'],'checkout rows respect blank lines, escapes and standalone URL direction');
requireSame($wire($order['blocks'][1]),$wire($multiOrder['blocks'][1]),'checkout facts unchanged');
requireSame(null,Commerce\document(static fn()=>[Layout\line(str_repeat("x\n",499))]),'line rows count against the native limit');
foreach ([$order['blocks'][0],$order['blocks'][4],$order['blocks'][2]['blocks'][0],$account[0],$guide[0][1]] as $block) {
    requireSame([false,true,'right'],[$block['is_bordered'],$block['is_compact'],$block['cells'][0][0]['align']],'right aligned prose');
}
requireSame('bold',$order['blocks'][0]['cells'][0][0]['text'][1]['type'],'existing heading');
requireSame('right',$order['blocks'][1]['cells'][0][0]['align'],'descriptive context');
$prices=$order['blocks'][3]['cells'];
requireSame(4,count($prices),'base, campaign, coupon and final');
foreach (['150,000','30,000','20,000','100,000'] as $k=>$amount) {
    $cell=$prices[$k][0];
    requireSame('center',$cell['align'],'center price');
    requireSame("\u{200E}\u{2067}\u{200F}",$cell['text'][0],'stable outer direction');
    requireSame("\u{200F}\u{2069}",$cell['text'][2],'close Persian run');
    requireSame(true,str_starts_with($k===3?$cell['text'][1]['text']:$cell['text'][1],$amount."\u{00A0}تومان"),'keep unit attached');
    requireSame($k===3,str_contains($wire($prices[$k][0]),'"bold"'),'payable emphasis only');
    requireSame('right',$prices[$k][1]['align'],'label alignment');
}
requireSame(true,str_contains($wire($prices[2][1]),'SALE'),'coupon retained');
requireSame(false,str_contains($wire($trial),'Asia/Tehran'),'local deadline only');
requireSame([2,1],[count($trial['blocks'][1]['cells']),count($trial['blocks'][2]['cells'])],'separate deadline');
requireSame(1,substr_count($wire($trial),'🎁'),'one title gift');
$deadline=$trial['blocks'][2]['cells'][0][0];
requireSame('center',$deadline['align'],'deadline alignment');
requireSame("\u{200E}2033-05-18\u{200E}\n\u{200E}07:03:20\u{200E}",$deadline['text'],'independent date and clock');
$quote['ends_at']=null;
achbotTrialOfferEntryView($quote,42,rich:$unbounded);
requireSame(true,str_contains($wire($unbounded),achbotMessage('trial_offer.no_deadline')),'unbounded');
$rates=achbotCataloguePlanPresentation($plan,0,null,['volume'=>12,'days'=>10],true);
requireSame(4,count($rates['rich']['blocks'][1]['cells']),'two custom rates');
$stockHeaders=[achbotMessage('bot.bot.process_callback_query.button.423ff3a159'),'📋 پلن','🌐 سرور'];
$stockPlan=['id'=>7,'server_id'=>2,'title'=>"✅ A <b>&\nطرح 4",'server_title'=>'EU 2','capacity'=>120];
$stockDoc=static fn($plans)=>Commerce\availability('📊 موجودی سرویس‌ها:',$stockHeaders,$plans,' اکانت');
$stockView=$stockDoc([$stockPlan,['title'=>'B','capacity'=>1]+$stockPlan]);
$stockRows=$stockView['blocks'][1]['cells'];
requireSame(3,count($stockRows),'one row per plan even on the same server');
requireSame("120\u{00A0}اکانت",$stockRows[1][0]['text'][1],'ASCII capacity with unit');
requireSame(\AchBot\Presentation\CustomerLayout\persian($stockPlan['title']),$stockRows[1][1]['text'],'literal multiline plan');
requireSame(\AchBot\Presentation\CustomerLayout\persian('B'),$stockRows[2][1]['text'],'catalogue order');
requireSame(null,$stockDoc(array_fill(0,497,$stockPlan)),'table budget includes title and header');
requireSame(null,$stockDoc([['title'=>str_repeat('a',32768)]+$stockPlan]),'no truncation of names');
$longPlan=['descr'=>str_repeat('abc ',1400)]+$plan;
$pages=achbotCataloguePlanPresentation($longPlan,150000,null,null,true);
requireSame(true,count($pages['pages'])>1 && !isset($pages['rich']),'retain pagination');
// A promoted draft has one immutable base and one effective allowance
// per subscription. The amount and savings apply to the whole order.
$commercialPolicy=$achbotTelegramPresentation;
$achbotTelegramPresentation+=['catalog_emoji_enabled'=>true,'premium_emoji_ids'=>array_fill_keys(
    ['🧾','🔄','💵','⚠️','📦','📅','💳','💎','🌐','👇','📥','🎁'],'76')];
foreach ([[10,0,1],[0,5,1],[10,5,3]] as [$extraVolume,$extraDays,$count]) {
    $candidate=$view;
    $fact=array_replace($view['context']['campaign'],['base_volume'=>20,'volume'=>20+$extraVolume,'days'=>30+$extraDays]);
    $candidate['context']['campaign']=$fact;
    $candidate['context']['discounts'][0]['base']=120000;
    $candidate['quote']=array_replace($view['quote'],['volume'=>$fact['volume'],'days'=>$fact['days'],
        'quantity'=>$count,'policy'=>$candidate['context']]);
    $plainCard=achbotCheckoutBenefitCard($candidate,false,false,null,$comparisonCard);
    $cells=$comparisonCard['blocks'][2]['cells'];
    requireSame([3,3,3,3],array_map('count',$cells),'two dimensions and a separate row label');
    foreach (['days'=>[0,30,$extraDays],'volume'=>[1,20,$extraVolume]] as $field=>[$column,$original,$extra]) {
        $values=['base'=>achbotUnitLabel($original,$field),'gift'=>$extra?achbotUnitLabel($extra,$field):'—',
            'final'=>achbotUnitLabel($original+$extra,$field)];
        requireSame(true,str_contains($plainCard,achbotMessage('payment.discounts.units_comparison',$values)),'ordinary unit comparison');
        foreach (array_values($values) as $i=>$value) {
            $cell=$cells[$i+1][$column];
            requireSame('center',$cell['align'],'center gift amounts');
            requireSame(true,str_contains($wire($cell),Layout\quantity($value)),'per-subscription base / gift / total');
        }
    }
    requireSame(1,substr_count($plainCard,'100,000 تومان'),'one order total');
    requireSame($count>1,str_contains($plainCard,achbotMessage('payment.discounts.card_quantity',['count'=>$count])),'quantity independent of units');
    requireSame(true,str_contains($wire($comparisonCard),'پلاس & <x>'),'actual plan identity');
}
[,, $fractional]=achbotPurchaseCardUnits(['volume'=>'b:536870912','days'=>30],['volume'=>'b:1610612736','days'=>30],true);
requireSame([achbotUnitLabel('b:536870912','volume'),achbotUnitLabel(1,'volume'),achbotUnitLabel('b:1610612736','volume')],
    array_values($fractional['volume']),'fractional original with whole gift');
$discounted=$view;
$discounted['pay']['price']=0;
$discounted['context']['discounts'][0]['saving']=120000;
$discounted['context']['discounts'][0]['base']=120000;
$plainCard=achbotCheckoutBenefitCard($discounted,false,false,null,$discountedDoc);
$button=achbotCheckoutPaymentKeyboard('standard','test',0,[],'')[0][0];
requireSame('pw_test',$button['callback_data'],'free confirmation only');
requireSame(true,str_contains($plainCard,$button['text']),'prompt matches the free action');
requireSame(true,str_contains($wire($discountedDoc),'دریافت رایگان'),'free rich action');
$renewal=$view;
$renewal['mode']='renew';
$renewal['quote']=array_replace($view['quote'],['kind'=>'RENEW','order_id'=>1,'remark'=>'account-3','volume'=>0]);
$renewal['pay']+=['server_id'=>2,'order_id'=>1,'type'=>'RENEW_ACCOUNT'];
$renewal['pay']['price']=500000;
$renewal['context']=['volume'=>0,'days'=>30];
$choose=achbotMessage('renewal.renewal_checkout.choose_method');
foreach ([[false,false],[true,false],[true,true]] as [$none,$rejected]) {
    $ordinary=achbotSimpleCheckoutCard($renewal,$none,$rejected,$summary);
    foreach ([$ordinary,$wire($summary)] as $projection) {
        requireSame(!$none,str_contains($projection,$choose),'no impossible instruction');
        requireSame(true,str_contains($projection,'نامحدود') && str_contains($projection,'500,000'),'unlimited renewal with amount');
    }
    requireSame(true,str_contains($wire($summary),'account-3') && str_contains($ordinary,'<code>account-3</code>'),'existing subscription');
    $icons=$wire(prepare('sendRichMessage',['rich_message'=>$summary]));
    requireSame($none?6:5,substr_count($icons,'"custom_emoji_id"'),'warning stays marked');
}
$literalSubject=['order_id'=>5,'remark'=>'A<🔄&B>'];
requireSame('',Commerce\subjectText(['order_id'=>0]+$literalSubject),'unverified subject omitted');
requireSame(true,str_ends_with(Commerce\subjectText($literalSubject,true),'A<🔄&B>'),'hosted login literal');
$loginPacket=prepare('sendMessage',['text'=>Commerce\subjectText($literalSubject),'parse_mode'=>'HTML']);
requireSame(true,str_ends_with($loginPacket['text'],'<code>A&lt;🔄&amp;B&gt;</code>'),'login escaped, including literal emoji');
$addon=$renewal;
$addon['mode']='day';
$addon['quote']['kind']='ADD_TIME';
achbotSimpleCheckoutCard($addon,false,false,$summary);
requireSame(false,str_contains($wire($summary),'نامحدود'),'absent dimension is not unlimited');
requireSame(true,str_contains($wire($summary),'account-3'),'add-on subject');
$renewal['pay']['price']=0;
achbotSimpleCheckoutCard($renewal,false,false,$free);
requireSame(['table','table'],array_column($free['blocks'],'type'),'no invented free title');
$renewal['pay']['price']=500000;
$offers=array_fill_keys(array_keys(achbotPromotionPaymentChoices(false)),['campaign'=>null,'coupon'=>null]);
$renewal['pay']['checkout_draft_context']=json_encode($renewal['context']+['service_offers'=>$offers]);
$methods=['bank_transfer'=>[],'manual_usdt'=>['TRC20'],'zarinpal'=>[]];
$methodRows=[];
$methodText=achbotServicePaymentOffersText($renewal['pay'],$methods,methodRows:$methodRows);
requireSame(3,count($methodRows),'only offered methods and networks');
foreach ([true,false] as $premium) {
    $textPacket=prepare('sendMessage',['text'=>$methodText,'parse_mode'=>'HTML'],$premium);
    requireSame($premium?3:0,substr_count($textPacket['text'],'<tg-emoji'),'marked method labels');
    requireSame($methodText,preg_replace('~</?tg-emoji[^>]*>~','',$textPacket['text']),'ordinary method fallback');
    $methodDoc=Commerce\document(static fn()=>Commerce\methodOffers($methodRows));
    $richPacket=prepare('sendRichMessage',['rich_message'=>$methodDoc],$premium);
    requireSame($premium?3:0,substr_count($wire($richPacket),'"custom_emoji_id"'),'matching Rich method labels');
}
// Exercise the same draft verifier and generator with a long legacy note,
// stacked method-specific offers and a conditional future Wallet reward.
$multi=$view;
$multi['pay']+=['type'=>'BUY_SUB','server_id'=>2,'order_id'=>0,'agent_count'=>1,'day'=>0,'volume'=>0];
$multi['pay']['price']=150000;
$campaign=$view['context']['campaign'];
$campaign['terms']['config']['stack']=true;
$campaign['days']=35;
$code=$view['context']['discounts'][0]+['base'=>120000];
$code['terms']['config']['stack']=true;
$code['terms']['mode']='coupon';
$reward=['id'=>3,'base'=>100000,'saving'=>0,'reward'=>10000,'route'=>'standard','segments'=>[],
    'revision'=>str_repeat('a',64),'terms'=>['mode'=>'reward','min'=>0,'amount'=>10000,'type'=>'amount','max'=>0,
        'config'=>['stack'=>true,'routes'=>['standard'],'public_title'=>str_repeat('A',64)]]];
$priorState=$GLOBALS['botState']??null;
$note=str_repeat('ن',1600);
$GLOBALS['botState']=['instanceMessages'=>['purchase_note'=>$note]];
foreach ([[true,'whole'],[false,'whole'],[false,'per_item']] as [$shared,$delivery]) {
    if ($delivery==='per_item') {
        $reward['terms']['config']['reward_delivery']=$delivery;
        $multi['server_title']=str_repeat('😀',200);
        $multi['category']['title']=str_repeat('😁',50);
        $multi['plan']['title']=str_repeat('😃',150);
    }
    $offers=[];
    foreach (achbotPromotionPaymentChoices(false) as $tag=>$choice) {
        $i=count($offers);
        $campaign['volume']=50+($shared?min(1,$i):$i);
        if ($delivery==='per_item') {
            $campaign['days']=35+$i;
            $campaign['saving']=30000+$i;
            $code['base']=120000-$i;
            $code['saving']=20000+$i;
            $reward['base']=100000-2*$i;
            $reward['terms']['amount']=$reward['reward']=10000+$i;
        }
        $offers[$tag]=['campaign'=>$campaign,'coupon'=>$code,'reward'=>$reward];
        $multi['payment_networks'][$choice['method']][]=$choice['network'];
    }
    [$multi['context']]=achbotServicePaymentOfferContext(['days'=>30,'volume'=>40],150000,$offers);
    $multi['pay']['checkout_draft_context']=json_encode($multi['context']);
    $full=achbotCheckoutBenefitCard($multi,false,false,null,$comparisonCard);
    requireSame(true,\AchBot\Subscription\Presentation\textLength($full)<=4096 && str_contains($full,$note),'method summary fits alongside note');
    requireSame(true,str_contains($full,'50 گیگ') && str_contains($full,'51 گیگ'),'retain different method gifts');
    foreach (['100,000','30,000','20,000','10,000'] as $money)
        requireSame(true,str_contains($full,$money) && str_contains($wire($comparisonCard),$money),'preserve payable, campaign, coupon and reward');
    if ($delivery==='per_item') {
        foreach ([$multi['server_title'],$multi['category']['title'],$multi['plan']['title']] as $literalLabel)
            requireSame(true,str_contains($full,$literalLabel),'maximum label kept intact');
        requireSame(true,str_contains($full,achbotMessage('payment.discounts.method_item_note')) &&
            str_contains($full,achbotMessage('payment.discounts.method_reward_max',['bonus'=>'10,000'])),'per-item ceiling still explicit');
    }
    $blocks=$comparisonCard['blocks'];
    requireSame(count($offers),count($blocks[count($blocks)-2]['cells']),'one rich price per eligible choice');
    requireSame($shared?2:count($offers),count(array_filter($blocks,static fn($b)=>count($b['cells'][0]??[])===3)),
        'group only identical allowances');
    foreach (achbotCheckoutMenuMethods() as $method) foreach ($method['choices'] as $choice)
        requireSame(true,str_contains($full,($choice['label'])()),'every method and network survives HTML fallback');
    $multi['payment_networks']=[];
    $unavailable=achbotCheckoutBenefitCard($multi,true,false,null,$noMethodsDoc);
    requireSame(true,$noMethodsDoc!==null && str_contains($unavailable,'150,000') &&
        !str_contains($unavailable,achbotMessage('payment.discounts.method_offer_heading')),'no method rows still show amount');
}
$GLOBALS['botState']=$priorState;
$achbotTelegramPresentation=$commercialPolicy;
requireSame(null,Commerce\document(static fn()=>[AdminRich\paragraph(str_repeat('a',50000))]),'retain ordinary on oversized document');
foreach ([
    [null,1],[['ok'=>true],1],
    [['ok'=>false,'error_code'=>429,'description'=>'rate limit'],1],
    [['ok'=>false,'error_code'=>400,'description'=>'message is not modified'],1],
    [['ok'=>false,'error_code'=>400,'description'=>'message to edit not found'],1],
    [['ok'=>false,'error_code'=>400,'description'=>'unsupported document'],2],
] as [$response,$count]) {
    $pending=$order;$attempts=[];
    Commerce\transmit($pending,$body,static function($value) use(&$attempts,$response) {
        $attempts[]=$value;
        return $response;
    });
    requireSame($count,count($attempts),'retry only definitive content rejection');
    requireSame($count===2,$pending===null,'accepted projection kind');
    if ($count===2) requireSame($body,$attempts[1],'original HTML fallback');
}
// Manage each stock prefix independently of a multi-line operator title.
$achbotTelegramPresentation=$savedPolicy+['rich_label_icons'=>['🎁'=>['id'=>'71','emoji'=>'🎁']]];
$promotion=achbotMessage('purchase.catalogue.detail_offer',['name'=>"🎁 literal\n".'<tg-emoji emoji-id="72">🎁</tg-emoji>']);
[, $gifts]=achbotPurchaseCardUnits(['volume'=>40,'days'=>30],['volume'=>50,'days'=>35]);
$giftPlan=Commerce\plan('plan',[],achbotMessageHtml('purchase.catalogue.detail_days',['total'=>'35']),[],
    $promotion,$gifts,'','');
requireSame(true,str_contains($wire($giftPlan),"10\u{00A0}گیگابایت") && str_contains($wire($giftPlan),"5\u{00A0}روز"),'generated gift units');
requireSame(false,str_contains($gifts,"\u{00A0}"),'ordinary gifts unchanged');
foreach ([true,false] as $eligible) {
    $observed=[];
    dispatch('sendRichMessage',['rich_message'=>$giftPlan],static function($packet) use(&$observed,$wire) {
        $observed[]=$wire($packet['rich_message']);
        return (object)['ok'=>true];
    },static fn()=>$eligible);
    requireSame($eligible?3:0,substr_count($observed[0],'"custom_emoji_id":"71"'),'offer + both gifts');
    requireSame($eligible?1:0,substr_count($observed[0],'"custom_emoji_id":"72"'),'operator gift');
    requireSame(5,substr_count($observed[0],'🎁'),'literal gift unaffected');
}
$achbotTelegramPresentation['rich_customer_enabled']=false;
requireSame([$html,$keys],achbotTrialOfferEntryView(array_replace($quote,['ends_at'=>2000000000]),42,rich:$disabled),'identical trial actions');
requireSame(null,$disabled,'customer opt-out');

// A sealed invoice is the sole source of destinations and amounts.
require_once __DIR__.'/../src/Finance/ReceiptHelpers.php';
require_once __DIR__.'/../src/Finance/PaymentCredit.php';
require_once __DIR__.'/../src/Finance/WalletPromotions.php';
use AchBot\Presentation\Payment;
$GLOBALS['achbotTelegramPresentation']=['rich_customer_enabled'=>true];
$pay=['id'=>7,'user_id'=>1001,'price'=>500000,'hash_id'=>'QA-1234','type'=>'INCREASE_WALLET','state'=>'pending','checkout_draft_context'=>'{}'];
$attempt=['id'=>4,'provider'=>'bank_transfer','pay_row_id'=>7,'stage'=>'pending','quote_currency'=>'toman','quote_amount'=>'500347','settlement_currency'=>null,'invoice_expires_at'=>2000000000,'receipt_grace_seconds'=>300,'evidence_profile'=>null,'checkout_url'=>achbotManualIntentEncode(['method'=>'bank_transfer','account'=>"0000000000000000\r\n0000000000000001",'holder'=>"QA <&> 🔑"])];
$attempt['wallet_invoice_sha256']=achbotCreditInvoiceFingerprint($pay,$attempt);
$html=achbotManualInvoiceText($pay,$attempt,$rich);
$bank=$rich;
requireSame(false,$bank['is_rtl'],'payment layout');
foreach ([$html,$wire($bank)] as $invoiceBody)
    requireSame(true,str_contains($invoiceBody,'ارسال رسید بانکی') && str_contains($invoiceBody,'اکانت شما مسدود'),'bank action and deterrent');
requireSame(true,$bank['skip_entity_detection'],'no automatic financial links');
$copies=static function(array $doc) use($wire) {
    preg_match_all('/"copy_text":\{"text":"([^"]+)"\}/u',$wire($doc),$matches);
    return $matches[1];
};
requireSame(['500347','5003470','0000000000000000','0000000000000001'],$copies($bank),'raw copies independent of display');
requireSame('center',$bank['blocks'][1]['cells'][0][0]['align'],'center numeric amount');
requireSame('left',$bank['blocks'][2]['cells'][2][0]['align'],'literal destination');
foreach (['QA <&> 🔑','2033-05-18','07:03','0000 0000 0000 0001','500,347','5,003,470'] as $literal)
    requireSame(true,str_contains($wire($bank),$literal),'invoice evidence '.$literal);
requireSame(false,str_contains($wire($bank),'(IR)'),'local deadline');
requireSame(null,Payment\bank('changed template',[],1,'',null),'unsupported template stays ordinary');
$GLOBALS['achbotTelegramPresentation']['rich_customer_enabled']=false;
requireSame($html,achbotManualInvoiceText($pay,$attempt,$rich),'ordinary unchanged');
requireSame(null,$rich,'opt out clears candidate');
$GLOBALS['achbotTelegramPresentation']['rich_customer_enabled']=true;
requireSame('',achbotManualInvoiceText($pay,array_replace($attempt,['quote_amount'=>'500001']),$rich),'pin mismatch');
requireSame(null,$rich,'unverified destination withheld');

foreach (['manual_usdt','manual_trx'] as $method) {
    $trx=$method==='manual_trx';
    $asset=$trx?'TRX':'USDT';
    $network=$trx?'TRON':'BEP20';
    $address=$trx?'TJRabPrwbZy45sbavfcjinPJC18kjpRTv8':'0x'.str_repeat('1',40);
    $a=array_replace($attempt,['provider'=>$method,'quote_amount'=>'3.25000000','quote_currency'=>$asset,
        'settlement_currency'=>$network,'checkout_url'=>achbotManualIntentEncode([
            'method'=>$method,'network'=>$network,'wallet'=>$address])]);
    $a['wallet_invoice_sha256']=achbotCreditInvoiceFingerprint($pay,$a);
    $body=achbotManualInvoiceText($pay,$a,$rich);
    requireSame([$trx?'3.250000':'3.25'],$copies($rich),'exact '.$asset);
    requireSame(true,str_contains($wire($rich),($trx?'3.250000':'3.25')."\u{00A0}".$asset),'keep amount with asset');
    requireSame('left',$rich['blocks'][1]['cells'][1][0]['align'],'address left');
    foreach ([$address,$network,$asset,'⚠️'] as $literal)
        requireSame(true,str_contains($body,$literal)&&str_contains($wire($rich),$literal),'network warning '.$literal);
    $a['quote_amount']='3.25000001';
    $a['wallet_invoice_sha256']=achbotCreditInvoiceFingerprint($pay,$a);
    requireSame(true,achbotManualInvoiceText($pay,$a,$rich)!=='','retain ordinary invoice');
    requireSame(null,$rich,'no rounded copy target');
}
foreach ([null,'fixture'] as $profile) {
    $a=array_replace($attempt,['provider'=>'gift_card','quote_amount'=>'500000','evidence_profile'=>$profile,
        'checkout_url'=>achbotManualIntentEncode(['method'=>'gift_card','seller_url'=>'https://example.org/gift'])]);
    $a['wallet_invoice_sha256']=achbotCreditInvoiceFingerprint($pay,$a);
    $body=achbotManualInvoiceText($pay,$a,$rich);
    requireSame(['500000'],$copies($rich),'gift face value');
    foreach ([$body,$wire($rich)] as $giftBody)
        requireSame(1,substr_count($giftBody,$profile===null?'ارسال گیفت کارت':'ارسال کد گیفت کارت'),'one gift action');
    requireSame(true,str_contains($wire($rich),"\u{00A0}تومان"),'gift unit outside copy');
    $waiting=achbotPayUxStatusText($pay,$a+['provider_status'=>'receipt_started'],$giftStatus);
    foreach ([$waiting,$wire($giftStatus)] as $statusText) {
        requireSame($profile===null,str_contains($statusText,'تصویر'),'waiting for photo only');
        requireSame($profile!==null,str_contains($statusText,'کد معتبر گیفت‌کارت'),'waiting for code only');
        requireSame(true,str_contains($statusText,'زدن دکمه به معنی ثبت پرداخت نیست'),'no payment inference');
    }
    foreach (['اسکرین شات'=>$profile===null,'کد گیفت کارت'=>$profile!==null,'پشتیبانی'=>false] as $text=>$present)
        requireSame([$present,$present],[str_contains($body,$text),str_contains($wire($rich),$text)],'gift evidence '.$text);
}
$fact=['version'=>1,'rule_id'=>1,'revision'=>str_repeat('a',64),'mode'=>'topup','principal'=>500000,'bonus'=>25000,'terms'=>['mode'=>'topup','config'=>[],'type'=>'amount','amount'=>25000,'min'=>0,'max'=>0,'cap'=>0]];
$choices=[];
foreach ([['bank_transfer',null,25000],['manual_usdt','TRC20',75000],['zarinpal',null,50000]] as [$method,$network,$bonus]) {
    $choice=achbotSelectedPaymentMethodFacts($method,$network);
    $item=$fact;
    $item['bonus']=$item['terms']['amount']=$bonus;
    $choices[achbotPaymentChoiceKey($choice)]=$item;
}
$draft=array_replace($pay,['checkout_draft_context'=>json_encode(['wallet_bonus_choices'=>$choices])]);
$options=['bank_transfer'=>[],'manual_usdt'=>['TRC20'],'zarinpal'=>[]];
$offers=achbotWalletTopupMethodOffersText($draft,$options,null,null,$rows);
$selector=Payment\selector(500000,null,$rows,achbotMessage('payment.select_method'));
$methodPolicy=$achbotTelegramPresentation;
$achbotTelegramPresentation=['premium_emoji_enabled'=>true,'catalog_emoji_enabled'=>true,
    'premium_emoji_ids'=>['💳'=>'710','💎'=>'720','🌐'=>'730','📌'=>'740','✅'=>'750']];
$walletOffers=achbotWalletTopupMethodOffersText($draft,$options);
requireSame($offers,$walletOffers,'unchanged literal Wallet amounts and labels');
$walletPayload=['text'=>$walletOffers,'parse_mode'=>'HTML'];
requireSame(3,substr_count(prepare('sendMessage',$walletPayload)['text'],'<tg-emoji'),'all visible Wallet method labels');
requireSame($walletPayload,prepare('sendMessage',$walletPayload,false),'Wallet method fallback');
$actionName=achbotCompose('<&> ',achbotMessage('broadcast.routes.pm_noop.text.f9b5a56317'));
$notice=achbotMessageHtml('jobs.message_actions.button.8ece62920c',
    ['bc_jobId'=>12,'broadcastId'=>$actionName,'action'=>$actionName],['action']);
$actionHtml=prepare('sendMessage',['text'=>$notice,'parse_mode'=>'HTML'])['text'];
requireSame(2,substr_count($actionHtml,'<tg-emoji'),'mark only catalog heading and approved fragment');
requireSame(2,substr_count($actionHtml,'&lt;&amp;&gt; '),'escape values exactly once');
requireSame(1,substr_count($actionHtml,'&lt;&amp;&gt; 📌'),'opaque literal has equal bytes');
$achbotTelegramPresentation=$methodPolicy;
requireSame([3,3,3,3],array_map('count',$selector['blocks'][3]['cells']),'three columns');
foreach (['525,000','575,000','550,000'] as $total)
    requireSame(true,str_contains($offers,$total)&&str_contains($wire($selector),$total),'method total '.$total);
achbotWalletTopupMethodOffersText($draft,$options,'Z',null,$rows);
requireSame(['550,000'],array_column($rows,2),'selected only');
$intro=achbotMessage('manual_payment.manual_crypto.message.d05b7cfc7d').
    achbotMessage('manual_payment.manual_crypto.text.0a49531de8').achbotMessage('manual_payment.manual_crypto.text.ee4ae4b0c7');
achbotWalletTopupMethodOffersText($draft,['manual_usdt'=>['TRC20']],null,null,$rows);
requireSame(['575,000'],array_column($rows,2),'network only');
requireSame(6,count(Payment\networks($intro,true,$rows)['blocks']),'network instructions and terms');
achbotWalletTopupMethodOffersText($draft,['manual_usdt'=>['BEP20']],null,null,$rows);
requireSame([], $rows,'unavailable offer excluded');

$issued=array_replace($pay,['payid'=>'qa-hosted','checkout_draft_context'=>json_encode(['wallet_bonus'=>$fact])]);
foreach ([['zarinpal','toman','500000.00000000','500,000'],['nowpayments','usd','3.25000000',"3.25\u{00A0}USD"]] as [$provider,$currency,$price,$expected]) {
    $a=array_replace($attempt,['provider'=>$provider,'quote_amount'=>$price,'quote_currency'=>$currency,
        'provider_reference'=>'qa-hosted','checkout_url'=>'https://fixture.invalid/private']);
    $a['wallet_invoice_sha256']=achbotCreditInvoiceFingerprint($issued,$a);
    achbotPayUxStatusText($issued,$a,$rich);
    requireSame(['QA-1234','1001'],$copies($rich),'order and actor');
    foreach ([$expected,'525,000','25,000'] as $field)
        requireSame(true,str_contains($wire($rich),$field),'hosted '.$field);
    requireSame(false,str_contains($wire($rich),'private'),'no checkout secret');
    $a['wallet_invoice_sha256']=str_repeat('0',64);
    achbotPayUxStatusText($issued,$a,$rich);
    requireSame(false,str_contains($wire($rich),'525,000'),'invalid pin no quote');
}
foreach (['consumed','held','released'] as $state) {
    $paid=array_replace($pay,['state'=>'paid','projection_outcome'=>'wallet_credited',
        'projection_wallet_promotion'=>['state'=>$state,'principal'=>500000,'bonus'=>25000,'balance'=>670000]]);
    achbotPayUxStatusText($paid,$attempt,$rich);
    requireSame(['QA-1234','1001'],$copies($rich),'paid references');
    requireSame($state!=='released',str_contains($wire($rich),'25,000'),'bonus '.$state);
    foreach (['525,000','670,000'] as $value)
        requireSame($state==='consumed',str_contains($wire($rich),$value),'only posted '.$value);
}
foreach (['expired','have_sent','declined','service_superseded'] as $state) {
    achbotPayUxStatusText(array_replace($pay,['state'=>$state]),$attempt,$rich);
    requireSame(['QA-1234','1001'],$copies($rich),'no destination '.$state);
    requireSame(false,str_contains($wire($rich),'2033-05-18'),'closed deadline '.$state);
}
achbotPayUxStatusText($pay+['unadmitted_closed'=>true],null,$rich);
requireSame(null,$rich,'no invoice for closed draft');

// The partner snapshot is already counted by the original keyboard producer.
$partnerCopy=achbotMessage('legacy_messages.agent_setting_message');
$partnerRows=[];
foreach ([0,'۱۴۰۵-۰۲-۰۴ ۰۹:۰۸:۰۷','1405-03-12 13:04:05'] as $k=>$v)
    $partnerRows[]=[['text'=>$v,'callback_data'=>'wizwizch'],['text'=>'field '.$k,'callback_data'=>'wizwizch']];
$partnerRows[]=[['text'=>'Back','callback_data'=>'mainMenu']];
$partnerView=static fn($rows)=>Customer\partner($partnerCopy,json_encode(['inline_keyboard'=>$rows]));
[$blocks,$actions]=$partnerView($partnerRows);
requireSame([false,true,false],array_column($blocks,'is_bordered'),'partner heading, facts and visible advice');
requireSame('0',$blocks[1]['cells'][0][0]['text'][1],'keep zero partner sales');
requireSame(Layout\deadline('1405-02-04 09:08:07'),$blocks[1]['cells'][1][0],'same Jalali date with seconds');
requireSame(3,count($blocks[2]['cells']),'keep all partner guidance');
requireSame([$partnerRows[3]],json_decode($actions,true)['inline_keyboard'],'partner navigation');
$partnerRows[0][0]['callback_data']='live';
requireSame(null,$partnerView($partnerRows),'do not remove a new action');
foreach (['enabled','disabled','enabled_by_admin'] as $state) {
    $status=achbotMessage('customer_marketing.'.$state);
    $settings=achbotMessageHtml('customer_marketing.settings',['status'=>$status]);
    [$blocks,$actions]=Customer\notifications($settings,$status,'unchanged');
    requireSame('unchanged',$actions,'preference controls');
    requireSame($status,$blocks[1]['cells'][0][0]['text'][1]['text'],'exact preference status');
    requireSame(explode("\n\n",$settings)[2],$blocks[2]['cells'][0][0]['text'][1],'essential messages explained');
}
foreach (['wallet_gift'=>'gift_success','wallet_service_reward'=>'service_reward_credited',
    'wallet_topup_bonus'=>'topup_bonus_recovered'] as $source=>$template) {
    $entry=['source_kind'=>$source,'delta_toman'=>25000,'balance_after'=>-1200];
    $ordinary=achbotMessageHtml('wallet_promotion.'.$template,['bonus'=>'25,000','balance'=>'-1,200']);
    requireSame(1,substr_count($ordinary,"\n"),'ordinary credit separates amount and balance');
    $packet=['text'=>$ordinary,'mode'=>'HTML'];
    $doc=Payment\reward($entry,$packet);
    requireSame(false,$doc['is_rtl'],'preserve physical credit columns');
    requireSame(2,count($doc['blocks'][0]['cells']),'only two confirmed facts');
    requireSame("25,000\u{00A0}تومان",$doc['blocks'][0]['cells'][0][0]['text'][1],'awarded amount');
    requireSame("-1,200\u{00A0}تومان",$doc['blocks'][0]['cells'][1][0]['text'][1]['text'],'balance can be negative');
    requireSame(null,Payment\reward(['balance_after'=>123]+$entry,$packet),'never substitute current balance');
    requireSame(null,Payment\reward($entry,['text'=>str_replace("\n",'\n',$ordinary)]+$packet),'historical evidence untouched');
    requireSame(null,Payment\reward($entry,['mode'=>'plain']+$packet),'plain packets remain plain');
    $GLOBALS['achbotTelegramPresentation']['rich_customer_enabled']=false;
    requireSame(null,Payment\reward($entry,$packet),'ordinary credit opt-out');
    $GLOBALS['achbotTelegramPresentation']['rich_customer_enabled']=true;
}

// Delayed notices use frozen values. Keep the original keyboard and
// preserve clipboard data separately from presentation controls.
require_once __DIR__.'/../src/Notifications/WarningText.php';
require_once __DIR__.'/../src/Telegram/Markup.php';
$warningSettings=$achbotTelegramPresentation;
$achbotTelegramPresentation=['catalog_emoji_enabled'=>true,'premium_emoji_enabled'=>true,'premium_emoji_ids'=>['💳'=>'11']];
$clock=1800000000;
foreach ([[36,null,null],[30,null,'time'],[12,null,'time'],[null,536870912,null],
          [null,536870911,'volume'],[0,null,'time_ended'],[30,0,'volume_ended'],
          [-1,0,'both_ended'],[null,null,null]] as [$hours,$bytes,$expectedWarning]) {
    $obs=['verified'=>true,'status'=>'active','expire'=>$hours===null?null:$clock+3600*$hours,'remaining'=>$bytes];
    $policyNow=achbotServiceLifecycle($obs,$clock,['time_seconds'=>7200,'volume_bytes'=>214748365]);
    requireSame($expectedWarning===null,$policyNow['warning']==='','only existing warning boundaries');
    if ($expectedWarning===null) continue;
    $warning=achbotServiceWarningText('💳 <id>&',$obs,$policyNow,$clock);
    requireSame(true,str_contains($warning,achbotMessage('notifications.warnings.'.$expectedWarning)),'correct near/ended reason');
    requireSame(true,str_contains($warning,'&lt;id&gt;&amp;'),'literal warning login');
    requireSame(true,str_contains($warning,'3 '),'retain approved grace copy');
    requireSame(2,substr_count($warning,'💳'),'warning advice and literal login');
    requireSame([strrpos($warning,'💳')],array_keys(CatalogOffsets::read($warning)),'only authored advice uses Premium');
}
$achbotTelegramPresentation=$warningSettings;
$auto=['remark'=>'qa<&> 🔑','amount'=>'120,000','wallet_before'=>'120,000','wallet_after'=>'0',
    'days'=>'30 days','volume'=>achbotMessage('renewal.automatic_renewal.unlimited_volume'),'payment_ref'=>'rn_'.str_repeat('a',32)];
$low=['remark'=>$auto['remark'],'amount'=>'120,000','wallet'=>'-5,000','shortfall'=>'125,000'];
foreach ([false,true] as $refused) {
    $v=$refused?$low:$auto;
    $k=$refused?'renewal.automatic_renewal.low_wallet':'renewal.automatic_renewal.success_customer';
    $packet=['mode'=>'HTML','text'=>achbotMessageHtml($k,$v),'catalog_offsets'=>[]];
    $doc=Payment\automaticRenewal($packet,$v,$refused);
    requireSame(false,$doc['is_rtl'],'physical column order');
    requireSame($refused?4:7,count($doc['blocks'][1]['cells']),'renewal fields');
    requireSame($refused?[$v['remark']]:[$v['remark'],$v['payment_ref']],$copies($doc),'raw copy without escaping');
    if ($refused) {
        requireSame('bold',$doc['blocks'][1]['cells'][3][0]['text'][1]['type'],'shortfall emphasis');
        requireSame(true,str_contains($wire($doc),explode("\n\n",$packet['text'])[2]),'disable and reactivate guidance');
    }
    requireSame(null,Payment\automaticRenewal($packet,['amount'=>'0']+$v,$refused),'different historical notice');
    requireSame(null,Payment\automaticRenewal(['mode'=>null]+$packet,$v,$refused),'preserve plain delivery');
}
foreach (['credit'=>350,'debit'=>0,'debt'=>-10] as $change=>$after) {
    $doc=Payment\adjustment(['kind'=>$change,'amount'=>350,'after'=>$after]);
    requireSame(true,str_contains($wire($doc),$after."\u{00A0}"),'signed adjustment');
}
requireSame(3,count(Payment\referral(100,-50,50)['blocks'][0]['cells']),'inviter facts only');
$resolution=['amount'=>3500,'retained'=>2,'cancelled'=>1];
$body=achbotMessageHtml('automatic_gateway_review.resolution_buy_notice',['id'=>53,'amount'=>'3,500']+$resolution);
$doc=Payment\purchaseResolution(53,$resolution,$body);
requireSame(['53'],$copies($doc),'original operation reference');
requireSame(3,count($doc['blocks'][1]['cells']),'partial resolution facts');
requireSame(true,str_contains($wire($doc),"3,500\u{00A0}"),'returned value');
requireSame(null,Payment\purchaseResolution(54,$resolution,$body),'wrong original operation');
$home=json_decode(\AchBot\Telegram\Markup\evidenceHome(),true);
requireSame([[['text'=>achbotMessage('labels.home'),'callback_data'=>'evidenceHome']]],$home['inline_keyboard'],'single non-destructive Home');
$GLOBALS['achbotTelegramPresentation']['rich_customer_enabled']=false;
requireSame(null,Payment\referral(100,0,100),'ordinary referral');
$GLOBALS['achbotTelegramPresentation']['rich_customer_enabled']=true;

// The two actor-owned previews share cross-client layout and no-replay delivery.
require_once __DIR__.'/../src/Presentation/Previews.php';
require_once __DIR__.'/../src/Subscription/ImportPreview.php';
use AchBot\Presentation\Previews;
foreach ([false,true] as $selectRecipient) {
    $action=achbotImportAction(2147483647,$selectRecipient);
    requireSame(true,strlen($action)<=64,'preview callback fits');
    requireSame(true,\AchBot\Telegram\Presentation\catalogAction($action),'preview button decorator');
    requireSame('2147483647',achbotImportCallback($action)[2],'server identity');
    requireSame(false,$action===achbotImportAction(2147483647,$selectRecipient),'new preview identity');
    requireSame(null,achbotImportCallback($action.'x'),'trailing callback data');
}
$copy=achbotMessage('subscription.external_accounts.customer_preview');
$login=str_repeat('account_',18).'✅ <&>';
$pairs=[];
foreach (['✅ active',$login,'1.25 GB','2 GB','768 MB','1405-10-09 21:30:00',0] as $i=>$value)
    $pairs[]=[['text'=>$value,'callback_data'=>'wizwizch'],['text'=>'📦 '.$i,'callback_data'=>'wizwizch']];
$actions=[[['text'=>'Add','callback_data'=>achbotImportAction(2)]],[['text'=>'Back','callback_data'=>'mainMenu']]];
$view=Previews\subscription($copy,[...$pairs,...$actions]);
requireSame($actions,json_decode($view[1],true)['inline_keyboard'],'only actionable rows in source order');
requireSame([false,true,false],array_column($view[0],'is_bordered'),'ownership advice visible');
requireSame(2,count($view[0][2]['cells']),'ownership and renewal instructions');
requireSame(true,str_contains($copy,'فقط اشتراک خودتان') && !str_contains($copy,'خودتان یا دیگران'),'no renewal for others');
requireSame('right',$view[0][1]['cells'][1][0]['align'],'long usernames stay readable');
requireSame(7,count($view[0][1]['cells']),'seven observed facts');
$short=$pairs;
$short[1][0]['text']='synthetic';
$shortView=Previews\subscription($copy,[...$short,...$actions]);
requireSame(array_fill(0,7,'center'),array_column(array_column($shortView[0][1]['cells'],0),'align'),'compact preview');
requireSame(array_fill(0,7,'right'),array_column(array_column($shortView[0][1]['cells'],1),'align'),'preview labels');
requireSame(true,str_contains($wire($view[0]),$login),'literal long username');
requireSame(true,str_contains($wire($view[0]),"1.25\u{00A0}GB"),'traffic unit stays with value');
requireSame("\u{200E}1405-10-09\u{200E}\n\u{200E}21:30:00\u{200E}",$view[0][1]['cells'][5][0]['text'],'original date and seconds');
requireSame('center',$view[0][1]['cells'][6][0]['align'],'zero remaining days');
foreach ([3,4,5,6] as $index) $pairs[$index][0]['text']='unlimited';
requireSame(4,substr_count($wire(Previews\subscription($copy,[...$pairs,...$actions])[0]),'unlimited'),'no invented expiry');
$pairs[0][0]['callback_data']='live';
requireSame(null,Previews\subscription($copy,[...$pairs,...$actions]),'never discard real actions');

$GLOBALS['achbotTelegramPresentation']=$savedPolicy;
$literal="✅ literal <b>&\n✅ next";
$meta=['hash'=>hash('sha256',$literal),'icons'=>[0=>'732']];
$ticket=Previews\ticket('✅ subject',$literal,'author',$literal,['category'=>$meta,'lastmsg'=>$meta],'{}');
requireSame(2,count($ticket[0][0]['cells']),'ticket subject and category');
requireSame('right',$ticket[0][2]['cells'][0][0]['align'],'right aligned message');
requireSame(2,count($ticket[0][2]['cells']),'ticket message lines have separate rows');
foreach ([true,false] as $eligible) {
    $observed=[];
    dispatch('sendRichMessage',['rich_message'=>['blocks'=>$ticket[0]]],static function($packet) use(&$observed,$wire) {
        $observed[]=$wire($packet['rich_message']);
        return (object)['ok'=>true];
    },static fn()=>$eligible);
    requireSame($eligible?2:0,substr_count($observed[0],'"custom_emoji_id":"732"'),'exact authored category and reply');
    requireSame(5,substr_count($observed[0],'✅'),'no extra icons');
    requireSame(2,substr_count($observed[0],'literal <b>&'),'unparsed message');
}
$linkTicket=Previews\ticket('title','category','author','https://example.org/qa',['category'=>[],'lastmsg'=>[]],'{}');
requireSame('left',$linkTicket[0][2]['cells'][0][0]['align'],'standalone link direction');
requireSame(true,$linkTicket['skip_entity_detection'],'no synthetic links');

// Exercise real composed notices, including an identical glyph inside a reference.
require_once __DIR__.'/../src/Finance/PaymentMessages.php';
require_once __DIR__.'/../src/Presentation/Statistics.php';
$achbotTelegramPresentation=['catalog_emoji_enabled'=>true,'premium_emoji_enabled'=>true,
    'premium_emoji_ids'=>array_fill_keys(array_keys(json_decode(file_get_contents(__DIR__.'/solar_glyphs.json'),true)),'9001')];
[$recovery,$controls]=achbotPayUxRecoveryNotice(['hash_id'=>'🧾<&>','user_id'=>77],21);
foreach (['editMessageText'=>'text','sendPhoto'=>'caption','editMessageCaption'=>'caption'] as $method=>$field) {
    $source=[$field=>$recovery,'parse_mode'=>'HTML','reply_markup'=>$controls];
    $actual=prepare($method,$source);
    requireSame(3,substr_count($actual[$field],'<tg-emoji'),'recovery title and both reference labels');
    requireSame(true,str_contains($actual[$field],'<code>🧾&lt;&amp;&gt;</code>'),'protected reference bytes');
    requireSame($source,prepare($method,$source,false),'recovery fallback');
}
$transfer=achbotCompose(achbotMessage('wallet.admin_wallet.admin_wallet_report_result.customer.a5b15e454e'),
    '10,000',achbotMessage('wallet.wallet_transfer.wallet_transfer_restart.text.ecbce64eed',['from_id'=>77]));
$queued=CatalogOffsets::freeze(['text'=>achbotCompose('<&> ',$transfer),'keys'=>null]);
CatalogOffsets::literal($queued['text']);
$send=static fn()=>prepare('sendMessage',['text'=>$queued['text']]);
requireSame(1,substr_count(CatalogOffsets::duringDelivery($queued,$send)['text'],'<tg-emoji'),'escaped queued transfer');
requireSame(['text'=>$queued['text']],CatalogOffsets::duringDelivery([],$send),'old envelope stays plain');
$metric=achbotMessage('admin_settings.config.get_bot_report_keys.button.674417d275');
$report=\AchBot\Presentation\Statistics\overview(achbotMessage('labels.admin_sales_stats'),
    [[$metric,'1'],['heading'=>achbotMessage('labels.admin_subscription_stats'),'collapsed'=>true,'plain_metrics'=>false],
    ['👤 raw','2']],[],'stats_users',0);
$rich=['rich_message'=>$report['body']];
$view=json_encode(prepare('sendRichMessage',$rich),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
requireSame(3,substr_count($view,'"custom_emoji_id"'),'staff title, metric and disclosure');
requireSame(true,str_contains($view,'👤 raw'),'unmarked metric remains literal');
requireSame($rich,prepare('sendRichMessage',$rich,false),'staff fallback');
$literalName='✅ <&> 💰';
$display=achbotMessage('bot.bot.manage_panel.msg.5db5d59c90',['first_name'=>$literalName]);
$view=prepare('sendRichMessage',['rich_message'=>AdminRich\document([AdminRich\catalogParagraph($display)])]);
requireSame(2,substr_count(json_encode($view),'"custom_emoji_id"'),'no decoration of interpolated names');
$escape=CatalogOffsets::escape(achbotCompose('&amp; ',$display,' &amp;'));
requireSame(2,substr_count(prepare('sendMessage',['text'=>$escape,'parse_mode'=>'HTML'])['text'],'<tg-emoji'),'escaped boundaries do not hide labels');

// Managed fields retain exact alternatives, even when operators select
// a different document for only one occurrence of a repeated glyph.
$achbotTelegramPresentation=['catalog_emoji_enabled'=>true,'premium_emoji_enabled'=>true,
    'premium_emoji_owner_id'=>9001,'premium_emoji_ids'=>['✅'=>'701','🎁'=>'702'],
    'inline_emoji_ids'=>['✅'=>'801','🎁'=>'802']];
$mixed='✅ ✅ ? 🧑‍💻 & https://example.org/✅';
$selected=Authored::capture((object)['text'=>$mixed,'entities'=>[
    ['type'=>'custom_emoji','offset'=>2,'length'=>1,'custom_emoji_id'=>'901']
]],$mixed);
$managedHtml='<tg-emoji emoji-id="701">✅</tg-emoji> <tg-emoji emoji-id="901">✅</tg-emoji> ? 🧑‍💻 &amp; https://example.org/✅';
requireSame($managedHtml,Authored::html($mixed,$selected),'automatic plus explicit per occurrence');
$body=Authored::rich($mixed,$selected);
$projection=prepare('sendRichMessage',['rich_message'=>['blocks'=>[['type'=>'paragraph','text'=>$body]]]]);
requireSame(['701','901'],array_column($projection['rich_message']['blocks'][0]['text'],'custom_emoji_id'),'Rich managed alternatives');
requireSame(['text'=>'plain'],Authored::button('plain',[]),'do not invent icon');
requireSame(['text'=>'✅'],Authored::button('✅',[]),'never empty a button');
requireSame(['text'=>$mixed,'_ach_icon'=>['✅','801']],Authored::button($mixed,$selected),'automatic leading icon only');
requireSame(['text'=>'service / ✅ group'],Authored::button('service / ✅ group',[],'service'),'category never owns service row');
requireSame('802',Authored::label('plan',0,'✅ example','🎁 ')['_ach_icon'][1],'one leading generated prefix');
requireSame(['text'=>'✅ example'],Authored::project(['reply_markup'=>['inline_keyboard'=>[[Authored::button('✅ example',[])]]]],false,true)['reply_markup']['inline_keyboard'][0][0],'Unicode button fallback');
requireSame(['name'=>'✅ name','reply'=>'✅ hello'],Authored::fields(['name'=>'✅ name','reply'=>'✅ hello'],[]),'ticket data unchanged');
require_once __DIR__.'/../src/Admin/InstanceContent.php';
$instance=['instanceMessages'=>['purchase_note'=>['format'=>'html','text'=>'✅ <code>✅</code> SUPPORTID <tg-emoji emoji-id="53">✅</tg-emoji>']],'supportID'=>'✅ profile'];
requireSame('<tg-emoji emoji-id="701">✅</tg-emoji> <code>✅</code> ✅ profile <tg-emoji emoji-id="53">✅</tg-emoji>',
    achbotInstanceMessage($instance,'purchase_note'),'template before substitutions');
require_once __DIR__.'/../src/Broadcast/WorkingDraft.php';
$draft=achbotBroadcastWorkingDraft();
$draft['content']=achbotBroadcastContentFields(['type'=>'photo','file'=>'inert','text'=>$mixed,'html'=>Authored::html($mixed,$selected,automatic:false)]);
$buttonText='✅ Wallet';
$buttonMeta=Authored::capture((object)['text'=>$buttonText,'entities'=>[
    ['type'=>'custom_emoji','offset'=>0,'length'=>1,'custom_emoji_id'=>'11']]],$buttonText);
$draft['buttons']=[[['kind'=>'url','text'=>'✅ link','url'=>'https://example.org'],['kind'=>'wallet','text'=>$buttonText,'emoji'=>$buttonMeta]]];
$achbotTelegramPresentation['inline_emoji_ids']['🛍']='805';
$inherited=array_replace($draft,['buttons'=>null]);
$defaultJob=achbotBroadcastWorkingJob(achbotBroadcastPreviewCopy($inherited));
requireSame(achbotMessage('broadcast.cta.count_default'),achbotBroadcastButtonSummary($defaultJob),'pinned default stays inherited');
requireSame('805',achbotBroadcastButtonRows($defaultJob)[0][0]['emoji']['icons'][0],'default CTA pinned');
$prior=achbotBroadcastWorkingJob($draft);
$frozen=achbotBroadcastPreviewCopy($draft);
$job=achbotBroadcastWorkingJob($frozen);
requireSame($managedHtml,$job['text_html'],'preview pins caption');
requireSame($mixed,$job['text'],'raw content unchanged');
$achbotTelegramPresentation['premium_emoji_ids']['✅']='102';
$achbotTelegramPresentation['inline_emoji_ids']['✅']='103';
$projectKeys=static function(array $job): array {
    $payload=['reply_markup'=>achbotBroadcastButtonMarkup($job,'inert')];
    return json_decode(Authored::project($payload,true,true)['reply_markup'],true)['inline_keyboard'][0];
};
requireSame(['801','11'],array_column($projectKeys($job),'icon_custom_emoji_id'),'frozen automatic and explicit');
requireSame(['11'],array_column($projectKeys($prior),'icon_custom_emoji_id'),'old job unchanged');
requireSame('https://example.org',$projectKeys($job)[0]['url'],'campaign URL unchanged');
requireSame($job,achbotBroadcastWorkingJob($frozen),'frozen packet never re-resolves');
$stage=['message'=>$draft,'key'=>'fixture'];
$session=['draft'=>['mode'=>'campaign','stages'=>[$stage,array_replace($stage,['key'=>'new'])]]];
$sourceSession=$session;
achbotBroadcastPreviewResolve($session,['fixture'=>['stage'=>$stage]]);
requireSame($stage,$session['draft']['stages'][0],'untouched or terminal stage');
requireSame(['103','11'],array_column($projectKeys(achbotBroadcastWorkingJob($session['draft']['stages'][1]['message'])),'icon_custom_emoji_id'),'new stage frozen');
achbotBroadcastPreviewRestore($session);
requireSame($sourceSession,$session,'Back restores exact sources');
$session=['draft'=>$draft];
achbotBroadcastPreviewResolve($session);
$achbotTelegramPresentation['premium_emoji_ids']['✅']='104';
achbotBroadcastPreviewResolve($session);
requireSame(str_replace('"701"','"104"',$managedHtml),$session['draft']['content']['text_html'],'preview refresh uses current map');
achbotBroadcastPreviewRestore($session);
requireSame(['draft'=>$draft],$session,'plain campaign Back restores buttons and HTML');
require_once __DIR__.'/../src/Finance/PromotionEditor.php';
$copy=achbotPromotionDisplayField(['emoji'=>['public_description'=>$selected]],'publicdescription',$mixed,'example: ');
$pages=achbotPromotionRichPreviewPages([['heading'=>'sample','lines'=>['line',$copy]]]);
$wireCopy=prepare('sendRichMessage',['rich_message'=>['blocks'=>$pages[0]]]);
requireSame(['104','901'],array_column($wireCopy['rich_message']['blocks'][2]['text'],'custom_emoji_id'),'public copy keeps per-occurrence provenance');
requireSame('✅ id',achbotPromotionDisplayField(['code'=>'✅ id'],'title','✅ id'),'code unchanged');
$achbotTelegramPresentation['rich_label_icons']['✅']=['id'=>'104','emoji'=>'☑️'];
$jobTitle=['title'=>$mixed,'title_emoji'=>$selected];
$shown=achbotBroadcastRichTitle($jobTitle,'#23 — ','✅ ✅ …');
$rendered=prepare('sendRichMessage',['rich_message'=>['blocks'=>[AdminRich\heading($shown)]]]);
$shownParts=$rendered['rich_message']['blocks'][0]['text'];
requireSame(['104','901'],array_column($shownParts,'custom_emoji_id'),'bound title survives number and display limit');
requireSame(['☑️','✅'],array_column($shownParts,'alternative_text'),'automatic pack alternative and operator original');
unset($achbotTelegramPresentation['rich_label_icons']);
require_once __DIR__.'/../src/Broadcast/ComposerRoutes.php';
$groupEditor=['screen'=>'name','draft'=>['mode'=>'segment','id'=>null]];
$groupMessage=(object)['text'=>'  ✅ ✅  ','entities'=>[
    (object)['type'=>'custom_emoji','offset'=>4,'length'=>1,'custom_emoji_id'=>'445']]];
achbotGroupWorkingInput($groupEditor,$groupMessage->text,time(),$groupMessage);
$groupDraft=$groupEditor['draft'];
$groupLabel=Authored::rich($groupDraft['title'],achbotGroupDraftTitleIcons($groupDraft));
$groupRef=achbotBroadcastWorkingAudience(['kind'=>'segment','id'=>42,'title'=>'✅ Group']);
$groupFacts=achbotPromotionSavedFactSection('fixture',[['scope','current']],[$groupLabel,'literal ✅',$groupRef]);
$pages=achbotPromotionRichPreviewPages([$groupFacts]);
$blocks=prepare('sendRichMessage',['rich_message'=>AdminRich\document($pages[0])])['rich_message']['blocks'];
requireSame(['104','445'],array_column($blocks[2]['text'],'custom_emoji_id'),'group editor keeps actual explicit slot');
requireSame('literal ✅',$blocks[3]['text'],'unmanaged literal next to group');
requireSame(['104'],array_column($blocks[4]['text'],'custom_emoji_id'),'live group reference allows mapped fallback');
requireSame('#42 — ✅ Group',achbotBroadcastAudienceLabel(['kind'=>'segment','id'=>42,'title'=>'✅ Group']),'historical snapshot remains literal');
$draftTitle=['screen'=>'title','draft'=>[]];
foreach ([' ',"  ","\n","\t\u{00a0}"] as $space) {
    $draftTitle['screen']='title';
    $text="  🎁".$space."🎁  🎁 \n";
    $unit=4+mb_strlen($space);
    achbotBroadcastWorkingInput($draftTitle,(object)['text'=>$text,'entities'=>[
        (object)['type'=>'custom_emoji','offset'=>$unit,'length'=>2,'custom_emoji_id'=>'401'],
        (object)['type'=>'custom_emoji','offset'=>$unit+4,'length'=>2,'custom_emoji_id'=>'402']]]);
    requireSame('🎁 🎁 🎁',$draftTitle['draft']['title'],'single line title');
    requireSame([5=>'401',10=>'402'],$draftTitle['draft']['title_emoji']['icons'],'distinct repeated emoji after normalization');
    requireSame('🎁 <tg-emoji emoji-id="401">🎁</tg-emoji> <tg-emoji emoji-id="402">🎁</tg-emoji>',
        Authored::html($draftTitle['draft']['title'],$draftTitle['draft']['title_emoji'],automatic:false),'title hash bound after folding');
}
$draftTitle['screen']='title';
achbotBroadcastWorkingInput($draftTitle,(object)['text'=>'🎁 🎁 🎁']);
requireSame(false,isset($draftTitle['draft']['title_emoji']),'new plain edit clears title selection');
$s1=['key'=>str_repeat('a',32),'message'=>['title'=>$mixed,'title_emoji'=>$selected],'conditions'=>null];
$s2=['key'=>str_repeat('b',32),'message'=>['title'=>$mixed,'title_emoji'=>$selected],
    'conditions'=>['kind'=>'stage_ack','stage'=>$s1['key']]];
$referenced=achbotCampaignStageConditionLabel($s2['conditions'],[$s1,$s2]);
$dependents=achbotCampaignStageDependentLabels($s1['key'],[$s1,$s2]);
$referenceLines=AdminRich\joinText("\n",[...$referenced,...$dependents]);
$summary=achbotPromotionSummaryTitle(['id'=>0,'title'=>'✅ '.str_repeat('a',150)],' — 120 ✅');
$hashTitle=achbotPromotionSummaryTitle(['id'=>0,'hash_id'=>'✅ hash'],' — 120 ✅');
requireSame('✅ hash — 120 ✅',$hashTitle,'missing title has only literal code');
$staffPolicy=$achbotTelegramPresentation;
$achbotTelegramPresentation['premium_emoji_ids']+=['💳'=>'601','🧲'=>'602','⚠️'=>'603','📦'=>'604','♻️'=>'605','📨'=>'606'];
$staffButtons=[];
foreach (['wallet','referral','trial'] as $key)
    $staffButtons[]=['kind'=>$key,'text'=>achbotMessage(achbotBroadcastButtonRegistry()[$key]['label'])];
$staffButtons[]=['kind'=>'wallet','text'=>$mixed,'emoji'=>$selected];
$staffButtons[]=['kind'=>'url','text'=>'link','url'=>'https://example.org/💳'];
$pages=achbotBroadcastWorkingButtonPages(new mysqli(),$staffButtons,time(),[]);
$rendered=prepare('sendRichMessage',['rich_message'=>AdminRich\document($pages[0])])['rich_message']['blocks'];
foreach (['601','602','702'] as $i=>$docId)
    requireSame([$docId],array_column($rendered[0]['cells'][$i+1][1]['text'],'custom_emoji_id'),'staff button comparison uses body palette');
requireSame(['104','901'],array_column($rendered[0]['cells'][4][1]['text'],'custom_emoji_id'),'staff alternate selection');
requireSame('https://example.org/💳',$rendered[1]['cells'][1][0]['text'],'destination never marked');
$report=achbotBroadcastOutcomeBlocks(['total'=>3,'downgraded'=>1,'counts'=>[
    'acknowledged'=>3,'pending'=>0,'sending'=>0,'deferred'=>0,'rejected'=>0,'unknown'=>0,'skipped'=>0,'cancelled'=>0]]);
$staffBlocks=[end($report),AdminRich\catalogParagraph(achbotCampaignStageDependencyReview($s1['key'],[$s1,$s2],false)[0])];
foreach (['archive','restore'] as $choice) {
    $prefix=achbotCompose(achbotMessage('payment.customer_groups.'.$choice),' — ');
    $staffBlocks[]=AdminRich\heading(Authored::display('plain',[],$prefix));
}
$staffBlocks[]=AdminRich\paragraph(RichLabel::catalog(CatalogOffsets::appendLiteral(
    achbotMessage('automatic_gateway_review.redrive_action'),' | 📨 literal')));
$rendered=prepare('sendRichMessage',['rich_message'=>AdminRich\document($staffBlocks)])['rich_message']['blocks'];
foreach (['603','603','604','605','606'] as $i=>$docId)
    requireSame([$docId],array_column($rendered[$i]['text'],'custom_emoji_id'),'only structured staff labels are eligible');
$achbotTelegramPresentation=$staffPolicy;
$refs=['rich_message'=>AdminRich\document([AdminRich\paragraph($referenceLines),AdminRich\paragraph($summary),
    AdminRich\paragraph($hashTitle)])];
$blocks=prepare('sendRichMessage',$refs)['rich_message']['blocks'];
requireSame(['104','901','104','901'],array_column($blocks[0]['text'],'custom_emoji_id'),'related titles retain exact selections');
requireSame(['104'],array_column($blocks[1]['text'],'custom_emoji_id'),'topup title alone receives automatic selection');
requireSame(true,str_contains(json_encode($blocks,JSON_UNESCAPED_UNICODE),'…'),'long title keeps clipping');
requireSame(true,str_contains(json_encode($blocks,JSON_UNESCAPED_UNICODE),' — 120 ✅'),'financial suffix preserved');
requireSame(json_encode($refs),json_encode(prepare('sendRichMessage',$refs,false)),'plain stage references');
$achbotTelegramPresentation['premium_emoji_ids']+=['👥'=>'314','⚠️'=>'315'];
$estimate=achbotPromotionPreviewLiteral(achbotMessageHtml('payment.promotions.wallet_estimate',['count'=>'12']));
$warning=achbotMessage('payment.campaigns.stage_expired_offer_warning');
$longLine=achbotCompose(str_repeat('a',32800),$warning);
$inert=achbotPromotionRichPreviewPages([['heading'=>'sample','lines'=>[$estimate,'👥 literal ⚠️',$longLine]]]);
requireSame(2,count($inert),'split long preview across native pages');
$projected=prepare('sendRichMessage',['rich_message'=>['blocks'=>array_merge(...$inert)]]);
$encoded=json_encode($projected,JSON_UNESCAPED_UNICODE);
requireSame(2,substr_count($encoded,'"custom_emoji_id"'),'estimate and warning survive paging');
$plain=prepare('sendRichMessage',['rich_message'=>['blocks'=>array_merge(...$inert)]],false);
requireSame(0,substr_count(json_encode($plain),'"custom_emoji_id"'),'paged estimates keep Unicode when ineligible');
requireSame(true,str_contains($encoded,'👥 literal ⚠️'),'literal customer data remains literal');

$achbotTelegramPresentation['rich_home_enabled']=true;
$achbotTelegramPresentation['home_icons']=['🎁'=>['id'=>'88','emoji'=>'🎁']];
require_once __DIR__.'/../src/Presentation/Home.php';
$homeDoc=\AchBot\Presentation\Home\document('🎁 ✅ <code>✅</code>',json_encode(['inline_keyboard'=>[[['text'=>'✅ option','callback_data'=>'showMainButtonAns3']]]]),111);
$wireHome=prepare('sendRichMessage',['rich_message'=>$homeDoc]);
requireSame(2,substr_count(json_encode($wireHome),'"custom_emoji_id":"104"'),'Home custom label and managed intro');
requireSame(1,substr_count(json_encode($wireHome),'"custom_emoji_id":"88"'),'Home palette wins');
$homeKeys=json_encode(['inline_keyboard'=>[[['text'=>'Account','callback_data'=>'myInfo'],['text'=>'Wallet','callback_data'=>'increaseMyWallet']]]]);
$intro="عنوان\n\n".'<a href="https://example.org/help"><i>راهنما'."\n".'پرسش</i></a>'."\n".
    '<tg-emoji emoji-id="34">✅</tg-emoji>'."\nhttps://example.org/";
$multiHome=\AchBot\Presentation\Home\document($intro,$homeKeys,111);
$introBlock=$multiHome['blocks'][0];
requireSame(['type'=>'bold','text'=>'عنوان'],$introBlock['summary'],'native Home summary unchanged');
requireSame(1,count($introBlock['blocks']),'one table per Home paragraph');
$introCells=$introBlock['blocks'][0]['cells'];
requireSame(['right','right','right','left'],array_column(array_column($introCells,0),'align'),'Home per-line alignment');
foreach (['راهنما','پرسش'] as $i=>$caption)
    requireSame(['type'=>'url','text'=>['type'=>'italic','text'=>$caption],'url'=>'https://example.org/help'],
        $introCells[$i][0]['text'][1],'Home link caption retains nested styles and destination');
requireSame('111',$multiHome['blocks'][1]['cells'][0][0]['text'][1]['button']['copy_text']['text'],'Home identity unchanged');
foreach ([true,false] as $enabled) {
    $projection=prepare('sendRichMessage',['rich_message'=>$multiHome],$enabled);
    requireSame($enabled?1:0,substr_count(json_encode($projection),'"custom_emoji_id":"34"'),'one explicit Home icon or its fallback');
}
requireSame(null,\AchBot\Presentation\Home\document(str_repeat("خط\n",497).'خط',$homeKeys,111),'Home rows plus controls exceed block budget');

foreach (['forwardall','copy'] as $native) {
    $copy=$draft;
    if ($native==='copy') $copy['content']['copy_origin']='{"mode":"copy"}';
    else $copy['content']['type']='forwardall';
    requireSame($copy,achbotBroadcastPreviewCopy($copy),'native '.$native.' unchanged');
}
$achbotTelegramPresentation['premium_emoji_enabled']=false;
requireSame($draft,achbotBroadcastPreviewCopy($draft),'disabled preview unchanged');
requireSame('✅ plan',Authored::html('✅ plan',[]),'disabled managed fallback');
echo json_encode(['status'=>'PASS','cases'=>$cases,'pass'=>true,
    'scope'=>'isolated-presentation-no-network','default_unchanged'=>true],
    JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),"\n";
