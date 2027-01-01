<?php
/** Shared purchase eligibility, catalogue and customer presentation. */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
use AchBot\Presentation\Commerce;
use AchBot\Telegram\Presentation\Authored;
use AchBot\Telegram\Presentation\CatalogOffsets;

require_once __DIR__ . '/../../messages/loader.php'; // ACHBOT_TEXT_CATALOG

require_once __DIR__.'/../Panel/ProviderRuntime.php';
require_once __DIR__.'/../Panel/ProviderStorage.php';
require_once __DIR__.'/../Plans/Addons.php';
require_once __DIR__.'/../Subscription/Presentation.php';
require_once __DIR__.'/../Presentation/Commerce.php';

if (!function_exists('getPlanDetails')) {
    function getPlanDetails($connection, $planId)
    {
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
        $stmt->bind_param("i", $planId);
        $stmt->execute();
        $plan = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$plan) {
            alert(\achbotMessage('purchase.core.get_plan_details.alert.93f191e066'));
            exit;
        }

        $days   = achbotPlanUnit($plan,'days');
        $vol    = achbotPlanUnit($plan,'volume');
        $price  = isset($plan['price']) ? (int)$plan['price'] : 0;
        $date   = time();

        return [
            'plan'             => $plan,
            'days'             => $days,
            'volume'           => $vol,
            'price'            => $price,
            'date'             => $date,
        ];
    }
}

if (!function_exists('ensureServerCapacity')) {
    function ensureServerCapacity(mysqli $connection, int $server_id): void
    {
        $server = achbotProviderRow($connection, 'SELECT ucount FROM server_info WHERE id=?', 'i', [$server_id]);
        if (!$server || (int)$server['ucount'] <= 0) {
            alert(\achbotMessage('legacy_messages.out_of_server_capacity'));
            exit;
        }
    }
}

// Physical Panel Groups are administrator-declared identities. Different
// connection endpoints and credentials may address the same physical panel.
if (!function_exists('achbotGroupNameValid')) {
    function achbotGroupNameValid($name) {
        $name = is_string($name) ? $name : '';
        // Reject ALL line breaks, including trailing ones before trimming.
        // 60 Unicode characters fit setting.value TEXT, including emoji.
        if (preg_match('/\R/u', $name) !== 0) return false;
        $name = trim($name);
        return $name !== '' && preg_match('/\A.{1,60}\z/u', $name) === 1;
    }
}
if (!function_exists('achbotListPanelGroups')) {
    function achbotListPanelGroups($connection) {
        $stmt = $connection->prepare(
            "SELECT id, value AS name FROM setting WHERE type = 'ACHBOT_PANEL_GROUP' ORDER BY id"
        );
        $stmt->execute();
        $result = $stmt->get_result();
        $groups = [];
        while ($row = $result->fetch_assoc()) {
            $groups[] = ['id'=>(int)$row['id'], 'name'=>(string)$row['name']];
        }
        $stmt->close();
        return $groups;
    }
}
if (!function_exists('achbotCreatePanelGroupRecord')) {
    function achbotCreatePanelGroupRecord($connection, $name) {
        if (!achbotGroupNameValid($name)) return null;
        $name = trim((string)$name);
        // No extra schema/index is authorized. MariaDB's connection-scoped
        // advisory lock serializes ALL group-name checks and inserts.
        // This helper owns its transaction: release the lock only AFTER
        // commit/rollback so another creator cannot observe uncommitted data.
        $lockName = achbotDatabaseLockName($connection,'settings:panel-groups');
        $held = false;
        $begun = false;
        try {
            $row = achbotProviderRow($connection,'SELECT GET_LOCK(?,10) AS acquired','s',[$lockName]);
            $held = (int)($row['acquired']??0)===1;
            if (!$held) throw new RuntimeException('panel_group_create_lock_unavailable');
            if (!$connection->begin_transaction()) throw new RuntimeException('panel_group_begin_failed');
            $begun = true;
            $row = achbotProviderRow($connection,
                "SELECT id FROM setting WHERE type='ACHBOT_PANEL_GROUP' AND value=? LIMIT 1",'s',[$name]);
            if ($row) return null;
            $stmt = achbotProviderStatement($connection,
                "INSERT INTO setting(type,value) VALUES ('ACHBOT_PANEL_GROUP',?)",'s',[$name]);
            $id = (int)$stmt->insert_id;
            $count = $stmt->affected_rows;
            $stmt->close();
            if ($id<=0 || $count!==1) throw new RuntimeException('panel_group_insert_failed');
            if (!$connection->commit()) throw new RuntimeException('panel_group_commit_uncertain');
            $begun = false;
            return $id;
        } finally {
            if ($begun) {
                try {$connection->rollback();} catch (Throwable $ignored) {}
            }
            if ($held) {
                try {achbotProviderRow($connection,'SELECT RELEASE_LOCK(?) AS released','s',[$lockName]);}
                catch (Throwable $ignored) {}
            }
        }
    }
}
if (!function_exists('achbotSetPanelGroupRecord')) {
    function achbotSetPanelGroupRecord($connection, $serverId, $groupId) {
        // Caller must own SQL transaction and server_config row lock.
        $serverId = (int)$serverId;
        $groupId = ($groupId === null || (int)$groupId === 0) ? null : (int)$groupId;
        if ($serverId <= 0 || ($groupId !== null && $groupId <= 0)) {
            throw new \InvalidArgumentException('invalid_panel_group_assignment');
        }
        if ($groupId !== null) {
            $stmt = $connection->prepare(
                "SELECT id FROM setting WHERE id = ? AND type = 'ACHBOT_PANEL_GROUP' FOR UPDATE"
            );
            $stmt->bind_param('i', $groupId);
            $stmt->execute();
            $exists = $stmt->get_result()->num_rows === 1;
            $stmt->close();
            if (!$exists) throw new \RuntimeException('unknown_panel_group');
        }
        // Panel Group is the administrator's declaration of real physical-panel
        // identity. Assigning it is configuration only: existing orders,
        // plans, invoices, provider effects and unfinished journals never
        // restrict this editor and are not mutated by it. The downstream
        // operations must independently recheck their own pinned identities.
        $groupStmt=$connection->prepare(
            'SELECT id FROM server_info WHERE id=? FOR UPDATE');
        $groupStmt->bind_param('i',$serverId);$groupStmt->execute();
        $groupRow=$groupStmt->get_result()->fetch_assoc();$groupStmt->close();
        if (!$groupRow) throw new \RuntimeException('group_target_unavailable');
        $stmt = $connection->prepare("UPDATE server_info SET panel_group_id = ? WHERE id = ?");
        $stmt->bind_param('ii', $groupId, $serverId);
        $stmt->execute();
        $stmt->close();
    }
}
if (!function_exists('achbotDeletePanelGroupRecord')) {
    function achbotDeletePanelGroupRecord($connection, $groupId) {
        $groupId = (int)$groupId;
        if ($groupId <= 0) return false;
        $stmt = $connection->prepare(
            "DELETE FROM setting WHERE id = ?
               AND type = 'ACHBOT_PANEL_GROUP'
               AND NOT EXISTS (SELECT 1 FROM server_info WHERE panel_group_id = ?)"
        );
        $stmt->bind_param('ii', $groupId, $groupId);
        $stmt->execute();
        $success = $stmt->affected_rows === 1;
        $stmt->close();
        return $success;
    }
}
// Group membership declares physical identity; it does not authorize a
// Native account mutation. The stable group ID remains the setting row PK.
if (!function_exists('achbotPanelGroups')) {
    function achbotPanelGroups($db): array { return achbotListPanelGroups($db); }
    function achbotPanelGroup($db,int $serverId): ?array {
        if ($serverId<=0) return null;
        $s=$db->prepare("SELECT g.id,g.value AS name,c.type FROM server_info i
            JOIN server_config c ON c.id=i.id
            JOIN setting g ON g.id=i.panel_group_id AND g.type='ACHBOT_PANEL_GROUP'
            WHERE i.id=? LIMIT 1");
        $s->bind_param('i',$serverId);$s->execute();
        $row=$s->get_result()->fetch_assoc();$s->close();
        return $row && achbotSupportsProviderType($row['type']) ? ['id'=>(int)$row['id'],'name'=>(string)$row['name']] : null;
    }
    function achbotSetPanelGroup($db,int $serverId,int $groupId): void {
        $s=$db->prepare("SELECT c.type FROM server_config c
            JOIN server_info i ON i.id=c.id WHERE c.id=? FOR UPDATE");
        $s->bind_param('i',$serverId);$s->execute();$row=$s->get_result()->fetch_assoc();$s->close();
        if (!$row || !achbotSupportsProviderType($row['type']))
            throw new \RuntimeException('panel_group_server_unavailable');
        achbotSetPanelGroupRecord($db,$serverId,$groupId);
    }
    function achbotSamePanelGroup($db,int $sourceId,int $targetId): bool {
        if ($sourceId<1 || $targetId<1 || $sourceId===$targetId) return false;
        $a=achbotPanelGroup($db,$sourceId);
        $b=achbotPanelGroup($db,$targetId);
        return $a!==null && $b!==null && $a['id']===$b['id'];
    }
}

/** Fresh native baseline shared by add-on selection and pre-payment checks. */
if (!function_exists('achbotOrderAddonEligibility')) {
function achbotOrderAddonEligibility($connection,array $order,string $kind,?array $nativeContext=null): array {
    $out=['eligible'=>false,'reason'=>'unknown'];
    if (!($connection instanceof mysqli) || !in_array($kind,['day','volume'],true) ||
        (int)($order['id']??0)<=0 || (int)($order['server_id']??0)<=0 ||
        !is_string($order['remark']??null) || $order['remark']==='') return $out;
    require_once __DIR__.'/../Panel/ServiceLifecycle.php';
    if (!achbotServerCommerceAvailable($connection,(int)$order['server_id'],false))
        return ['eligible'=>false,'reason'=>'server_renewal_disabled'];
    $native=$nativeContext===null?achbotServiceObserve((int)$order['server_id'],$order['remark']):($nativeContext['observation']??[]);
    if (!$native['verified'] || !in_array($native['status'],['active','disabled','expired','limited'],true)) return $out;
    if ($native['expire']===null) return ['eligible'=>false,'reason'=>'unlimited_time'];
    // Existing day extensions may revive an expired finite account. Volume
    // extensions preserve its date and therefore require a still-valid date.
    if ($kind==='volume' && $native['expire']<=time()) return ['eligible'=>false,'reason'=>'expired'];
    if ($kind==='volume' && $native['quota']===null) return ['eligible'=>false,'reason'=>'unlimited_volume'];
    return ['eligible'=>true,'reason'=>''];
}
}

/**
 * Provider-independent nonpaid gift modification boundary. Paid mutations
 * use the funded service engine. Native effects require verified readback.
 */
if (!function_exists('achbotApplyServiceEdit')) {
    function achbotApplyServiceEdit($db, $serverId, array $change,
                                   ?array $giftTarget=null): object {
        $serverId=(int)$serverId;
        if (!($db instanceof mysqli) || $serverId<=0 ||
            !isset($change['remark']) ||
            !is_string($change['remark']) || $change['remark']==='')
            return (object)['success'=>false,'uncertain'=>false,
                'msg'=>'service_edit_invalid_request'];

        // Paid edits have exactly one entry point: the funded service engine.
        if ($giftTarget===null || array_diff(array_keys($change),['remark','order_id','plus_day','plus_volume','operation_key']))
            return (object)['success'=>false,'uncertain'=>false,'msg'=>'service_edit_invalid_request'];
        $stmt=$db->prepare('SELECT type FROM server_config WHERE id=?');
        if (!$stmt) return (object)['success'=>false,'uncertain'=>true,
                                   'msg'=>'service_adapter_lookup_unavailable'];
        $stmt->bind_param('i',$serverId);
        if (!$stmt->execute()) {
            $stmt->close();
            return (object)['success'=>false,'uncertain'=>true,
                            'msg'=>'service_adapter_lookup_unavailable'];
        }
        $panel=$stmt->get_result()->fetch_assoc();
        $stmt->close();
        $type=(string)($panel['type']??'');
        if ($giftTarget!==null) {
            require_once __DIR__ . '/../Subscription/GiftBatch.php';
            if (!achbotSupportsProviderType($type) ||
                !achbotGiftTargetMatches($db,$serverId,$giftTarget))
                return (object)['success'=>false,'uncertain'=>true,
                                'msg'=>'gift_service_target_changed'];
        }
        // The transport-specific code only exists inside its own adapter.
        // No speculative fallback or implicit behavior for future panels.
        $outcome=achbotProviderServiceEdit($db,$type,$serverId,$change,$giftTarget);
        if (!is_object($outcome) && !is_array($outcome))
            return (object)['success'=>false,'uncertain'=>true,
                            'msg'=>'service_edit_invalid_outcome'];
        $outcome=is_array($outcome)?(object)$outcome:$outcome;
        if (($outcome->success??false)!==true) return $outcome;
        // Every adapter must expose a verified, absolute remote readback.
        if (($outcome->verified??false)!==true ||
            !isset($outcome->applied_expire,$outcome->applied_bytes) ||
            !is_numeric($outcome->applied_expire) ||
            !is_numeric($outcome->applied_bytes) ||
            (int)$outcome->applied_expire<=0 ||
            (int)$outcome->applied_bytes<0)
            return (object)['success'=>false,'uncertain'=>true,
                            'msg'=>'service_edit_unverified_outcome'];
        return $outcome;
    }
}

if (!function_exists('getServerInfoAndConfig')) {
    function getServerInfoAndConfig($connection, $server_id)
    {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $serverInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $serverConfig = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$serverInfo || !$serverConfig) {
            alert(\achbotMessage('purchase.core.get_server_info_and_config.alert.c0552cb2f5'));
            exit;
        }

        return [$serverInfo, $serverConfig];
    }
}

if (!function_exists('buildRemark')) {
    function buildRemark($botState, $srv_remark, $description, $userId, $forcedRemark = null)
    {
        if ($forcedRemark !== null && $forcedRemark !== '') {
            return $forcedRemark;
        }

        $remarkMode = $botState['remark'] ?? '';

        if ($remarkMode === "digits") {
            $rnd = rand(10000, 99999);
            return "{$srv_remark}-{$rnd}";
        } elseif ($remarkMode === "manual") {
            return $description;
        } else {
            $rnd = rand(10000, 99999);
            return "{$srv_remark}-{$userId}-{$rnd}";
        }
    }
}

// Only bounded, internally defined reasons may be forwarded to Telegram
// operators. Never send provider response bodies or Throwable::getMessage().
// One canonical purchase bootstrap for webhook, payment return and scheduled consumers.
require_once __DIR__.'/../Subscription/Delivery.php';
require_once __DIR__.'/OrderWrites.php';
require_once __DIR__.'/../Finance/ReferralReward.php';
require_once __DIR__.'/AgentPricing.php';
require_once __DIR__.'/../Finance/ReceiptHelpers.php';

/** Shared current structural offering selection. The purpose determines
 * commercial eligibility, not provider compatibility alone. */
function achbotAvailablePlans(mysqli $db,?int $server=null,?int $category=null,string $purpose='standard',?int $planId=null,bool $strictObservation=false): array {
    require_once __DIR__.'/../Panel/ProviderRuntime.php';
    $price=match($purpose) {
        'standard'=>' AND p.price>0',
        'trial'=>' AND p.price=0',
        'admin'=>' AND p.price>=0',
        default=>throw new InvalidArgumentException('offering_purpose_invalid')
    };
    // The ordinary catalogue keeps its existing fail-closed filters.
    // Observation retains an orphaned logical/config identity until the
    // shared Native support reader can classify it. Known local negatives
    // (including an explicitly disabled server) still exclude the plan.
    $join=$strictObservation?'LEFT JOIN':'JOIN';
    $serverCondition='si.active=1 AND si.state=1 AND si.ucount>0';
    $providerCondition=$strictObservation?'':'sc.type IN ('.achbotProviderSqlTypes().') AND ';
    if ($strictObservation) $serverCondition='(si.id IS NULL OR ('.$serverCondition.'))';
    $sql="SELECT p.*,si.title AS server_title,si.flag AS server_flag,si.ucount AS capacity,
        cat.title AS category_title
        FROM server_plans p $join server_config sc ON sc.id=p.server_id
        $join server_info si ON si.id=p.server_id JOIN server_categories cat ON cat.id=p.catid
        WHERE ".$providerCondition.$serverCondition." AND p.active=1 AND cat.active=1 AND cat.parent=0".$price;
    $types='';$values=[];
    if ($server!==null) {$sql.=' AND p.server_id=?';$types.='i';$values[]=$server;}
    if ($category!==null) {$sql.=' AND p.catid=?';$types.='i';$values[]=$category;}
    if ($planId!==null) {$sql.=' AND p.id=?';$types.='i';$values[]=$planId;}
    $s=achbotProviderStatement($db,$sql.' ORDER BY p.id',$types,$values);
    $rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();
    return array_values(array_filter($rows,static fn($p)=>achbotSupportsPlan($db,(int)$p['id'],(int)$p['server_id'],false,false,$strictObservation)));
}

/** Existing custom purchasing is a separate enabled offering, with configured
 * per-unit prices. Only ordinary saleable plans may be used as templates;
 * zero-base-price plans are reserved for the dedicated trial route. */
function achbotCustomUnitRate(mixed $raw): ?int {
    if (!is_int($raw) && !is_string($raw)) return null;
    $rate=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    return $rate===false?null:$rate;
}
function achbotCustomPurchaseEnabled(array $states,string $mode): bool {
    if (($states['plandelkhahState']??'off')!=='on' || !in_array($mode,['none','one'],true))
        return false;
    foreach (['gbPrice','dayPrice'] as $key)
        if (achbotCustomUnitRate($states[$key]??null)===null) return false;
    return true;
}
function achbotSaleablePlans(mysqli $db,?int $server=null,?int $category=null): array {
    return achbotAvailablePlans($db,$server,$category,'standard');
}

function achbotPurchaseEntryMode(string $action): ?string {
    return match ($action) {
        'buySubscription'=>'none',
        'agentOneBuy'=>'one',
        'agentMuchBuy'=>'much',
        default=>null,
    };
}

function achbotPurchaseModeAllowed(array $user,array $states,string $mode): bool {
    return $mode==='none' || (in_array($mode,['one','much'],true) &&
        achbotAgencyActive($user,$states));
}

/**
 * A previously offered button or an open editor can outlive its access.
 * A null mode leaves the existing custom template lookup in charge of its
 * own mode error. Catalogue discovery and financial admission recheck access.
 */
function achbotPurchaseRouteDenied($update,int $actor,int $primary,array $user,array $states,?string $mode,bool $shortcut=false): bool {
    if (!achbotCustomerSaleAllowed($states,$actor,$primary)) {
        $error=achbotMessage('legacy_messages.selling_is_off');
    } elseif ($mode!==null && !achbotPurchaseModeAllowed($user,$states,$mode)) {
        $error=achbotMessage('purchase.catalogue.alert.10fd7f4fa9');
    } else {
        return false;
    }

    $callback=isset($update->callback_query);
    if (\AchBot\Telegram\Conversation\source($update,$actor,$callback)) {
        if ($callback && !$shortcut) alert($error);
        else sendMessage($error,null,'HTML');
    }
    return true;
}

/** Custom purchase uses the same commercial templates as standard.
 * Payment-method discovery belongs to checkout, after the price is known. */
function achbotCustomerCustomPlans(mysqli $db,array $user,array $states,string $mode,int $actor,int $primary,?int $server=null,?int $category=null): array {
    if (!achbotCustomPurchaseEnabled($states,$mode)) return [];
    return achbotCustomerPurchasePlans($db,$user,$states,$mode,$actor,$primary,$server,$category);
}

/** Select a template from the same current eligible custom catalogue. */
function achbotCustomerCustomPlan(mysqli $db,array $user,array $states,string $mode,int $actor,int $primary,int $category,int $planId): ?array {
    foreach (achbotCustomerCustomPlans($db,$user,$states,$mode,$actor,$primary,null,$category) as $candidate)
        if ((int)$candidate['id']===$planId) return $candidate;
    return null;
}

/** Shared presentation helpers: consume observed amounts/units only. */
function achbotPurchaseCardMoney(int $amount): string {
    return $amount===0?achbotMessage('labels.free_price'):
        number_format($amount).achbotMessage('labels.currency_toman_suffix');
}
function achbotPurchaseCardSections(array $sections): string {
    return CatalogOffsets::join("\n\n",array_filter($sections,static fn($s)=>$s!==''));
}
/**
 * Unit grants are per subscription. Compare the original and effective
 * dimensions of the same verified quote, including fractional base plans.
 * Zero is unlimited only for a plan-backed subscription, never an absent add-on.
 */
function achbotPurchaseCardUnits(array $base,array $total,bool $checkout=false): array {
    $units=[];$gifts=[];$comparison=[];
    $compare=$checkout && ($total['volume']!==$base['volume'] || $total['days']!==$base['days']);
    foreach (['volume','days'] as $field) {
        $value=$total[$field];$original=$base[$field];
        if ($value===null || $original===null) continue;
        $unlimited=$field==='volume' && $original===0 && $value===0 &&
            achbotQuotePlanBacked($total) && ($total['kind']!=='RENEW' || ($total['order_id']??0)>0);
        if ($value===0 && $original===0 && !$unlimited) continue;
        $final=$field==='volume'?achbotSubscriptionVolumeLabel($value):achbotUnitLabel($value,$field);
        $bonus=achbotUnitWholeDelta($value,$original,$field);
        if ($compare) {
            $comparison[$field]=[
                'base'=>$unlimited?$final:($original===0?'—':achbotUnitLabel($original,$field)),
                'gift'=>$bonus>0?achbotUnitLabel($bonus,$field):'—',
                'final'=>$final,
            ];
            $final=achbotMessage('payment.discounts.units_comparison',$comparison[$field]);
        } elseif ($bonus>0) {
            $gifts[]=$field==='volume'?achbotMessageHtml('purchase.catalogue.offer_volume',['volume'=>$bonus]):
                achbotMessageHtml('purchase.catalogue.offer_days',['days'=>$bonus]);
        }
        $units[]=achbotMessageHtml($checkout?
            ($field==='volume'?'payment.discounts.card_base_volume':'payment.discounts.card_base_days'):
            ($field==='volume'?'purchase.catalogue.detail_volume':'purchase.catalogue.detail_days'),['total'=>$final]);
    }
    return [CatalogOffsets::join("\n",$units),CatalogOffsets::join("\n",$gifts),$comparison];
}
/** Join optional literal descriptions once; a checkout reserves its fixed facts
 * and action guidance before fitting the optional text to Telegram's budget. */
function achbotPurchaseCardDescription(array $parts,?int $budget=null,array $icons=[]): string {
    $unique=[];$rendered=[];
    $room=$budget===null?null:$budget-\AchBot\Subscription\Presentation\textLength(
        achbotMessage('purchase.catalogue.detail_description',['description'=>'']));
    if ($room!==null && $room<2) return '';
    foreach ($parts as $i=>$raw) {
        [$text,$meta]=Authored::combine([[(string)$raw,$icons[$i]??[]]]);
        if ($text!=='' && !isset($unique[$text])) $unique[$text]=[$text,$meta];
    }
    if (!$unique) return '';
    $literal=implode("\n",array_column($unique,0));
    $cut=$room!==null && intdiv(strlen(mb_convert_encoding($literal,'UTF-16LE','UTF-8')),2)>$room;
    if ($cut) {
        preg_match_all('/\X/u',$literal,$matches);
        $visible='';
        foreach ($matches[0] as $glyph) {
            $room-=intdiv(strlen(mb_convert_encoding($glyph,'UTF-16LE','UTF-8')),2);
            if ($room<1) break;
            $visible.=$glyph;
        }
        $literal=rtrim($visible);
    }
    $remaining=strlen($literal);
    foreach ($unique as [$part,$meta]) {
        if ($remaining<=0) break;
        $rendered[]=Authored::html($part,$meta,substr($part,0,$remaining));
        $remaining-=strlen($part)+1;
    }
    if ($cut) {
        if (!$rendered) $rendered[]='';
        $rendered[array_key_last($rendered)].='…';
    }
    return achbotMessage('purchase.catalogue.detail_description',['description'=>implode("\n",$rendered)]);
}
/** The contextual header uses the same eligible catalogue facts as its plans. */
function achbotCatalogueContextRow(array $plan): array {
    // Only the first field can own Telegram's single leading Inline icon.
    $service=$plan['server_title'];
    $text=achbotMessage('purchase.catalogue.context_header',[
        'service'=>$service,'category'=>$plan['category_title']]);
    return [Authored::button($text,Authored::get('server',(int)$plan['server_id']),$service)+['callback_data'=>'wizwizch']];
}
function achbotCatalogueContextHtml(?string $service,?string $category,array $plan=[]): string {
    return CatalogOffsets::join("\n",achbotCatalogueContextLines($service,$category,$plan));
}
function achbotCatalogueContextLines(?string $service,?string $category,array $plan): array {
    $unknown=achbotMessage('purchase.catalogue.context_unknown');
    $service=trim((string)$service)!==''?$service:$unknown;
    $category=trim((string)$category)!==''?$category:$unknown;
    return [
        achbotMessage('purchase.catalogue.context_service',[
            'service'=>Authored::html($service,Authored::get('server',(int)($plan['server_id']??0)))]),
        achbotMessage('purchase.catalogue.context_category',[
            'category'=>Authored::html($category,Authored::get('category',(int)($plan['catid']??0)))])
    ];
}
function achbotCataloguePlanPresentation(array $plan,int $price,?array $offer,?array $rates=null,bool $detail=false,bool $includeBasePlan=false): array {
    $name=(string)$plan['title'];
    $description=trim((string)($plan['descr']??''));
    $conditional=$offer!==null && ($offer['conditional']??true);
    $fact=$offer!==null && !$conditional?$offer['fact']:null;
    $hasDetails=$description!=='' || $offer!==null;
    $marker=$fact!==null?'🎁 ':($hasDetails?'📃 ':'');
    $final=$fact!==null?$fact['base']-$fact['saving']:$price;
    $suffix=$rates===null?' - '.achbotPurchaseCardMoney($final):'';
    if (!$hasDetails && !$includeBasePlan) return ['prefix'=>$marker,'suffix'=>$suffix,'pages'=>[]];
    $planId=(int)($plan['id']??0);
    $promoId=(int)($fact['id']??0);
    $title=achbotMessage('purchase.catalogue.detail_title',['name'=>Authored::html($name,Authored::get('plan',$planId))]);
    $units='';$gifts='';$prices=[];$descriptions=[$plan['descr']??''];
    $config=$fact['terms']['config']??[];
    $offerName=trim((string)($config['public_title']??''));
    if ($rates!==null) {
        $units=achbotMessageHtml('purchase.catalogue.detail_custom_rates',[
            'volume'=>achbotPurchaseCardMoney($rates['volume']),
            'days'=>achbotPurchaseCardMoney($rates['days'])]);
    } else {
        $base=['volume'=>$fact['base_volume']??achbotPlanUnit($plan,'volume',true,0),
            'days'=>$fact['base_days']??achbotPlanUnit($plan,'days',true,0)];
        $total=['kind'=>'BUY','variant'=>'standard',
            'volume'=>$fact['volume']??$base['volume'],'days'=>$fact['days']??$base['days']];
        [$units,$gifts]=achbotPurchaseCardUnits($base,$total);
        if ($fact!==null && $fact['saving']>0) {
            $prices[]=achbotMessageHtml('purchase.catalogue.detail_base',['price'=>achbotPurchaseCardMoney($fact['base'])]);
            $prices[]=achbotMessageHtml('purchase.catalogue.detail_discount',['saving'=>achbotPurchaseCardMoney($fact['saving'])]);
        }
        $prices[]=achbotMessageHtml('purchase.catalogue.detail_price',['price'=>achbotPurchaseCardMoney($final)]);
    }
    $offerText=$offerName!==''?achbotMessage('purchase.catalogue.detail_offer',['name'=>Authored::html($offerName,Authored::get('promotion',$promoId,'public_title'))]):'';
    $benefits=CatalogOffsets::join("\n",array_filter([$offerText,$gifts],static fn($s)=>$s!==''));
    $descriptions[]=$config['public_description']??'';
    $context=isset($plan['server_title'],$plan['category_title'])?
        achbotCatalogueContextLines($plan['server_title'],$plan['category_title'],$plan):[];
    $condition=$conditional?achbotMessage('purchase.catalogue.detail_conditional'):'';
    $description=achbotPurchaseCardDescription($descriptions,null,[
        Authored::get('plan',$planId,'description'),Authored::get('promotion',$promoId,'public_description')]);
    $body=achbotPurchaseCardSections([$title,CatalogOffsets::join("\n",array_filter([...$context,$units],static fn($v)=>$v!=='')),
        $benefits,CatalogOffsets::join("\n",$prices),$condition,$description]);
    $pages=\AchBot\Subscription\Presentation\messageParts($body);
    $result=['prefix'=>$marker,'suffix'=>$suffix,'pages'=>$pages];
    if ($detail && count($pages)===1)
        $result['rich']=Commerce\plan($title,$context,$units,$prices,$offerText,$gifts,$condition,$description);
    return $result;
}

/** Discover eligible commercial offerings even with no monetary method:
 * a valid discount can make the final command free. Admission still owns
 * sales policy, identity, capacity, quote and actual funding. */
function achbotCustomerPurchasePlans(mysqli $db,array $user,array $states,string $mode,int $actor,int $primary,?int $server=null,?int $category=null): array {
    if (!achbotCustomerSaleAllowed($states,$actor,$primary) || !achbotPurchaseModeAllowed($user,$states,$mode)) return [];
    return achbotSaleablePlans($db,$server,$category);
}

/** Resolve and price one current offering for both the catalogue detail
 * and a registered deep-link destination. No quote or operation is created. */
function achbotCatalogueDetailFacts(mysqli $db,array $user,array $state,int $actor,int $primary,int $pid,int $cid,string $mode,string $variant,int $now): ?array {
    $plans=$variant==='custom'
        ?achbotCustomerCustomPlans($db,$user,$state,$mode,$actor,$primary,null,$cid)
        :achbotCustomerPurchasePlans($db,$user,$state,$mode,$actor,$primary,null,$cid);
    $plan=null;
    foreach ($plans as $candidate) if ((int)$candidate['id']===$pid) {$plan=$candidate;break;}
    if (!$plan) return null;
    $sid=(int)$plan['server_id'];
    $price=achbotStandardPurchasePrice($user,$state,$pid,$sid,(int)$plan['price'],1,$actor,$primary);
    if ($price===null) return null;
    require_once __DIR__.'/../Finance/PromotionRules.php';
    $offer=achbotPromotionCatalogue($db,$actor,$primary,$user,$state,[$plan],$mode,$variant,$now)[$pid]??null;
    $rates=$variant==='custom'?[
        'volume'=>achbotAgencyPrice($user,$state,$pid,$sid,(int)$state['gbPrice'])[0],
        'days'=>achbotAgencyPrice($user,$state,$pid,$sid,(int)$state['dayPrice'])[0]]:null;
    return ['plan'=>$plan,'price'=>$price,'view'=>achbotCataloguePlanPresentation($plan,$price,$offer,$rates,true)];
}
function achbotCatalogueShortcutLabel(array $facts): string {
    $view=$facts['view'];$plan=$facts['plan'];
    return \AchBot\Subscription\Presentation\escape($view['prefix'])
        .Authored::html($plan['title'],Authored::get('plan',(int)$plan['id']))
        .\AchBot\Subscription\Presentation\escape($view['suffix']);
}
function achbotCatalogueDetailProjection(array $facts,string $mode,string $variant,int $page,bool $entry=false): array {
    $plan=$facts['plan'];$pid=(int)$plan['id'];$cid=(int)$plan['catid'];$sid=(int)$plan['server_id'];$view=$facts['view'];
    $back=$variant==='custom'?"selectCustomPlan{$cid}_{$sid}_{$mode}":"selectCategory{$cid}_{$sid}_{$mode}";
    $continue=$variant==='custom'?"selectCustomePlan{$pid}_{$cid}_{$mode}":"selectPlan{$pid}_{$cid}_{$mode}";
    $keys=[[achbotInlineButton(achbotMessage('purchase.catalogue.continue_button'),$continue)]];
    $nav=[];$prefix="catalogueDetail{$pid}_{$cid}_{$mode}_{$variant}_";
    if ($page>0 && isset($view['pages'][$page-1])) $nav[]=['text'=>achbotMessage('purchase.catalogue.previous_page'),'callback_data'=>$prefix.($page-1)];
    if (isset($view['pages'][$page+1])) $nav[]=['text'=>achbotMessage('purchase.catalogue.next_page'),'callback_data'=>$prefix.($page+1)];
    if ($nav) $keys[]=$nav;
    $keys[]=[achbotInlineButton(achbotMessage('legacy_buttons.back_button'),$back)];
    $body=$view['pages'][$page]??($entry && $page===0?
        achbotPurchaseCardSections([achbotCatalogueContextHtml($plan['server_title'],$plan['category_title'],$plan),
            achbotCatalogueShortcutLabel($facts)]):achbotMessage('purchase.catalogue.details_changed'));
    return [$body,json_encode(['inline_keyboard'=>$keys],JSON_THROW_ON_ERROR),$page===0?($view['rich']??null):null];
}

/** A deep link opens an ordinary current catalogue/selection projection,
 * retaining agent purchase modes and all checkout-side revalidation. */
function achbotCataloguePlanShortcut(mysqli $db,array $user,array $state,int $actor,int $primary,array $destination,int $now): array {
    if (!achbotCustomerSaleAllowed($state,$actor,$primary)) return [achbotMessage('legacy_messages.selling_is_off'),null];
    $pid=$destination['plan'];$cid=$destination['category'];
    $agent=achbotAgencyActive($user,$state);$mode=$agent?'one':'none';
    $facts=achbotCatalogueDetailFacts($db,$user,$state,$actor,$primary,$pid,$cid,$mode,'standard',$now);
    if (!$facts) return [achbotMessage('legacy_messages.no_plan_available'),json_encode(['inline_keyboard'=>[
        [['text'=>achbotMessage('legacy_buttons.buy_subscriptions'),'callback_data'=>'shortcutBuy']],
        [['text'=>achbotMessage('legacy_buttons.back_to_main'),'callback_data'=>'navHome']]
    ]],JSON_THROW_ON_ERROR)];
    if (!$agent) return achbotCatalogueDetailProjection($facts,$mode,'standard',0,true);
    // The existing agency single/bulk modes remain the customer's choice.
    // Only the already selected service/category/plan steps are skipped.
    $keys=[];
    foreach (['one'=>'legacy_buttons.agent_one_buy','much'=>'legacy_buttons.agent_much_buy'] as $m=>$label) {
        $f=$m===$mode?$facts:achbotCatalogueDetailFacts($db,$user,$state,$actor,$primary,$pid,$cid,$m,'standard',$now);
        if (!$f) continue;
        $keys[]=[achbotInlineButton(achbotMessage($label),$f['view']['pages']?
            "catalogueDetail{$pid}_{$cid}_{$m}_standard_0":"selectPlan{$pid}_{$cid}_{$m}")];
    }
    $keys[]=[['text'=>achbotMessage('legacy_buttons.back_to_main'),'callback_data'=>'navHome']];
    return [achbotPurchaseCardSections([achbotCatalogueContextHtml($facts['plan']['server_title'],$facts['plan']['category_title'],$facts['plan']),
        achbotCatalogueShortcutLabel($facts),
        achbotMessage('admin_settings.config.get_callback_from_command.message.ce7759512b')]),
        json_encode(['inline_keyboard'=>$keys],JSON_THROW_ON_ERROR)];
}
