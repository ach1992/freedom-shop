<?php
/**
 * Optional, presentation-only Telegram decoration.
 *
 * The existing message catalog, keyboard builders and callback contracts stay
 * authoritative. Without an explicit per-instance opt-in this layer is an
 * identity transform, including wire-level payloads and return values.
 */
namespace AchBot\Telegram\Presentation;

require_once __DIR__.'/../Presentation/Text.php';
require_once __DIR__.'/Response.php';
require_once __DIR__.'/Authored.php';

/** Telegram entities use UTF-16 offsets; literal input is always escaped. */
function inputHtml(string $text,array $entities=[]): ?string {
    if (!mb_check_encoding($text,'UTF-8') ||
        preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$text)) return null;
    if ($text==='') return '';
    $chars=preg_split('//u',$text,-1,PREG_SPLIT_NO_EMPTY);$bounds=[0=>0];$unit=0;$bytes=0;
    foreach ($chars as $char) {
        $unit+=(int)(strlen(mb_convert_encoding($char,'UTF-16LE','UTF-8'))/2);
        $bytes+=strlen($char);$bounds[$unit]=$bytes;
    }
    $spans=[];$tags=['bold'=>'b','italic'=>'i','underline'=>'u','strikethrough'=>'s','code'=>'code',
                    'pre'=>'pre','blockquote'=>'blockquote','expandable_blockquote'=>'blockquote'];
    foreach ($entities as $index=>$entity) {
        $e=(array)$entity;$type=$e['type']??'';
        if (!isset($tags[$type]) && !in_array($type,['spoiler','text_link','text_mention','custom_emoji'],true)) continue;
        $start=$e['offset']??null;$length=$e['length']??null;
        if (!is_int($start)||!is_int($length)||$start<0||$length<=0||!isset($bounds[$start],$bounds[$start+$length])) return null;
        if ($type==='text_link') {
            $url=\AchBot\Presentation\Text\destinationUrl($e['url']??'');
            if ($url==='' && is_string($e['url']??null) && preg_match('/\Atg:\/\/[a-zA-Z0-9_?=&%+.-]+\z/D',$e['url'])) $url=$e['url'];
            if ($url==='') return null;
            $open='<a href="'.htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">';$close='</a>';
        } elseif ($type==='text_mention') {
            $id=(string)(((array)($e['user']??[]))['id']??'');
            if (!preg_match('/\A[1-9][0-9]*\z/D',$id)) return null;
            $open='<a href="tg://user?id='.$id.'">';$close='</a>';
        } elseif ($type==='custom_emoji') {
            $id=(string)($e['custom_emoji_id']??'');
            if (!preg_match('/\A[1-9][0-9]*\z/D',$id)) return null;
            $open='<tg-emoji emoji-id="'.$id.'">';$close='</tg-emoji>';
        } elseif ($type==='expandable_blockquote') {$open='<blockquote expandable>';$close='</blockquote>';}
        elseif ($type==='pre' && isset($e['language']) && is_string($e['language']) && preg_match('/\A[A-Za-z0-9_+.#-]+\z/D',$e['language'])) {
            $open='<pre><code class="language-'.htmlspecialchars($e['language'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">';$close='</code></pre>';
        } elseif ($type==='spoiler') {$open='<tg-spoiler>';$close='</tg-spoiler>';}
        else {$open='<'.$tags[$type].'>';$close='</'.$tags[$type].'>';}
        $spans[]=['start'=>$start,'end'=>$start+$length,'open'=>$open,'close'=>$close,'index'=>$index,'type'=>$type];
    }
    foreach ($spans as $i=>$a) foreach ($spans as $j=>$b) if ($i<$j) {
        if (($a['start']<$b['start'] && $b['start']<$a['end'] && $a['end']<$b['end']) ||
            ($b['start']<$a['start'] && $a['start']<$b['end'] && $b['end']<$a['end'])) return null;
        if (max($a['start'],$b['start'])<min($a['end'],$b['end']) &&
            ((in_array($a['type'],['text_link','text_mention'],true) && in_array($b['type'],['text_link','text_mention'],true)) || in_array($a['type'],['pre','code'],true)||in_array($b['type'],['pre','code'],true))) return null;
    }
    $starts=[];$ends=[];
    foreach($spans as $span){$starts[$span['start']][]=$span;$ends[$span['end']][]=$span;}
    $out='';$position=0;
    foreach (array_merge($chars,['']) as $char) {
        $closing=$ends[$position]??[];
        usort($closing,static fn($a,$b)=>($b['start']<=>$a['start'])?:($b['index']<=>$a['index']));
        foreach($closing as $span)$out.=$span['close'];
        $opening=$starts[$position]??[];
        usort($opening,static fn($a,$b)=>($b['end']<=>$a['end'])?:($a['index']<=>$b['index']));
        foreach($opening as $span)$out.=$span['open'];
        $out.=htmlspecialchars($char,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $position+=(int)(strlen(mb_convert_encoding($char,'UTF-16LE','UTF-8'))/2);
    }
    return $out;
}
/** Render native Telegram formatting, falling back to the exact literal text
 * when entity metadata cannot be represented. Never interpret free text as markup. */
function incomingHtml($text,array $entities=[]): string {
    $text=(string)$text;
    return inputHtml($text,$entities)??htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}

/** Read optional local-only instance policy from baseInfo.php. */
function policy(): array {
    $value = $GLOBALS['achbotTelegramPresentation'] ?? null;
    return is_array($value) ? $value : [];
}

/** Never infer permission to use custom emoji from a user's Premium status. */
function emojiIds(array $policy): array {
    if (($policy['premium_emoji_enabled'] ?? false) !== true ||
        !is_array($policy['premium_emoji_ids'] ?? null)) return [];
    $result = [];
    foreach ($policy['premium_emoji_ids'] as $emoji => $id) {
        if (!is_string($emoji) || $emoji === '' || preg_match('//u', $emoji) !== 1 ||
            !is_string($id) || preg_match('/\A[1-9][0-9]{0,19}\z/D', $id) !== 1) continue;
        // A mapping key must be one complete Unicode grapheme, not a substring
        // of another emoji (e.g. a ZWJ sequence or variation selector).
        if (preg_match('/\A\X\z/u', $emoji) !== 1) continue;
        $result[$emoji] = $id;
    }
    return $result;
}

// Keep entire URI schemes (including native configuration fragments) and
// entities intact when splitting bot-owned text into individual graphemes.
const DISPLAY_TOKEN = '~(?:[A-Za-z][A-Za-z0-9+.-]*://|mailto:|t\.me/|www\.)[^\s<>]+|&(?:#[0-9]+|#x[0-9a-fA-F]+|[A-Za-z][A-Za-z0-9]+);|\X~iu';

/** Custom emoji must not alter HTML attributes, URLs or literal code spans. */
function htmlEmoji(string $html, array $ids,?array $offsets=null): string {
    if (!$ids || preg_match('//u', $html) !== 1) return $html;
    // Split only at complete quoted HTML tags; preserving entities within a
    // text token lets a bare URL containing &amp; stay intact. Do not decode
    // or re-encode markup, whitespace, URLs or copyable data.
    $tokens = preg_split(
        '~(<(?:[^\x22\x27<>]|\x22[^\x22]*\x22|\x27[^\x27]*\x27)+>)~u',
        $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE
    );
    if (!is_array($tokens)) return $html;
    $out = ''; $protected = [];
    foreach ($tokens as [$token,$base]) {
        if ($token !== '' && $token[0] === '<' && str_ends_with($token, '>')) {
            if (preg_match('~^<(/?)([a-zA-Z][a-zA-Z0-9-]*)\b~', $token, $tag)) {
                $name = strtolower($tag[2]);
                if (in_array($name, ['a','code','pre','tg-emoji'], true)) {
                    if ($tag[1] === '/') {
                        // Remove the most recent matching protected span.
                        for ($i = count($protected)-1; $i >= 0; $i--) {
                            if ($protected[$i] === $name) {
                                array_splice($protected, $i, 1);
                                break;
                            }
                        }
                    } elseif (!str_ends_with($token, '/>')) $protected[] = $name;
                }
            }
            $out .= $token;
            continue;
        }
        if ($protected || $token === '') { $out .= $token; continue; }
        $replaced = preg_replace_callback(
            DISPLAY_TOKEN,
            static function (array $match) use ($ids,$offsets,$base): string {
                [$emoji,$at]=$match[0];
                return isset($ids[$emoji]) && ($offsets===null || isset($offsets[$base+$at]))
                    ? '<tg-emoji emoji-id="'.$ids[$emoji].'">'.$emoji.'</tg-emoji>'
                    : $emoji;
            }, $token,-1,$count,PREG_OFFSET_CAPTURE);
        $out .= $replaced ?? $token;
    }
    return $out;
}

/**
 * Treat an unformatted Telegram text as literal input when opting in to
 * premium emoji. Only HTML and unformatted literal text are current producers.
 */
function decoratedText(array $payload, string $field, array $ids): array {
    if (!$ids || !isset($payload[$field]) || !is_string($payload[$field]) ||
        preg_match('//u', $payload[$field]) !== 1) return $payload;
    if (array_key_exists($field === 'text' ? 'entities' : 'caption_entities', $payload))
        return $payload;
    $mode = $payload['parse_mode'] ?? null;
    if ($mode !== null && strcasecmp((string)$mode, 'HTML') !== 0) return $payload;
    $original = $payload[$field];
    $allowed=null;
    $html = $mode === null ? CatalogOffsets::escape($original,$allowed) : $original;
    if ((policy()['catalog_emoji_enabled']??false)===true) {
        $allowed??=CatalogOffsets::read($original);
        if (!$allowed) return $payload;
    }
    $decorated = htmlEmoji($html, $ids,$allowed);
    if ($decorated === $html) return $payload;
    $payload[$field] = $decorated;
    $payload['parse_mode'] = 'HTML';
    return $payload;
}

function validButtonStyle($candidate): ?string {
    return is_string($candidate) && in_array($candidate, ['primary','success','danger'], true)
        ? $candidate : null;
}

/** Only these routes use source-owned labels. Never infer ownership from
 * a matching emoji or title. URL titles, catalogue selections, ticket
 * metadata, custom Home buttons and arbitrary callbacks stay literal. */
function ownedInlineAction(mixed $action): bool {
    if (!is_string($action)) return false;
    if (in_array($action,[
        'mainMenu','navHome','evidenceHome','myInfo','mySubscriptions','increaseMyWallet',
        'transferMyWallet','walletGift','mksettings','phone_profile','reciveApplications',
        'trialOffer','getTestAccount','buySubscription','inviteFriends','supportSection',
        'agencySettings','requestAgency','agentOneBuy','agentMuchBuy','agentConfigsList',
        'showUUIDLeft','searchUsersConfig','managePanel','increaseWalletCustom'
    ],true)) return true;
    return preg_match('/\A(?:(?:toggleAutoRenew|renewAccountAsk|increaseAVolume|increaseADay|'.
        'changAccountConnectionLink|updateConfigConnectionLink|changePlan_|showQrConfig|showQrSub|'.
        'agentChangeUserConfigState|deleteMyConfig|changeAgentOrder|changeOrdersPage|increaseWallet_)[0-9]+'.
        '|switchLocation[0-9]+_[0-9]+_0_0|toC_[0-9a-z]+_[0-9a-z]+_[0-9a-z]+_[0-9a-f]{32})\z/D',$action)===1;
}

/** Track only offsets of glyphs in source-owned template literals.
 * No names, captions or credentials are retained. Eviction simply leaves
 * an older composition undecorated. The original strings never change. */
final class CatalogOffsets {
    private static array $positions=[];
    private static ?array $queued=null;

    public static function duringDelivery(array $packet,callable $send): mixed {
        $previous=self::$queued;
        self::$queued=$packet['catalog_offsets']??[];
        try {return $send();}
        finally {self::$queued=$previous;}
    }

    public static function freeze(array $packet): array {
        unset($packet['catalog_offsets']);
        if ($map=self::snapshot($packet)) $packet['catalog_offsets']=$map;
        return $packet;
    }

    public static function validSnapshot(mixed $map): bool {
        if (!is_array($map)) return false;
        foreach ($map as $key=>$list) {
            if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D',$key) || !is_array($list) || !array_is_list($list)) return false;
            foreach ($list as $at) if (!is_int($at) || $at<0) return false;
        }
        return true;
    }

    public static function read(string $text): array {
        $key=hash('sha256',$text);
        if (self::$queued!==null) return array_fill_keys(self::$queued[$key]??[],true);
        return self::$positions[$key]??[];
    }

    /** Operator-authored text takes precedence over a same-request label. */
    public static function literal(string $text): string {
        unset(self::$positions[hash('sha256',$text)]);
        return $text;
    }

    private static function remember(string $text,array $offsets): void {
        if (count(self::$positions)>=256) array_shift(self::$positions);
        self::$positions[hash('sha256',$text)]=$offsets;
    }

    public static function record(string $template,array $arguments,string $result): void {
        if (!preg_match('/\p{Extended_Pictographic}|\p{Regional_Indicator}|\x{20E3}/u',$template)) return;
        // Byte-preserving blanks omit all untrusted substitutions, including
        // ones containing the very same glyph as the static label.
        $mask=$arguments?strtr($template,array_map(static fn($v)=>str_repeat(' ',strlen($v)),$arguments)):$template;
        preg_match_all('/\X/u',$mask,$tokens,PREG_OFFSET_CAPTURE);
        $offsets=[];
        foreach ($tokens[0] as [$glyph,$at])
            if (isset($GLOBALS['achbotTelegramPresentation']['premium_emoji_ids'][$glyph])) $offsets[$at]=true;
        if ($offsets) self::remember($result,$offsets);
    }

    /** Only the recorded portions of each fragment belong to the catalog. */
    public static function join(string $separator,array $parts): string {
        $text='';$positions=[];$first=true;
        foreach ($parts as $part) {
            if (!$first) $text.=$separator;
            $first=false;
            foreach (self::read((string)$part) as $at=>$_) $positions[strlen($text)+$at]=true;
            $text.=$part;
        }
        if ($positions) self::remember($text,$positions);
        return $text;
    }

    /** Carry existing byte positions across non-recursive template substitutions.
     * Replacement values stay literal even if identical to another label. */
    public static function replace(string $template,array $values,array $fragments=[]): string {
        $result=strtr($template,$values);
        $source=self::read($template);
        if ((!$source && !$fragments) || $result===$template) return $result;
        $keys=array_keys($values);
        usort($keys,static fn($a,$b)=>strlen($b)<=>strlen($a));
        $pattern='~'.implode('|',array_map(static fn($key)=>preg_quote($key,'~'),$keys)).'~';
        preg_match_all($pattern,$template,$matches,PREG_OFFSET_CAPTURE);
        $positions=[];
        foreach ($source as $at=>$_) {
            $shift=0;
            foreach ($matches[0] as [$key,$offset]) {
                if ($offset>$at) break;
                if ($at<$offset+strlen($key)) continue 2;
                $shift+=strlen((string)$values[$key])-strlen($key);
            }
            $positions[$at+$shift]=true;
        }
        // Only explicitly named, independently rendered fragments may
        // contribute positions. Ordinary parameters are always opaque.
        if ($fragments) {
            $shift=0;
            foreach ($matches[0] as [$key,$offset]) {
                $value=(string)$values[$key];
                if (in_array($key,$fragments,true))
                    foreach (self::read($value) as $at=>$_) $positions[$offset+$shift+$at]=true;
                $shift+=strlen($value)-strlen($key);
            }
            ksort($positions);
        }
        self::remember($result,$positions);
        return $result;
    }

    /** Translate offsets as a previously composed plain report becomes HTML. */
    public static function escape(string $text,?array &$translated=null): string {
        $html=htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        if ($html===$text || !($source=self::read($text))) return $html;
        $positions=[];$previous=$length=0;
        foreach ($source as $at=>$_) {
            $length+=strlen(htmlspecialchars(substr($text,$previous,$at-$previous),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));
            $positions[$length]=true;
            $previous=$at;
        }
        $translated=$positions;
        if (self::$queued===null) self::remember($html,$positions);
        return $html;
    }

    public static function trimmed(string $source,string $characters=" \n\r\t\v\0"): string {
        $from=strlen($source)-strlen(ltrim($source,$characters));
        return self::slice($source,$from,strlen(trim($source,$characters)));
    }

    /** Split existing markup without rescanning inserted or user-owned text. */
    public static function slice(string $source,int $from,int $length): string {
        return self::page($source,$from,$from+$length,'',substr($source,$from,$length));
    }

    public static function page(string $source,int $from,int $until,string $prefix,string $page): string {
        $positions=[];
        foreach (self::read($source) as $at=>$_)
            if ($at>=$from && $at<$until) $positions[$at-$from+strlen($prefix)]=true;
        self::remember($page,$positions);
        return $page;
    }

    /** Snapshot provenance, never a recipient's eligibility or a pack ID. */
    public static function snapshot(array $packet): array {
        $texts=[$packet['text']];
        $raw=$packet['keys']??$packet['text'];
        $markup=str_starts_with(ltrim($raw),'{')?json_decode($raw,true):null;
        foreach (['inline_keyboard','keyboard'] as $kind) {
            if (!is_array($markup[$kind]??null)) continue;
            foreach ($markup[$kind] as $row) if (is_array($row))
                foreach ($row as $button) if (is_string($button['text']??null)) $texts[]=$button['text'];
        }
        $map=[];
        foreach ($texts as $text)
            if ($positions=self::read($text)) $map[hash('sha256',$text)]=array_keys($positions);
        return $map;
    }

    public static function appendLiteral(string $header,string $literal): string {
        $text=$header.$literal;
        if ($positions=self::read($header)) self::remember($text,$positions);
        return $text;
    }
}

/** Only fixed operations whose labels are not taken from catalog items,
 * customer names or operator-configured buttons may consume a prefix. */
function catalogAction(string $action): bool {
    return in_array($action,[
        'shortcutBuy','shortcutMySubs','searchAgentConfig','searchMyConfig',
        'botReports','adminsList','userReports','messageToSpeceficUser','increaseUserWallet','decreaseUserWallet',
        'createMultipleAccounts','giftVolumeAndDay','banUser','unbanUser','manageorderdatabase','serversSetting',
        'categoriesSetting','backplan','promoHome','mainMenuButtons','ticketsList','message2All','agentsList',
        'attentionInbox','userAccess','gateWays_Channels','botSettings','availableServers2','usersNewTicket',
        'usersOpenTickets','userAllTickets','ticketsCategory','addTicketCategory','allTickets','openTickets',
        'newTickets','addNewAdmin','addNewCategory','addNewMainButton','addManagedServer','addPanelGroup',
        'paymentPolicySettings',
        'inviteSetting','planDays','planVolume','plansList','managePanelGroups','agent_users_list',
        'haveJoined','noDontDelete','addExemptUser','removeExemptUser','inviteBanner','editInviteBannerText',
        'stats_exclusions_edit','show_stats_menu','addManagedPlan','volumePlanSettings','dayPlanSettings',
        'editCustomPlan','editCustomgbPrice','editCustomdayPrice'
    ],true) || preg_match('/\A(?:
        # Fixed labels on numeric IDs. Do not include orderDetails, selectServer,
        # createAccServer, showServerSettings or wizwizch. Those also render literal names.
        (?:replySupport_|reply_|closeTicket_c_|closeTicket_|moreTicket_|latestMsg_|
           renewAccount|yesDeleteConfig|yesDeleteUserConfig|addToOrders|addSubscriptionToCustomer|
           delUserConfig|nextServerPage|sendMessageToUser|channelExemptList_|giftToAll|giftToUser|
           agentPercentDetails|userInfoDetails|addDiscountPlanAgent|addDiscountServerAgent|
           serverDisplay(?:Edit|SelectD|SelectV|Select)?|pgRotateServerKey|newPlanForServer|wizwizdeleteserver|
           pgResetAccount|quickUserOrderDetails_|deleteOrder_|changeExpireDate_|changeServerId_|
           changeFileId_|returnToPanel_|attentionReceipt_|attentionOpenCase_|attentionInbox_|
           attentionService(?:Resume|CloseC|RefundC)_|banUserDirect_|noop_sum_|
           broadcastHistory_|jobCreate_(?:pin|unpin|delete)_|editBroadcastAsk_|broadcastDispatch_|
           pinManageSelect_|jobsStatus_)[0-9]+
        |(?:jobsStatusBid_|attentionServicePage_|reviewPlanCorrection_|
           confirmPlanCorrection_)[0-9]+_[0-9]+
        |(?:addToOrders|addSubscriptionToCustomer)[1-9][0-9]*_[a-f0-9]{24}
        |rate_[0-9]+_[1-5]
        |pinManageSelect_[0-9]+_p[0-9]+|selectCustomPlan[0-9]+_[0-9]+_(?:none|one|much)
        |(?:pw_|dc_|pv_|pv_back_|mkpref_|ph_|ps_|dsc_|dsr_|pm_[bg]_|mc_[bcet]_|rv_|rcg_|rs_|
           gatewayReview_[ARV]_|declineAction_|walletDebt(?:Yes|No):|addonScope(?:Global|Server|Groups)_|
           cancelSearchConfig_|changePlanBack_|recoverPlanJournal_|confirmDeleteOrder_|
           (?:agencyApprove|agencyDecline|delDiscount)[0-9]+_)[a-zA-Z0-9_-]+
    )\z/Dx',$action)===1;
}

/** Telegram reports the Reply button's visible text, without its icon.
 * Normalize just this command at ingress. Never trim or alter free text,
 * the raw update, contact fields, or the text of the quoted message. */
function replyCommand(string $input): string {
    $options=policy();
    if (($options['catalog_emoji_enabled']??false)!==true ||
        ($options['premium_emoji_enabled']??false)!==true) return $input;
    require_once __DIR__.'/../../messages/loader.php';
    $cancel=\achbotMessage('legacy_buttons.cancel');
    return preg_match('/\A(\X) +(.+)\z/u',$cancel,$match) && $input===$match[2] &&
        isset(emojiIds($options)[$match[1]])?$cancel:$input;
}

/** Keep all keyboard action fields untouched. Only Cancel has a Reply alias. */
function decoratedMarkup($markup, array $policy, array $ids,array $inline=[]) {
    $stylesEnabled = ($policy['button_styles_enabled'] ?? false) === true;
    if ((!$ids && !$inline && !$stylesEnabled) || (!is_array($markup) && !is_string($markup))) return $markup;
    $data = is_string($markup) ? json_decode($markup, true) : $markup;
    if (!is_array($data)) return $markup;
    $kind = isset($data['inline_keyboard']) && is_array($data['inline_keyboard'])
        ? 'inline_keyboard'
        : (isset($data['keyboard']) && is_array($data['keyboard']) ? 'keyboard' : null);
    if ($kind === null) return $markup;
    $stylePolicy = is_array($policy['button_styles'] ?? null) ? $policy['button_styles'] : [];
    $lookup = $kind === 'inline_keyboard' ? 'callback_data' : 'reply_text';
    $configured = is_array($stylePolicy[$lookup] ?? null) ? $stylePolicy[$lookup] : [];
    $changed = false;
    foreach ($data[$kind] as &$row) {
        if (!is_array($row)) continue;
        foreach ($row as &$button) {
            if (!is_array($button) || !isset($button['text']) || !is_string($button['text'])) continue;
            if ($stylesEnabled && !isset($button['style'])) {
                $value = $kind === 'inline_keyboard'
                    ? ($button['callback_data'] ?? null) : $button['text'];
                $style = is_string($value)
                    ? validButtonStyle($configured[$value] ?? null) : null;
                if ($style !== null) { $button['style'] = $style; $changed = true; }
            }
            if ((!$ids && !$inline) || isset($button['icon_custom_emoji_id']) ||
                preg_match('/\A\X/u', $button['text'], $found) !== 1) continue;
            $glyph=$found[0];
            $catalog=($policy['catalog_emoji_enabled']??false)===true;
            $icon=$ids[$glyph]??null;
            if ($kind==='keyboard') {
                if (!$catalog || $icon===null || isset($button['request_contact'])) continue;
                require_once __DIR__.'/../../messages/loader.php';
                if ($button['text']!==\achbotMessage('legacy_buttons.cancel')) continue;
            } elseif (isset($inline[$glyph])) {
                $action=$button['callback_data']??null;
                if (!ownedInlineAction($action) && !($catalog && is_string($action) &&
                    catalogAction($action) && isset(CatalogOffsets::read($button['text'])[0]))) continue;
                $icon=$inline[$glyph];
            } elseif ($catalog) {
                // Never fall back to a fixed body color on a glass button.
                continue;
            }
            if ($icon===null) continue;
            $rest = ltrim(substr($button['text'], strlen($found[0])), ' ');
            // Never leave an empty label or change a callback/url/other action.
            if ($rest === '') continue;
            $button['text'] = $rest;
            $button['icon_custom_emoji_id'] = $icon;
            $changed = true;
        }
        unset($button);
    }
    unset($row);
    if (!$changed) return $markup;
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** A producer explicitly marks a bot-owned RichText label. Its ordinary
 * JSON form is always the original string, including on a rejected send.
 * Free text, existing native entities and previously stored JSON stay literal.
 */
final readonly class RichLabel implements \JsonSerializable {
    public function __construct(public string $text,public bool $home=false,
        public ?string $iconName=null,public ?string $customId=null,private ?array $positions=null,
        private ?string $alternative=null) {}
    public function jsonSerialize(): string {return $this->text;}

    /** Preserve a composite staff label's trusted positions through pagination.
     * Never opt entire dynamic rows, URLs or literal values into decoration. */
    public static function catalog(string|array|self $label): string|array|self {
        if (!is_string($label) || (policy()['catalog_emoji_enabled']??false)!==true) return $label;
        $positions=CatalogOffsets::read($label);
        return $positions?new self($label,positions:$positions):$label;
    }

    /** A split must not turn trusted byte offsets into a whole-label opt-in. */
    public function split(string $separator): array {
        if (!str_contains($this->text,$separator)) return [$this];
        $offsets=array_keys($this->positions??[]);
        sort($offsets,SORT_NUMERIC);
        $result=[];$start=$i=0;
        foreach (explode($separator,$this->text) as $part) {
            $end=$start+strlen($part);
            $positions=$this->positions===null?null:[];
            while (isset($offsets[$i]) && $offsets[$i]<$end) {
                $at=$offsets[$i++];
                if ($at>=$start) $positions[$at-$start]=true;
            }
            $result[]=$part===''?'':new self($part,$this->home,$start===0?$this->iconName:null,
                $this->customId,$positions,$this->alternative);
            $start=$end+strlen($separator);
        }
        return $result;
    }

    /** Decorate every mapped grapheme, including paired button icons.
     * Telegram validates each pack alternative. Plain serialization always
     * returns the complete original label. */
    public function decorated(array $ids,bool $explicit=false): string|array {
        if ((!$ids && !($explicit && $this->customId!==null)) || !preg_match_all(DISPLAY_TOKEN,$this->text,$matches,PREG_OFFSET_CAPTURE)) return $this->text;
        $parts=[];$start=0;
        foreach ($matches[0] as [$glyph,$offset]) {
            if ($this->positions!==null && !isset($this->positions[$offset])) continue;
            if ($this->home || is_array($ids[$glyph]??null)) {
                $key=$offset===0 && $this->iconName!==null?$this->iconName:$glyph;
                $icon=$this->customId!==null?['id'=>$this->customId,'emoji'=>$this->alternative??$glyph]:($ids[$key]??null);
                if (!is_array($icon) || !is_string($icon['id']??null) ||
                    !preg_match('/\A[1-9][0-9]{0,19}\z/D',$icon['id']) ||
                    !is_string($icon['emoji']??null) || !preg_match('/\A\X\z/u',$icon['emoji']) ||
                    !preg_match('/\A\X\z/u',$glyph)) continue;
                $id=$icon['id'];$alt=$icon['emoji'];
            } else {
                if (!isset($ids[$glyph])) continue;
                $id=$ids[$glyph];$alt=$glyph;
            }
            if ($offset>$start) $parts[]=substr($this->text,$start,$offset-$start);
            $parts[]=['type'=>'custom_emoji','custom_emoji_id'=>$id,'alternative_text'=>$alt];
            $start=$offset+strlen($glyph);
        }
        if (!$parts) return $this->text;
        if ($start<strlen($this->text)) $parts[]=substr($this->text,$start);
        return $this->home && count($parts)===1?$parts[0]:$parts;
    }
}

/** Project complete navigation rows or let the caller keep the original
 * inline keyboard. Never discard an unsupported control or split a row. */
function richButtonRows(array $rows): ?array {
    if (!array_is_list($rows)) return null;
    $blocks=[];
    foreach ($rows as $row) {
        if (!is_array($row) || !array_is_list($row) || !$row || count($row)>8) return null;
        $buttons=[];
        foreach ($row as $button) {
            if (!is_array($button) || !is_string($button['text']??null) || $button['text']==='' ||
                array_diff(array_keys($button),['text','callback_data','url','style']) ||
                (array_key_exists('callback_data',$button)===array_key_exists('url',$button))) return null;
            $action=$button['callback_data']??$button['url']??null;
            if (!is_string($action) || $action==='' || (isset($button['callback_data']) && strlen($action)>64)) return null;
            if (array_key_exists('style',$button) && validButtonStyle($button['style'])===null) return null;
            $button=array_replace($button,['text'=>new RichLabel($button['text'])]);
            $buttons[]=$button;
        }
        $blocks[]=['type'=>'buttons','buttons'=>$buttons];
    }
    return $blocks;
}

/** Only PHP label objects opt in. Never infer ownership from a string
 * matching a catalog value or from an arbitrary wire key. */
function decoratedBlocks(array $node,array $ids,array $styles,int $depth=0,array $homeIcons=[],bool $explicit=false): array {
    // Native JSON has a finite encoding depth. Leave malformed documents
    // to the existing wire encoder. Never traverse code, links or metadata.
    if ($depth>=512 || in_array($node['type']??null,['pre','code','url','custom_emoji'],true)) return $node;
    $changes=[];
    foreach ($node as $key=>$value) {
        if (!is_int($key) && !in_array($key,['text','summary','credit','caption','blocks','items','cells','button','buttons'],true)) continue;
        if ($value instanceof RichLabel) {
            $text=$value->decorated($value->home?$homeIcons:$ids,$explicit);
            if (is_array($text)) $changes[$key]=$text;
            if (!$value->home && $key==='text' && !isset($node['style']) && is_string($node['callback_data']??null)) {
                $style=validButtonStyle($styles[$node['callback_data']]??null);
                if ($style!==null) $changes['style']=$style;
            }
        } elseif (is_array($value)) {
            $child=decoratedBlocks($value,$ids,$styles,$depth+1,$homeIcons,$explicit);
            if ($child!==$value) $changes[$key]=$child;
        }
    }
    return $changes ? array_replace($node,$changes) : $node;
}

/** Central capture for both form-encoded and multipart Bot API requests. */
function prepare(string $method, array $payload, bool $useEmoji=true): array {
    $options = policy();
    $catalog=($options['catalog_emoji_enabled']??false)===true;
    $exact=!empty($GLOBALS['achbotTelegramDiagnosticContext']['exact_markup']);
    $keyboard=isset($payload['reply_markup']) && in_array($method,[
        'sendMessage','sendRichMessage','editMessageText','sendPhoto','sendDocument','sendVideo',
        'sendAudio','sendVoice','sendAnimation','editMessageCaption','editMessageReplyMarkup'
    ],true);
    // Outline is reserved for Inline buttons, independent of message format.
    $inline=[];
    if ($useEmoji && $keyboard && !$exact && ($options['premium_emoji_enabled']??false)===true)
        $inline=emojiIds(['premium_emoji_enabled'=>true,'premium_emoji_ids'=>$options['inline_emoji_ids']??[]]);
    $payload=Authored::project($payload,$useEmoji && ($options['premium_emoji_enabled']??false)===true,
        $catalog || array_key_exists('premium_emoji_owner_id',$options),$catalog?$inline:[]);
    if ($catalog && $exact) return $payload;
    $ids = $useEmoji ? emojiIds($options) : [];
    $homeIcons=[];
    if ($useEmoji && isset($payload['rich_message'],$options['premium_emoji_owner_id']) &&
        ($options['premium_emoji_enabled']??false)===true &&
        ($options['rich_home_enabled']??false)===true && is_array($options['home_icons']??null))
        $homeIcons=$options['home_icons'];
    $labels=$ids;
    $explicit=$useEmoji && isset($payload['rich_message']) && ($options['premium_emoji_enabled']??false)===true;
    if ($explicit) {
        if (is_array($options['rich_label_icons']??null))
            $labels=array_filter($options['rich_label_icons'],'is_array')+$ids;
    }
    if (!$explicit && !$labels && !$inline && !$homeIcons && ($options['button_styles_enabled'] ?? false) !== true) return $payload;

    $field = match ($method) {
        'sendMessage','editMessageText' => 'text',
        'sendPhoto','sendDocument','sendVideo','sendAudio','sendVoice',
        'sendAnimation','editMessageCaption' => 'caption',
        default => null
    };
    if ($field !== null) $payload = decoratedText($payload, $field, $ids);

    if (!empty($GLOBALS['achbotTelegramDiagnosticContext']['exact_markup'])) return $payload;
    if (in_array($method,['sendRichMessage','editMessageText','sendRichMessageDraft'],true) &&
        is_array($payload['rich_message']??null) && is_array($payload['rich_message']['blocks']??null)) {
        $styles=($options['button_styles_enabled']??false)===true
            ? ($options['button_styles']['callback_data']??[]) : [];
        $rich=$payload['rich_message'];
        $blocks=decoratedBlocks($rich['blocks'],$labels,is_array($styles)?$styles:[],0,$homeIcons,$explicit);
        if ($blocks!==$rich['blocks'])
            $payload=array_replace($payload,['rich_message'=>array_replace($rich,['blocks'=>$blocks])]);
    }
    if ($keyboard) {
        $payload['reply_markup'] = decoratedMarkup($payload['reply_markup'], $options, $ids, $inline);
    }
    return $payload;
}

/** Retry only when Telegram explicitly rejected our presentation extension. */
function rejectedDecoration($result,bool $emojiApplied=true): bool {
    $data = is_object($result) ? (array)$result : $result;
    $code=\AchBot\Telegram\Response\deliveryOutcome($data)['code'];
    if (!in_array($code,[400,403],true)) return false;
    $description = strtolower($data['description']);
    if ($emojiApplied && (str_contains($description,'rich_message_emoji_invalid') ||
        str_contains($description,'custom emoji') || str_contains($description,'custom_emoji') ||
        preg_match('/\bpremium[ _](?:(?:account|subscription)[ _])?required\b/',$description))) return true;
    if ($code!==400) return false;
    return str_contains($description, 'button style') ||
        str_contains($description, 'button_style') ||
        str_contains($description, "can't parse entities");
}

/**
 * One known rejected decorated request can be sent as the original payload.
 * Never retry a network timeout, unknown response, rate-limit, or 5xx where
 * the original financial/customer delivery may already have been accepted.
 */
function dispatch(string $method, array $payload, callable $send, ?callable $ownerPremium=null) {
    $decorated = prepare($method, $payload);
    $options=policy();
    $fallback=Authored::project($payload,false,($options['catalog_emoji_enabled']??false)===true ||
        array_key_exists('premium_emoji_owner_id',$options));
    // Inline icons have no alternative_text. Check before removing a label's
    // Unicode prefix. Never edit an acknowledged keyboard to repair it later:
    // that could restore controls already revoked by another request.
    $plain=null;
    if ($decorated!==$fallback && array_key_exists('premium_emoji_owner_id',$options) && ($options['premium_emoji_enabled']??false)===true) {
        $plain=prepare($method,$payload,false);
        if ($plain!==$decorated) {
            $owner=$options['premium_emoji_owner_id'];
            $eligible=false;
            if (is_int($owner) && $owner>0 && $ownerPremium!==null) {
                try {$eligible=$ownerPremium($owner)===true;}
                catch (\Throwable) {error_log('achbot_presentation_owner_lookup_unavailable');}
            }
            if (!$eligible) $decorated=$plain;
        }
    }
    $exact=!empty($GLOBALS['achbotTelegramDiagnosticContext']['exact_markup']);
    if ($exact && $decorated===$fallback && $fallback!==$payload)
        $GLOBALS['achbotTelegramDiagnosticContext']['ordinary_sent']=true;
    $result = $send($decorated);
    if ($decorated!==$fallback && \AchBot\Telegram\Response\deliveryOutcome($result)['result']==='rejected') {
        $plain??=prepare($method,$payload,false);
        if (rejectedDecoration($result,$decorated!==$plain)) {
            if ($exact) $GLOBALS['achbotTelegramDiagnosticContext']['ordinary_sent']=true;
            return $send($fallback);
        }
    }
    return $result;
}
