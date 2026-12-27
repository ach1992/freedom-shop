<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/../../Purchase/TrialOffers.php';
require_once __DIR__.'/../../Purchase/TrialOfferPreview.php';
require_once __DIR__.'/../../Purchase/TrialOfferReports.php';

require_once __DIR__.'/../TrialOfferLabels.php';

function achbotTrialAdminRecord(mysqli $db,int $id): array {
    $row=achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=?','i',[$id]);
    if (!$row) throw new DomainException('trial_offer_stale');
    return $row;
}
function achbotTrialAdminState(array $offer,string $screen='detail'): array {
    return ['trial_admin'=>true,'draft'=>['mode'=>'trial_admin'],'field'=>$screen==='customer'?'customer':null,
        'screen'=>$screen,'id'=>(int)$offer['id'],'revision'=>$offer['revision'],
        'token'=>bin2hex(random_bytes(8))];
}
function achbotTrialAdminTime(mixed $value): string {
    if ($value===null) return achbotMessage('trial_admin.unbounded');
    return (new DateTimeImmutable('@'.(int)$value))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i');
}
function achbotTrialAdminList(mysqli $db,int $page): array {
    $offers=achbotTrialOfferList($db);$page=max(0,$page);$rows=[];
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.create'),'promoTrialCreate')];
    $now=time();
    foreach (array_slice($offers,$page*10,10) as $offer)
        $rows[]=[achbotPromotionButton(achbotPromotionEditorLabel(achbotTrialPickerLabel($offer,$now),64),
            'promoTrialOpen_'.$offer['id'])];
    $nav=[];
    if ($page>0) $nav[]=achbotPromotionButton(achbotMessage('trial_admin.previous'),'promoTrialList_'.($page-1));
    if (($page+1)*10<count($offers)) $nav[]=achbotPromotionButton(achbotMessage('trial_admin.next'),'promoTrialList_'.($page+1));
    if ($nav) $rows[]=$nav;
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'promoHome')];
    return achbotGroupViewText(achbotMessage('trial_admin.list'),$offers?[]:[achbotMessage('trial_admin.empty')],$rows);
}
function achbotTrialAdminTerms(array $offer): array {
    $keys=['name','group_id','plan_id','server_id','volume_bytes','duration_seconds','eligibility','priority','status','starts_at','ends_at'];
    $terms=[];
    foreach ($keys as $key) {
        $value=$offer[$key];
        $terms[$key]=in_array($key,['group_id','plan_id','server_id','volume_bytes','duration_seconds','priority','starts_at','ends_at'],true)
            ?($value===null?null:(int)$value):$value;
    }
    return $terms;
}
function achbotTrialAdminLines(array $offer): array {
    return [
        achbotMessage('trial_admin.name',['value'=>$offer['name']]),
        achbotMessage('trial_admin.group',['value'=>$offer['group_id']]),
        achbotMessage('trial_admin.server',['value'=>$offer['server_id']]),
        achbotMessage('trial_admin.plan',['value'=>$offer['plan_id']]),
        achbotMessage('trial_admin.volume',['value'=>achbotUnitLabel(achbotUnitEncode((int)$offer['volume_bytes'],'volume'),'volume')]),
        achbotMessage('trial_admin.duration',['value'=>achbotUnitLabel(achbotUnitEncode((int)$offer['duration_seconds'],'days'),'days')]),
        achbotMessage('trial_admin.eligibility',['value'=>match($offer['eligibility']) {
            'first'=>achbotMessage('trial_admin.first'),'regrant'=>achbotMessage('trial_admin.regrant'),
            'both'=>achbotMessage('trial_admin.both'),default=>throw new DomainException('trial_offer_terms')}]),
        achbotMessage('trial_admin.priority',['value'=>$offer['priority']]),
        achbotMessage('trial_admin.round',['value'=>$offer['current_round']]),
        achbotMessage('trial_admin.status',['value'=>match($offer['status']) {
            'open'=>achbotMessage('trial_admin.open'),'paused'=>achbotMessage('trial_admin.paused'),
            default=>throw new DomainException('trial_offer_terms')}]),
        achbotMessage('trial_admin.start',['value'=>achbotTrialAdminTime($offer['starts_at'])]),
        achbotMessage('trial_admin.end',['value'=>achbotTrialAdminTime($offer['ends_at'])])
    ];
}
function achbotTrialAdminDetail(array $offer,array $state): array {
    $lines=achbotTrialAdminLines($offer);
    $token=$state['token'];$rows=[];
    if ($offer['status']==='open')
        $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.pause'),'promoTrial_'.$token.'_pause')];
    else
        $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.resume'),'promoTrial_'.$token.'_resume')];
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.edit'),'promoTrial_'.$token.'_edit')];
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.new_round'),'promoTrial_'.$token.'_regrant')];
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.preview'),'promoTrial_'.$token.'_preview')];
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.report'),'promoTrial_'.$token.'_report')];
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrial_'.$token.'_back')];
    return achbotGroupViewText('#'.$offer['id'],$lines,$rows);
}
const ACHBOT_TRIAL_FIELDS=['name','group','server','plan','volume','duration','eligibility','priority','start','end'];
function achbotTrialAdminWizard(?array $offer): array {
    return ['trial_admin'=>true,'draft'=>['mode'=>'trial_admin'],'screen'=>'wizard','field'=>'name',
        'id'=>$offer===null?null:(int)$offer['id'],'revision'=>$offer['revision']??null,
        'terms'=>$offer===null?[]:achbotTrialAdminTerms($offer),'token'=>bin2hex(random_bytes(8))];
}
function achbotTrialAdminPickerItems(mysqli $db,array $state): array {
    $page=$state['picker_page']??0;
    if (!is_int($page) || $page<0 || $page>intdiv(PHP_INT_MAX,10)-1) throw new DomainException('trial_offer_stale');
    $offset=$page*10;
    if ($state['field']==='plan') {
        $server=(int)$state['terms']['server_id'];$after=0;$found=0;$items=[];
        do {
            $q=achbotProviderStatement($db,'SELECT p.id,p.title FROM server_plans p
                JOIN server_info s ON s.id=p.server_id JOIN server_categories c ON c.id=p.catid
                WHERE p.server_id=? AND p.id>? AND p.active=1 AND p.price=0
                AND s.active=1 AND s.state=1 AND s.ucount>0 AND c.active=1 AND c.parent=0
                ORDER BY p.id LIMIT 100','ii',[$server,$after]);
            try {$batch=$q->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$q->close();}
            foreach ($batch as $row) {
                $after=(int)$row['id'];
                if (!achbotSupportsPlan($db,$after,$server)) continue;
                if ($found++ >= $offset) $items[]=$row;
                if (count($items)===11) return $items;
            }
        } while (count($batch)===100);
        return $items;
    }
    $sql=match($state['field']) {
        'group'=>'SELECT id,title FROM customer_segments WHERE archived_at IS NULL ORDER BY id',
        'server'=>'SELECT id,title FROM server_info WHERE active=1 AND state=1 ORDER BY id',
        default=>throw new DomainException('trial_offer_stale')
    };
    $q=achbotProviderStatement($db,$sql.' LIMIT 11 OFFSET '.$offset);
    try {return $q->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$q->close();}
}
function achbotTrialAdminWizardView(mysqli $db,array $state): array {
    $field=$state['field'];$lines=[];$rows=[];$token=$state['token'];
    $prompt=match($field) {
        'name'=>achbotMessage('trial_admin.prompt_name'),
        'group'=>achbotMessage('trial_admin.prompt_group'),
        'server'=>achbotMessage('trial_admin.prompt_server'),
        'plan'=>achbotMessage('trial_admin.prompt_plan'),
        'volume'=>achbotMessage('trial_admin.prompt_volume'),
        'duration'=>achbotMessage('trial_admin.prompt_duration'),
        'eligibility'=>achbotMessage('trial_admin.prompt_eligibility'),
        'priority'=>achbotMessage('trial_admin.prompt_priority'),
        'start'=>achbotMessage('trial_admin.prompt_start'),
        'end'=>achbotMessage('trial_admin.prompt_end'),
        default=>throw new DomainException('trial_offer_stale')
    };
    if (in_array($field,['group','server','plan'],true)) {
        $items=achbotTrialAdminPickerItems($db,$state);$more=count($items)>10;
        if (!$items) {
            $reason=match($field) {
                'group'=>achbotProviderRow($db,'SELECT id FROM customer_segments WHERE archived_at IS NOT NULL LIMIT 1')
                    ?achbotMessage('trial_admin.archived_groups'):achbotMessage('trial_admin.no_group'),
                'server'=>achbotMessage('trial_admin.no_server'),
                'plan'=>achbotProviderRow($db,'SELECT id FROM server_info WHERE id=? AND ucount<=0','i',[$state['terms']['server_id']])
                    ?achbotMessage('trial_admin.no_capacity'):achbotMessage('trial_admin.no_plan')
            };
            $lines[]=empty($state['picker_page'])?$reason:achbotMessage('trial_admin.page_changed');
        }
        foreach (array_slice($items,0,10) as $row)
            $rows[]=[achbotPromotionButton(achbotPromotionEditorLabel('#'.$row['id'].' — '.$row['title'],64),
                'promoTrial_'.$token.'_pick_'.$row['id'])];
        $nav=[];
        if (($state['picker_page']??0)>0) $nav[]=achbotPromotionButton(achbotMessage('trial_admin.previous'),'promoTrial_'.$token.'_prev');
        if ($more) $nav[]=achbotPromotionButton(achbotMessage('trial_admin.next'),'promoTrial_'.$token.'_next');
        if ($nav) $rows[]=$nav;
        if ($field==='group')
            $rows[]=[achbotPromotionButton(achbotMessage('payment.customer_groups.create'),'promoTrial_'.$token.'_newgroup')];
        $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.refresh'),'promoTrial_'.$token.'_refresh')];
    } elseif ($field==='eligibility') {
        foreach (['first'=>achbotMessage('trial_admin.first'),'regrant'=>achbotMessage('trial_admin.pick_regrant'),
            'both'=>achbotMessage('trial_admin.both')] as $value=>$label)
            $rows[]=[achbotPromotionButton($label,'promoTrial_'.$token.'_'.$value)];
    } elseif (in_array($field,['start','end'],true)) {
        $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.unbounded'),'promoTrial_'.$token.'_unbounded')];
    }
    $rows[]=[achbotPromotionButton(achbotMessage('payment.customer_groups.save_draft'),'promoTrial_'.$token.'_draft')];
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrial_'.$token.'_back')];
    return achbotGroupViewText($prompt,$lines,$rows);
}
function achbotTrialAdminWizardInput(mysqli $db,array $state,string $input,int $now): array {
    $field=$state['field'];$input=trim($input);$terms=$state['terms'];
    switch ($field) {
        case 'name':
            if ($input==='' || !mb_check_encoding($input,'UTF-8') || mb_strlen($input,'UTF-8')>255)
                throw new InvalidArgumentException('trial_offer_terms');
            $terms['name']=$input;break;
        case 'group':
            $id=achbotPromotionInputInt($input,1);$group=achbotSegmentRead($db,$id,$now);
            if (!$group) throw new DomainException('trial_offer_group_unavailable');
            foreach ($group['dependencies']??[] as $dependency)
                if ($dependency['revision']===null) throw new DomainException('trial_offer_group_unavailable');
            $terms['group_id']=$id;break;
        case 'server':
            $id=achbotPromotionInputInt($input,1);
            if (!achbotProviderRow($db,'SELECT id FROM server_info WHERE id=? AND active=1 AND state=1','i',[$id]))
                throw new DomainException('trial_claim_plan_unavailable');
            $terms['server_id']=$id;break;
        case 'plan':
            $id=achbotPromotionInputInt($input,1);
            if (!achbotProviderRow($db,'SELECT id FROM server_plans WHERE id=? AND server_id=? AND active=1 AND price=0',
                'ii',[$id,$terms['server_id']])) throw new DomainException('trial_claim_plan_unavailable');
            $terms['plan_id']=$id;break;
        case 'volume': $terms['volume_bytes']=achbotPlanUnitInput($input,'volume',$now);break;
        case 'duration': $terms['duration_seconds']=achbotPlanUnitInput($input,'days',$now);break;
        case 'eligibility':
            if (!in_array($input,['first','regrant','both'],true)) throw new InvalidArgumentException('trial_offer_terms');
            $terms['eligibility']=$input;break;
        case 'priority': $terms['priority']=achbotPromotionInputInt($input,-2147483648,2147483647);break;
        case 'start': case 'end':
            $terms[$field==='start'?'starts_at':'ends_at']=$input==='none'?null:achbotPromotionInputTime($input,$now);
            if ($field==='end' && $terms['starts_at']!==null && $terms['ends_at']!==null && $terms['ends_at']<=$terms['starts_at'])
                throw new InvalidArgumentException('trial_offer_terms');
            break;
        default: throw new DomainException('trial_offer_stale');
    }
    $fields=ACHBOT_TRIAL_FIELDS;
    $index=array_search($field,$fields,true);
    if ($terms!==$state['terms']) $state['changed']=true;
    unset($state['exit_confirm']);
    $state['terms']=$terms;$state['token']=bin2hex(random_bytes(8));unset($state['picker_page']);
    if ($index===count($fields)-1 || (!empty($state['review_edit']) && !in_array($field,['server','volume','start'],true))) {
        unset($state['review_edit']);
        $state['field']=null;$state['screen']='save';$state['terms']['status']='paused';
    } else $state['field']=$fields[$index+1];
    return $state;
}
function achbotTrialAdminWizardNextView(mysqli $db,array $state,array $next,?array $offer): array {
    if ($next['screen']!=='save') return achbotTrialAdminWizardView($db,$next);
    $display=$next['terms']+['current_round'=>$state['id']===null?1:(int)$offer['current_round']];
    $actions=[];
    foreach (['name'=>achbotMessage('trial_admin.change_name'),'group'=>achbotMessage('trial_admin.change_group'),
        'server'=>achbotMessage('trial_admin.change_server'),'volume'=>achbotMessage('trial_admin.change_volume'),
        'eligibility'=>achbotMessage('trial_admin.change_eligibility'),'priority'=>achbotMessage('trial_admin.change_priority'),
        'start'=>achbotMessage('trial_admin.change_start')] as $field=>$label)
        $actions[]=achbotPromotionButton($label,'promoTrial_'.$next['token'].'_change_'.$field);
    return achbotGroupViewText(achbotMessage($state['id']===null?'trial_admin.create_notice':'trial_admin.edit_notice'),
        achbotTrialAdminLines($display),[...array_chunk($actions,2),
            [achbotPromotionButton(achbotMessage('payment.customer_groups.save_draft'),'promoTrial_'.$next['token'].'_draft')],
            [achbotPromotionButton(achbotMessage('trial_admin.save_paused'),'promoTrial_'.$next['token'].'_save')],
            [achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrial_'.$next['token'].'_back')]
        ]);
}
function achbotTrialAdminAudienceLines(array $audience): array {
    $lines=[achbotMessage('trial_admin.audience_title')];
    if ($audience['unavailable']) {
        $lines[]=achbotMessage('trial_admin.audience_unavailable',['ids'=>implode(', ',$audience['unavailable'])]);
    } else {
        $lines[]=achbotMessage('trial_admin.audience_eligible',['value'=>$audience['eligible']]);
        $lines[]=achbotMessage('trial_admin.audience_overlap',['value'=>$audience['overlap']]);
        $lines[]=achbotMessage('trial_admin.audience_winner',['value'=>$audience['winner']]);
        $lines[]=achbotMessage('trial_admin.audience_unknown',['value'=>$audience['unknown']]);
        if (!$audience['plan_available']) $lines[]=achbotMessage('trial_admin.audience_plan_unavailable');
    }
    $lines[]=achbotMessage('trial_admin.audience_note');
    return $lines;
}
function achbotTrialAdminReportLines(array $bucket): array {
    $lines=[
        achbotMessage('trial_admin.report_claims',['value'=>$bucket['claims']]),
        achbotMessage('trial_admin.report_provisioned',['value'=>$bucket['provisioned']]),
        achbotMessage('trial_admin.report_pending',['value'=>$bucket['pending']]),
        achbotMessage('trial_admin.report_failed',['value'=>$bucket['failed']]),
        achbotMessage('trial_admin.report_unknown',['value'=>$bucket['unknown']]),
        achbotMessage('trial_admin.report_paid_purchases',['value'=>$bucket['paid_purchases']]),
        achbotMessage('trial_admin.report_paid_customers',['value'=>$bucket['paid_customers']]),
        achbotMessage('trial_admin.report_paid_amount',['value'=>preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/',',',(string)$bucket['paid_amount'])]),
        achbotMessage('trial_admin.report_paid_unknown',['value'=>$bucket['paid_unknown']]),
        achbotMessage('trial_admin.report_attribution_unknown',['value'=>$bucket['attribution_unknown']])
    ];
    $conversion=$bucket['conversion'];
    $lines[]=$conversion===null?achbotMessage('trial_admin.report_conversion_empty'):
        achbotMessage($conversion['complete']?'trial_admin.report_conversion':'trial_admin.report_conversion_incomplete',
            ['numerator'=>$conversion['numerator'],'denominator'=>$conversion['denominator']]);
    return $lines;
}
function achbotTrialAdminReportView(array $report,array $state,int $page,?array $audience=null): array {
    $campaigns=$report['campaigns'];
    $sendIds=array_keys($report['dispatches']);$last=count($campaigns)+count($sendIds);
    if ($page<0 || $page>$last) throw new DomainException('trial_offer_stale');
    $title=achbotMessage('trial_admin.report_title',['id'=>$report['offer_id'],'round'=>$report['round']]);
    if ($page===0) {
        $lines=[achbotMessage('trial_admin.report_entries',$report['entries']),achbotMessage('trial_admin.report_sources',$report['claim_sources']),'',achbotMessage('trial_admin.report_total'),...achbotTrialAdminReportLines($report['total']),
            '',achbotMessage('trial_admin.report_unattributed'),...achbotTrialAdminReportLines($report['unattributed'])];
        $after=$report['after_provision'];
        $lines[]=achbotMessage('trial_admin.report_after',['delivered'=>$after['delivered'],'missing'=>$after['missing_clock']]);
        if ($after['denominator']) foreach ($after['windows'] as $days=>$window)
            $lines[]=achbotMessage('trial_admin.report_window',[
                'period'=>$days?achbotMessage('trial_admin.report_days',['value'=>$days]):achbotMessage('trial_admin.report_all'),
                'buyers'=>$window['customers'],'total'=>$after['denominator'],'amount'=>$window['amount'],'attributed'=>$window['attributed'],
                'unknown'=>$window['unknown'],'ambiguous'=>$window['attribution_unknown']]);
        if ($audience!==null) {
            $lines[]='';array_push($lines,...achbotTrialAdminAudienceLines($audience));
        }
    } elseif ($page>count($campaigns)) {
        $id=$sendIds[$page-count($campaigns)-1];$item=$report['dispatches'][$id];
        $lines=[achbotMessage('trial_admin.dispatch',['id'=>$id,'campaign'=>$item['campaign_id']??'—','stage'=>$item['stage_key']??'—']),
            achbotMessage('trial_admin.report_entries',['clicks'=>$item['clicks'],'customers'=>$item['customers']]),
            achbotMessage('trial_admin.report_claims',['value'=>$item['claims']]),
            achbotMessage('trial_admin.report_provisioned',['value'=>$item['provisioned']]),
            achbotMessage('trial_admin.dispatch_paid',['customers'=>$item['paid_customers'],'amount'=>$item['paid_amount']])];
    } else {
        $bucket=$campaigns[$page-1];
        $lines=[achbotMessage('trial_admin.report_campaign',['id'=>$bucket['campaign_id']]),
            ...achbotTrialAdminReportLines($bucket)];
    }
    $lines[]='';$lines[]=achbotMessage('trial_admin.report_note');
    $rows=[];$nav=[];$token=$state['token'];
    if ($page>0) $nav[]=achbotPromotionButton(achbotMessage('trial_admin.previous'),'promoTrial_'.$token.'_reportprev');
    if ($page<$last) $nav[]=achbotPromotionButton(achbotMessage('trial_admin.next'),'promoTrial_'.$token.'_reportnext');
    if ($nav) $rows[]=$nav;
    $rounds=[];
    if ($report['round']>1) $rounds[]=achbotPromotionButton(achbotMessage('trial_admin.older'),'promoTrial_'.$token.'_older');
    if ($report['round']<$state['latest_round']) $rounds[]=achbotPromotionButton(achbotMessage('trial_admin.newer'),'promoTrial_'.$token.'_newer');
    if ($rounds) $rows[]=$rounds;
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrial_'.$token.'_back')];
    return achbotGroupViewText($title,$lines,$rows);
}
/** Pause only the exact revision displayed in the actor-owned confirmation. */
function achbotTrialAdminPauseLocked(mysqli $db,int $actor,int $primary,array $state,int $now): array {
    achbotTrialOfferTransaction($db);
    if (!achbotAdminCanLocked($db,$actor,$primary,'operations')) throw new DomainException('trial_offer_unauthorized');
    achbotTrialOfferGuardLocked($db);
    $offer=achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=? FOR UPDATE','i',[$state['id']]);
    if (!$offer || $offer['status']!=='open' || !hash_equals($offer['revision'],$state['revision']))
        throw new DomainException('trial_offer_stale');
    // Pausing is status-only and remains possible if the group was archived.
    $revision=bin2hex(random_bytes(16));
    $q=achbotProviderStatement($db,"UPDATE trial_offers SET status='paused',revision=? WHERE id=?",
        'si',[$revision,$state['id']]);
    $changed=$q->affected_rows;$q->close();
    if ($changed!==1 || $db->warning_count) throw new RuntimeException('trial_offer_write_unconfirmed');
    return achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=? FOR UPDATE','i',[$state['id']]);
}
function achbotTrialAdminOverlap(mysqli $db,int $userid,int $now): array {
    return achbotAudienceConsistent($db,false,static function() use($db,$userid,$now): array {
        $offers=[];
        foreach (achbotTrialOfferList($db) as $o) {
            if ($o['status']!=='open' || ($o['starts_at']!==null && $now<(int)$o['starts_at']) ||
                ($o['ends_at']!==null && $now>=(int)$o['ends_at'])) continue;
            $offers[]=['id'=>(int)$o['id'],'group_id'=>(int)$o['group_id'],'priority'=>(int)$o['priority']];
        }
        return achbotTrialOfferOverlapPreview($db,$userid,$offers,$now);
    });
}
function achbotTrialAdminNested(array $cached,array $parent): void {
    global $connection;
    $next=achbotTrialAdminWizard(null);
    $next['trial_return']=$parent;
    $view=achbotTrialAdminWizardView($connection,$next);
    if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
    achbotPromotionEmit($view,true);
}
function achbotTrialAdminParentView(mysqli $db,array &$parent,int $now): array {
    require_once __DIR__.'/../../Broadcast/ComposerRoutes.php';
    $parent['token']=bin2hex(random_bytes(8));
    if (!empty($parent['broadcast_session'])) {
        $parent['trial_page']=0;
        return achbotBroadcastWorkingView($db,$parent,$now);
    }
    if ($parent['guide']['screen']==='trial_pick') $parent['guide']['page']=0;
    return achbotPromoGuideView($db,$parent);
}
function achbotTrialAdminResumeDraft(array $cached,array $row): void {
    global $connection;
    $d=$row['draft'];
    if ($row['mode']!=='trial' || $row['state']!=='open') throw new DomainException('promotion_draft_stale');
    $offer=$d['id']===null?null:achbotTrialAdminRecord($connection,$d['id']);
    if ($offer && !hash_equals($offer['revision'],$d['revision'])) throw new DomainException('promotion_draft_target_changed');
    $next=achbotTrialAdminWizard($offer);
    $next['terms']=$d['terms'];$next['field']=$d['field'];
    if ($next['field']===null) $next['screen']='save';
    $next['working_key']=$row['draft_key'];$next['saved_revision']=$row['revision'];
    $view=achbotTrialAdminWizardNextView($connection,$next,$next,$offer);
    if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
    achbotPromotionEmit($view,true);
}
function achbotTrialAdminRoute(array $cached,?array $state,bool $callback,string $data,string $text,int $now): bool {
    global $connection,$from_id,$admin;
    if (!str_starts_with($data,'promoTrial') && !(!$callback && !empty($state['trial_admin']))) return false;
    if ($callback && preg_match('/^promoTrialList_(0|[1-9][0-9]*)$/D',$data,$m)) {
        $page=achbotPromotionInputInt($m[1],0,intdiv(PHP_INT_MAX,10)-1);
        $view=achbotTrialAdminList($connection,$page);
        if (!achbotPromotionEditorTransition($cached,null)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,true);return true;
    }
    if ($callback && $data==='promoTrialCreate') {
        $next=achbotTrialAdminWizard(null);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit(achbotTrialAdminWizardView($connection,$next),true);return true;
    }
    if ($callback && preg_match('/^promoTrialOpen_([1-9][0-9]*)$/D',$data,$m)) {
        $offer=achbotTrialAdminRecord($connection,achbotPromotionInputInt($m[1],1));
        $next=achbotTrialAdminState($offer);
        $view=achbotTrialAdminDetail($offer,$next);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,true);return true;
    }
    if (empty($state['trial_admin'])) throw new DomainException('trial_offer_stale');
    if ($callback && preg_match('/^promoTrial_([a-f0-9]{16})_change_(name|group|server|volume|eligibility|priority|start)$/D',$data,$change)) {
        if ($state['screen']!=='save' || !hash_equals($state['token'],$change[1])) throw new DomainException('trial_offer_stale');
        $next=$state;$next['review_edit']=true;$next['field']=$change[2];$next['screen']='wizard';
        $next['token']=bin2hex(random_bytes(8));
        $view=achbotTrialAdminWizardView($connection,$next);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,true);return true;
    }
    if ($callback && preg_match('/^promoTrial_([a-f0-9]{16})_draft$/D',$data,$match)) {
        if (!in_array($state['screen'],['wizard','save'],true) || !hash_equals($state['token'],$match[1]))
            throw new DomainException('trial_offer_stale');
        $draft=['mode'=>'trial','title'=>$state['terms']['name']??'']+
            array_intersect_key($state,array_flip(['id','revision','terms','field']));
        $working=achbotPromotionWorkingState($draft);
        if (isset($state['working_key'])) {
            $working['working_key']=$state['working_key'];$working['saved_revision']=$state['saved_revision'];
        }
        $parent=$state['trial_return']??null;
        $view=$parent===null?achbotTrialAdminList($connection,0):achbotTrialAdminParentView($connection,$parent,$now);
        if (is_string($view[0])) $view[0]=achbotMessage('payment.customer_groups.draft_saved')."\n\n".$view[0];
        if (!achbotPromotionEditorTransition($cached,$parent,static fn(mysqli $db)=>
            achbotPromotionWorkingSaveLocked($db,(int)$from_id,(int)$admin,$working),
            !empty($parent['broadcast_session'])?'broadcastCompose':'promoEdit'))
            throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,true);return true;
    }
    if ($callback && preg_match('/^promoTrial_([a-f0-9]{16})_back$/D',$data,$back)) {
        if (!in_array($state['screen']??null,['detail','wizard','save','report','pause','resume','resume_unavailable','regrant','customer','result'],true) ||
            !hash_equals((string)($state['token']??''),$back[1])) throw new DomainException('trial_offer_stale');
        if ($state['screen']==='wizard' && $state['field']==='name' && !empty($state['changed']) && empty($state['exit_confirm'])) {
            $state['exit_confirm']=true;
            if (!achbotPromotionEditorTransition($cached,$state)) throw new DomainException('trial_offer_stale');
            alert(achbotMessage('payment.customer_groups.unsaved_exit'),true);return true;
        }
        if ($state['screen']==='save' || ($state['screen']==='wizard' && $state['field']!=='name')) {
            $index=$state['screen']==='save'?count(ACHBOT_TRIAL_FIELDS):array_search($state['field'],ACHBOT_TRIAL_FIELDS,true);
            if (!$index) throw new DomainException('trial_offer_stale');
            $next=$state;$next['screen']='wizard';$next['field']=ACHBOT_TRIAL_FIELDS[$index-1];
            unset($next['picker_page'],$next['review_edit']);
            $next['token']=bin2hex(random_bytes(8));
            $view=achbotTrialAdminWizardView($connection,$next);
        } elseif (isset($state['trial_return'])) {
            $next=$state['trial_return'];
            $view=achbotTrialAdminParentView($connection,$next,$now);
            if (!achbotPromotionEditorTransition($cached,$next,null,!empty($next['broadcast_session'])?'broadcastCompose':'promoEdit'))
                throw new DomainException('trial_offer_stale');
            achbotPromotionEmit($view,true);return true;
        } elseif ($state['screen']==='detail' || $state['id']===null) {
            $next=null;$view=achbotTrialAdminList($connection,0);
        } else {
            $offer=achbotTrialAdminRecord($connection,$state['id']);
            $next=achbotTrialAdminState($offer);$view=achbotTrialAdminDetail($offer,$next);
        }
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,true);return true;
    }
    if (!$callback && ($state['screen']??null)==='wizard') {
        if (in_array($state['field'],['group','server','plan','eligibility'],true) ||
            (in_array($state['field'],['start','end'],true) && trim($text)==='none'))
            throw new DomainException('trial_offer_stale');
        $offer=null;
        if ($state['id']!==null) {
            $offer=achbotTrialAdminRecord($connection,$state['id']);
            if (!hash_equals($offer['revision'],$state['revision'])) throw new DomainException('trial_offer_stale');
        }
        $next=achbotTrialAdminWizardInput($connection,$state,$text,$now);
        $view=achbotTrialAdminWizardNextView($connection,$state,$next,$offer);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,false);return true;
    }
    if ($callback && ($state['screen']??null)==='wizard' &&
        preg_match('/^promoTrial_([a-f0-9]{16})_(pick_([1-9][0-9]*)|prev|next|newgroup|refresh|first|regrant|both|unbounded)$/D',$data,$pick)) {
        if (!hash_equals((string)$state['token'],$pick[1])) throw new DomainException('trial_offer_stale');
        $offer=null;
        if ($state['id']!==null) {
            $offer=achbotTrialAdminRecord($connection,$state['id']);
            if (!hash_equals($offer['revision'],$state['revision'])) throw new DomainException('trial_offer_stale');
        }
        $field=$state['field'];$action=$pick[2];
        if ($field==='group' && $action==='newgroup') {
            $group=achbotGroupWorking(['mode'=>'segment','id'=>null,'revision'=>null,'title'=>'','definition'=>['kind'=>'everyone']],null,null,'name');
            $group['initial_name']=true;$group['trial_parent']=$state;
            achbotGroupRouteShow($cached,$group,true,$now);return true;
        }
        if (in_array($field,['group','server','plan'],true)) {
            $items=achbotTrialAdminPickerItems($connection,$state);
            if ($action==='refresh') {
                $next=$state;$next['picker_page']=0;$next['token']=bin2hex(random_bytes(8));
            } elseif ($action==='prev' || $action==='next') {
                $page=$state['picker_page']??0;
                if (($action==='prev' && $page===0) || ($action==='next' && count($items)<=10)) throw new DomainException('trial_offer_stale');
                $next=$state;$next['picker_page']=$page+($action==='next'?1:-1);
                $next['token']=bin2hex(random_bytes(8));
            } else {
                $ids=array_map('strval',array_column(array_slice($items,0,10),'id'));
                if (!isset($pick[3]) || !in_array($pick[3],$ids,true)) throw new DomainException('trial_offer_stale');
                $next=achbotTrialAdminWizardInput($connection,$state,$pick[3],$now);
            }
        } elseif ($field==='eligibility' && in_array($action,['first','regrant','both'],true)) {
            $next=achbotTrialAdminWizardInput($connection,$state,$action,$now);
        } elseif (in_array($field,['start','end'],true) && $action==='unbounded') {
            $next=achbotTrialAdminWizardInput($connection,$state,'none',$now);
        } else throw new DomainException('trial_offer_stale');
        $view=achbotTrialAdminWizardNextView($connection,$state,$next,$offer);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,true);return true;
    }
    if (!$callback && ($state['screen']??null)==='customer') {
        $uid=achbotPromotionInputInt(trim($text),1);
        $preview=achbotTrialAdminOverlap($connection,$uid,$now);
        $lines=[achbotMessage('trial_admin.preview_note')];
        foreach ($preview['matched'] as $match) $lines[]='#'.$match['id'].' — '.$match['priority'];
        if (!$preview['matched']) $lines[]=achbotMessage('trial_admin.preview_none');
        if ($preview['unavailable']) $lines[]=achbotMessage('trial_admin.preview_unavailable',['ids'=>implode(', ',$preview['unavailable'])]);
        $offer=achbotTrialAdminRecord($connection,$state['id']);
        $next=achbotTrialAdminState($offer,'result');
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit(achbotGroupViewText(achbotMessage('trial_admin.preview'),$lines,[
            [achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrial_'.$next['token'].'_back')]
        ]),false);return true;
    }
    if (!$callback || !preg_match('/^promoTrial_([a-f0-9]{16})_(pause|confirm|preview|report|reportprev|reportnext|older|newer|edit|save|resume|regrant)$/D',$data,$m) ||
        !hash_equals((string)($state['token']??''),$m[1])) throw new DomainException('trial_offer_stale');
    if ($m[2]==='save') {
        if (($state['screen']??null)!=='save') throw new DomainException('trial_offer_stale');
        $updated=null;$resultState=null;$actor=(int)$from_id;$primary=(int)$admin;
        $next=static function() use(&$updated,&$resultState,$state): array {
            $resultState=achbotTrialAdminState($updated,'result');
            if (isset($state['trial_return'])) {
                $parent=$state['trial_return'];
                if (empty($parent['broadcast_session'])) {
                    $parent['draft']['config']['trial']=['offer_id'=>(int)$updated['id'],'round'=>(int)$updated['current_round']];
                    $parent['guide']=['screen'=>'section','section'=>'benefits'];
                }
                $resultState['trial_return']=$parent;
            }
            return $resultState;
        };
        if (!achbotPromotionEditorTransition($cached,$next,static function(mysqli $db) use($actor,$primary,$state,$now,&$updated): void {
            if (isset($state['working_key'])) {
                $saved=achbotPromotionDraftRead($db,$actor,$primary,$state['working_key'],true);
                if (!$saved || $saved['mode']!=='trial' || $saved['state']!=='open' ||
                    !hash_equals($saved['revision'],$state['saved_revision']) ||
                    achbotPromotionDraftIdentity($saved['draft'])!==['trial',$state['id'],$state['revision']])
                    throw new DomainException('promotion_draft_stale');
            }
            $updated=achbotTrialOfferWriteLocked($db,$actor,$primary,$state['id'],$state['revision'],$state['terms'],$now);
            if (isset($saved)) achbotPromotionDraftCompleteLocked($db,$saved['draft_key'],$saved['revision'],
                'apply',bin2hex(random_bytes(12)),(int)$updated['id']);
        })) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit(achbotGroupViewText(achbotMessage('trial_admin.saved_notice'),achbotTrialAdminLines($updated),[
            [achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrial_'.$resultState['token'].'_back')]
        ]),true);return true;
    }
    $offer=achbotTrialAdminRecord($connection,$state['id']);
    if (!hash_equals($offer['revision'],$state['revision'])) throw new DomainException('trial_offer_stale');
    if (in_array($m[2],['report','reportprev','reportnext','older','newer'],true)) {
        $round=(int)$offer['current_round'];
        if ($m[2]==='report') {
            if (($state['screen']??null)!=='detail') throw new DomainException('trial_offer_stale');
            $page=0;
        } else {
            if (($state['screen']??null)!=='report' || !is_int($state['report_page']??null))
                throw new DomainException('trial_offer_stale');
            $round=$state['report_round']??$round;
            if ($m[2]==='older' || $m[2]==='newer') {
                $round+=$m[2]==='older'?-1:1;$page=0;
            } else $page=$state['report_page']+($m[2]==='reportnext'?1:-1);
        }
        if ($round<1 || $round>(int)$offer['current_round']) throw new DomainException('trial_offer_stale');
        $report=achbotTrialOfferReport($connection,(int)$offer['id'],$round);
        $next=achbotTrialAdminState($offer,'report');$next['report_page']=$page;
        $next['report_round']=$round;$next['latest_round']=(int)$offer['current_round'];
        $audience=$page===0 && $round===$next['latest_round']?achbotTrialOfferAudiencePreview($connection,(int)$offer['id'],$now,$state['revision']):null;
        $view=achbotTrialAdminReportView($report,$next,$page,$audience);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,true);return true;
    }
    if ($m[2]==='confirm') {
        if (!in_array($state['screen']??null,['pause','resume','regrant'],true)) throw new DomainException('trial_offer_stale');
        $updated=null;$resultState=null;$actor=(int)$from_id;$primary=(int)$admin;
        $next=static function() use(&$updated,&$resultState): array {return $resultState=achbotTrialAdminState($updated,'result');};
        if (!achbotPromotionEditorTransition($cached,$next,static function(mysqli $db) use($actor,$primary,$state,$now,&$updated): void {
            if ($state['screen']==='pause') {
                $updated=achbotTrialAdminPauseLocked($db,$actor,$primary,$state,$now);
            } elseif ($state['screen']==='resume') {
                achbotTrialOfferTransaction($db);
                if (!achbotAdminCanLocked($db,$actor,$primary,'operations')) throw new DomainException('trial_offer_unauthorized');
                achbotTrialOfferGuardLocked($db);
                $offer=achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=? FOR UPDATE','i',[$state['id']]);
                if (!$offer || $offer['status']!=='paused' || !hash_equals($offer['revision'],$state['revision']))
                    throw new DomainException('trial_offer_stale');
                if (!achbotTrialOfferPlanLocked($db,$offer,$now)) throw new DomainException('trial_claim_plan_unavailable');
                $terms=achbotTrialAdminTerms($offer);$terms['status']='open';
                $updated=achbotTrialOfferWriteLocked($db,$actor,$primary,$state['id'],$state['revision'],$terms,$now);
            } else {
                achbotTrialOfferTransaction($db);
                if (!achbotAdminCanLocked($db,$actor,$primary,'operations')) throw new DomainException('trial_offer_unauthorized');
                achbotTrialOfferGuardLocked($db);
                $offer=achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=? FOR UPDATE','i',[$state['id']]);
                if (!$offer || !hash_equals($offer['revision'],$state['revision'])) throw new DomainException('trial_offer_stale');
                if ($offer['status']==='open') {
                    $terms=achbotTrialAdminTerms($offer);$terms['status']='paused';
                    $offer=achbotTrialOfferWriteLocked($db,$actor,$primary,$state['id'],$state['revision'],$terms,$now);
                }
                $updated=achbotTrialOfferRegrantLocked($db,$actor,$primary,$state['id'],$offer['revision']);
            }
        })) throw new DomainException('trial_offer_stale');
        $notice=match($state['screen']) {
            'pause'=>achbotMessage('trial_admin.paused_notice'),
            'resume'=>achbotMessage('trial_admin.opened_notice'),
            default=>achbotMessage('trial_admin.saved_notice')
        };
        achbotPromotionEmit(achbotGroupViewText($notice,
            achbotTrialAdminLines($updated),[
            [achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrial_'.$resultState['token'].'_back')]
        ]),true);return true;
    }
    if (($state['screen']??null)!=='detail') throw new DomainException('trial_offer_stale');
    if ($m[2]==='edit') {
        $next=achbotTrialAdminWizard($offer);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit(achbotTrialAdminWizardView($connection,$next),true);return true;
    }
    if ($m[2]==='resume' || $m[2]==='regrant') {
        if ($m[2]==='resume' && $offer['status']!=='paused') throw new DomainException('trial_offer_stale');
        $next=achbotTrialAdminState($offer,$m[2]);
        $lines=achbotTrialAdminLines($offer);
        $canConfirm=true;
        if ($m[2]==='resume') {
            $audience=achbotTrialOfferAudiencePreview($connection,(int)$offer['id'],$now,$state['revision']);
            $lines=[...$lines,'',...achbotTrialAdminAudienceLines($audience)];
            $canConfirm=!$audience['unavailable'] && $audience['plan_available'];
            if (!$canConfirm) $next['screen']='resume_unavailable';
        }
        $rows=[];
        if ($canConfirm) $rows[]=[achbotPromotionButton(achbotMessage($m[2]==='resume'?'trial_admin.open_confirm':'trial_admin.round_confirm'),'promoTrial_'.$next['token'].'_confirm')];
        $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrial_'.$next['token'].'_back')];
        $view=achbotGroupViewText(achbotMessage($m[2]==='resume'?'trial_admin.open_notice':'trial_admin.round_notice'),$lines,$rows);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,true);return true;
    }
    if ($m[2]==='pause' && $offer['status']!=='open') throw new DomainException('trial_offer_stale');
    $next=achbotTrialAdminState($offer,$m[2]==='pause'?'pause':'customer');
    $rows=[];
    if ($m[2]==='pause') $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.confirm'),'promoTrial_'.$next['token'].'_confirm')];
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrial_'.$next['token'].'_back')];
    $view=achbotGroupViewText($m[2]==='pause'?achbotMessage('trial_admin.pause_confirm'):achbotMessage('trial_admin.preview_prompt'),
        $m[2]==='pause'?achbotTrialAdminLines($offer):[],$rows);
    if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
    achbotPromotionEmit($view,true);return true;
}
