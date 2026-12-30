<?php
declare(strict_types=1);
namespace AchBot\Presentation\CustomerLayout;

use AchBot\Presentation\AdminRich as R;
use AchBot\Telegram\Presentation\RichLabel;

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/AdminRich.php';

/** Split text nodes only. Carry each enclosing style or link to both
 * sides of a paragraph break so the two fragments remain independent. */
function splitText(string|array|RichLabel $text,string $separator): array {
    if ($text instanceof RichLabel) {
        if (!str_contains($text->text,$separator)) return [$text];
        return array_map(static fn($line)=>$line===''?'':new RichLabel($line,$text->home,$text->iconName,$text->customId),
            explode($separator,$text->text));
    }
    if (is_string($text)) return explode($separator,$text);
    if (!array_is_list($text)) {
        if (in_array($text['type'],['custom_emoji','button'],true)) return [$text];
        $out=[];
        foreach (splitText($text['text'],$separator) as $part)
            $out[]=$part===''?'':array_replace($text,['text'=>$part]);
        return $out;
    }
    $groups=[[]];$at=0;
    foreach ($text as $child) foreach (splitText($child,$separator) as $i=>$piece) {
        if ($i>0) $groups[++$at]=[];
        if ($piece!=='') $groups[$at][]=$piece;
    }
    return array_map(static fn($group)=>count($group)>1?$group:($group[0]??''),$groups);
}

/** Keep each Persian line inside its own isolate. The outer LRM fixes
 * the paragraph direction for clients with paragraph-relative alignment. */
function persian(string|array|RichLabel $value): array {
    $text=[];
    foreach (splitText($value,"\n") as $i=>$line) {
        if ($i) $text[]="\n";
        array_push($text,"\u{200E}\u{2067}\u{200F}",$line,"\u{200F}\u{2069}");
    }
    return $text;
}

/** Apply only to a generated quantity. Leave names and trailing prose literal. */
function quantity(string $value): string {
    return preg_replace('/\A(-?[0-9][0-9,.]*) /u', '$1'."\u{00A0}",$value);
}

function deadline(string $local): array {
    $lines=explode(' ',$local);
    return R\cell("\u{200E}".implode("\u{200E}\n\u{200E}",$lines)."\u{200E}");
}

function cell(string|array|RichLabel $value,bool $short=false): array {
    $text=is_array($value) && ($value['type']??null)==='button'
        ?["\u{200E}",$value]:persian($value);
    return R\cell($text,false,$short?'center':'right');
}

function row(string|array|RichLabel $label,string|array|RichLabel $value,bool $short=false): array {
    return [cell($value,$short),cell($label)];
}

function facts(array $rows): array {
    return ['type'=>'table','cells'=>$rows,'is_compact'=>false,'is_bordered'=>true];
}

function compactRows(array $cells): array {
    return ['type'=>'table','is_bordered'=>false,'is_compact'=>true,
        'cells'=>array_map(static fn($cell)=>[$cell],$cells)];
}

function line(string|array|RichLabel $value): array {
    return compactRows([cell($value)]);
}

function title(string|array|RichLabel $value): array {
    return line(['type'=>'bold','text'=>$value]);
}

/** One full-width target. Never add direction marks inside code or copy_text. */
function literalCell(array $literal): array {
    return R\cell(["\u{200E}",$literal],false,'left');
}
