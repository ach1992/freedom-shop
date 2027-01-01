<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
use AchBot\Presentation\Commerce;
use AchBot\Presentation\CustomerLayout as Layout;
use AchBot\Telegram\Presentation\Authored;
use AchBot\Telegram\Presentation\CatalogOffsets;

require_once __DIR__.'/../Finance/CheckoutAdmission.php';
require_once __DIR__.'/../Admin/InstanceContent.php';
require_once __DIR__.'/../Telegram/Conversation.php';
require_once __DIR__.'/Core.php';

/** Compact UI coordinates for existing method/network routes. They contain
 * no amount or authorization; the selected original draft owns both. */
function achbotPhoneCheckoutChoice(string $tag): ?array {
    $choice=achbotCheckoutChoiceDefinition($tag);
    return $choice===null?null:['method'=>$choice['method'],'network'=>$choice['network']];
}
function achbotPhoneCheckoutChoiceNeeds(array $needed,string $tag): bool {
    $choice=achbotPhoneCheckoutChoice($tag);
    return $choice!==null&&(isset($needed['tag:'.$tag])||isset($needed[$choice['method']]));
}
function achbotPhoneCheckoutButton(string $tag,string $hash,string $botUrl,array $needed): ?array {
    $choice=achbotCheckoutChoiceDefinition($tag);
    if (!$choice) return null;
    $method=$choice['method'];
    $label=($choice['label'])();
    if (achbotPhoneCheckoutChoiceNeeds($needed,$tag))
        return achbotInlineButton($label.achbotMessage('phone_assurance.required_suffix'),'pv_'.$tag.'_'.$hash);
    if ($choice['kind']==='hosted') {
        $url=achbotPayUxHostedLink($method,$hash,$botUrl);
        return $url===null?null:achbotInlineButton($label,$url,url:true);
    }
    return achbotInlineButton($label,$choice['callback_prefix'].$hash);
}

function achbotCheckoutFreeLabel(string $mode): string {
    return match($mode) {
        'standard','custom'=>achbotMessage('purchase.select_plan.button.8719396e1e'),
        'renew'=>achbotMessage('renewal.free_confirmation.renew'),
        'day'=>achbotMessage('renewal.free_confirmation.day'),
        'volume'=>achbotMessage('renewal.free_confirmation.volume')
    };
}

/** Shared payment rows for every current checkout. Preserve OFF behavior
 * and every established route. Only an eligible, unsatisfied method gets
 * the authenticated step-up action; a resumed selection uses its original
 * payment button and requires a new explicit click, not contact-as-payment. */
function achbotCheckoutPaymentKeyboard(string $mode,string $hash,int $amount,array $methods,string $botUrl,array $needed=[],?string $selected=null,array $choicePrices=[]): array {
    if (!in_array($mode,['standard','custom','renew','day','volume','topup'],true)) throw new InvalidArgumentException('checkout_mode_invalid');
    if ($amount===0 && $mode!=='topup') {
        $label=achbotCheckoutFreeLabel($mode);
        return [[achbotInlineButton($label,'pw_'.$hash)]];
    }
    if ($amount<=0) return [];
    if ($selected!==null) {
        $choice=achbotPhoneCheckoutChoice($selected);
        if ($choice && in_array($choice['method'],$methods,true) &&
            !achbotPhoneCheckoutChoiceNeeds($needed,$selected) && ($mode!=='topup' || achbotCheckoutMethodDefinition($choice['method'])['topup'])) {
            $button=achbotPhoneCheckoutButton($selected,$hash,$botUrl,$needed);
            if ($button!==null) return [[$button],[['text'=>achbotMessage('phone_assurance.back_methods'),'callback_data'=>'pv_back_'.$hash]]];
        }
    }
    $keyboard=[];$renderedGroups=[];
    $registered=achbotCheckoutMenuMethods();
    $groups=achbotCheckoutMenuGroups();
    foreach ($registered as $method=>$definition) {
        if (!in_array($method,$methods,true) || ($mode==='topup' && !$definition['topup'])) continue;
        $group=$definition['group']??null;
        if ($group!==null) {
            if (isset($renderedGroups[$group])) continue;
            $renderedGroups[$group]=true;
            $members=[];
            foreach ($registered as $candidate=>$meta)
                if (($meta['group']??null)===$group && in_array($candidate,$methods,true) &&
                    ($mode!=='topup' || $meta['topup'])) $members[]=$candidate;
            $label=($groups[$group]['label'])();
            if (!array_diff($members,array_keys($needed))) $label.=achbotMessage('phone_assurance.required_suffix');
            $keyboard[]=[achbotInlineButton($label,$groups[$group]['callback_prefix'].$hash)];
        } else {
            foreach ($definition['choices'] as $tag=>$unused) {
                $button=achbotPhoneCheckoutButton($tag,$hash,$botUrl,$needed);
                if ($button!==null) {
                    if ($definition['kind']==='wallet'&&($choicePrices[$tag]['price']??null)===0)
                        $button=achbotInlineButton(achbotMessage('payment.discounts.confirm_free_method'),$button['callback_data']);
                    $keyboard[]=[$button];
                }
            }
        }
    }
    return $keyboard;
}

/** Publish a typed coupon replacement only after preserving its current
 * projection owner. Normal navigation still prefers an exact target edit. */
function achbotCheckoutPublishSelector(mysqli $db,array $pay,string $body,string $keys,?int $preferred,bool $appendAfterInput=false,?array $rich=null,?int $source=null): bool {
    $id=(int)$pay['id'];$actor=(int)$pay['user_id'];$hash=(string)$pay['hash_id'];
    try {
        return achbotPayUxWithLease($db,$id,static function() use ($db,$id,$actor,$hash,$body,$keys,$preferred,$appendAfterInput,$rich,$source): bool {
            $current=achbotProviderRow($db,'SELECT * FROM pays WHERE id=? AND user_id=?','ii',[$id,$actor]);
            if (!$current || !hash_equals((string)$current['hash_id'],$hash) ||
                !achbotPayUxCurrentDraft($current) || !achbotPayUxUnclaimedDraftUsable($db,$current) ||
                achbotPayUxReceiptCancelled($db,$id) || !achbotPayUxDraftWithoutEvidence($db,$id,$actor)) {
                achbotPayUxSyncMessages($db,$id);
                return false;
            }
            $pending=achbotPayUxSelectorReplacementPending($db,$id,$actor);
            $digest=achbotPayUxTextDigest($body,$keys,$rich);
            $publish=static function(?int $mid=null) use(&$rich,$body,$keys,$actor) {
                return Commerce\transmit($rich,$body,static fn($text)=>$mid===null?
                    sendMessage($text,$keys,'HTML',$actor):editText($mid,$text,$keys,'HTML',$actor));
            };
            $q=achbotProviderStatement($db,"SELECT * FROM payment_message_refs
                WHERE pay_row_id=? AND chat_id=? AND purpose IN ('selector','replace_wait') AND retired_reason IS NULL
                ORDER BY (message_id=?) DESC,(synced_digest<=>?) DESC,updated_at DESC,id DESC",
                'iiis',[$id,$actor,$preferred??0,$digest]);
            $refs=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
            if ($preferred!==null && (!$refs || (int)$refs[0]['message_id']!==$preferred)) return false;
            $message=null;
            // For successful typed entry send the full new card FIRST.
            // Retain the old verified target(s) through any transport failure.
            // With an unresolved send, only an exact safe edit is permitted.
            $editOnly=$pending;
            if ($appendAfterInput && !$pending) {
                if (!$refs || !achbotPayUxClaimSelectorReplacement($db,$id,$actor)) return false;
                try {$sent=$publish();} catch (Throwable $ignored) {$sent=null;}
                $outcome=\AchBot\Telegram\Response\messageDeliveryOutcome($sent,(string)$actor);
                $message=$outcome['ack']['message_id']??null;
                if ($message!==null) {
                    // A non-idempotent send must produce a distinct new ID.
                    foreach ($refs as $ref) if ((int)$ref['message_id']===$message) return false;
                    if (!achbotPayUxRegister($db,$id,$actor,$message,'selector') ||
                        !achbotPayUxSelectorPublished($db,$id,$actor,$message,$body,$keys,$rich)) return false;
                    achbotPayUxCleanupSelectors($db,$id,$actor,$message);
                    return true;
                }
                // Definitive nonapplication permits an exact old-card edit,
                // not another immediate send. Rate-limits keep that card
                // available for a later explicit recovery. Unknown ACK
                // leaves the claim intact and no last target is destroyed.
                if ($outcome['result']!=='rejected') return false;
                achbotPayUxClearSelectorReplacement($db,$id,$actor);
                if ($outcome['code']===429) return false;
                $editOnly=true;
            }
            foreach ($refs as $target) {
                $mid=(int)$target['message_id'];
                $touch=achbotProviderStatement($db,"UPDATE payment_message_refs
                    SET updated_at=NOW(6) WHERE id=? AND purpose IN ('selector','replace_wait') AND retired_reason IS NULL",
                    'i',[(int)$target['id']]);$touch->close();
                try {$response=$publish($mid);} catch (Throwable $ignored) {$response=null;}
                if (achbotPayUxEditAccepted($response,$actor,$mid)) {$message=$mid;break;}
                $failure=\AchBot\Telegram\Response\editTargetFailure($response);
                if ($failure==='followup_edit_target_missing') {
                    if (!achbotPayUxRetire($db,$target,'message_missing')) return false;
                } elseif ($failure==='followup_edit_target_uneditable' && !$editOnly) {
                    if (!achbotCheckoutDeleteSelector($db,$target)) return false;
                } else return false;
            }
            if ($message===null) {
                if ($editOnly) return false;
                if (!achbotPayUxDraftWithoutEvidence($db,$id,$actor)) {achbotPayUxSyncMessages($db,$id);return false;}
                if (!achbotPayUxClaimSelectorReplacement($db,$id,$actor)) return false;
                try {$sent=$publish();} catch (Throwable $ignored) {$sent=null;}
                $outcome=\AchBot\Telegram\Response\messageDeliveryOutcome($sent,(string)$actor);
                $message=$outcome['ack']['message_id']??null;
                if ($message===null) {
                    if ($outcome['result']==='rejected') achbotPayUxClearSelectorReplacement($db,$id,$actor);
                    return false;
                }
                // A new selector cannot reuse the callback screen it replaces.
                if ($message===$source) return false;
                if (!achbotPayUxRegister($db,$id,$actor,$message,'selector')) return false;
            }
            if (!achbotPayUxSelectorPublished($db,$id,$actor,$message,$body,$keys,$rich)) return false;
            achbotPayUxCleanupSelectors($db,$id,$actor,$message);
            return true;
        },false);
    } catch (Throwable $error) {
        achbotDiagnosticEvent('achbot.finance.checkout_selector_deferred',
            ['pay_id'=>$id,'actor_id'=>$actor]+achbotDiagnosticLocalFailure($error),'warning');
        return false;
    }
}

/** Each visible alternative has an exact total; the original base
 * price is not the payable amount until a method is selected. */
function achbotCheckoutRewardTitle(?string $title): string {
    if ($title===null||$title==='') return '';
    // A compact label is presentation only; preserve the full authored
    // public copy in the optional description. Never truncate the amounts.
    if (mb_strlen($title)<=64) return $title;
    preg_match_all('/\X/u',$title,$tokens);
    $short='';$room=63;
    foreach ($tokens[0] as $glyph) {
        $room-=mb_strlen($glyph);
        if ($room<0) break;
        $short.=$glyph;
    }
    return $short.'…';
}
function achbotCheckoutRewardProgressText(array $progress,bool $html=true): string {
    $metrics=$progress['metrics']??[];$count=number_format($progress['verified_count']);$threshold=number_format($progress['next_threshold']);
    $label=match(true) {
        $metrics===['success_buy']=>achbotMessage('wallet_promotion.progress_buy'),
        $metrics&&array_diff($metrics,['success_manual_renew','success_auto_renew'])===[]=>achbotMessage('wallet_promotion.progress_renew'),
        $metrics===['success_volume']=>achbotMessage('wallet_promotion.progress_volume'),
        $metrics===['success_time']=>achbotMessage('wallet_promotion.progress_day'),
        default=>achbotMessage('wallet_promotion.progress_events')
    };
    $scope=$progress['scope']==='subscription'?achbotMessage('wallet_promotion.progress_subscription'):achbotMessage('wallet_promotion.progress_customer');
    $name=achbotCheckoutRewardTitle($progress['public_title']??null);
    $text=achbotMessage('wallet_promotion.progress_verified',['scope'=>$scope,'metric'=>$label,'count'=>$count,'threshold'=>$threshold,
        'basis'=>$progress['measure']==='streak'?achbotMessage('wallet_promotion.progress_streak'):achbotMessage('wallet_promotion.progress_count')])
        .($name!==''?' — ':'');
    return $html?htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').
        Authored::html($progress['public_title']??'',Authored::get('promotion',(int)($progress['rule_id']??0),'public_title'),$name):$text.$name;
}
function achbotRewardDescription(array $reward,string $separator,string $fallback=''): array {
    $id=(int)($reward['id']??0);
    $config=$reward['terms']['config'];
    return Authored::combine([
        [$config['public_title']??$fallback,Authored::get('promotion',$id,'public_title')],
        [$separator,[]],
        [$config['public_description']??'',Authored::get('promotion',$id,'public_description')]
    ]);
}

/** Use the same public labels and frozen savings for common and method-specific offers. */
function achbotCheckoutOfferLines(?array $campaign,?array $coupon): array {
    $prices=[];$offers=[];
    if ($campaign!==null) {
        $offerName=$campaign['terms']['config']['public_title']??achbotMessage('payment.discounts.public_offer');
        $offerName=Authored::html($offerName,Authored::get('promotion',(int)($campaign['id']??0),'public_title'));
        if ($campaign['saving']>0)
            $prices[]=achbotMessage('payment.discounts.card_campaign',['name'=>$offerName,'saving'=>number_format($campaign['saving'])]);
        else
            $offers[]=achbotMessage('purchase.catalogue.detail_offer',['name'=>$offerName]);
    }
    if ($coupon!==null) {
        $name=$coupon['terms']['config']['public_title']??null;
        $args=['code'=>htmlspecialchars($coupon['terms']['code'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')];
        if ($name!==null) $args['name']=Authored::html($name,Authored::get('promotion',(int)($coupon['id']??0),'public_title'));
        if ($coupon['saving']>0) {
            $args['saving']=number_format($coupon['saving']);
            $prices[]=achbotMessage($name===null?'payment.discounts.card_coupon':'payment.discounts.card_coupon_named',$args);
        } else $offers[]=achbotMessage($name===null?'payment.discounts.card_coupon_gift':'payment.discounts.card_coupon_gift_named',$args);
    }
    return [$prices,$offers];
}

/** Fit repeated alternatives in one HTML selector. Share terms only for
 * adjacent methods with identical customer-visible amounts and benefits. */
function achbotServicePaymentLines(array $entries,bool $group): string {
    $groups=[];
    foreach ($entries as [$label,$amount,$suffix]) {
        $last=array_key_last($groups);
        if ($group && $last!==null && $groups[$last][1]===$amount && $groups[$last][2]===$suffix)
            $groups[$last][0][]=$label;
        else $groups[]=[[$label],$amount,$suffix];
    }
    $lines=[];
    foreach ($groups as [$labels,$amount,$suffix]) {
        $line=achbotMessageHtml('payment.discounts.method_offer_line',
            ['method'=>CatalogOffsets::join(' / ',$labels),'amount'=>$amount],['method']);
        $lines[]=CatalogOffsets::appendLiteral($line,$suffix);
    }
    return $lines?\achbotCompose(achbotMessage('payment.discounts.method_offer_heading'), "\n", CatalogOffsets::join("\n",$lines)):'';
}

function achbotServicePaymentOffersText(array $pay,array $available,?string $selected=null,?array $onlyTags=null,
    ?array &$rewardDescriptions=null,?array &$rewardIcons=null,?array &$methodRows=null,int $budget=4096,array &$fallbackTitles=[]): string {
    $offers=achbotServicePaymentDraftOffers($pay);
    if ($offers===null) return '';
    $context=json_decode((string)$pay['checkout_draft_context'],true,32,JSON_THROW_ON_ERROR);
    $base=achbotPromotionDraftBase($pay,$context);$entries=$brief=$titles=[];
    $hasReward=$hasItem=false;
    foreach (achbotCheckoutMenuMethods() as $method=>$def) {
        if (!isset($available[$method])) continue;
        foreach ($def['choices'] as $tag=>$meta) {
            if (($selected!==null&&$tag!==$selected)||($onlyTags!==null&&!in_array($tag,$onlyTags,true))||
                ($meta['network']!==null&&!in_array($meta['network'],$available[$method],true))) continue;
            $choice=achbotSelectedPaymentMethodFacts($method,$meta['network']);
            $offer=$offers[achbotPaymentChoiceKey($choice)]??null;
            if ($offer===null) continue;
            $price=achbotServicePaymentOfferPrice($offer,$base['price']);
            $units=achbotPromotionComposeUnits(array_values(array_filter([$offer['campaign'],$offer['coupon']])),$base);
            $label=($meta['label'])();
            if ($method==='wallet'&&$price===0) $label=achbotMessage('payment.discounts.confirm_free_method');
            $amount=achbotPurchaseCardMoney($price);
            $tail=$caption=$details=$discount='';$comparison=$gifts=$totals=[];
            if ($units['days']!==$base['days'] || $units['volume']!==$base['volume'])
                [,, $comparison]=achbotPurchaseCardUnits($base,$units+$base,true);
            foreach ($comparison as $field=>$values) {
                if ($units[$field]===$base[$field]) continue;
                $details.=achbotMessageHtml($field==='days'?'payment.discounts.method_offer_days':'payment.discounts.method_offer_volume',
                    ['total'=>achbotMessage('payment.discounts.units_comparison',$values)]);
                $gifts[]=achbotUnitLabel(achbotUnitWholeDelta($units[$field],$base[$field],$field),$field,true);
                $totals[]=achbotUnitLabel($units[$field],$field,true);
            }
            $bonus=$gifts?achbotMessageHtml('payment.discounts.method_offer_gift',[
                'gift'=>implode(' + ',$gifts),'final'=>implode(' + ',$totals)]):'';
            if (($offer['campaign']['saving']??0)>0)
                $discount.=achbotMessageHtml('payment.discounts.method_campaign_saving',['amount'=>number_format($offer['campaign']['saving'])]);
            if (($offer['coupon']['saving']??0)>0)
                $discount.=achbotMessageHtml('payment.discounts.method_coupon_saving',['amount'=>number_format($offer['coupon']['saving'])]);
            elseif ($offer['coupon']!==null) $tail.=achbotMessage('payment.discounts.method_offer_coupon');
            $shortTail=$tail;
            if (isset($offer['reward'])) {
                $c=$offer['reward']['terms']['config'];$name=achbotCheckoutRewardTitle($c['public_title']??null);
                $hasReward=true;
                $item=($c['reward_delivery']??null)==='per_item';
                $hasItem=$hasItem||$item;
                $credit=['bonus'=>number_format($offer['reward']['reward'])];
                $tail.=achbotMessageHtml($item?'wallet_promotion.service_reward_item_method':'payment.discounts.method_offer_reward',$credit);
                $shortTail.=achbotMessageHtml($item?'payment.discounts.method_reward_max':'payment.discounts.method_reward_sum',$credit);
                if ($name!=='') $caption=' ('.Authored::html($c['public_title'],
                    Authored::get('promotion',(int)($offer['reward']['id']??0),'public_title'),$name).')';
                if ($rewardDescriptions!==null&&(!empty($c['public_description'])||($c['public_title']??'')!==$name))
                    [$rewardDescriptions[],$rewardIcons[]]=achbotRewardDescription($offer['reward'],': ',$label);
                elseif ($name!=='') $titles[]=$offer['reward'];
            }
            if ($methodRows!==null) {
                [$savings]=achbotCheckoutOfferLines($offer['campaign'],$offer['coupon']);
                $methodRows[]=[$label,$amount,Layout\generatedUnits($tail).$caption,$savings,$comparison];
            }
            $entries[]=[$label,$amount,$details.$discount.$tail.$caption];
            $shortDiscount=($offer['campaign']['saving']??0)>0 && ($offer['coupon']['saving']??0)>0
                ?achbotMessageHtml('payment.discounts.method_pair_saving',[
                    'campaign'=>number_format($offer['campaign']['saving']),'coupon'=>number_format($offer['coupon']['saving'])])
                :$discount;
            $brief[]=[$label,$price===0?$amount:number_format($price),$bonus.$shortDiscount.$shortTail];
        }
    }
    foreach ([false,true] as $group) {
        $text=achbotServicePaymentLines($entries,$group);
        if (\AchBot\Subscription\Presentation\textLength($text)<=$budget) return $text;
    }
    // The selector already shows the original units above the options.
    // Keep each gift, final allowance, saving, reward and payable visible.
    // Move optional reward titles into the existing description budget.
    if ($rewardDescriptions!==null) foreach ($titles as $reward)
        $fallbackTitles[]=achbotRewardDescription($reward,'');
    $notes=[achbotMessage('payment.discounts.method_currency')];
    if ($hasReward) $notes[]=achbotMessage('payment.discounts.method_reward_note');
    if ($hasItem) $notes[]=achbotMessage('payment.discounts.method_item_note');
    return achbotCompose(CatalogOffsets::join(' ',$notes),"\n",achbotServicePaymentLines($brief,false));
}

/** Render one commercial summary from the already checked original quote.
 * Price and final units have one authoritative display; per-source savings
 * are informational and never a second calculator or eligibility rule. */
function achbotCheckoutBenefitCard(array $view,bool $noMethod,bool $rejectionShown,?string $selected=null,?array &$rich=null): string {
    $q=$view['quote'];$pay=$view['pay'];$ctx=$view['context'];$mode=$view['mode'];
    $campaign=$ctx['campaign']??null;$coupon=$ctx['discounts'][0]??null;
    $methodOffers=achbotServicePaymentDraftOffers($pay)!==null;
    $buy=in_array($mode,['standard','custom'],true);
    $title=match($mode) {
        'standard','custom'=>achbotMessage('payment.discounts.card_buy'),
        'renew'=>achbotMessage('payment.discounts.card_renew'),
        'volume'=>achbotMessage('payment.discounts.card_volume'),
        'day'=>achbotMessage('payment.discounts.card_day')
    };
    $heading=htmlspecialchars($title,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $title=\achbotCompose('<b>',$heading,'</b>');
    $plan=$view['plan'];$amount=(int)$pay['price'];
    $context=$buy?achbotCatalogueContextLines($view['server_title']??null,$view['category']['title']??null,$plan):[];
    $planId=(int)($plan['id']??$pay['plan_id']??0);
    $planLine=achbotMessage('payment.discounts.card_plan',['plan'=>Authored::html($plan['title'],Authored::get('plan',$planId))]);
    $quantity=$q['quantity']>1?achbotMessageHtml('payment.discounts.card_quantity',['count'=>$q['quantity']]):'';
    $spec=[...$context,$planLine];
    if ($mode==='renew' && ($subject=Commerce\subjectText($q))!=='') array_unshift($spec,$subject);
    if ($quantity!=='') $spec[]=$quantity;
    [$units,, $comparison]=achbotPurchaseCardUnits(achbotPromotionOriginalQuoteUnits($q),$q,true);
    if ($units!=='') $spec[]=$units;
    $prices=[];$rewardDescriptions=[];$rewardIcons=[];
    $base=achbotPromotionBasePrice($ctx,$amount);
    if ($base!==$amount||$methodOffers)
        $prices[]=achbotMessageHtml('purchase.catalogue.detail_base',['price'=>achbotPurchaseCardMoney($base)]);
    [$savings,$offers]=achbotCheckoutOfferLines($campaign,$coupon);
    array_push($prices,...$savings);
    if ($q['quantity']>1&&!$methodOffers) {
        $qty=$q['quantity'];
        $exact=$amount%$qty===0;
        $unit=$exact?achbotPurchaseCardMoney(intdiv($amount,$qty)):
            number_format($amount/$qty,2).achbotMessage('labels.currency_toman_suffix');
        $prices[]=achbotMessageHtml($exact?'payment.discounts.card_unit_price':'payment.discounts.card_average_price',['amount'=>$unit]);
    }
    $methodRows=$methodOffers && Commerce\enabled()?[]:null;
    if (!$methodOffers) $prices[]=achbotMessageHtml('payment.discounts.card_payable',['amount'=>achbotPurchaseCardMoney($amount)]);
    $richOffers=$offers;$fallbackTitles=[];
    if (isset($ctx['service_reward'])) {
        $c=$ctx['service_reward']['terms']['config'];$name=achbotCheckoutRewardTitle($c['public_title']??null);
        $line=achbotMessageHtml(($c['reward_delivery']??null)==='per_item'?
            'wallet_promotion.service_reward_item_promised':'wallet_promotion.service_reward_promised',['bonus'=>number_format($ctx['service_reward']['reward'])]);
        $caption=$name!==''?'<b>'.Authored::html($c['public_title'],
            Authored::get('promotion',(int)($ctx['service_reward']['id']??0),'public_title'),$name)."</b>\n":'';
        $offers[]=$caption.$line;
        $richOffers[]=$caption.Layout\generatedUnits($line);
        if (!empty($c['public_description'])||($c['public_title']??'')!==$name)
            [$rewardDescriptions[],$rewardIcons[]]=achbotRewardDescription($ctx['service_reward'],' ');
    }
    if (isset($view['reward_progress'])) $offers[]=$richOffers[]=achbotCheckoutRewardProgressText($view['reward_progress']);
    $msg=achbotPurchaseCardSections([$title,CatalogOffsets::join("\n",$spec),CatalogOffsets::join("\n",$offers),CatalogOffsets::join("\n",$prices)]);
    $prompt=$amount===0?achbotMessageHtml('payment.discounts.card_confirm',['action'=>achbotCheckoutFreeLabel($mode)],['action']):
        ($noMethod?($rejectionShown?achbotMessage('payment.no_available_method'):achbotMessage('payment.discounts.no_monetary_method')):achbotMessage($buy?'payment.discounts.card_purchase_method':'payment.select_method'));
    // The secondary icon in a free prompt belongs to the same action
    // label as the button. Keep the independently authored note outside it.
    $richPrompt=$amount===0?Authored::template($prompt):$prompt;
    if ($buy && (($campaign===null && $coupon===null) || (!$noMethod && $amount>0))) {
        $note=achbotInstanceMessage((array)($GLOBALS['botState']??[]),'purchase_note',(int)$pay['user_id']);
        if ($note!=='') {
            $prompt=CatalogOffsets::appendLiteral($prompt,"\n\n".$note);
            $richPrompt.="\n\n".$note;
        }
    }
    if ($methodOffers) {
        $remaining=4096-\AchBot\Subscription\Presentation\textLength($msg."\n\n\n".$prompt);
        $methods=achbotServicePaymentOffersText($pay,$view['payment_networks'],$selected,null,
            $rewardDescriptions,$rewardIcons,$methodRows,$remaining,$fallbackTitles);
        if ($methods!=='') {
            $prices[]=$methods;
            $msg=achbotCompose($msg,"\n",$methods);
        } else $methodRows=null;
    }
    // Method captions are already visible in the Rich rows. Their compact
    // HTML replacements and 4096-character budget must not shorten Rich.
    $details=[
        $buy?(string)$plan['descr']:'',
        $campaign['terms']['config']['public_description']??'',
        $coupon['terms']['config']['public_description']??'',
    ];
    $detailIcons=[
        Authored::get('plan',$planId,'description'),
        Authored::get('promotion',(int)($campaign['id']??0),'public_description'),
        Authored::get('promotion',(int)($coupon['id']??0),'public_description')
    ];
    $rich=null;
    if (Commerce\enabled()) {
        $full=achbotPurchaseCardDescription([...$rewardDescriptions,...$details],null,[...$rewardIcons,...$detailIcons]);
        $rich=Commerce\order($heading,$q,$context,$planLine,$quantity,$units,$richOffers,$prices,$methodRows,$full,$richPrompt,$comparison);
    }
    $description=achbotPurchaseCardDescription(
        [...$rewardDescriptions,...array_column($fallbackTitles,0),...$details],
        4096-\AchBot\Subscription\Presentation\textLength($msg."\n\n\n\n".$prompt),
        [...$rewardIcons,...array_column($fallbackTitles,1),...$detailIcons]);
    return achbotPurchaseCardSections([$msg,$description,$prompt]);
}

function achbotSimpleCheckoutCard(array $view,bool $noMethod,bool $rejectionShown,?array &$rich): string {
    $renew=$view['mode']==='renew';
    $amount=(int)$view['pay']['price'];
    if ($amount===0) {
        $header='';
        $prompt=achbotMessage('renewal.free_confirmation.prompt');
    } else {
        $header=achbotMessageHtml($renew?'renewal.renewal_checkout.message.24ae8c4399':'renewal.extensions.amount',
            ['amount'=>number_format($amount)]);
        $prompt=$noMethod
            ?achbotMessage($renew && !$rejectionShown?'payment.discounts.no_monetary_method':'payment.no_available_method')
            :achbotMessage($renew?'renewal.renewal_checkout.choose_method':'payment.select_method');
    }
    $q=$view['quote'];
    [$units]=achbotPurchaseCardUnits($q,$q);
    $rich=Commerce\simple($view,$header,$prompt,$units);
    return achbotPurchaseCardSections([$header,$renew?Commerce\subjectText($q):'',$renew && $q['volume']===0?$units:'',$prompt]);
}

function achbotRenderCheckoutDraft(mysqli $db,array $view,string $botUrl,bool $offerDiscount,bool $discountRejectionAlreadyShown=false,?int $preferredSelector=null,bool $appendAfterInput=false,?string $selected=null,?int $source=null): bool {
    $pay=$view['pay'];$q=$view['quote'];$plan=$view['plan'];$mode=$view['mode'];
    if (achbotPayUxReceiptCancelled($db,(int)$pay['id'])) return false;

    $hash_id=$pay['hash_id'];$actor=(int)$pay['user_id'];$amount=(int)$pay['price'];
    $renew=$mode==='renew';$addon=in_array($mode,['day','volume'],true);
    $methods=$view['payment_methods'];
    if ($selected!==null) {
        $choice=achbotPhoneCheckoutChoice($selected);
        if (!$choice || $amount<=0 || !in_array($choice['method'],$methods,true) || achbotPhoneCheckoutChoiceNeeds($view['phone_needed']??[],$selected) ||
            ($choice['network']!==null && !in_array($choice['network'],$view['payment_networks'][$choice['method']]??[],true))) $selected=null;
    }
    $keyboard=achbotCheckoutPaymentKeyboard($mode,$hash_id,$amount,$methods,$botUrl,$view['phone_needed']??[],$selected,$view['service_payment_choices']??[]);
    $noMethod=$amount>0 && !$keyboard;
    $discount=$view['context']['discounts'][0]??null;
    $campaign=$view['context']['campaign']??null;
    if ($selected===null && achbotServicePaymentDraftHasCoupon($pay)) {
        $keyboard[]=[
            ['text'=>achbotMessage('payment.discounts.change_code'),'callback_data'=>'dsc_'.$hash_id],
            ['text'=>achbotMessage('payment.discounts.remove_code'),'callback_data'=>'dsr_'.$hash_id]
        ];
    } elseif ($selected===null && ($offerDiscount || $noMethod || $discountRejectionAlreadyShown) && achbotServicePaymentDraftCanCoupon($pay))
        $keyboard[]=[achbotInlineButton(achbotMessage('purchase.catalogue.button.05c3a1e3f4'),'dsc_'.$hash_id)];
    if ($selected===null && $mode==='standard') {
        $buyType=(int)$pay['agent_bought']===1?((int)$pay['agent_count']>0?'much':'one'):'none';
        $back='selectCategory'.$view['context']['category_id'].'_'.$q['server_id'].'_'.$buyType;
        $keyboard[]=[achbotInlineButton(achbotMessage('legacy_buttons.back_to_main'),$back)];
    } elseif ($selected===null) {
        $keyboard[]=[['text'=>achbotMessage('legacy_buttons.cancel'),'callback_data'=>'dc_'.$hash_id]];
    }
    // Progress is optional observation; failure cannot restrict ordinary
    // checkout or alter the frozen commercial promise.
    try {$view['reward_progress']=achbotServiceRewardCheckoutProgress($db,$view);}
    catch (Throwable $e) {
        achbotDiagnosticEvent('achbot.finance.reward_progress_deferred',['pay_id'=>(int)$pay['id'],'actor_id'=>$actor]+achbotDiagnosticLocalFailure($e),'warning');
    }
    $rich=null;
    if (!$renew && !$addon || $campaign!==null || $discount!==null || isset($view['context']['service_reward']) ||
        isset($view['reward_progress']) || achbotServicePaymentDraftOffers($pay)!==null) {
        if (!$renew && !$addon) {
            $service=achbotProviderRow($db,'SELECT title FROM server_info WHERE id=?','i',[(int)$q['server_id']]);
            $view['server_title']=$service['title']??null;
        }
        $msg=achbotCheckoutBenefitCard($view,$noMethod,$discountRejectionAlreadyShown,$selected,$rich);
    }
    else $msg=achbotSimpleCheckoutCard($view,$noMethod,$discountRejectionAlreadyShown,$rich);
    return achbotCheckoutPublishSelector($db,$pay,$msg,json_encode(['inline_keyboard'=>$keyboard]),$preferredSelector,$appendAfterInput,$rich,$source);
}

/** A disposable source may retire only once its replacement is registered. */
function achbotRenderNewCheckoutDraft(mysqli $db,int $id,int $actor,array $states,string $botUrl,?int $source=null): bool {
    $view=achbotCheckoutDraftView($db,$id,$actor,$states);
    if ($view===null || !achbotRenderCheckoutDraft($db,$view,$botUrl,true,source:$source)) return false;
    if ($source!==null && $source>0) {
        try {delMessage($source,$actor);} catch (Throwable $ignored) {}
    }
    return true;
}

/** A typed message has no callback query to answer. */
function achbotPurchaseFailure(bool $callback,?string $body=null): void {
    $body??=achbotMessage('purchase.catalogue.alert.201380d8bf');
    if ($callback) alert($body,true);
    else sendMessage($body,null,'HTML');
}

/** Standard and custom purchases consume a typed editor at admission.
 * Only a successful callback draft may retire the disposable plan screen. */
function achbotPresentPurchaseDraft(mysqli $db,int $id,int $actor,array $states,string $botUrl,?int $source): void {
    if ($id<=0) {achbotPurchaseFailure($source!==null);return;}
    if ($source!==null) alert(achbotMessage('legacy_messages.receving_information'));
    else \AchBot\Telegram\Conversation\removeReplyKeyboard(achbotMessage('legacy_messages.saved_successfuly'));
    if (!achbotRenderNewCheckoutDraft($db,$id,$actor,$states,$botUrl,$source)) {
        // A callback has already been answered. Report this separately.
        achbotPurchaseFailure(false);
    }
}
