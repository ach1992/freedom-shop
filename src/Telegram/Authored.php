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

    private static function spans(string $value,array $meta): iterable {
        if (!is_array($meta['icons']??null) || ($meta['hash']??null)!==hash('sha256',$value)) return;
        preg_match_all('/\X/u',$value,$tokens,PREG_OFFSET_CAPTURE);
        foreach ($tokens[0] as [$glyph,$at]) {
            $id=$meta['icons'][$at]??null;
            if (self::validId($id)) yield [$at,$glyph,$id];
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

    public static function html(string $value,array $meta,?string $visible=null): string {
        if ($visible!==null && $visible!==$value) {
            $prefix=str_ends_with($visible,'…')?substr($visible,0,-strlen('…')):$visible;
            if (!str_starts_with($value,$prefix) || ($meta['hash']??null)!==hash('sha256',$value)) $meta=[];
            else $meta['hash']=hash('sha256',$visible);
            $value=$visible;
        }
        $out='';$start=0;
        foreach (self::spans($value,$meta) as [$at,$glyph,$id]) {
            $out.=htmlspecialchars(substr($value,$start,$at-$start),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')
                .'<tg-emoji emoji-id="'.$id.'">'.htmlspecialchars($glyph,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</tg-emoji>';
            $start=$at+strlen($glyph);
        }
        return $out.htmlspecialchars(substr($value,$start),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }

    public static function fields(array $values,array $maps): array {
        foreach ($values as $key=>$value) $values[$key]=self::html((string)$value,$maps[$key]??[]);
        return $values;
    }

    public static function rich(string $value,array $meta): string|array {
        $parts=[];$start=0;
        foreach (self::spans($value,$meta) as [$at,$glyph,$id]) {
            if ($at>$start) $parts[]=substr($value,$start,$at-$start);
            $parts[]=new RichLabel($glyph,true,customId:$id);
            $start=$at+strlen($glyph);
        }
        if (!$parts) return $value;
        if ($start<strlen($value)) $parts[]=substr($value,$start);
        return $parts;
    }

    /** Telegram Inline supports one leading icon only. Retain the original
     * label through queueing and owner lookup, including icon-only labels. */
    public static function button(string $text,array $meta,?string $source=null): array {
        $button=['text'=>$text];
        foreach (self::spans($source??$text,$meta) as [$at,$glyph,$id]) {
            if ($at===0 && str_starts_with($text,$glyph) && trim(substr($text,strlen($glyph)))!=='')
                $button['_ach_icon']=[$glyph,$id];
            break;
        }
        return $button;
    }

    public static function label(string $kind,int $id,string $name,string $prefix='',string $suffix=''): array {
        $label=$prefix.$name.$suffix;
        if ($kind==='server' && $prefix!=='') {
            $button=self::button($label,self::get($kind,$id,'flag'),rtrim($prefix));
            if (isset($button['_ach_icon'])) return $button;
        }
        $button=self::button($name.$suffix,self::get($kind,$id),$name);
        if ($prefix!=='' && isset($button['_ach_icon'])) $button['_ach_icon'][]=$prefix;
        $button['text']=$label;
        return $button;
    }

    public static function project(array $payload,bool $premium,bool $managed): array {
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
                    if (!$premium || !is_array($icon) || !self::validId($icon[1]??null) ||
                        !is_string($icon[0]??null) || !preg_match('/\A\X\z/u',$icon[0]) ||
                        !is_string($button['text']??null) || !is_string($icon[2]??'')) continue;
                    $prefix=$icon[2]??'';
                    if (!str_starts_with($button['text'],$prefix.$icon[0])) continue;
                    $label=$prefix.ltrim(substr($button['text'],strlen($prefix.$icon[0])));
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
