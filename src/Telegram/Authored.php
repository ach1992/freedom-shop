<?php
namespace AchBot\Telegram\Presentation;

/** Keep operator choices separate from literal names used for matching, reporting
 * and fulfillment. Offsets in this sidecar are bytes in the exact stored value. */
final class Authored {
    private static ?\WeakMap $cache=null;

    public static function capture(?object $message,string $value): array {
        $caption=!isset($message->text);
        $raw=$message->text??$message->caption??null;
        if (!is_string($raw) || $value==='' || ($raw!==$value && trim($raw)!==$value)) return [];
        $wanted=[];
        foreach (($caption?$message->caption_entities??[]:$message->entities??[]) as $entity) {
            $e=(array)$entity;
            if (($e['type']??null)==='custom_emoji' && is_int($e['offset']??null) && is_int($e['length']??null)
                && self::validId($e['custom_emoji_id']??null)) $wanted[$e['offset']]=$e;
        }
        if (!$wanted) return [];
        $unit=$raw===$value?0:strlen($raw)-strlen(ltrim($raw));
        preg_match_all('/\X/u',$value,$tokens,PREG_OFFSET_CAPTURE);
        $icons=[];
        foreach ($tokens[0] as [$glyph,$at]) {
            $length=intdiv(strlen(mb_convert_encoding($glyph,'UTF-16LE','UTF-8')),2);
            if (($wanted[$unit]['length']??0)===$length) $icons[$at]=$wanted[$unit]['custom_emoji_id'];
            $unit+=$length;
        }
        return $icons?['hash'=>hash('sha256',$value),'icons'=>$icons]:[];
    }

    private static function validId(mixed $id): bool {
        return is_string($id) && preg_match('/\A[1-9][0-9]{0,19}\z/D',$id)===1;
    }

    /** Called inside the existing parent-row mutation transaction. */
    public static function store(\mysqli $db,string $kind,int $id,string $field,array $meta): void {
        if ($id<=0) throw new \DomainException('emoji_subject_invalid');
        $key="emoji:$kind:$id:$field";
        if (self::$cache!==null) unset(self::$cache[$db]);
        if (!$db->execute_query('DELETE FROM setting WHERE type=?',[$key]))
            throw new \RuntimeException('emoji_reset_failed');
        if ($meta && !$db->execute_query('INSERT INTO setting(type,value) VALUES(?,?)',[$key,json_encode($meta,JSON_THROW_ON_ERROR)]))
            throw new \RuntimeException('emoji_write_failed');
    }

    public static function get(string $kind,int $id,string $field='title'): array {
        global $connection;
        if ($id<=0 || !($connection instanceof \mysqli)) return [];
        self::$cache??=new \WeakMap();
        self::$cache[$connection]??=[];
        try {
            if (!isset(self::$cache[$connection][$kind])) {
                $index=[];
                $rows=$connection->execute_query('SELECT type,value FROM setting WHERE type LIKE ?',["emoji:$kind:%"]);
                if (!$rows) return [];
                while ($row=$rows->fetch_assoc()) {
                    $value=json_decode($row['value'],true,8);
                    if (is_array($value)) $index[$row['type']]=$value;
                }
                self::$cache[$connection][$kind]=$index;
            }
            return self::$cache[$connection][$kind]["emoji:$kind:$id:$field"]??[];
        } catch (\Throwable) {
            error_log('achbot_authored_emoji_read_failed');
            return [];
        }
    }

    /** Only designated display values can opt in. Automatic choices never
     * enter the record sidecar, the quote or the source used for matching. */
    public static function automatic(): bool {
        $options=policy();
        return ($options['catalog_emoji_enabled']??false)===true && ($options['premium_emoji_enabled']??false)===true;
    }

    /** Mark the template itself, before interpolation of any user data.
     * Existing tags, code, links and explicit emoji are opaque to htmlEmoji. */
    public static function template(string $html): string {
        return self::automatic()?htmlEmoji($html,emojiIds(policy())):$html;
    }

    private static function spans(string $value,array $meta,?string $palette=null): iterable {
        $explicit=is_array($meta['icons']??null) && ($meta['hash']??null)===hash('sha256',$value)?$meta['icons']:[];
        $ids=$palette!==null && self::automatic()?(policy()[$palette]??[]):[];
        if (!$explicit && !$ids) return;
        preg_match_all(DISPLAY_TOKEN,$value,$tokens,PREG_OFFSET_CAPTURE);
        foreach ($tokens[0] as [$glyph,$at]) {
            $id=$explicit[$at]??null;
            $chosen=self::validId($id);
            if (!$chosen) $id=$ids[$glyph]??null;
            if (self::validId($id) && preg_match('/\A\X\z/u',$glyph)) yield [$at,$glyph,$id,$chosen];
        }
    }

    /** Combine separately bound fields without searching for their text.
     * Trimming and an optional display budget never move an icon to a sibling. */
    public static function combine(array $pieces): array {
        $value='';$icons=[];
        foreach ($pieces as [$part,$meta]) {
            foreach (self::spans($part,$meta) as [$at,$glyph,$id]) $icons[strlen($value)+$at]=$id;
            $value.=$part;
        }
        $start=strlen($value)-strlen(ltrim($value));
        $value=trim($value);
        $bound=[];
        foreach ($icons as $at=>$id)
            if ($at>=$start && $at<$start+strlen($value)) $bound[$at-$start]=$id;
        return [$value,$bound?['hash'=>hash('sha256',$value),'icons'=>$bound]:[]];
    }

    /** Project only a managed field, never a reference number, financial
     * amount or condition attached to it. Clip against the original binding. */
    public static function display(string $value,array $meta,string $prefix='',string $suffix='',?string $visible=null): string|array {
        $visible??=$value;
        if ($visible!==$value) {
            $end=str_ends_with($visible,'…')?substr($visible,0,-strlen('…')):$visible;
            if (!str_starts_with($value,$end)) return $prefix.$visible.$suffix;
            $meta=self::clip($value,$meta,$visible,strlen($end));
        }
        $rich=self::rich($visible,$meta);
        if (is_string($rich)) return CatalogOffsets::appendLiteral($prefix,$rich.$suffix);
        if ($prefix!=='') array_unshift($rich,RichLabel::catalog($prefix));
        if ($suffix!=='') $rich[]=$suffix;
        return $rich;
    }

    /** Translate explicit offsets to a truncated display-only prefix. */
    private static function clip(string $source,array $meta,string $visible,int $bytes): array {
        $icons=[];
        foreach (self::spans($source,$meta) as [$at,$glyph,$id])
            if ($at+strlen($glyph)<=$bytes) $icons[$at]=$id;
        return $icons?['hash'=>hash('sha256',$visible),'icons'=>$icons]:[];
    }

    public static function html(string $value,array $meta,?string $visible=null,bool $automatic=true): string {
        $visible??=$value;
        $prefix=$visible!==$value && str_ends_with($visible,'…')?substr($visible,0,-strlen('…')):$visible;
        if (!str_starts_with($value,$prefix)) return htmlspecialchars($visible,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $out='';$start=0;
        foreach (self::spans($value,$meta,$automatic?'premium_emoji_ids':null) as [$at,$glyph,$id]) {
            if ($at+strlen($glyph)>strlen($prefix)) break;
            $out.=htmlspecialchars(substr($value,$start,$at-$start),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')
                .'<tg-emoji emoji-id="'.$id.'">'.htmlspecialchars($glyph,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</tg-emoji>';
            $start=$at+strlen($glyph);
        }
        return $out.htmlspecialchars(substr($visible,$start),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }

    /** Ticket values can include customer input. Only replay saved selections. */
    public static function fields(array $values,array $maps): array {
        foreach ($values as $key=>$value) $values[$key]=self::html((string)$value,$maps[$key]??[],automatic:false);
        return $values;
    }

    public static function rich(string $value,array $meta,bool $automatic=true): string|array {
        $parts=[];$start=0;
        foreach (self::spans($value,$meta,$automatic?'premium_emoji_ids':null) as [$at,$glyph,$id,$chosen]) {
            if ($at>$start) $parts[]=substr($value,$start,$at-$start);
            $pack=policy()['rich_label_icons'][$glyph]??null;
            $alt=!$chosen && ($pack['id']??null)===$id?($pack['emoji']??null):null;
            $parts[]=new RichLabel($glyph,true,customId:$id,alternative:is_string($alt)?$alt:null);
            $start=$at+strlen($glyph);
        }
        if (!$parts) return $value;
        if ($start<strlen($value)) $parts[]=substr($value,$start);
        return $parts;
    }

    /** Telegram Inline supports one leading icon only. Retain the original
     * label through queueing and owner lookup, including icon-only labels. */
    public static function button(string $text,array $meta,?string $source=null,bool $automatic=true): array {
        $button=['text'=>$text];
        foreach (self::spans($source??$text,$meta,$automatic?'inline_emoji_ids':null) as [$at,$glyph,$id]) {
            if ($at===0 && str_starts_with($text,$glyph) && trim(substr($text,strlen($glyph)))!=='')
                $button['_ach_icon']=[$glyph,$id];
            break;
        }
        return $button;
    }

    public static function label(string $kind,int $id,string $name,string $prefix='',string $suffix=''): array {
        $label=$prefix.$name.$suffix;
        $meta=self::get($kind,$id);
        if ($prefix==='') return self::button($label,$meta,$name);
        $flag=$kind==='server'?self::get($kind,$id,'flag'):[];
        $button=self::button($label,$flag,rtrim($prefix),false);
        if (isset($button['_ach_icon'])) return $button;
        // A generated plan prefix must not displace the operator's selection.
        $button=self::button($name.$suffix,$meta,$name,false);
        if (isset($button['_ach_icon'])) $button['_ach_icon'][]=$prefix;
        else return self::button($label,[]);
        $button['text']=$label;
        return $button;
    }

    public static function project(array $payload,bool $premium,bool $managed,array $inline=[]): array {
        $markup=$payload['reply_markup']??null;
        $json=is_string($markup);
        if ($json && str_contains($markup,'"_ach_icon"')) $markup=json_decode($markup,true);
        if (is_array($markup) && is_array($markup['inline_keyboard']??null)) {
            $changed=false;
            foreach ($markup['inline_keyboard'] as &$row) {
                if (!is_array($row)) continue;
                foreach ($row as &$button) {
                    if (!is_array($button) || !isset($button['_ach_icon'])) continue;
                    $icon=$button['_ach_icon'];unset($button['_ach_icon']);$changed=true;
                    if (!$premium || isset($button['icon_custom_emoji_id']) || !is_array($icon)) continue;
                    // A one-element hint is source-owned, with no stored pack ID.
                    // Only a current, verified Outline mapping may resolve it.
                    $automatic=count($icon)===1;
                    if ($automatic && is_string($icon[0]??null))
                        $icon[1]=$inline[$icon[0]]??null;
                    if (!self::validId($icon[1]??null) ||
                        !is_string($icon[0]??null) || !preg_match('/\A\X\z/u',$icon[0]) ||
                        !is_string($button['text']??null) || !is_string($icon[2]??'')) continue;
                    $prefix=$icon[2]??'';
                    $source=$automatic?ltrim($button['text'],' '):$button['text'];
                    if (!str_starts_with($source,$prefix.$icon[0])) continue;
                    $label=$prefix.ltrim(substr($source,strlen($prefix.$icon[0])));
                    if ($label!=='') {
                        $button['text']=$label;
                        $button['icon_custom_emoji_id']=$icon[1];
                    }
                }
                unset($button);
            }
            unset($row);
            if ($changed) $payload['reply_markup']=$json?json_encode($markup,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE):$markup;
        }
        if ($managed && !$premium && strcasecmp((string)($payload['parse_mode']??''),'HTML')===0) {
            foreach (['text','caption'] as $field) {
                $text=$payload[$field]??null;
                if (is_string($text) && str_contains($text,'<tg-emoji '))
                    $payload[$field]=preg_replace('~<tg-emoji emoji-id="[0-9]+">([^<]*)</tg-emoji>~','$1',$text)??$text;
            }
        }
        return $payload;
    }
}
