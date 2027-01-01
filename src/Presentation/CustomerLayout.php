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
    if ($text instanceof RichLabel) return $text->split($separator);
    if (is_string($text)) return explode($separator,$text);
    if (!array_is_list($text)) {
        if (in_array($text['type'],['custom_emoji','button','code'],true)) return [$text];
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

/** Only for catalogue fragments containing exclusively generated facts.
 * Apply before joining operator titles or descriptions. */
function generatedUnits(string $text): string {
    return preg_replace('/(?<=[0-9]) (?=\p{L})/u',"\u{00A0}",$text);
}

function deadline(string $local): array {
    $lines=explode(' ',$local);
    return R\cell("\u{200E}".implode("\u{200E}\n\u{200E}",$lines)."\u{200E}");
}

function singleSpan(string|array|RichLabel $value): ?string {
    while (is_array($value) && isset($value['text'])) $value=$value['text'];
    if ($value instanceof RichLabel) return $value->text;
    return is_string($value)?$value:null;
}

/** Use a one-line handle as the alignment guide for names and short
 * statuses. Measure the original text, including any managed emoji.
 * This only changes alignment. Never truncate a value to make it fit. */
function compactValue(string|array $value): bool {
    if (is_array($value)) {
        $text='';
        foreach ($value as $part) $text.=$part instanceof RichLabel?$part->text:$part;
        $value=$text;
    }
    return !preg_match('/\R/u',$value) && mb_strwidth($value,'UTF-8')<=32;
}

function cell(string|array|RichLabel $value,bool $short=false): array {
    $plain=singleSpan($value);
    $ltr=$short && is_string($plain) && preg_match('/\A[ -~\x{00A0}]+\z/u',$plain);
    $text=$ltr || (is_array($value) && ($value['type']??null)==='button')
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

/** A multiline cell aligns the paragraph as a whole on iOS. Keep a
 * single table, but give each line its own alignment. Facts use cell(). */
function line(string|array|RichLabel $value): array {
    return compactRows(array_map(lineCell(...),splitText($value,"\n")));
}

function lineCell(string|array|RichLabel $value): array {
    if (is_array($value) && in_array($value['type']??null,['code','button'],true))
        return literalCell($value);
    // Look only at the entire visible span. Never inspect or rewrite
    // a hidden destination, a mixed sentence or a caption in Persian.
    $span=singleSpan($value);
    if (is_string($span) && preg_match('~\A(?:(?:https?://|t\.me/)\S+|@[A-Za-z0-9_]+|\+?[0-9][0-9 -]*)\z~iD',$span))
        return literalCell($value);
    return cell($value);
}

function title(string|array|RichLabel $value): array {
    return line(['type'=>'bold','text'=>$value]);
}

/** One full-width target. Never add direction marks inside code or copy_text. */
function literalCell(string|array|RichLabel $literal): array {
    return R\cell(["\u{200E}",$literal],false,'left');
}
