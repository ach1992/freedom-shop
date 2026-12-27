<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/../Customers/Segments.php';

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
