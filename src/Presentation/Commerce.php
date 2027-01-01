<?php
declare(strict_types=1);
namespace AchBot\Presentation\Commerce;

use AchBot\Presentation\AdminRich as R;
use AchBot\Presentation\CustomerLayout as Layout;
use AchBot\Presentation\HomeIntro;
use AchBot\Telegram\Presentation\Authored;
use AchBot\Telegram\Presentation\RichLabel;
use AchBot\Telegram\Response;

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/Customer.php';

function enabled(): bool {
    return ($GLOBALS['achbotTelegramPresentation']['rich_customer_enabled']??false)===true;
}

/** Only verified, lossless projections qualify. Keep the original HTML and
 * keyboard available for unsupported copy, formats or document budgets. */
function document(callable $build): ?array {
    if (!enabled()) return null;
    try {
        $blocks=$build();
        if (!$blocks || !R\fits(...R\cost($blocks))) return null;
        return ['blocks'=>$blocks,'is_rtl'=>false,'skip_entity_detection'=>true];
    } catch (\UnexpectedValueException) {return null;}
}

/** Never parse dynamic values as labels. Input fragments have already been
 * escaped or validated by their HTML owner. Explicit emoji stay deferred. */
function content(string $html): string|array|RichLabel {
    $parsed=HomeIntro\compile($html);
    if ($parsed===null) throw new \UnexpectedValueException();
    return HomeIntro\labels($parsed[0]['text'],[]);
}
function marked(string $html): string|array|RichLabel {
    if (!preg_match('/\A(\X) (.+)\z/us',$html,$m) || !preg_match('/\p{Extended_Pictographic}/u',$m[1]))
        return content($html);
    return [new RichLabel($m[1]),' ',content($m[2])];
}
function bold(mixed $value): array {return ['type'=>'bold','text'=>$value];}
/** One bot-owned template at a time. A newline, colon or fake label in
 * an escaped name can never introduce a new row. */
function pair(string $html): array {
    if (!preg_match('~\A(\X) <b>([^<>]+):</b> (.+)\z~us',$html,$m)) throw new \UnexpectedValueException();
    return [marked($m[1].' '.$m[2]),$m[3]];
}
function fact(string $html,bool $emphasis=false,bool $numeric=false): array {
    [$label,$value]=pair($html);
    if ($numeric) $value=Layout\quantity($value);
    $value=content($value);
    return Layout\row($label,$emphasis?bold($value):$value,$numeric);
}
function description(string $html): array {
    [$summary,$value]=pair($html);
    return ['type'=>'details','summary'=>$summary,'blocks'=>[Layout\line(content($value))]];
}
function units(string $lines): array {
    if ($lines==='') return [];
    return array_map(static fn($line)=>fact($line,numeric:true),explode("\n",$lines));
}
function plan(string $title,array $context,string $units,array $prices,string $offer,string $gifts,string $condition,string $description): ?array {
    return document(static function() use($title,$context,$units,$prices,$offer,$gifts,$condition,$description) {
        $cells=[...array_map(__NAMESPACE__.'\\fact',$context),...units($units)];
        foreach ($prices as $i=>$price) $cells[]=fact($price,$i===array_key_last($prices),true);
        $blocks=[Layout\title(marked($title)),Layout\facts($cells)];
        if ($offer!=='') $blocks[]=Layout\line(marked($offer));
        if ($gifts!=='') foreach (explode("\n",$gifts) as $gift) $blocks[]=Layout\line(marked(Layout\generatedUnits($gift)));
        if ($condition!=='') $blocks[]=Layout\line(marked($condition));
        if ($description!=='') $blocks[]=description($description);
        return $blocks;
    });
}
function trial(string $title,string $terms,bool $stock,bool $timed): ?array {
    return document(static function() use($title,$terms,$stock,$timed) {
        $lines=explode("\n",$terms);
        if (count($lines)!==5 || $lines[3]!=='' || !preg_match('~\A<b>(.+)</b>\z~us',$title,$match))
            throw new \UnexpectedValueException();
        $cells=[];
        foreach (array_slice($lines,0,3) as $i=>$line) {
            $pair=explode(': ',$line,2);
            if (count($pair)!==2) throw new \UnexpectedValueException();
            [$label,$value]=$pair;
            $label=marked($label);
            if ($i<2) $cells[]=Layout\row($label,bold(content(Layout\quantity($value))),true);
            elseif ($timed) $cells[]=[Layout\deadline($value),Layout\cell($label)];
            else $cells[]=Layout\row($label,content($value));
        }
        return [Layout\title($stock?marked($match[1]):content($match[1])),
            Layout\facts([$cells[0],$cells[1]]),Layout\facts([$cells[2]]),Layout\line(marked($lines[4]))];
    });
}

/** The caller still owns target recovery, selector registration and ACKs.
 * Only downgrade an explicit content rejection. Never retry an uncertain
 * request or misclassify a missing target or identical edit as bad content. */
function transmit(?array &$rich,string $html,callable $request): mixed {
    if ($rich!==null) {
        $response=$request($rich);
        $result=Response\deliveryOutcome($response);
        if ($result['result']!=='rejected' || !in_array($result['code'],[400,404],true) ||
            Response\isEditNoop($response) || Response\editTargetFailure($response)!==null) return $response;
        $rich=null;
    }
    return $request($html);
}

/** Keep the verified value literal in both types of service receipt. */
function subjectText(array $quote,bool $plain=false): string {
    $login=$quote['remark']??'';
    if (($quote['order_id']??0)<=0 || $login==='') return '';
    $value=$plain?$login:'<code>'.htmlspecialchars($login,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</code>';
    return \AchBot\Telegram\Presentation\CatalogOffsets::appendLiteral(\achbotMessage('customer_views.login'),' '.$value);
}

function subject(array $quote): array {
    return ($quote['order_id']??0)>0 && ($quote['remark']??'')!==''
        ?[Layout\row(new RichLabel(\achbotMessage('customer_views.login')),(string)$quote['remark'],true)]:[];
}
function unitComparison(array $values): array {
    // Telegram keeps physical cell order when document RTL is disabled.
    $head=[];
    if (isset($values['days'])) $head['days']=\achbotMessage('payment.discounts.units_days');
    if (isset($values['volume'])) $head['volume']=\achbotMessage('payment.discounts.units_volume');
    $rows=[array_map(static fn($label)=>R\cell(Layout\persian(new RichLabel($label)),true),
        [...array_values($head),\achbotMessage('payment.discounts.units_item')])];
    $labels=['base'=>\achbotMessage('payment.discounts.units_base'),
        'gift'=>\achbotMessage('payment.discounts.units_gift'),'final'=>\achbotMessage('payment.discounts.units_final')];
    foreach ($labels as $key=>$label) {
        $row=[];
        foreach ($head as $field=>$_) {
            $value=Layout\quantity($values[$field][$key]);
            $row[]=Layout\cell($key==='final'?bold($value):$value,true);
        }
        $row[]=Layout\cell(new RichLabel($label));
        $rows[]=$row;
    }
    return Layout\facts($rows);
}

function methodOffers(array $methods): array {
    if (!$methods) throw new \UnexpectedValueException();
    $heading=Layout\line(content(\achbotMessage('payment.discounts.method_offer_heading')));
    $rows=[];$groups=[];
    foreach ($methods as [$method,$amount,$tail,$savings,$comparison]) {
        if ($comparison) {
            $key=json_encode($comparison,JSON_THROW_ON_ERROR);
            $groups[$key]['labels'][]=new RichLabel($method);
            $groups[$key]['values']=$comparison;
        }
        $value=[bold(content(Layout\quantity($amount)))];
        if ($tail!=='') $value[]=content($tail);
        foreach ($savings as $line) {
            [$label,$amountSaved]=pair($line);
            array_push($value,"\n",$label,': ',content(Layout\quantity($amountSaved)));
        }
        $rows[]=Layout\row(new RichLabel($method),$value,$tail==='' && !$savings);
    }
    $blocks=[];
    foreach ($groups as $group) {
        $blocks[]=Layout\compactRows(array_map(Layout\lineCell(...),$group['labels']));
        $blocks[]=unitComparison($group['values']);
    }
    return [...$blocks,$heading,Layout\facts($rows)];
}

function order(string $title,array $quote,array $context,string $plan,string $quantity,string $units,
    array $offers,array $prices,?array $methods,string $description,string $prompt,array $comparison): ?array {
    return document(static function() use($title,$quote,$context,$plan,$quantity,$units,$offers,$prices,$methods,$description,$prompt,$comparison) {
        $cells=[...subject($quote),...array_map(__NAMESPACE__.'\\fact',$context),fact($plan)];
        if ($quantity!=='') $cells[]=fact($quantity,numeric:true);
        if (!$comparison) array_push($cells,...units($units));
        $blocks=[Layout\title(marked($title)),Layout\facts($cells)];
        if ($comparison) $blocks[]=unitComparison($comparison);
        foreach ($offers as $offer) $blocks[]=Layout\line(marked($offer));
        if ($description!=='') $blocks[]=description($description);
        $money=[];
        foreach ($prices as $i=>$line) {
            if ($methods!==null && $i===array_key_last($prices)) break;
            $money[]=fact($line,$methods===null && $i===array_key_last($prices),true);
        }
        if ($money) $blocks[]=Layout\facts($money);
        if ($methods!==null) {
            array_push($blocks,...methodOffers($methods));
        }
        $blocks[]=Layout\line(marked($prompt));
        return $blocks;
    });
}

/** Physical order is the same as the original inert keyboard rows. */
function availability(string $title,array $headers,array $plans,string $unit,string $note=''): ?array {
    return document(static function() use($title,$headers,$plans,$unit,$note) {
        $head=[];
        foreach ($headers as $i=>$label)
            $head[]=R\cell(Layout\persian(new RichLabel($label)),true,$i===0?'center':'right');
        $rows=[$head];
        foreach ($plans as $plan) {
            $rows[]=[
                Layout\cell(Layout\quantity($plan['capacity'].$unit),true),
                Layout\cell(Authored::rich($plan['title'],Authored::get('plan',(int)$plan['id']))),
                Layout\cell(Authored::rich($plan['server_title'],Authored::get('server',(int)$plan['server_id']))),
            ];
        }
        $blocks=[Layout\title(new RichLabel($title)),Layout\facts($rows)];
        if ($note!=='') $blocks[]=Layout\line(new RichLabel($note));
        return $blocks;
    });
}

/** The plain renewal/add-on route has distinct wording, including the
 * free confirmation. Add only authorized facts from its checked draft. */
function simple(array $view,string $header,string $prompt,string $units): ?array {
    return document(static function() use($view,$header,$prompt,$units) {
        $q=$view['quote'];$blocks=[];$cells=subject($q);
        if (!$cells) {
            $plan=$view['plan'];
            $cells[]=Layout\row(new RichLabel(\achbotMessage('legacy_buttons.plan_name')),
                \AchBot\Telegram\Presentation\Authored::rich($plan['title'],
                    \AchBot\Telegram\Presentation\Authored::get('plan',(int)$plan['id'])));
        }
        array_push($cells,...units($units));
        if ($header!=='') {
            if (!preg_match('~\A<b>([^<]+)</b>\n([^:]+): (.+)\z~u',$header,$m))
                throw new \UnexpectedValueException();
            $blocks[]=Layout\title(marked($m[1]));
            $cells[]=Layout\row(marked($m[2]),bold(content(Layout\quantity($m[3]))),true);
        }
        $blocks[]=Layout\facts($cells);
        if ($prompt!=='') $blocks[]=Layout\line(marked($prompt));
        return $blocks;
    });
}
