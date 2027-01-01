<?php
/**
 * AChBot copy loader for the two audience files. Safe for isolated modules.
 * Templates never evaluate PHP or implicitly escape existing display values.
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

/** Internal merged view; the only editable prose sources are user.php/admin.php. */
function achbotMessageCatalog(): array {
    static $catalog = null;
    if ($catalog !== null) return $catalog;
    $loaded = [];
    foreach (['user', 'admin'] as $audience) {
        $groups = require __DIR__ . '/fa/' . $audience . '.php';
        if (!is_array($groups)) throw new UnexpectedValueException('message_catalog_invalid');
        foreach ($groups as $topic => $entries) {
            if (!is_string($topic) || !preg_match('/\\A[a-z][a-z0-9_]*\\z/D', $topic) || !is_array($entries)) {
                throw new UnexpectedValueException('message_topic_invalid');
            }
            if (!array_key_exists($topic, $loaded)) $loaded[$topic] = [];
            foreach ($entries as $key => $entry) {
                if (!is_string($key) || array_key_exists($key, $loaded[$topic])) {
                    throw new UnexpectedValueException('message_key_duplicate_or_invalid');
                }
                $loaded[$topic][$key] = $entry;
            }
        }
    }
    $catalog = $loaded;
    return $catalog;
}

/** Logical topics remain stable independently of the two-file editing layout. */
function achbotMessageTopics(): array {
    return array_keys(achbotMessageCatalog());
}

function achbotMessages(string $topic): array {
    if (!preg_match('/\\A[a-z][a-z0-9_]*\\z/D', $topic)) {
        throw new InvalidArgumentException('message_topic_invalid');
    }
    $catalog = achbotMessageCatalog();
    if (!array_key_exists($topic, $catalog)) throw new OutOfBoundsException('message_topic_unknown:' . $topic);
    return $catalog[$topic];
}

/**
 * Explicit, one-pass substitutions. Call sites retain their existing escaping
 * and dynamic expressions; replacement values cannot introduce new slots.
 * Missing/extra slots fail as internal programming errors, never silent text.
 */
function achbotMessage(string $key, array $values = [], array $fragments = []): string {
    $parts = explode('.', $key, 2);
    if (count($parts) !== 2) throw new InvalidArgumentException('message_key_invalid');
    $entries = achbotMessages($parts[0]);
    if (!array_key_exists($parts[1], $entries)) throw new OutOfBoundsException('message_key_unknown:' . $key);
    $entry = $entries[$parts[1]];
    $text = is_array($entry) ? $entry['text'] : $entry;
    $expected = is_array($entry) ? $entry['parameters'] : [];
    if (!is_string($text) || !is_array($expected)) throw new UnexpectedValueException('message_entry_invalid:' . $key);
    if (count($values) !== count($expected) || array_diff($expected, array_keys($values)) || array_diff($fragments,$expected)) {
        throw new InvalidArgumentException('message_parameters_mismatch:' . $key);
    }
    $replace = [];
    foreach ($expected as $name) $replace['{' . $name . '}'] = (string)$values[$name];
    $marked=($GLOBALS['achbotTelegramPresentation']['catalog_emoji_enabled']??false)===true &&
        ($GLOBALS['achbotTelegramPresentation']['premium_emoji_enabled']??false)===true;
    if ($marked && $fragments) {
        // Only named, already rendered catalog fragments carry positions.
        // Ordinary substitutions stay opaque, even with identical spelling.
        require_once __DIR__.'/../src/Telegram/Presentation.php';
        \AchBot\Telegram\Presentation\CatalogOffsets::record($text,[],$text);
        return \AchBot\Telegram\Presentation\CatalogOffsets::replace($text,$replace,
            array_map(static fn($name)=>'{'.$name.'}',$fragments));
    }
    $rendered=$replace ? strtr($text, $replace) : $text;
    if ($marked) {
        require_once __DIR__.'/../src/Telegram/Presentation.php';
        \AchBot\Telegram\Presentation\CatalogOffsets::record($text,$replace,$rendered);
    }
    return $rendered;
}

/** Concatenate rendered copy and presentation fragments without losing the
 * positions recorded before substitution. Use message parameters for user data. */
function achbotCompose(mixed ...$parts): string {
    if (($GLOBALS['achbotTelegramPresentation']['catalog_emoji_enabled']??false)!==true ||
        ($GLOBALS['achbotTelegramPresentation']['premium_emoji_enabled']??false)!==true)
        return implode('', $parts);
    require_once __DIR__.'/../src/Telegram/Presentation.php';
    return \AchBot\Telegram\Presentation\CatalogOffsets::join('', $parts);
}

/** Construct a control whose leading glyph belongs to the bot. Keep its
 * original text for proof, fallback and delayed delivery. Bare names,
 * credentials and other literal controls never enter this constructor. */
function achbotInlineButton(string $text,string $target,bool $url=false): array {
    $button=['text'=>$text,($url?'url':'callback_data')=>$target];
    $policy=$GLOBALS['achbotTelegramPresentation']??[];
    if (($policy['catalog_emoji_enabled']??false)===true && ($policy['premium_emoji_enabled']??false)===true &&
        preg_match('/\A *(\X)/u',$text,$match) && isset($policy['inline_emoji_ids'][$match[1]]) &&
        preg_match('/\p{Extended_Pictographic}|\p{Regional_Indicator}|\x{20E3}/u',$match[1]) &&
        trim(substr($text,strlen($match[0])))!=='')
        $button['_ach_icon']=[$match[1]];
    return $button;
}

/** For new HTML callers whose explicit parameters are entirely untrusted. */
function achbotMessageHtml(string $key, array $values = [], array $fragments = []): string {
    if ($fragments) require_once __DIR__.'/../src/Telegram/Presentation.php';
    foreach ($values as $name => $value) {
        $values[$name] = in_array($name,$fragments,true)
            ? \AchBot\Telegram\Presentation\CatalogOffsets::escape((string)$value)
            : htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    return achbotMessage($key, $values, $fragments);
}

/** Lazy access to per-installation and runtime-dependent copy.
 * All bot-owned editable prose still lives in the two audience catalogs.
 * Isolated modules can use this API without loading DB/config/bootstrap.
 */
function achbotCurrentMessage(string $key): string {
    require_once __DIR__ . '/../src/Admin/InstanceContent.php';
    return achbotInstanceContextMessage($key);
}
