<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/../../Purchase/TrialOffers.php';
require_once __DIR__.'/../../Purchase/TrialOfferPreview.php';
require_once __DIR__.'/../../Purchase/TrialOfferReports.php';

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
    foreach (array_slice($offers,$page*10,10) as $offer)
        $rows[]=[achbotPromotionButton(achbotPromotionEditorLabel('#'.$offer['id'].' '.$offer['name'],64),
            'promoTrialOpen_'.$offer['id'])];
    $nav=[];
    if ($page>0) $nav[]=achbotPromotionButton(achbotMessage('trial_admin.previous'),'promoTrialList_'.($page-1));
    if (($page+1)*10<count($offers)) $nav[]=achbotPromotionButton(achbotMessage('trial_admin.next'),'promoTrialList_'.($page+1));
    if ($nav) $rows[]=$nav;
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'botSettings')];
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
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrialList_0')];
    return achbotGroupViewText('#'.$offer['id'],$lines,$rows);
}
function achbotTrialAdminWizard(?array $offer): array {
    return ['trial_admin'=>true,'draft'=>['mode'=>'trial_admin'],'screen'=>'wizard','field'=>'name',
        'id'=>$offer===null?null:(int)$offer['id'],'revision'=>$offer['revision']??null,
        'terms'=>$offer===null?[]:achbotTrialAdminTerms($offer),'token'=>bin2hex(random_bytes(8))];
}
function achbotTrialAdminWizardView(mysqli $db,array $state): array {
    $field=$state['field'];$lines=[];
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
    if ($field==='group') {
        $q=achbotProviderStatement($db,'SELECT id,title FROM customer_segments WHERE archived_at IS NULL ORDER BY id');
        try {foreach ($q->get_result() as $row) $lines[]='#'.$row['id'].' — '.$row['title'];}
        finally {$q->close();}
    } elseif ($field==='server') {
        $q=achbotProviderStatement($db,'SELECT id,title FROM server_info WHERE active=1 AND state=1 ORDER BY id');
        try {foreach ($q->get_result() as $row) $lines[]='#'.$row['id'].' — '.$row['title'];}
        finally {$q->close();}
    } elseif ($field==='plan') {
        $q=achbotProviderStatement($db,'SELECT id,title FROM server_plans WHERE server_id=? AND active=1 AND price=0 ORDER BY id',
            'i',[$state['terms']['server_id']]);
        try {foreach ($q->get_result() as $row) $lines[]='#'.$row['id'].' — '.$row['title'];}
        finally {$q->close();}
    }
    $back=$state['id']===null?'promoTrialList_0':'promoTrialOpen_'.$state['id'];
    return achbotGroupViewText($prompt,$lines,[
        [achbotPromotionButton(achbotMessage('trial_admin.back'),$back)]
    ]);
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
    $fields=['name','group','server','plan','volume','duration','eligibility','priority','start','end'];
    $index=array_search($field,$fields,true);
    $state['terms']=$terms;$state['token']=bin2hex(random_bytes(8));
    if ($index===count($fields)-1) {
        $state['field']=null;$state['screen']='save';$state['terms']['status']='paused';
    } else $state['field']=$fields[$index+1];
    return $state;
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
    if ($page<0 || $page>count($campaigns)) throw new DomainException('trial_offer_stale');
    $title=achbotMessage('trial_admin.report_title',['id'=>$report['offer_id'],'round'=>$report['round']]);
    if ($page===0) {
        $lines=[achbotMessage('trial_admin.report_total'),...achbotTrialAdminReportLines($report['total']),
            '',achbotMessage('trial_admin.report_unattributed'),...achbotTrialAdminReportLines($report['unattributed'])];
        if ($audience!==null) {
            $lines[]='';array_push($lines,...achbotTrialAdminAudienceLines($audience));
        }
    } else {
        $bucket=$campaigns[$page-1];
        $lines=[achbotMessage('trial_admin.report_campaign',['id'=>$bucket['campaign_id']]),
            ...achbotTrialAdminReportLines($bucket)];
    }
    $lines[]='';$lines[]=achbotMessage('trial_admin.report_note');
    $rows=[];$nav=[];$token=$state['token'];
    if ($page>0) $nav[]=achbotPromotionButton(achbotMessage('trial_admin.previous'),'promoTrial_'.$token.'_reportprev');
    if ($page<count($campaigns)) $nav[]=achbotPromotionButton(achbotMessage('trial_admin.next'),'promoTrial_'.$token.'_reportnext');
    if ($nav) $rows[]=$nav;
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrialOpen_'.$report['offer_id'])];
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
    if (!$callback && ($state['screen']??null)==='wizard') {
        if ($state['id']!==null) {
            $offer=achbotTrialAdminRecord($connection,$state['id']);
            if (!hash_equals($offer['revision'],$state['revision'])) throw new DomainException('trial_offer_stale');
        }
        $next=achbotTrialAdminWizardInput($connection,$state,$text,$now);
        if ($next['screen']==='save') {
            $display=$next['terms']+['current_round'=>$state['id']===null?1:(int)$offer['current_round']];
            $view=achbotGroupViewText(achbotMessage($state['id']===null?'trial_admin.create_notice':'trial_admin.edit_notice'),
                achbotTrialAdminLines($display),[
                    [achbotPromotionButton(achbotMessage('trial_admin.save_paused'),'promoTrial_'.$next['token'].'_save')],
                    [achbotPromotionButton(achbotMessage('trial_admin.back'),$state['id']===null?'promoTrialList_0':'promoTrialOpen_'.$state['id'])]
                ]);
        } else $view=achbotTrialAdminWizardView($connection,$next);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,false);return true;
    }
    if (!$callback && ($state['screen']??null)==='customer') {
        $uid=achbotPromotionInputInt(trim($text),1);
        $preview=achbotTrialAdminOverlap($connection,$uid,$now);
        $lines=[achbotMessage('trial_admin.preview_note')];
        foreach ($preview['matched'] as $match) $lines[]='#'.$match['id'].' — '.$match['priority'];
        if (!$preview['matched']) $lines[]=achbotMessage('trial_admin.preview_none');
        if ($preview['unavailable']) $lines[]=achbotMessage('trial_admin.preview_unavailable',['ids'=>implode(', ',$preview['unavailable'])]);
        $offer=achbotTrialAdminRecord($connection,$state['id']);
        $next=achbotTrialAdminState($offer);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit(achbotGroupViewText(achbotMessage('trial_admin.preview'),$lines,[
            [achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrialOpen_'.$offer['id'])]
        ]),false);return true;
    }
    if (!$callback || !preg_match('/^promoTrial_([a-f0-9]{16})_(pause|confirm|preview|report|reportprev|reportnext|edit|save|resume|regrant)$/D',$data,$m) ||
        !hash_equals((string)($state['token']??''),$m[1])) throw new DomainException('trial_offer_stale');
    if ($m[2]==='save') {
        if (($state['screen']??null)!=='save') throw new DomainException('trial_offer_stale');
        $updated=null;$actor=(int)$from_id;$primary=(int)$admin;
        $next=static function() use(&$updated): array {return achbotTrialAdminState($updated);};
        if (!achbotPromotionEditorTransition($cached,$next,static function(mysqli $db) use($actor,$primary,$state,$now,&$updated): void {
            $updated=achbotTrialOfferWriteLocked($db,$actor,$primary,$state['id'],$state['revision'],$state['terms'],$now);
        })) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit(achbotGroupViewText(achbotMessage('trial_admin.saved_notice'),achbotTrialAdminLines($updated),[
            [achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrialOpen_'.$updated['id'])]
        ]),true);return true;
    }
    $offer=achbotTrialAdminRecord($connection,$state['id']);
    if (!hash_equals($offer['revision'],$state['revision'])) throw new DomainException('trial_offer_stale');
    if (in_array($m[2],['report','reportprev','reportnext'],true)) {
        if ($m[2]==='report') {
            if (($state['screen']??null)!=='detail') throw new DomainException('trial_offer_stale');
            $page=0;
        } else {
            if (($state['screen']??null)!=='report' || !is_int($state['report_page']??null))
                throw new DomainException('trial_offer_stale');
            $page=$state['report_page']+($m[2]==='reportnext'?1:-1);
        }
        $report=achbotTrialOfferReport($connection,(int)$offer['id'],(int)$offer['current_round']);
        $next=achbotTrialAdminState($offer,'report');$next['report_page']=$page;
        $audience=$page===0?achbotTrialOfferAudiencePreview($connection,(int)$offer['id'],$now,$state['revision']):null;
        $view=achbotTrialAdminReportView($report,$next,$page,$audience);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,true);return true;
    }
    if ($m[2]==='confirm') {
        if (!in_array($state['screen']??null,['pause','resume','regrant'],true)) throw new DomainException('trial_offer_stale');
        $updated=null;$actor=(int)$from_id;$primary=(int)$admin;
        $next=static function() use(&$updated): array {return achbotTrialAdminState($updated);};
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
            [achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrialOpen_'.$updated['id'])]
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
        $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrialOpen_'.$offer['id'])];
        $view=achbotGroupViewText(achbotMessage($m[2]==='resume'?'trial_admin.open_notice':'trial_admin.round_notice'),$lines,$rows);
        if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
        achbotPromotionEmit($view,true);return true;
    }
    if ($m[2]==='pause' && $offer['status']!=='open') throw new DomainException('trial_offer_stale');
    $next=achbotTrialAdminState($offer,$m[2]==='pause'?'pause':'customer');
    $rows=[];
    if ($m[2]==='pause') $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.confirm'),'promoTrial_'.$next['token'].'_confirm')];
    $rows[]=[achbotPromotionButton(achbotMessage('trial_admin.back'),'promoTrialOpen_'.$offer['id'])];
    $view=achbotGroupViewText($m[2]==='pause'?achbotMessage('trial_admin.pause_confirm'):achbotMessage('trial_admin.preview_prompt'),
        $m[2]==='pause'?achbotTrialAdminLines($offer):[],$rows);
    if (!achbotPromotionEditorTransition($cached,$next)) throw new DomainException('trial_offer_stale');
    achbotPromotionEmit($view,true);return true;
}
