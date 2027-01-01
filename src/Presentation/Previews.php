<?php
declare(strict_types=1);
namespace AchBot\Presentation\Previews;

use AchBot\Presentation\Commerce;
use AchBot\Presentation\Customer;
use AchBot\Presentation\CustomerLayout as L;
use AchBot\Telegram\Presentation\Authored;
use AchBot\Telegram\Presentation\RichLabel;

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/Commerce.php';

/** Read only the seven display pairs. The caller retains the complete
 * ordinary keyboard for fallback and owns all actions and credentials. */
function subscription(string $copy,array $keyboard): ?array {
    $rows=[];
    foreach (array_slice($keyboard,0,7) as $i=>$pair) {
        if (count($pair)!==2 || array_column($pair,'callback_data')!==['wizwizch','wizwizch']) return null;
        $value=(string)$pair[0]['text'];
        $cell=match ($i) {
            0=>L\cell(new RichLabel($value),L\compactValue($value)),
            1=>L\cell($value,L\compactValue($value)),
            5=>preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D',$value)
                ?L\deadline($value):L\cell($value,true),
            default=>L\cell(L\quantity($value),true),
        };
        $rows[]=[$cell,L\cell(new RichLabel(trim($pair[1]['text'])))];
    }
    $actions=array_slice($keyboard,7);
    if (count($rows)!==7 || !$actions) return null;
    $lines=explode("\n",rtrim($copy));
    try {
        $heading=L\title(Commerce\marked(array_shift($lines)));
        $guidance=array_map(static fn($line)=>L\cell(Commerce\marked(rtrim($line))),$lines);
    } catch (\UnexpectedValueException) {return null;}
    if (!$guidance) return null;
    return [[$heading,L\facts($rows),L\compactRows($guidance)],
        json_encode(['inline_keyboard'=>$actions],JSON_THROW_ON_ERROR),'skip_entity_detection'=>true];
}

/** Literal customer text is never parsed as HTML, a label or a command. */
function ticket(string $title,string $category,string $author,string $text,array $maps,string $keys): array {
    $blocks=[Customer\facts([
        [\achbotMessage('support.ticket_subject'),$title],
        [\achbotMessage('support.ticket_category'),Authored::rich($category,$maps['category'],false)],
    ])];
    if ($author!=='') $blocks[]=L\line(Commerce\bold($author.':'));
    if ($text!=='') $blocks[]=L\line(Authored::rich($text,$maps['lastmsg'],false));
    return [$blocks,$keys,'skip_entity_detection'=>true];
}
