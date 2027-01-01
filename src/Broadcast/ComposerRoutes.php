<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/WorkingDraft.php';
require_once __DIR__.'/../Finance/TrialOfferLabels.php';
require_once __DIR__.'/CampaignStageRoutes.php';
require_once __DIR__.'/ManagementRoutes.php';
require_once __DIR__.'/../Finance/CustomerGroupEditor.php';
require_once __DIR__.'/../Finance/Routes/CustomerGroups.php';
require_once __DIR__.'/../Purchase/Core.php';
use AchBot\Presentation\AdminRich as Rich;
use AchBot\Telegram\Presentation\Authored;

function achbotBroadcastWorkingSession(array $draft,?array $saved=null,?array $origin=null): array {
    return ['broadcast_session'=>true,'screen'=>'home','token'=>bin2hex(random_bytes(8)),
        'broadcast_origin'=>$origin]+achbotPromotionWorkingState($draft,$saved);
}
function achbotBroadcastWorkingRow(array $e,string $label,string $action): array {
    return achbotBroadcastCleanupButton(achbotPromotionEditorLabel($label,64),'broadcastW_'.$e['token'].'_'.$action);
}
function achbotBroadcastWorkingPurpose(?string $purpose): string {
    return achbotMessage(match($purpose){'marketing'=>'broadcast.auto.purpose_marketing_label',
        'service'=>'broadcast.auto.purpose_service_label',default=>'broadcast.auto.unset'});
}
function achbotBroadcastWorkingMode(?array $c): string {
    return $c===null?achbotMessage('broadcast.auto.immediate'):achbotAutomationModeLabel($c);
}
function achbotBroadcastWorkingAudience(array $snapshot): string|array {
    return $snapshot['kind']==='segment'?achbotAudienceRichReference('segments',(int)$snapshot['id'],$snapshot['title']):
        achbotBroadcastAudienceLabel($snapshot);
}
function achbotBroadcastWorkingGroup(mysqli $db,?string $group,int $now): string|array {
    if ($group==='campaign') return achbotMessage('payment.campaigns.stage_live_audience');
    if ($group===null) return achbotMessage('broadcast.auto.unset');
    $snapshot=achbotBroadcastSnapshot($db,$group,$now);
    return $snapshot===null?achbotMessage('broadcast.auto.audience_unavailable').(str_starts_with($group,'seg_')?' — #'.substr($group,4):''):achbotBroadcastWorkingAudience($snapshot);
}
function achbotBroadcastWorkingTitle(array $d): string {
    return $d['title']!==''?$d['title']:achbotMessage('payment.promotions.draft_untitled');
}
function achbotBroadcastWorkingScheduleBlocks(?array $c): array {
    if ($c===null) return [];
    $facts=[[achbotMessage('admin_rich.broadcast_start'),$c['start_at']===0?
        achbotMessage($c['mode']==='condition'?'broadcast.composer.start_activation':'broadcast.auto.unset'):Rich\dateTime(achbotAutomationDate($c['start_at']))]];
    if ($c['mode']==='condition') $facts[]=[achbotMessage('admin_rich.broadcast_cooldown'),
        $c['cooldown_seconds']===0?achbotMessage('broadcast.auto.episode'):achbotAutomationDuration($c['cooldown_seconds'])];
    else {
        if ($c['period_seconds']>0) $facts[]=[achbotMessage('admin_rich.broadcast_period'),achbotAutomationDuration($c['period_seconds'])];
        $facts[]=[achbotMessage('admin_rich.broadcast_grace'),achbotAutomationGrace($c['grace_seconds'])];
    }
    return [Rich\facts($facts,'right')];
}
function achbotBroadcastWorkingPlans(mysqli $db): array {
    $plans=[];
    foreach (achbotSaleablePlans($db) as $p) $plans[(int)$p['id']]=$p;
    return $plans;
}
/** Keep managed labels, actual actions and literal destinations distinct.
 * Short comparisons share a table; destinations never compete for column width.
 * Move editor selectors into the complete table only. On overflow leave
 * every selector on the last page's keyboard, never on passive pages. */
function achbotBroadcastWorkingButtonPages(mysqli $db,array $buttons,int $now,array $frame,?int $send=null,
        array &$selectors=[]): array {
    if (!$buttons) return [[]];
    $number=achbotMessage('fsdisplay.cta_number');
    $text=achbotMessage('fsdisplay.cta_text');
    $action=achbotMessage('fsdisplay.cta_action');
    $rows=$details=$sections=[];$plans=null;
    foreach ($buttons as $index=>$button) {
        $position=$index+1;
        $kind=$button['kind'];
        $label=Authored::rich($button['text'],$button['emoji']??[]);
        $target=match($kind) {
            'trial'=>achbotMessage(isset($button['offer_id'])?'fsdisplay.cta_group':'broadcast.cta.trial_public'),
            'plan'=>achbotMessage('broadcast.cta.plan'),
            'buy'=>achbotMessage('fsdisplay.cta_buy'),
            'subs'=>achbotMessage('fsdisplay.cta_subs'),
            'wallet'=>achbotMessage('fsdisplay.cta_wallet'),
            'referral'=>achbotMessage('fsdisplay.cta_referral'),
            'url'=>achbotMessage('fsdisplay.cta_url')
        };
        $entry=$selectors?Rich\itemButton($label,$selectors[$index][0]['callback_data']):$label;
        $rows[]=[$target,$entry,(string)$position];
        $item=achbotMessage('fsdisplay.cta_item',['number'=>$position]);
        $intro=[Rich\heading($item)];
        $facts=Rich\facts([[$text,$label,'right'],[$action,$target,'right']],'right');
        $extra=[];
        if ($kind==='plan') {
            $plans??=achbotBroadcastWorkingPlans($db);
            $p=$plans[$button['plan']]??null;
            if ($p && (int)$p['catid']===$button['category']) {
                $extra[]=Rich\facts([
                    [Rich\label('plan'),Authored::display($p['title'],Authored::get('plan',$button['plan']),'#'.$button['plan'].' — ')],
                    [achbotMessage('fsdisplay.cta_server'),Authored::rich($p['server_title'],Authored::get('server',(int)$p['server_id']))],
                    [Rich\label('category'),Authored::rich($p['category_title'],Authored::get('category',$button['category']))],
                ],'right');
            } else {
                $extra[]=Rich\facts([[Rich\label('plan'),'#'.$button['plan']],[Rich\label('category'),'#'.$button['category']]],'right');
                $extra[]=Rich\catalogParagraph(achbotMessage('fsdisplay.cta_unavailable'));
            }
        } elseif ($kind==='trial' && isset($button['offer_id'])) {
            foreach (achbotCampaignTrialReview($db,$button,$now,$send) as $line) $extra[]=Rich\catalogParagraph($line);
        }
        $items=[['intro'=>[],'blocks'=>[$facts,...$extra]]];
        if ($extra) array_push($details,...$intro,...$extra);
        if ($kind==='url') {
            $link=achbotMessage('fsdisplay.cta_link');
            $items[]=['intro'=>[Rich\heading($link)],'lines'=>[$button['url']]];
            $details[]=Rich\table([achbotCompose($link,' — ',$item)],[[$button['url']]],['left']);
        }
        $sections[]=['intro'=>$intro,'items'=>$items];
    }
    $overview=count($rows)===1 && !$selectors?[$facts]:
        [Rich\table([$action,$text,$number],$rows,['right',$selectors?'center':'right','center'])];
    $preview=[...$overview,...$details];
    if (Rich\fits(...Rich\cost([...$frame,...$preview]))) {
        $selectors=[];
        return [$preview];
    }

    // Oversized sets use per-item facts with their own repeated context.
    // The final approval and all of its notices still need their full budget.
    return Rich\textPages($sections,[...$frame,Rich\pageIndicatorReserve()]);
}

/** Send passive continuation pages first. Only the last page may carry
 * controls, and only after every preceding page was acknowledged privately. */
function achbotBroadcastWorkingAttachButtons(mysqli $db,array $buttons,int $now,array &$body,?int $send=null,
        ?int $position=null,array &$selectors=[]): array {
    if (!$buttons) return [];
    $blocks=&$body['blocks'];
    $pages=achbotBroadcastWorkingButtonPages($db,$buttons,$now,$blocks,$send,$selectors);
    $total=count($pages);
    $earlier=[];
    foreach ($pages as $index=>$page) {
        if ($total>1) array_unshift($page,Rich\catalogParagraph(achbotMessage('phone_admin.page',['page'=>$index+1,'pages'=>$total])));
        if ($index+1<$total) $earlier[]=Rich\document([$blocks[0],...$page]);
        else array_splice($blocks,$position??count($blocks),0,$page);
    }
    return $earlier;
}
/** A condition start and a repeat anchor are not a promised send time. */
function achbotBroadcastWorkingSendTime(array $d): ?int {
    $c=$d['schedule'];
    return $c!==null && $c['mode']==='schedule' && $c['period_seconds']===0 && $c['start_at']>0?$c['start_at']:null;
}
function achbotBroadcastWorkingSendPages(array $pages,int $actor,?int $replyTo=null): void {
    foreach ($pages as $page) {
        $result=sendMessage($page,null,'HTML',$actor,$replyTo);
        if (\AchBot\Telegram\Conversation\acknowledgedMessage($result,$actor)===null)
            throw new DomainException('broadcast_preview_content_unconfirmed');
    }
}
function achbotBroadcastWorkingContentLabel(string $type): string {
    return $type==='draft'?achbotMessage('broadcast.auto.content_missing'):
        achbotMessage('fsdisplay.composer_input',['type'=>achbotMessage('broadcast.composer.type_'.$type)]);
}
function achbotBroadcastWorkingSelection(string|array $current,string|array|null $proposed): array {
    $label=achbotMessage('fsdisplay.composer_current');
    return $proposed===null?Rich\paragraph(Rich\joinText(' — ',[$label,$current])):
        Rich\facts([[$label,$current],[achbotMessage('fsdisplay.composer_proposed'),$proposed]],'right');
}
function achbotBroadcastWorkingDurationLabel(string $field): string {
    return achbotMessage(match($field) {
        'period'=>'broadcast.auto.period','grace'=>'admin_rich.broadcast_grace','cooldown'=>'broadcast.auto.cooldown',
        'track'=>'fsdisplay.composer_track','attribute'=>'fsdisplay.composer_attribute',
    });
}
function achbotBroadcastWorkingDurationPrompt(array $e): string {
    return achbotMessage('fsdisplay.stage_duration',[
        'field'=>achbotBroadcastWorkingDurationLabel($e['duration']),
        'unit'=>achbotMessage('broadcast.composer.unit_'.$e['unit'])]);
}
function achbotBroadcastWorkingSummary(mysqli $db,array $d,int $now,?array $facts=null,?string $modeLabel=null): array {
    $job=achbotBroadcastWorkingJob($d);$rows=[
        [achbotMessage('broadcast.composer.title'),Authored::rich(achbotBroadcastWorkingTitle($d),$d['title_emoji']??[])],
        [Rich\label('audience'),$facts===null?achbotBroadcastWorkingGroup($db,$d['group'],$now):achbotBroadcastWorkingAudience($facts['snapshot'])],
        [achbotMessage('broadcast.composer.purpose'),achbotBroadcastWorkingPurpose($d['purpose'])],
        [achbotMessage('admin_rich.broadcast_mode'),$modeLabel??(!empty($d['copy_schedule_unknown'])?achbotMessage('broadcast.auto.unset'):achbotBroadcastWorkingMode($d['schedule']))],
        [achbotMessage('broadcast.composer.content'),achbotBroadcastWorkingContentLabel($job['type'])]
    ];
    if ($facts!==null) $rows[]=[achbotMessage('admin_rich.broadcast_eligible'),number_format($facts['count'])];
    $blocks=[Rich\facts($rows,'right'),...achbotBroadcastWorkingScheduleBlocks($d['schedule'])];
    foreach (achbotPromotionCopyReviewLines($d,$now) as $line) $blocks[]=Rich\paragraph($line);
    if (!empty($d['copy_schedule_unknown'])) $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.composer.schedule_required'));
    if ($job['type']!=='draft') {
        $blocks[]=Rich\paragraph(achbotBroadcastButtonSummary($job));
    }
    if ($d['purpose']==='marketing' && !in_array($job['type'],['draft','forwardall'],true)) {
        $w=achbotAdWindows($job);
        $blocks[]=Rich\paragraph($w===null?achbotMessage('broadcast.auto.tracking_off'):achbotMessage('broadcast.auto.tracking_on',[
            'track'=>achbotAutomationDuration($w['track']),'attribute'=>achbotAutomationDuration($w['attribute'])]));
        if ($w!==null&&!achbotBroadcastHasPurchaseButton($job)) $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.cta.tracking_without_buy'));
    } elseif ($job['type']==='forwardall') $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.auto.forward_unmeasurable'));
    if ($d['id']!==null && $facts===null) $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.auto.future_edit_note'));
    return $blocks;
}
function achbotBroadcastWorkingButtonPositions(array $draft): array {
    $layout=achbotBroadcastButtonRows(achbotBroadcastWorkingJob($draft));$flat=[];$positions=[];
    foreach ($layout as $r=>$row) foreach ($row as $c=>$button) {$flat[]=$button;$positions[]=[$r,$c];}
    return [$layout,$flat,$positions];
}
function achbotBroadcastWorkingButtonCommit(array &$e): void {
    [$layout,$buttons,$pos]=achbotBroadcastWorkingButtonPositions($e['draft']);
    $f=$e['button_form'];$index=$f['index'];$button=$f['button'];
    if ($index===count($buttons)) $layout[]=[$button];
    elseif (isset($pos[$index])) {[$r,$c]=$pos[$index];$layout[$r][$c]=$button;}
    else throw new DomainException('broadcast_draft_stale');
    achbotBroadcastButtonDefinition(achbotBroadcastSnapshotJson($layout));
    if (isset($e['campaign_stage']['conditions'],$button['offer_id'],$button['offer_round'])) {
        require_once __DIR__.'/CampaignStages.php';
        $first=!achbotCampaignTrialDestinations(['message'=>$e['draft']]);
        if ($first || isset($buttons[$index]))
            achbotCampaignTrialRetarget($e['campaign_stage']['conditions'],$first?null:$buttons[$index],$button);
    }
    $e['draft']['buttons']=$layout;$e['screen']='buttons';$e['button_page']=intdiv($index,6);
    unset($e['button_form'],$e['picker']);
}
function achbotBroadcastWorkingButtonNext(array &$e): void {
    $b=$e['button_form']['button'];
    if ($b['kind']==='url' && !isset($b['url'])) $e['screen']='button_url';
    elseif ($b['kind']==='plan' && !isset($b['plan'])) {
        $e['screen']='button_plans';$e['picker']=['after'=>0,'query'=>'','history'=>[]];
    } elseif ($b['kind']==='trial' && !array_key_exists('offer_selected',$e['button_form'])) {
        $e['screen']='button_trial';$e['trial_page']=0;
    } elseif (trim($b['text'])==='') $e['screen']='button_label';
    else achbotBroadcastWorkingButtonCommit($e);
}
function achbotBroadcastWorkingDurations(): array {
    return ['minute'=>60,'hour'=>3600,'day'=>86400,'week'=>604800];
}
function achbotBroadcastWorkingDurationValue(string $field,string $unit,string $text): int {
    $scale=achbotBroadcastWorkingDurations()[$unit]??throw new DomainException('automation_minutes');
    $n=filter_var(\AchBot\Presentation\Text\decimalDigits(trim($text)),FILTER_VALIDATE_INT,[
        'options'=>['min_range'=>in_array($field,['grace','cooldown'],true)?0:1,'max_range'=>intdiv(PHP_INT_MAX,$scale)]]);
    if ($n===false) throw new DomainException('automation_minutes');
    return $n*$scale;
}
function achbotBroadcastWorkingDurationSet(array &$e,int $value): void {
    $field=$e['duration'];
    if (in_array($field,['track','attribute'],true))
        $e['draft'][$field==='track'?'tracking':'attribution']=$value;
    else $e['draft']['schedule'][match($field){'period'=>'period_seconds','grace'=>'grace_seconds','cooldown'=>'cooldown_seconds'}]=$value;
    $e['screen']=in_array($field,['track','attribute'],true)?'tracking':'schedule';
    unset($e['duration'],$e['unit']);
}
function achbotBroadcastWorkingSelectMode(array &$d,string $mode): void {
    unset($d['copy_schedule_unknown']);
    if ($mode!=='condition') unset($d['schedule_start_on_activation']);
    if ($mode==='now') {
        if ($d['id']!==null) throw new DomainException('automation_edit_requires_schedule');
        $d['schedule']=null;return;
    }
    $old=$d['schedule'];$condition=$mode==='condition';
    $d['schedule']=['mode'=>$condition?'condition':'schedule','start_at'=>$old['start_at']??0,
        'period_seconds'=>$mode==='repeat'?(($old['period_seconds']??0)>0?$old['period_seconds']:86400):0,
        'grace_seconds'=>$condition?0:(($old['mode']??null)==='schedule'?$old['grace_seconds']:300),
        'cooldown_seconds'=>$condition?($old['cooldown_seconds']??0):0];
}
function achbotBroadcastWorkingInputScreen(string $screen): bool {
    return in_array($screen,['title','content_input','audience_search','date','duration_input',
        'button_label','button_url','button_plan_search','button_trial'],true);
}
function achbotBroadcastWorkingView(mysqli $db,array $e,int $now): array {
    if (isset($e['campaign_parent']) && ($view=achbotCampaignStageComposerView($db,$e,$now))!==null) return $view;
    $d=$e['draft'];$screen=$e['screen'];$rows=[];$blocks=[];$title='';$visible=[];$selectors=[];
    if ($d['title']!=='' && in_array($screen,['content','content_input','duration','duration_input','date','buttons','button_item','tracking'],true))
        $blocks[]=Rich\paragraph(Authored::display($d['title'],$d['title_emoji']??[],achbotMessage('broadcast.composer.title').' — '));
    $add=static function(string $label,string $action) use($e,&$rows):void {$rows[]=achbotBroadcastWorkingRow($e,$label,$action);};
    $msg=static function(string $key) use($add):void {$add(achbotMessage('broadcast.composer.'.$key),$key);};
    if ($screen==='home') {
        $title=achbotMessage($d['id']===null?'broadcast.auto.new_send':'broadcast.auto.edit_future');
        $blocks=achbotBroadcastWorkingSummary($db,$d,$now);
        $msg('title');$msg('content');$msg('audience');$msg('purpose');$msg('schedule');
        if ($d['purpose']==='marketing' && !in_array($d['content']['type'],['draft','forwardall'],true))
            $add(achbotMessage('broadcast.auto.tracking_menu'),'tracking');
        $add(achbotMessage('broadcast.auto.preview'),'preview');
        $add(achbotMessage('payment.customer_groups.save_draft'),'save');
    } elseif ($screen==='title') {
        $title=achbotMessage('broadcast.composer.title');
        $blocks[] = Rich\catalogParagraph(achbotMessage('broadcast.composer.title_prompt'));
        if ($d['title']!=='') $blocks[]=Rich\paragraph(\AchBot\Telegram\Presentation\Authored::rich($d['title'],$d['title_emoji']??[]));
    } elseif ($screen==='content') {
        $title=achbotMessage('broadcast.composer.content');
        $job=achbotBroadcastWorkingJob($d);
        $blocks[]=Rich\catalogParagraph(achbotBroadcastWorkingContentLabel($job['type']));
        if ($job['type']!=='draft') $blocks[]=Rich\catalogParagraph(achbotMessage('fsdisplay.composer_next'));
        $add(achbotMessage('broadcast.auto.edit_content'),'content_input');
        if (!in_array($job['type'],['draft','forwardall'],true)) $add(achbotMessage('broadcast.cta.menu'),'buttons');
        if (achbotBroadcastCopyAvailable($job)) {
            $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.cta.forward_copy_hint'));
            $add(achbotMessage('broadcast.cta.copy'),'copy');
        }
    } elseif ($screen==='content_input') {
        $title=achbotMessage('broadcast.composer.content');
        $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.composer.content_prompt'));
    } elseif ($screen==='audience') {
        $title=achbotMessage('broadcast.composer.audience');$f=$e['picker'];$selected=$e['choice']??$d['group'];
        $blocks[]=achbotBroadcastWorkingSelection(achbotBroadcastWorkingGroup($db,$d['group'],$now),
            $selected!==$d['group']?achbotBroadcastWorkingGroup($db,$selected,$now):null);
        if (isset($e['campaign_parent']) && $f['after']===0 && $f['query']==='')
            $add(($selected==='campaign'?'✅ ':'').achbotMessage('payment.campaigns.stage_live_audience'),'pick_campaign');
        if ($f['after']===0 && $f['query']==='') foreach (['all','has','none','agents'] as $g)
            $add(($selected===$g?'✅ ':'').groupFa($g),'pick_'.$g);
        $items=achbotPromoGuideList($db,'segments',$f['after'],$f['query'],null);
        $more=count($items)>20;if ($more) array_pop($items);
        foreach ($items as $item) $add(($selected==='seg_'.$item['id']?'✅ ':'').$item['label'],'pick_seg_'.$item['id']);
        if ($f['history']) $add(achbotMessage('payment.customer_groups.previous_page'),'previous_page');
        if ($more) $add(achbotMessage('payment.promotions.next'),'page_'.end($items)['id']);
        $add(achbotMessage('payment.customer_groups.search'),'audience_search');
        if ($f['query']!=='') $add(achbotMessage('payment.promotions.search_reset'),'reset_search');
        if ($selected!==null) $add(achbotMessage('broadcast.auto.confirm_transition'),'audience_confirm');
    } elseif (in_array($screen,['audience_search','button_plan_search'],true)) {
        $title=achbotMessage('payment.customer_groups.search');$blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.composer.search_prompt'));
    } elseif ($screen==='purpose') {
        $title=achbotMessage('broadcast.composer.purpose');
        $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.composer.purpose_help'));
        $choice=$e['choice']??$d['purpose'];
        if ($choice!==$d['purpose']) $blocks[]=achbotBroadcastWorkingSelection(
            achbotBroadcastWorkingPurpose($d['purpose']),achbotBroadcastWorkingPurpose($choice));
        foreach (['marketing','service'] as $p) $add(($choice===$p?'✅ ':'').achbotBroadcastWorkingPurpose($p),'pick_'.$p);
        if ($choice==='service' && $d['tracking']!==null) $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.auto.confirm_service_switch'));
        $add(achbotMessage('broadcast.auto.confirm_transition'),'purpose_confirm');
    } elseif ($screen==='schedule') {
        $title=achbotMessage('broadcast.composer.schedule');$c=$d['schedule'];
        $blocks[]=Rich\paragraph(!empty($d['copy_schedule_unknown'])?achbotMessage('broadcast.composer.schedule_required'):achbotBroadcastWorkingMode($c));
        array_push($blocks,...achbotBroadcastWorkingScheduleBlocks($c));
        $add(achbotMessage('broadcast.composer.choose_mode'),'mode');
        if ($c!==null) {
            $add(achbotMessage('broadcast.auto.date'),'date');
            if ($c['mode']==='condition') {
                $add(achbotMessage('broadcast.composer.start_activation'),'start_now');
                $add(achbotMessage('broadcast.auto.cooldown'),'duration_cooldown');
                $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.composer.condition_help'));
            } else {
                if ($c['period_seconds']>0) $add(achbotMessage('broadcast.auto.period'),'duration_period');
                $add(achbotMessage('broadcast.auto.grace'),'duration_grace');
                $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.composer.schedule_help'));
            }
        }
    } elseif ($screen==='mode') {
        $title=achbotMessage('broadcast.composer.choose_mode');
        $c=$d['schedule'];
        $current=!empty($d['copy_schedule_unknown'])?null:($c===null?'now':($c['mode']==='condition'?'condition':($c['period_seconds']>0?'repeat':'once')));
        $selected=$e['choice']??$current;
        $modes=['now'=>'immediate','once'=>'once','repeat'=>'repeat','condition'=>'condition'];
        if ($selected!==$current) $blocks[]=achbotBroadcastWorkingSelection(
            $current===null?achbotMessage('broadcast.auto.unset'):achbotBroadcastWorkingMode($c),
            achbotMessage('broadcast.auto.'.$modes[$selected]));
        foreach ($modes as $choice=>$label) {
            if ($d['id']!==null && $choice==='now') continue;
            $add(($choice===$selected?'✅ ':'').achbotMessage('broadcast.auto.'.$label),'pick_'.$choice);
        }
        $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.composer.mode_help'));
        $add(achbotMessage('broadcast.auto.confirm_transition'),'mode_confirm');
    } elseif ($screen==='date') {
        $title=achbotMessage('broadcast.auto.date');$blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.auto.date_prompt'));
    } elseif ($screen==='tracking') {
        $title=achbotMessage('broadcast.auto.tracking_menu');
        $w=achbotAdWindows(achbotBroadcastWorkingJob($d));
        $blocks[]=Rich\paragraph($w===null?achbotMessage('broadcast.auto.tracking_off'):achbotMessage('broadcast.auto.tracking_on',[
            'track'=>achbotAutomationDuration($w['track']),'attribute'=>achbotAutomationDuration($w['attribute'])]));
        $add(achbotMessage($w===null?'broadcast.auto.enable_tracking':'broadcast.auto.disable_tracking'),'toggle_tracking');
        if ($w!==null) {
            if (!achbotBroadcastHasPurchaseButton(achbotBroadcastWorkingJob($d))) $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.cta.tracking_without_buy'));
            $add(achbotMessage('broadcast.auto.track_window'),'duration_track');$add(achbotMessage('broadcast.auto.attribute_window'),'duration_attribute');
        }
    } elseif ($screen==='duration') {
        $title=achbotBroadcastWorkingDurationLabel($e['duration']);
        foreach (achbotBroadcastWorkingDurations() as $unit=>$seconds) $add(achbotMessage('broadcast.composer.unit_'.$unit),'unit_'.$unit);
        if (in_array($e['duration'],['grace','cooldown'],true)) {
            $blocks[]=Rich\paragraph('0 — '.($e['duration']==='grace'?achbotAutomationGrace(0):achbotMessage('broadcast.auto.episode')));
            $add(achbotMessage('broadcast.auto.no_interval'),'duration_zero');
        }
    } elseif ($screen==='duration_input') {
        $title=achbotMessage('broadcast.composer.duration');
        $blocks[]=Rich\catalogParagraph(achbotBroadcastWorkingDurationPrompt($e));
    } elseif ($screen==='buttons') {
        $title=achbotMessage('broadcast.cta.menu');[, $buttons]=achbotBroadcastWorkingButtonPositions($d);
        $page=$e['button_page']??0;$visible=array_slice($buttons,$page*6,6,true);
        $blocks[]=Rich\paragraph(achbotBroadcastButtonSummary(achbotBroadcastWorkingJob($d)));
        foreach ($visible as $i=>$button) {
            $selectors[$i]=achbotBroadcastWorkingRow($e,'#'.($i+1).' — '.$button['text'],'button_'.$i);
        }
        if ($page>0) $add(achbotMessage('purchase.catalogue.previous_page'),'button_page_'.($page-1));
        if (($page+1)*6<count($buttons)) $add(achbotMessage('purchase.catalogue.next_page'),'button_page_'.($page+1));
        $add(achbotMessage('broadcast.cta.add'),'button_add');
        $add(achbotMessage('broadcast.cta.default'),'button_default');
        $add(achbotMessage('broadcast.cta.remove_all'),'button_none');
    } elseif ($screen==='button_item') {
        $title=achbotMessage('broadcast.cta.menu');[, $buttons]=achbotBroadcastWorkingButtonPositions($d);$i=$e['button_form']['index'];
        $title=achbotCompose($title,' — ',achbotMessage('fsdisplay.cta_item',['number'=>$i+1]));
        $visible=[$i=>$buttons[$i]];
        $add(achbotMessage('broadcast.cta.edit_text'),'button_edit_label');$add(achbotMessage('broadcast.cta.edit_action'),'button_kind');
        if ($buttons[$i]['kind']==='url') $add(achbotMessage('broadcast.cta.edit_link'),'button_edit_url');
        if ($buttons[$i]['kind']==='plan') $add(achbotMessage('broadcast.cta.plan'),'button_edit_plan');
        if ($i>0) $add(achbotMessage('broadcast.cta.up'),'button_up');
        if ($i+1<count($buttons)) $add(achbotMessage('broadcast.cta.down'),'button_down');
        $add(achbotMessage('labels.delete'),'button_remove');
    } elseif ($screen==='button_kind') {
        $title=achbotMessage('broadcast.cta.choose');
        foreach (achbotBroadcastButtonRegistry() as $kind=>$descriptor) $add(achbotMessage($descriptor['label']),'kind_'.$kind);
    } elseif ($screen==='button_label' || $screen==='button_url') {
        $title=achbotMessage($screen==='button_label'?'broadcast.cta.label_prompt':'broadcast.cta.link_prompt');
    } elseif ($screen==='button_trial') {
        $title=achbotMessage('broadcast.cta.trial_offer_prompt');
        $page=$e['trial_page']??0;
        if (!is_int($page) || $page<0 || $page>intdiv(PHP_INT_MAX,20)-1) throw new DomainException('broadcast_draft_stale');
        $offers=achbotTrialPickerItems($db,$page);
        $add(achbotMessage('trial_admin.create'),'trial_create');
        if (!$offers) $blocks[]=Rich\catalogParagraph(achbotMessage('trial_admin.empty'));
        $add(achbotMessage('broadcast.cta.trial_public'),'trial_public');
        foreach (array_slice($offers,0,20) as $offer)
            $add(achbotTrialPickerLabel($offer,$now),'trial_'.$offer['id'].'_'.$offer['current_round']);
        if ($page>0) $add(achbotMessage('payment.customer_groups.previous_page'),'trial_prev');
        if (count($offers)>20) $add(achbotMessage('payment.promotions.next'),'trial_next');
    } elseif ($screen==='button_plans') {
        $title=achbotMessage('broadcast.cta.plan');$f=$e['picker'];$items=[];
        foreach (achbotBroadcastWorkingPlans($db) as $id=>$p) {
            if ($id<=$f['after']) continue;
            $label='#'.$id.' — '.$p['title'].' / '.$p['server_title'].' / '.$p['category_title'];
            if ($f['query']!=='' && mb_stripos($label,$f['query'],0,'UTF-8')===false) continue;
            $items[]=['id'=>$id,'label'=>$label];if (count($items)===21) break;
        }
        $more=count($items)>20;if ($more) array_pop($items);
        foreach ($items as $item) $add($item['label'],'plan_'.$item['id']);
        if (!$items) $blocks[]=Rich\catalogParagraph(achbotMessage('broadcast.auto.empty'));
        if ($f['history']) $add(achbotMessage('payment.customer_groups.previous_page'),'previous_page');
        if ($more) $add(achbotMessage('payment.promotions.next'),'page_'.end($items)['id']);
        $add(achbotMessage('payment.customer_groups.search'),'button_plan_search');
        if ($f['query']!=='') $add(achbotMessage('payment.promotions.search_reset'),'reset_search');
    } else throw new DomainException('broadcast_draft_stale');
    $add(achbotMessage('legacy_buttons.back_button'),'back');
    $body=Rich\document([Rich\heading($title,1),...$blocks]);
    $pages=achbotBroadcastWorkingAttachButtons($db,$visible,$now,$body,achbotBroadcastWorkingSendTime($d),selectors:$selectors);
    return [$body,achbotPromotionKeyboard([...$selectors,...$rows]),$pages];
}
function achbotBroadcastWorkingShow(array $cached,array $e,bool $callback,int $now): void {
    global $connection;
    $e['token']=bin2hex(random_bytes(8));
    $view=achbotBroadcastWorkingView($connection,$e,$now);
    achbotBroadcastWorkingSendPages($view[2]??[],(int)$GLOBALS['from_id']);
    if (!achbotPromotionEditorTransition($cached,$e,null,'broadcastCompose')) throw new DomainException('broadcast_draft_stale');
    achbotPromotionEmit($view,$callback);
}
function achbotBroadcastWorkingExit(array $cached,array $e,bool $save,int $now): void {
    global $connection,$from_id,$admin,$update,$message_id;
    $actor=(int)$from_id;$primary=(int)$admin;$origin=$e['broadcast_origin']??null;
    if (!$save && isset($e['return_draft'])) {
        if (isset($e['return_draft']['general_page'])) {
            achbotPromotionGeneralDraftsShow($cached,$e['return_draft']['general_page']);return;
        }
        $browser=achbotGroupDraftListState($connection,$actor,$primary,$e['return_draft']);
        achbotGroupRouteShow($cached,$browser,true,$now);return;
    }
    if ($save) {
        $scope=($e['draft']['schedule']??null)!==null?'rule':'current';
        $origin=$origin??['kind'=>'admin'];
        if (($origin['list']['kind']??null)!==$scope)
            $origin['list']=['kind'=>$scope,'query'=>'','page'=>0];
        unset($origin['rule'],$origin['dispatch'],$origin['draft_return']);
    }
    [$next,$temp]=achbotBroadcastNavigationDestination($origin,$update);
    if (\AchBot\Telegram\Conversation\transitionEditor($connection,$actor,$cached,$next,$temp,
        static function(mysqli $db) use($actor,$primary,$save,$e):void {
            achbotBroadcastRequireOperationsLocked($db,$actor,$primary);
            if ($save) achbotPromotionWorkingSaveLocked($db,$actor,$primary,$e);
        },$update)===null) throw new DomainException('broadcast_draft_stale');
    if (!$save && isset($e['copy_return'])) {
        $source=$e['copy_return'];
        if ($source['kind']==='rule') achbotAutomationRuleView($connection,$actor,(int)$message_id,$source['id']);
        else achbotBroadcastDispatchDetail($connection,$actor,(int)$message_id,$source['id'],achbotBroadcastDispatchBack($connection,$actor,$source['id']));
        return;
    }
    if (!$save && ($e['draft']['id']??null)!==null) {
        achbotAutomationRuleView($connection,$actor,(int)$message_id,$e['draft']['id']);return;
    }
    if ($save) {
        $page=(int)($origin['list']['page']??0);
        $notice=achbotMessage('payment.customer_groups.draft_saved');
        if (($e['draft']['schedule']??null)!==null)
            achbotAutomationListView($connection,$actor,(int)$message_id,'rule',$page,$notice);
        else achbotBroadcastDispatchList($connection,$actor,(int)$message_id,'current',$page,$notice);
        return;
    }
    achbotBroadcastRootRender($connection,$actor,$primary,(int)$message_id,$origin);
}
function achbotBroadcastWorkingPreviewView(array $cached,array $e,int $now): void {
    global $connection,$from_id,$admin,$message_id;
    achbotBroadcastPreviewResolve($e);
    $actor=(int)$from_id;$facts=achbotBroadcastWorkingPreview($connection,$actor,(int)$admin,$e,$now);
    $e['screen']='preview';$e['token']=bin2hex(random_bytes(8));$e['preview']=$facts['token'];
    $d=$e['draft'];
    $effect=achbotMessage(match(true) {
        $d['id']!==null=>'fsdisplay.composer_edit',
        $d['schedule']===null=>'fsdisplay.composer_now',
        $d['schedule']['mode']==='condition'=>'fsdisplay.composer_condition',
        default=>'fsdisplay.composer_schedule',
    });
    $summary=achbotBroadcastWorkingSummary($connection,$d,$now,$facts);
    $body=Rich\document([Rich\heading(achbotMessage('broadcast.auto.preview_heading'),1),...$summary,
        Rich\catalogParagraph(achbotMessage($d['purpose']==='marketing'?'fsdisplay.composer_marketing':'fsdisplay.composer_service')),
        Rich\catalogParagraph(achbotMessage('broadcast.composer.preview_help')),
        Rich\catalogParagraph($effect)]);
    $identity=achbotBroadcastPresentContent($facts['job'],$actor);
    if ($identity===null) throw new DomainException('broadcast_preview_content_unconfirmed');
    if (($identity['fidelity']??null)!==null)
        $body=Rich\notice($body,achbotMessage($identity['fidelity']==='emoji'?'broadcast.cta.preview_emoji':'broadcast.cta.preview_plain'),false);
    // The comparison is body text. Keep the reviewed Inline palette
    // on the recipient keyboard and explicit author choices on both.
    $display=$d;
    if (isset($e['preview_original']['broadcast'])) $display['buttons']=$e['preview_original']['broadcast'][1];
    [, $buttons]=achbotBroadcastWorkingButtonPositions($display);
    $pages=achbotBroadcastWorkingAttachButtons($connection,$buttons,$now,$body,achbotBroadcastWorkingSendTime($d),count($summary)+1);
    achbotBroadcastWorkingSendPages($pages,$actor,$identity['message_id']);
    $label=$d['id']!==null?'broadcast.auto.apply_future':($d['schedule']===null?'broadcast.composer.send':
        ($d['schedule']['mode']==='condition'?'broadcast.auto.activate':'broadcast.auto.register_schedule'));
    $rows=[achbotBroadcastWorkingRow($e,achbotMessage($label),'confirm'),
        achbotBroadcastWorkingRow($e,achbotMessage('broadcast.routes.refresh_preview'),'preview'),
        achbotBroadcastWorkingRow($e,achbotMessage('broadcast.composer.back_edit'),'back')];
    // Positive content AND summary ACK before the new callback generation is
    // authorized. The shared actor projection lease serializes this read/emit
    // sequence against other callbacks without holding a SQL transaction.
    $mid=achbotBroadcastCleanupEmit($actor,null,$body,$rows,$identity['message_id']);
    if ($mid===null) throw new DomainException('broadcast_preview_content_unconfirmed');
    $e['preview_message']=$mid;
    if (!achbotPromotionEditorTransition($cached,$e,null,'broadcastCompose')) {
        \AchBot\Telegram\Conversation\retireTransientControls($actor,$mid);
        throw new DomainException('broadcast_draft_stale');
    }
    if ((int)$message_id!==$mid) \AchBot\Telegram\Conversation\retireTransientControls($actor,(int)$message_id);
}
function achbotBroadcastWorkingFinal(array $cached,array $e,int $now): void {
    global $connection,$from_id,$admin,$update,$message_id;
    $actor=(int)$from_id;$primary=(int)$admin;$origin=$e['broadcast_origin']??null;$result=null;
    if (!is_string($e['preview']??null) || ($e['preview_message']??null)!==(int)$message_id)
        throw new DomainException('broadcast_preview_stale');
    if (isset($e['return_draft'])) {
        $origin=$origin??['kind'=>'admin'];
        $browser=$e['return_draft'];
        unset($browser['broadcast_origin']['draft_return']);
        $token=bin2hex(random_bytes(8));
        $next='broadcastBrowse';
        $temp=static function() use(&$result,$origin,$browser,$token,$update):string {
            $origin['draft_return']=$result+['token'=>$token,'browser'=>$browser];
            return achbotBroadcastNavigationTemp($origin,(int)$update->update_id,time());
        };
    } else [$next,$temp]=achbotBroadcastNavigationDestination($origin,$update);
    if (\AchBot\Telegram\Conversation\transitionEditor($connection,$actor,$cached,$next,$temp,
        static function(mysqli $db) use($actor,$primary,$e,$now,&$result):void {
            $result=achbotBroadcastWorkingConfirmLocked($db,$actor,$primary,$e,$e['preview'],$now);
        },$update)===null) throw new DomainException('broadcast_preview_stale');
    if ($result['kind']==='rule') achbotAutomationRuleView($connection,$actor,(int)$message_id,$result['id']);
    else achbotBroadcastDispatchDetail($connection,$actor,(int)$message_id,$result['id'],achbotBroadcastDispatchBack($connection,$actor,$result['id']));
}
function achbotBroadcastWorkingBack(array &$e): void {
    $screen=$e['screen'];
    if ($screen==='preview') achbotBroadcastPreviewRestore($e);
    $e['screen']=match($screen) {
        'title','audience','purpose','schedule','content','tracking','preview'=>'home',
        'content_input','buttons'=>'content',
        'audience_search'=>'audience',
        'mode','date'=>'schedule',
        'duration'=>in_array($e['duration'],['track','attribute'],true)?'tracking':'schedule',
        'duration_input'=>'duration',
        'button_plan_search'=>'button_plans',
        'button_item','button_kind','button_label','button_url','button_plans','button_trial'=>'buttons',
        default=>throw new DomainException('broadcast_draft_stale')};
    if ($e['screen']==='home') unset($e['choice'],$e['picker'],$e['preview'],$e['preview_message']);
    if ($e['screen']==='buttons') unset($e['button_form'],$e['picker'],$e['trial_page']);
}
function achbotBroadcastWorkingInput(array &$e,object $message): void {
    $screen=$e['screen'];$text=$message->text??null;
    if ($screen==='content_input') {
        $fields=achbotBroadcastContentFields(achbotBroadcastIncomingPayload($message));
        $e['draft']['content']=$fields;
        if ($fields['type']==='forwardall') $e['draft']['tracking']=$e['draft']['attribution']=null;
        $e['screen']='content';return;
    }
    if (!is_string($text)) throw new DomainException('broadcast_content_invalid');
    if ($screen==='title') {
        $e['draft']['title']=achbotBroadcastTitle($text,$message,$meta);
        unset($e['draft']['title_emoji']);
        if ($meta) $e['draft']['title_emoji']=$meta;
        $e['screen']='home';
    }
    elseif (in_array($screen,['audience_search','button_plan_search'],true)) {
        if (!mb_check_encoding($text,'UTF-8')) throw new DomainException('promotion_search');
        achbotGroupListReset($e['picker'],trim($text));$e['screen']=$screen==='audience_search'?'audience':'button_plans';
    } elseif ($screen==='date') {
        $e['draft']['schedule']['start_at']=achbotAutomationInputValue('date',$text);
        unset($e['draft']['schedule_start_on_activation']);$e['screen']='schedule';
    } elseif ($screen==='duration_input') achbotBroadcastWorkingDurationSet($e,achbotBroadcastWorkingDurationValue($e['duration'],$e['unit'],$text));
    elseif ($screen==='button_label') {
        if (trim($text)==='' || str_contains($text,"\n") || !mb_check_encoding($text,'UTF-8')) throw new DomainException('broadcast_buttons_invalid');
        $e['button_form']['button']['text']=trim($text);
        unset($e['button_form']['button']['emoji']);
        if ($meta=\AchBot\Telegram\Presentation\Authored::capture($message,trim($text))) $e['button_form']['button']['emoji']=$meta;
        achbotBroadcastWorkingButtonNext($e);
    } elseif ($screen==='button_url') {
        if (!achbotBroadcastButtonUrl(trim($text))) throw new DomainException('broadcast_button_url');
        $e['button_form']['button']['url']=trim($text);achbotBroadcastWorkingButtonNext($e);
    } else throw new DomainException('broadcast_draft_stale');
}
function achbotBroadcastWorkingAction(mysqli $db,array &$e,string $action,int $now): void {
    $screen=$e['screen'];$d=&$e['draft'];
    if ($action==='back') {achbotBroadcastWorkingBack($e);return;}
    if ($screen==='home') {
        if (!in_array($action,['title','content','audience','purpose','schedule','tracking'],true)) throw new DomainException('broadcast_draft_stale');
        if ($action==='tracking' && ($d['purpose']!=='marketing'||in_array($d['content']['type'],['draft','forwardall'],true)))
            throw new DomainException('broadcast_draft_stale');
        $e['screen']=$action;unset($e['choice']);
        if ($action==='audience') $e['picker']=['after'=>0,'query'=>'','history'=>[]];
        return;
    }
    if ($screen==='content') {
        if ($action==='content_input') $e['screen']=$action;
        elseif ($action==='buttons' && !in_array($d['content']['type'],['draft','forwardall'],true)) {$e['screen']='buttons';$e['button_page']=0;}
        elseif ($action==='copy' && achbotBroadcastCopyAvailable(achbotBroadcastWorkingJob($d))) {
            $copy=achbotBroadcastCopyCandidate(json_decode($d['content']['copy_origin'],true,32,JSON_THROW_ON_ERROR));
            $d['content']=array_replace($d['content'],['type'=>$copy['kind'],'text'=>$copy['text'],'text_html'=>$copy['html'],'copy_origin'=>'{"mode":"copy"}']);
        } else throw new DomainException('broadcast_draft_stale');
        return;
    }
    if (in_array($screen,['audience','button_plans'],true)) {
        if (achbotGroupListAction($e['picker'],$action)) return;
        if ($action==='reset_search') {achbotGroupListReset($e['picker']);return;}
    }
    if ($screen==='audience') {
        if ($action==='pick_campaign' && isset($e['campaign_parent'])) $e['choice']='campaign';
        elseif (preg_match('/^pick_(all|has|none|agents|seg_[1-9][0-9]*)$/D',$action,$m)) {
            if (!achbotBroadcastSnapshot($db,$m[1],$now)) throw new DomainException('broadcast_group_unavailable');
            $e['choice']=$m[1];
        } elseif ($action==='audience_search') $e['screen']=$action;
        elseif ($action==='audience_confirm') {
            $g=$e['choice']??$d['group'];
            if ($g===null || (!($g==='campaign' && isset($e['campaign_parent'])) && !achbotBroadcastSnapshot($db,$g,$now))) throw new DomainException('broadcast_group_unavailable');
            $d['group']=$g;$e['screen']='home';unset($e['choice'],$e['picker']);
        } else throw new DomainException('broadcast_draft_stale');
        return;
    }
    if ($screen==='purpose') {
        if (preg_match('/^pick_(marketing|service)$/D',$action,$m)) $e['choice']=$m[1];
        elseif ($action==='purpose_confirm') {
            $d['purpose']=$e['choice']??$d['purpose'];
            if ($d['purpose']==='service') $d['tracking']=$d['attribution']=null;
            unset($e['choice']);$e['screen']='home';
        } else throw new DomainException('broadcast_draft_stale');
        return;
    }
    if ($screen==='mode') {
        if (preg_match('/^pick_(now|once|repeat|condition)$/D',$action,$m)) {
            if ($m[1]==='now' && $d['id']!==null) throw new DomainException('automation_edit_requires_schedule');
            $e['choice']=$m[1];
        } elseif ($action==='mode_confirm') {
            if (isset($e['choice'])) achbotBroadcastWorkingSelectMode($d,$e['choice']);
            unset($e['choice']);$e['screen']='schedule';
        } else throw new DomainException('broadcast_draft_stale');
        return;
    }
    if ($screen==='schedule') {
        $c=$d['schedule'];
        if ($action==='mode') {$e['screen']='mode';unset($e['choice']);}
        elseif ($action==='date'&&$c!==null) $e['screen']='date';
        elseif ($action==='start_now'&&($c['mode']??null)==='condition') $d['schedule']['start_at']=0;
        elseif (preg_match('/^duration_(period|grace|cooldown)$/D',$action,$m)&&$c!==null&&
            ($m[1]==='cooldown'?$c['mode']==='condition':($c['mode']==='schedule'&&($m[1]==='grace'||$c['period_seconds']>0)))) {
            $e['duration']=$m[1];$e['screen']='duration';
        } else throw new DomainException('broadcast_draft_stale');
        return;
    }
    if ($screen==='tracking') {
        if ($action==='toggle_tracking') $d['tracking']=$d['attribution']=$d['tracking']===null?604800:null;
        elseif (preg_match('/^duration_(track|attribute)$/D',$action,$m)&&$d['tracking']!==null) {
            $e['duration']=$m[1];$e['screen']='duration';
        } else throw new DomainException('broadcast_draft_stale');
        return;
    }
    if ($screen==='duration') {
        if ($action==='duration_zero' && in_array($e['duration'],['grace','cooldown'],true)) achbotBroadcastWorkingDurationSet($e,0);
        elseif (preg_match('/^unit_(minute|hour|day|week)$/D',$action,$m)) {$e['unit']=$m[1];$e['screen']='duration_input';}
        else throw new DomainException('broadcast_draft_stale');
        return;
    }
    if ($screen==='buttons') {
        [, $buttons]=achbotBroadcastWorkingButtonPositions($d);
        if ($action==='button_add') {$e['button_form']=['index'=>count($buttons),'button'=>['kind'=>'buy','text'=>'']];$e['screen']='button_kind';}
        elseif ($action==='button_default'||$action==='button_none') {$d['buttons']=$action==='button_default'?null:[];$e['button_page']=0;}
        elseif (preg_match('/^button_page_([0-9]+)$/D',$action,$m)) $e['button_page']=min((int)$m[1],max(0,intdiv(count($buttons)-1,6)));
        elseif (preg_match('/^button_([0-9]+)$/D',$action,$m)&&isset($buttons[(int)$m[1]])) {
            $e['button_form']=['index'=>(int)$m[1],'button'=>$buttons[(int)$m[1]]];$e['screen']='button_item';
        } else throw new DomainException('broadcast_draft_stale');
        return;
    }
    if ($screen==='button_item') {
        [$layout,$buttons,$positions]=achbotBroadcastWorkingButtonPositions($d);$i=$e['button_form']['index'];
        if (!isset($buttons[$i])) throw new DomainException('broadcast_draft_stale');
        if ($action==='button_kind') $e['screen']='button_kind';
        elseif ($action==='button_edit_label') $e['screen']='button_label';
        elseif ($action==='button_edit_url' && $buttons[$i]['kind']==='url') $e['screen']='button_url';
        elseif ($action==='button_edit_plan' && $buttons[$i]['kind']==='plan') {
            $e['screen']='button_plans';$e['picker']=['after'=>0,'query'=>'','history'=>[]];
        } elseif ($action==='button_up'||$action==='button_down'||$action==='button_remove') {
            [$r,$c]=$positions[$i];
            if ($action==='button_remove') {
                array_splice($layout[$r],$c,1);if (!$layout[$r]) array_splice($layout,$r,1);
            } else {
                $other=$i+($action==='button_up'?-1:1);
                if (!isset($positions[$other])) throw new DomainException('broadcast_draft_stale');
                [$r2,$c2]=$positions[$other];[$layout[$r][$c],$layout[$r2][$c2]]=[$layout[$r2][$c2],$layout[$r][$c]];
            }
            $d['buttons']=$layout;$e['button_page']=0;$e['screen']='buttons';unset($e['button_form']);
        } else throw new DomainException('broadcast_draft_stale');
        return;
    }
    if ($screen==='button_kind' && preg_match('/^kind_([a-z]+)$/D',$action,$m)&&isset(achbotBroadcastButtonRegistry()[$m[1]])) {
        $text=$e['button_form']['button']['text'];
        if ($m[1]==='trial' && $text==='') $text=achbotMessage('broadcast.cta.trial');
        unset($e['button_form']['offer_selected']);
        $e['button_form']['button']=['kind'=>$m[1],'text'=>$text]+array_intersect_key($e['button_form']['button'],['emoji'=>true]);
        achbotBroadcastWorkingButtonNext($e);return;
    }
    if ($screen==='button_trial') {
        $page=$e['trial_page']??0;
        if (!is_int($page) || $page<0 || $page>intdiv(PHP_INT_MAX,20)-1) throw new DomainException('broadcast_draft_stale');
        $offers=achbotTrialPickerItems($db,$page);
        if ($action==='trial_prev' || $action==='trial_next') {
            if (($action==='trial_prev' && $page===0) || ($action==='trial_next' && count($offers)<=20))
                throw new DomainException('broadcast_draft_stale');
            $e['trial_page']=$page+($action==='trial_next'?1:-1);return;
        }
        if ($action==='trial_public') unset($e['button_form']['button']['offer_id'],$e['button_form']['button']['offer_round']);
        elseif (preg_match('/^trial_([1-9][0-9]*)_([1-9][0-9]*)$/D',$action,$m) &&
            ($index=array_search($m[1],array_map('strval',array_column(array_slice($offers,0,20),'id')),true))!==false &&
            (string)$offers[$index]['current_round']===$m[2]) {
            $e['button_form']['button']['offer_id']=(int)$m[1];
            $e['button_form']['button']['offer_round']=(int)$offers[$index]['current_round'];
        } else throw new DomainException('broadcast_draft_stale');
        $e['button_form']['offer_selected']=true;unset($e['trial_page']);achbotBroadcastWorkingButtonNext($e);return;
    }
    if ($screen==='button_plans') {
        if ($action==='button_plan_search') {$e['screen']=$action;return;}
        if (preg_match('/^plan_([1-9][0-9]*)$/D',$action,$m)) {
            $p=achbotBroadcastWorkingPlans($db)[(int)$m[1]]??null;
            if (!$p) throw new DomainException('broadcast_button_plan');
            $e['button_form']['button']['plan']=(int)$p['id'];$e['button_form']['button']['category']=(int)$p['catid'];
            achbotBroadcastWorkingButtonNext($e);return;
        }
    }
    throw new DomainException('broadcast_draft_stale');
}
/** The new composer intercepts all of its own generations before any
 * legacy draft route. Current saved rules are opened read-only until apply. */
function achbotBroadcastWorkingHandle(mysqli $db,int $actor,int $primary,array $cached,$update): bool {
    $cb=isset($update->callback_query);$action=$update->callback_query->data??null;
    $working=($cached['step']??'')==='broadcastCompose';$entry=$cb&&is_string($action)&&
        ($action==='broadcastStart'||$action==='broadcastAutoDrafts_0'||preg_match('/^broadcastAuto(?:Edit|Copy)_[1-9][0-9]*_[a-f0-9]{32}$/D',$action)||
            preg_match('/^broadcastCopyDispatch_[1-9][0-9]*_[a-f0-9]{24}$/D',$action)||
            preg_match('/^broadcastDraftReturn_[a-f0-9]{16}$/D',$action));
    $own=$cb&&is_string($action)&&str_starts_with($action,'broadcastW_');
    if (!$entry&&!$own&&!$working) return false;
    $frame=\AchBot\Telegram\Conversation\source($update,$actor,$cb);
    $item=$own && preg_match('/^broadcastW_[a-f0-9]{16}_button_[0-9]+$/D',$action)===1;
    if (!$frame || ($cb&&!\AchBot\Telegram\Conversation\verifiedCallback($update,$actor,$frame->message_id,richContent:$item)) ||
        !achbotAdminCanFor($db,$actor,$primary,'operations')) return true;
    $now=time();
    try {
        if ($working) {
            $e=json_decode((string)$cached['temp'],true,512,JSON_THROW_ON_ERROR);
            if (empty($e['broadcast_session'])||!is_string($e['token']??null)) throw new DomainException('broadcast_draft_stale');
            if (!\AchBot\Telegram\Conversation\editorAcceptsUpdate($cached,$actor,$update)) return true;
            if ($cb) {
                if (!$own || !preg_match('/^broadcastW_([a-f0-9]{16})_([a-z0-9_]+)$/D',$action,$m)||!hash_equals($e['token'],$m[1]))
                    throw new DomainException('broadcast_draft_stale');
                $a=$m[2];$screen=$e['screen'];
                if ($screen==='button_trial' && $a==='trial_create') {
                    require_once __DIR__.'/../Finance/Routes/TrialOfferAdministration.php';
                    achbotTrialAdminNested($cached,$e);return true;
                }
                if (isset($e['campaign_parent']) && achbotCampaignStageComposerAction($cached,$e,$a,$now)) return true;
                if ($a==='back' && $screen==='home') {
                    if (achbotPromotionWorkingDirty($e)&&empty($e['exit_confirm'])) {
                        $e['exit_confirm']=true;
                        if (!achbotPromotionEditorTransition($cached,$e,null,'broadcastCompose')) throw new DomainException('broadcast_draft_stale');
                        alert(achbotMessage('payment.customer_groups.unsaved_exit'),true);return true;
                    }
                    achbotBroadcastWorkingExit($cached,$e,false,$now);return true;
                }
                unset($e['exit_confirm']);
                if ($a==='save'&&$screen==='home') {achbotBroadcastWorkingExit($cached,$e,true,$now);return true;}
                if ($a==='preview'&&in_array($screen,['home','preview'],true)) {achbotBroadcastWorkingPreviewView($cached,$e,$now);return true;}
                if ($a==='confirm'&&$screen==='preview') {achbotBroadcastWorkingFinal($cached,$e,$now);return true;}
                $before=achbotPromotionWorkingHash($e['draft']);achbotBroadcastWorkingAction($db,$e,$a,$now);
            } else {
                if (isset($e['campaign_parent']) && in_array($e['screen'],['stage_date','stage_duration'],true)) {
                    if (($frame->text??null)===achbotMessage('legacy_buttons.cancel')) achbotCampaignStageComposerAction($cached,$e,'back',$now);
                    else {achbotCampaignStageComposerInput($e,(string)($frame->text??''));achbotBroadcastWorkingShow($cached,$e,false,$now);}
                    return true;
                }
                if (!achbotBroadcastWorkingInputScreen($e['screen'])) return true;
                if (($frame->text??null)===achbotMessage('legacy_buttons.cancel')) {achbotBroadcastWorkingBack($e);}
                else {unset($e['exit_confirm']);$before=achbotPromotionWorkingHash($e['draft']);achbotBroadcastWorkingInput($e,$frame);}
            }
            if (isset($before)&&!hash_equals($before,achbotPromotionWorkingHash($e['draft']))) {
                $e['working_revision']=bin2hex(random_bytes(16));unset($e['preview'],$e['preview_message']);
            }
            achbotBroadcastWorkingShow($cached,$e,$cb,$now);return true;
        }
        if (!$entry) throw new DomainException('broadcast_draft_stale');
        $origin=achbotBroadcastNavigation($cached);
        if (str_starts_with($action,'broadcastDraftReturn_')) {
            $r=$origin['draft_return']??null;
            if (!is_array($r) || achbotBroadcastDraftReturn($origin,$r['kind']??'',(int)($r['id']??0))!==$action)
                throw new DomainException('broadcast_draft_stale');
            if (isset($r['browser']['general_page'])) {
                achbotPromotionGeneralDraftsShow($cached,$r['browser']['general_page']);return true;
            }
            $browser=achbotGroupDraftListState($db,$actor,$primary,$r['browser']);
            achbotGroupRouteShow($cached,$browser,true,$now);return true;
        }
        unset($origin['draft_return']);
        if ($action==='broadcastAutoDrafts_0') {
            $browser=achbotGroupDraftBrowse(null,'broadcast');$browser['broadcast_origin']=$origin;
            achbotGroupRouteShow($cached,$browser,true,$now);return true;
        }
        $draft=achbotBroadcastWorkingDraft();$copyReturn=null;
        if (preg_match('/^broadcastCopyDispatch_([1-9][0-9]*)_([a-f0-9]{24})$/D',$action,$m)) {
            $id=(int)$m[1];$job=achbotBroadcastDispatchRead($db,$id);
            if (!$job || !hash_equals(achbotBroadcastCopyFingerprint($job),$m[2])) throw new DomainException('broadcast_draft_stale');
            $draft=achbotBroadcastCopyDraft($job);
            $copyReturn=['kind'=>'dispatch','id'=>$id];
        } elseif (preg_match('/^broadcastAutoCopy_([1-9][0-9]*)_([a-f0-9]{32})$/D',$action,$m)) {
            $id=(int)$m[1];$rule=achbotProviderRow($db,'SELECT * FROM broadcast_automations WHERE id=?','i',[$id]);
            if (!$rule || !hash_equals($rule['revision'],$m[2])) throw new DomainException('automation_state_stale');
            $job=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?','i',[(int)$rule['template_job_id']]);
            if (!$job) throw new DomainException('automation_template_unavailable');
            $draft=achbotBroadcastCopyDraft($job,$rule);
            $origin=achbotAutomationRuleOrigin($origin??['kind'=>'admin'],$id,achbotAutomationRuleCursor($origin,$id),$rule['state']);
            $copyReturn=['kind'=>'rule','id'=>$id];
        } elseif (preg_match('/^broadcastAutoEdit_([1-9][0-9]*)_([a-f0-9]{32})$/D',$action,$m)) {
            $rule=achbotProviderRow($db,'SELECT * FROM broadcast_automations WHERE id=?','i',[(int)$m[1]]);
            if (!$rule||!hash_equals($rule['revision'],$m[2])) throw new DomainException('automation_state_stale');
            $job=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?','i',[(int)$rule['template_job_id']]);
            $id=(int)$m[1];
            $origin=achbotAutomationRuleOrigin($origin??['kind'=>'admin'],$id,achbotAutomationRuleCursor($origin,$id),$rule['state']);
            $draft=achbotBroadcastWorkingDraft($rule,$job);
        }
        $e=achbotBroadcastWorkingSession($draft,null,$origin);
        if ($copyReturn!==null) $e['copy_return']=$copyReturn;
        achbotBroadcastWorkingShow($cached,$e,true,$now);
    } catch (Throwable $error) {
        if (!$error instanceof DomainException && !$error instanceof InvalidArgumentException)
            error_log('achbot_broadcast_composer_unconfirmed actor='.$actor.' class='.get_class($error));
        $key=match($error->getMessage()){
            'campaign_stage_stale'=>'broadcast.auto.invalid_or_stale',
            'broadcast_title_invalid','broadcast_title_too_long'=>'broadcast.composer.title_prompt',
            'broadcast_content_invalid'=>'broadcast.composer.content_required',
            'broadcast_group_unavailable'=>'broadcast.composer.audience_required',
            'broadcast_purpose_invalid'=>'broadcast.composer.purpose',
            'automation_date'=>'broadcast.auto.date_invalid',
            'automation_minutes'=>'fsdisplay.composer_invalid',
            'automation_config'=>'broadcast.composer.schedule_required',
            'broadcast_preview_content_unconfirmed'=>'broadcast.routes.preview_unavailable',
            'broadcast_button_url'=>'broadcast.cta.invalid_link',
            default=>'broadcast.auto.invalid_or_stale'};
        if ($cb) alert(achbotMessage($key),true);
        elseif (isset($e)&&$working) {
            $notice=achbotMessage($key);
            if ($error->getMessage()==='automation_minutes') {
                $prompt=$e['screen']==='stage_duration'?achbotCampaignStageDurationPrompt($e):achbotBroadcastWorkingDurationPrompt($e);
                $notice=achbotCompose($notice,"\n",$prompt);
            }
            sendMessage($notice,null,'HTML',$actor);
        }
    }
    return true;
}
