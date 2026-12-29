<?php
declare(strict_types=1);
namespace AchBot\Presentation\HomeIntro;

use AchBot\Telegram\Presentation as P;
use AchBot\Presentation\AdminRich as Rich;

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/../Telegram/Presentation.php';
require_once __DIR__.'/AdminRich.php';

const TAGS=['b'=>'bold','i'=>'italic','s'=>'strikethrough','u'=>'underline',
    'tg-spoiler'=>'spoiler','code'=>'code','a'=>'url'];

/** Convert only the formatting produced by inputHtml. Never copy incoming
 * buttons, actions, arbitrary HTML attributes or raw Rich documents. */
function content(\DOMNode $root): string|array {
    $parts=[];
    foreach ($root->childNodes as $node) {
        if ($node instanceof \DOMText) {$parts[]=$node->data;continue;}
        if (!$node instanceof \DOMElement) throw new \UnexpectedValueException();
        $tag=$node->tagName;
        $text=content($node);
        if ($tag==='tg-emoji' && is_string($text)) {
            $parts[]=['type'=>'custom_emoji','custom_emoji_id'=>$node->getAttribute('emoji-id'),'alternative_text'=>$text];
        } else {
            $part=['type'=>TAGS[$tag]??throw new \UnexpectedValueException(),'text'=>$text];
            if ($tag==='a') $part['url']=$node->getAttribute('href');
            $parts[]=$part;
        }
    }
    return count($parts)===1?$parts[0]:$parts;
}

function html(mixed $node): string {
    if (is_string($node)) return htmlspecialchars($node,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    if (!is_array($node)) throw new \UnexpectedValueException();
    if (array_is_list($node)) return implode('',array_map(__NAMESPACE__.'\\html',$node));
    $type=$node['type']??null;
    if ($type==='custom_emoji') {
        $id=$node['custom_emoji_id']??null;$alt=$node['alternative_text']??null;
        if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,19}\z/D',$id) ||
            !is_string($alt) || !preg_match('/\A\X\z/u',$alt)) throw new \UnexpectedValueException();
        return '<tg-emoji emoji-id="'.$id.'">'.html($alt).'</tg-emoji>';
    }
    $tag=array_search($type,TAGS,true);
    if ($tag===false) throw new \UnexpectedValueException();
    $attr='';
    if ($tag==='a') {
        $url=$node['url']??null;
        if (!is_string($url) || $url==='' || \AchBot\Presentation\Text\destinationUrl($url)!==$url)
            throw new \UnexpectedValueException();
        $attr=' href="'.html($url).'"';
    }
    return '<'.$tag.$attr.'>'.html($node['text']??null).'</'.$tag.'>';
}

/** One stored representation. Ordinary sends reconstruct the exact template. */
function fallback(array $blocks): ?string {
    try {
        $out=[];
        foreach ($blocks as $block) {
            if (($block['type']??null)!=='paragraph') return null;
            $out[]=html($block['text']??null);
        }
        return implode("\n\n",$out);
    } catch (\UnexpectedValueException) {return null;}
}

/** Split text nodes only. Carry each enclosing style or link to both
 * sides of a paragraph break so the two fragments remain independent. */
function splitText(string|array $text,string $separator): array {
    if (is_string($text)) return explode($separator,$text);
    if (!array_is_list($text)) {
        if ($text['type']==='custom_emoji') return [$text];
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

function compile(string $source): ?array {
    if (str_contains($source,'<!') || str_contains($source,'<?')) return null;
    try {
        if (!str_contains($source,'<')) $text=html_entity_decode($source,ENT_QUOTES|ENT_HTML5,'UTF-8');
        else {
            if (!class_exists(\DOMDocument::class)) return null;
            $doc=new \DOMDocument();
            if (!@$doc->loadXML('<body>'.$source.'</body>',LIBXML_NONET)) return null;
            $text=content($doc->documentElement);
        }
        if (html($text)!==$source) return null;
        // Keep a single source tree at rest. Splitting a long link or a
        // nested span across paragraphs must not multiply its stored size.
        return [Rich\paragraph($text)];
    } catch (\UnexpectedValueException) {return null;}
}

/** Only decorate visible copy, never code, destinations or attributes. */
function labels(string|array $text,array $icons): string|array|P\RichLabel {
    if (is_string($text)) {
        $parts=[];$start=0;
        preg_match_all(P\DISPLAY_TOKEN,$text,$tokens,PREG_OFFSET_CAPTURE);
        foreach ($tokens[0] as [$token,$offset]) {
            if (!isset($icons[$token]) || !preg_match('/\A\X\z/u',$token)) continue;
            if ($offset>$start) $parts[]=substr($text,$start,$offset-$start);
            $parts[]=new P\RichLabel($token,true);
            $start=$offset+strlen($token);
        }
        if (!$parts) return $text;
        if ($start<strlen($text)) $parts[]=substr($text,$start);
        return $parts;
    }
    if (array_is_list($text)) {
        $out=[];
        foreach ($text as $part) {
            $value=labels($part,$icons);
            if (is_array($value) && array_is_list($value)) array_push($out,...$value);
            else $out[]=$value;
        }
        return $out;
    }
    if ($text['type']==='custom_emoji')
        return new P\RichLabel($text['alternative_text'],true,customId:$text['custom_emoji_id']);
    if ($text['type']!=='code') $text['text']=labels($text['text'],$icons);
    return $text;
}

/** Move only a standalone identity footer. Preserve all other numbers,
 * URLs, and author-provided placeholders in the introduction. */
function paragraphs(string $source,int $actor): ?array {
    $blocks=compile(trim($source));
    if (!$blocks) return $blocks;
    $blocks=array_map(static fn($part)=>Rich\paragraph($part),splitText($blocks[0]['text'],"\n\n"));
    $index=array_key_last($blocks);
    $lines=splitText($blocks[$index]['text'],"\n");
    $label=trim(html_entity_decode(strip_tags(html(end($lines))),ENT_QUOTES|ENT_HTML5,'UTF-8'));
    if ($label!==\achbotMessage('instance_content.home_identity').' '.$actor) return $blocks;
    array_pop($lines);
    array_pop($blocks);
    if ($lines) {
        $joined=[];
        foreach ($lines as $i=>$line) {
            if ($i) $joined[]="\n";
            if (is_array($line) && array_is_list($line)) array_push($joined,...$line);
            else $joined[]=$line;
        }
        $blocks[]=Rich\paragraph(count($joined)===1?$joined[0]:$joined);
    }
    return $blocks;
}

/** On the opt-in path only, keep the same actor and compact/full choice
 * even if Telegram rejects the rich surface or a template needs HTML. */
function ordinary(string $source,int $actor,bool $compact,string $abandoned='idle'): string {
    $title=\achbotMessage('instance_content.default_return');
    $blocks=$abandoned!=='idle' || $source===$title?[]:paragraphs($source,$actor);
    // A failed parse cannot safely split a formatted slogan from its details.
    if ($compact) $blocks=array_slice($blocks??[],0,1);
    $body=$blocks===null?$source:fallback($blocks);
    $body=preg_replace('~</?tg-emoji(?: emoji-id="[0-9]+")?>~u','',$body);
    return $title."\n\n".($body!==''?$body."\n\n":'').
        \achbotMessage('instance_content.home_identity').' <code>'.$actor.'</code>';
}

function introduction(string $source,int $actor,bool $compact,string $abandoned,array $icons): ?array {
    $title=\achbotMessage('instance_content.default_return');
    $intro=[Rich\heading(new P\RichLabel($title,true))];
    // Reply keyboard removal already delivered its own cancellation notice.
    if ($abandoned==='inline') $intro[]=Rich\paragraph(new P\RichLabel(\achbotMessage('legacy_messages.operation_canceled'),true));
    $identity=\achbotMessage('instance_content.home_identity');
    if ($abandoned==='idle' && $source!==$title) {
        $blocks=paragraphs($source,$actor);
        if ($blocks===null) return null;
        $parts=[];
        foreach ($blocks as $block) {
            if ($block['text']!=='') $parts[]=Rich\paragraph(labels($block['text'],$icons));
        }
        if (count($parts)>1) {
            $summary=array_shift($parts)['text'];
            if (is_string($blocks[0]['text'])) $summary=['type'=>'bold','text'=>$summary];
            $intro[]=$compact?Rich\paragraph($summary):['type'=>'details','summary'=>$summary,'blocks'=>$parts];
        } elseif ($parts) $intro[]=$parts[0];
    }
    preg_match('/\A\X/u',$identity,$prefix);
    $label=[new P\RichLabel($prefix[0],true,'identity'),rtrim(substr($identity,strlen($prefix[0])),': ')];
    $intro[]=['type'=>'table','is_bordered'=>true,'is_compact'=>true,'cells'=>[[
        Rich\cell(['type'=>'code','text'=>(string)$actor]),Rich\cell($label,true)
    ]]];
    return $intro;
}
