<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/../Customers/Segments.php';
require_once __DIR__.'/TrialOffers.php';

/**
 * Read-only overlap preview for proposed group offers. Higher priority sorts
 * first; equal priorities sort by offer ID. This is membership evidence only:
 * it is neither a claim nor an eligibility or activation decision.
 *
 * Each input is an existing offer identity, group identity and integer
 * priority. Missing or archived groups are reported rather than interpreted
 * as a match. Group revisions bind the exact definitions used by the preview.
 */
function achbotTrialOfferOverlapPreview(mysqli $db,int $userId,array $offers,int $now): array {
    if ($userId<=0 || !array_is_list($offers)) throw new InvalidArgumentException('trial_preview_input');
    $ids=[];
    foreach ($offers as $offer) {
        if (!is_array($offer) || !is_int($offer['id']??null) || $offer['id']<=0 ||
            !is_int($offer['group_id']??null) || $offer['group_id']<=0 ||
            !is_int($offer['priority']??null) || isset($ids[$offer['id']]))
            throw new InvalidArgumentException('trial_preview_input');
        $ids[$offer['id']]=true;
    }
    usort($offers,static fn(array $a,array $b): int =>
        ($b['priority']<=>$a['priority']) ?: ($a['id']<=>$b['id']));
    return achbotAudienceConsistent($db,false,static function() use($db,$userId,$offers,$now): array {
        $q=achbotProviderStatement($db,'SELECT id FROM users WHERE userid=? LIMIT 2','i',[$userId]);
        try {$users=$q->get_result()->fetch_all(MYSQLI_ASSOC);}
        finally {$q->close();}
        if (count($users)!==1) throw new DomainException('trial_preview_owner_ambiguous');
        $groups=[];$matched=[];$unavailable=[];
        foreach ($offers as $offer) {
            $id=$offer['group_id'];
            if (!array_key_exists($id,$groups)) {
                $group=achbotSegmentRead($db,$id,$now);
                $missing=$group===null;
                foreach ($group['dependencies']??[] as $dependency)
                    if ($dependency['revision']===null) $missing=true;
                $groups[$id]=$missing?null:[
                    'revision'=>$group['revision'],
                    'matched'=>achbotAudienceMatches($db,$userId,$group['definition'],$now)
                ];
            }
            $group=$groups[$id];
            if ($group===null) $unavailable[]=$offer['id'];
            elseif ($group['matched']) $matched[]=[
                'id'=>$offer['id'],'group_id'=>$id,'priority'=>$offer['priority'],
                'group_revision'=>$group['revision']
            ];
        }
        return ['matched'=>$matched,'unavailable'=>$unavailable];
    });
}

/**
 * Exact, read-only current snapshot, treating the selected offer as open and
 * within its window. Other offers participate only while open and current.
 * Audience plans operate on aligned pages; history is fetched once per page,
 * not once per customer. Unknown audience facts are reported separately.
 */
function achbotTrialOfferAudiencePreview(mysqli $db,int $offerId,int $now,?string $revision=null,?array $within=null): array {
    return achbotAudienceConsistent($db,false,static function() use($db,$offerId,$now,$revision,$within): array {
        $offers=achbotTrialOfferList($db);$selected=null;$active=[];
        foreach ($offers as $offer) {
            if ((int)$offer['id']===$offerId) $selected=$offer;
            if ((int)$offer['id']===$offerId || ($offer['status']==='open' &&
                ($offer['starts_at']===null || $now>=(int)$offer['starts_at']) &&
                ($offer['ends_at']===null || $now<(int)$offer['ends_at']))) $active[]=$offer;
        }
        if (!$selected) throw new DomainException('trial_offer_stale');
        if ($revision!==null && !hash_equals($selected['revision'],$revision)) throw new DomainException('trial_offer_stale');
        $plans=[];$groups=[];$availableOffers=[];
        foreach ($active as $offer) {
            $gid=(int)$offer['group_id'];
            if (!array_key_exists($gid,$groups)) {
                $group=achbotSegmentRead($db,$gid,$now);
                foreach ($group['dependencies']??[] as $dependency)
                    if ($dependency['revision']===null) $group=null;
                $groups[$gid]=$group===null?null:achbotAudienceExecutionPlan($group['definition'],$now);
            }
            if ($groups[$gid]===null) {
                if ((int)$offer['id']===$offerId) return ['unavailable'=>[$offerId]];
                continue;
            }
            $plans[(int)$offer['id']]=$groups[$gid];
            $availableOffers[]=$offer;
        }
        // Match claim-time selection: unavailable competitors cannot win.
        $active=$availableOffers;
        $availability=[];
        foreach ($active as $offer) {
            $plan=achbotProviderRow($db,'SELECT p.id FROM server_plans p JOIN server_info i ON i.id=p.server_id
                JOIN server_config c ON c.id=p.server_id JOIN server_categories cat ON cat.id=p.catid
                WHERE p.id=? AND p.server_id=? AND p.active=1 AND p.price=0 AND i.active=1 AND i.state=1
                AND i.ucount>0 AND cat.active=1 AND cat.parent=0','ii',[(int)$offer['plan_id'],(int)$offer['server_id']]);
            $availability[(int)$offer['id']]=$plan!==null &&
                achbotSupportsPlan($db,(int)$offer['plan_id'],(int)$offer['server_id'],false,false,true) &&
                achbotPlanUnit($offer,'days',false,$now)!==null;
        }
        $available=$availability[$offerId];
        $out=['unavailable'=>[],'plan_available'=>$available,'eligible'=>0,'overlap'=>0,'winner'=>0,'unknown'=>0];
        $scope=$within===null?null:achbotAudienceExecutionPlan($within,$now);
        $cursor=null;$query=['where'=>'u.userid>0','fields'=>'u.step,u.freetrial'];
        do {
            $pages=[];$groupPages=[];$first=null;
            foreach ($active as $offer) {
                $id=(int)$offer['id'];$gid=(int)$offer['group_id'];
                if (!array_key_exists($gid,$groupPages))
                    $groupPages[$gid]=achbotAudiencePlanPage($db,$plans[$id],$cursor,$query);
                $page=$groupPages[$gid];
                if ($first===null) $first=$page;
                elseif (array_keys($first)!==array_keys($page)) throw new RuntimeException('audience_snapshot_changed');
                $pages[$id]=$page;
            }
            if (!$first) break;
            $scopeRows=$scope===null?null:achbotAudiencePlanPage($db,$scope,$cursor,$query);
            if ($scopeRows!==null && array_keys($first)!==array_keys($scopeRows)) throw new RuntimeException('audience_snapshot_changed');
            $uids=array_column($first,'userid');[$where,$params]=achbotAudienceIn('actor_userid',$uids);
            $received=[];$pending=[];$claims=[];
            $q=achbotProviderStatement($db,"SELECT DISTINCT actor_userid FROM service_effects WHERE $where
                AND source_kind IN ('free_trial','free_trial_offer') AND effect_kind='create'
                AND state IN ('verified','local_recorded')",str_repeat('i',count($params)),$params);
            try {foreach ($q->get_result() as $row) $received[(int)$row['actor_userid']]=true;}
            finally {$q->close();}
            [$where,$params]=achbotAudienceIn('c.userid',$uids);
            $q=achbotProviderStatement($db,"SELECT c.userid,c.offer_id,c.round_no,c.dispatch_failed,
                EXISTS (SELECT 1 FROM service_effects e WHERE e.source_kind='free_trial_offer'
                AND e.source_ref=CONCAT('trial_offer:',c.userid,':',c.id) AND e.ordinal=1) AS has_effect
                FROM trial_claims c WHERE $where",str_repeat('i',count($params)),$params);
            try {foreach ($q->get_result() as $row) {
                $uid=(int)$row['userid'];
                $claims[$uid][(int)$row['offer_id']][(int)$row['round_no']]=true;
                if (!(int)$row['dispatch_failed'] || (int)$row['has_effect']) $pending[$uid]=true;
            }} finally {$q->close();}
            foreach ($first as $rowId=>$row) {
                $uid=$row['userid'];
                if (in_array($row['step'],['banned','Bot_Blocked'],true)) continue;
                if ($scopeRows!==null && $scopeRows[$rowId]['matched']!==true) {
                    if ($scopeRows[$rowId]['matched']===null) ++$out['unknown'];
                    continue;
                }
                $had=$row['freetrial']==='used' || isset($received[$uid]);
                $wait=$row['freetrial']==='reserved' || isset($pending[$uid]);
                $candidates=[];$unknown=false;
                foreach ($active as $offer) {
                    $id=(int)$offer['id'];
                    if ($pages[$id][$rowId]['userid']!==$uid) throw new RuntimeException('audience_snapshot_changed');
                    $own=isset($claims[$uid][$id][(int)$offer['current_round']]);
                    $eligible=match($offer['eligibility']) {
                        'first'=>!$had && !$wait,'regrant'=>$had,'both'=>$had || !$wait,
                        default=>throw new DomainException('trial_offer_terms')
                    };
                    if (!$eligible && !$own) continue;
                    $matched=$pages[$id][$rowId]['matched'];
                    if ($matched===null) $unknown=true;
                    elseif ($matched) $candidates[$id]=$own;
                }
                if ($unknown) {++$out['unknown'];continue;}
                if (!array_key_exists($offerId,$candidates) || $candidates[$offerId]) continue;
                ++$out['eligible'];
                if (count($candidates)>1) ++$out['overlap'];
                // Claims also skip higher-priority offers whose plan is unavailable.
                foreach ($candidates as $id=>$_own) {
                    if (!$availability[$id]) continue;
                    if ($id===$offerId) ++$out['winner'];
                    break;
                }
            }
            $cursor=end($first);
        } while (count($first)===4096);
        return $out;
    });
}
