<?php
declare(strict_types=1);
namespace AchBot\Presentation\Payment;

use AchBot\Presentation\AdminRich as R;
use AchBot\Presentation\Commerce as C;
use AchBot\Presentation\Customer;
use AchBot\Presentation\CustomerLayout as L;
use AchBot\Telegram\Presentation\RichLabel;

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/Commerce.php';

/** The caller owns the frozen facts, keyboard, target and acknowledgement.
 * The ordinary body remains available even when Rich content is rejected. */
function send(string $html,?string $keys,int $actor,?array &$rich,?string $mode='HTML'): mixed {
    return C\transmit($rich,$html,static fn($body)=>\sendMessage($body,$keys,$mode,$actor));
}

/** Render only an authenticated new purchase. Copy actions are local to
 * the client, so opening a forwarded message needs no account lookup. */
function purchase(array $view): ?array {
    return C\document(static function() use($view) {
        $login=$view['login'];
        $primary=$view['primary'];
        $backups=$view['backups'];
        $blocks=[
            L\title(new RichLabel(\achbotMessage('delivery.title'))),
            L\facts([
                L\row(new RichLabel(\achbotMessage('delivery.login')),
                    Customer\copyable($login)?R\copyValue($login):['type'=>'code','text'=>$login],true),
                L\row(new RichLabel(\achbotMessage('delivery.volume')),L\quantity($view['volume']),true),
                L\row(new RichLabel(\achbotMessage('delivery.duration')),L\quantity($view['days']),true),
            ]),
        ];
        $inside=[];
        if ($primary!=='') {
            if (Customer\copyable($primary))
                $blocks[]=['type'=>'buttons','buttons'=>[R\copyValue($primary,\achbotMessage('delivery.primary'))['button']+['style'=>'primary']]];
            $inside[]=Customer\credentialSection(\achbotMessage('delivery.primary_heading'),[$primary]);
        }
        if ($backups) {
            if (count($backups)===1 && Customer\copyable($backups[0]))
                $blocks[]=['type'=>'buttons','buttons'=>[R\copyValue($backups[0],\achbotMessage('delivery.auxiliary'))['button']]];
            $inside[]=Customer\credentialSection(\achbotMessage('delivery.backup_heading'),$backups);
        }
        if ($primary!=='') $blocks[]=L\line(new RichLabel(\achbotDeliveryGuidance((bool)$backups)));
        if ($view['notice']!=='') $blocks[]=L\line(new RichLabel(R\catalogLiteral($view['notice'])));
        if ($view['configs'])
            $inside[]=Customer\credentialSection(\achbotMessage('delivery.configs'),$view['configs'],$view['names']);
        if (!$inside) return $blocks;
        // Keep the only usable method visible, even beyond the copy-button limit.
        if (!Customer\copyable($primary) && !(count($backups)===1 && Customer\copyable($backups[0])))
            return [...$blocks,...$inside];
        $blocks[]=['type'=>'details','summary'=>\achbotMessage('delivery.links'),'blocks'=>$inside];
        return $blocks;
    });
}

function money(string $label,int $amount,bool $bold=false): array {
    $value=L\quantity(number_format($amount).\achbotMessage('labels.currency_toman_suffix'));
    return L\row(new RichLabel($label),$bold?C\bold($value):$value,true);
}

/** Only current, authenticated credit notices qualify. A historical packet
 * with different wording or amounts keeps its original wire representation. */
function reward(array $entry,array $packet): ?array {
    return C\document(static function() use($entry,$packet) {
        $bonus=(int)$entry['delta_toman'];
        $balance=(int)$entry['balance_after'];
        if ($bonus<=0 || ($packet['mode']??null)!=='HTML') return [];
        $values=['bonus'=>number_format($bonus),'balance'=>number_format($balance)];
        $expected=match ($entry['source_kind']) {
            'wallet_gift'=>\achbotMessageHtml('wallet_promotion.gift_success',$values),
            'wallet_topup_bonus'=>\achbotMessageHtml('wallet_promotion.topup_bonus_recovered',$values),
            'wallet_service_reward'=>\achbotMessageHtml('wallet_promotion.service_reward_credited',$values),
            default=>null,
        };
        if ($packet['text']!==$expected) return [];
        $lines=templateLines($packet['text'],2);
        $rows=[];
        foreach ([$bonus,$balance] as $i=>$amount) {
            $pair=explode(': ',$lines[$i],2);
            if (count($pair)!==2) return [];
            $rows[]=money($pair[0],$amount,$i===1);
        }
        return [L\facts($rows)];
    });
}

function referral(int $amount,int $before,int $after): ?array {
    return C\document(static fn()=>[L\facts([
        money(\achbotMessage('customer_views.referral_credit'),$amount,true),
        money(\achbotMessage('customer_views.wallet_before'),$before),
        money(\achbotMessage('customer_views.wallet_after'),$after,true),
    ])]);
}

function adjustment(array $operation): ?array {
    return C\document(static fn()=>[L\facts([
        money($operation['kind']==='credit'?\achbotMessage('customer_views.wallet_added'):\achbotMessage('customer_views.wallet_removed'),
            (int)$operation['amount']),
        money(\achbotMessage('customer_views.wallet_adjusted'),(int)$operation['after'],true),
    ])]);
}

/** Labels come from the same approved notice. Values come from the
 * verified operation, never from a later subscription or Wallet read. */
function noticeLabel(string $line): RichLabel {
    $pair=explode(': ',$line,2);
    if (count($pair)!==2 || $pair[0]==='') throw new \UnexpectedValueException();
    return new RichLabel($pair[0]);
}

function purchaseResolution(int $id,array $facts,string $text): ?array {
    return C\document(static function() use($id,$facts,$text) {
        [$title,$kept,$cancelled,$refund]=templateLines($text,4);
        $suffix='#'.$id;
        if (!str_ends_with($title,$suffix)) return [];
        return [L\title([new RichLabel(substr($title,0,-strlen($suffix))),R\copyValue((string)$id,$suffix)]),
            L\facts([
                L\row(noticeLabel($kept),(string)$facts['retained'],true),
                L\row(noticeLabel($cancelled),(string)$facts['cancelled'],true),
                money(noticeLabel($refund)->text,(int)$facts['amount'],true),
            ])];
    });
}

function automaticRenewal(array $packet,array $values,bool $refused): ?array {
    return C\document(static function() use($packet,$values,$refused) {
        $expected=$refused?\achbotMessageHtml('renewal.automatic_renewal.low_wallet',$values):
            \achbotMessageHtml('renewal.automatic_renewal.success_customer',$values);
        if (($packet['mode']??null)!=='HTML' || $packet['text']!==$expected ||
            !\AchBot\Presentation\Customer\copyable($values['remark']) || strpbrk($values['remark'],"\r\n")!==false) return [];
        $lines=templateLines($packet['text'],$refused?6:8);
        $title=L\title(new RichLabel(\AchBot\Presentation\Customer\literal($lines[0])));
        $rows=[L\row(noticeLabel($lines[1]),R\copyValue($values['remark']),true)];
        $fields=$refused?['amount','wallet','shortfall']:['amount','wallet_before','wallet_after'];
        foreach ($fields as $i=>$field) {
            $value=L\quantity($values[$field].\achbotMessage('labels.currency_toman_suffix'));
            $rows[]=L\row(noticeLabel($lines[$i+2]),$field===($refused?'shortfall':'amount')?C\bold($value):$value,true);
        }
        if ($refused) return [$title,L\facts($rows),L\line(new RichLabel($lines[5]))];
        $rows[]=L\row(noticeLabel($lines[5]),L\generatedUnits($values['days']),true);
        $rows[]=L\row(noticeLabel($lines[6]),L\generatedUnits(explode(': ',$lines[6],2)[1]),true);
        $rows[]=L\row(noticeLabel($lines[7]),R\copyValue($values['payment_ref']),true);
        return [$title,L\facts($rows)];
    });
}

function deadline(string $local): array {
    return $local===''?[]:[[L\deadline($local),L\cell(new RichLabel(\achbotMessage('customer_views.payment_deadline')))]];
}

function conditions(): array {
    return L\line(new RichLabel(\achbotMessage('customer_views.topup_condition',[
        'text'=>\achbotMessage('wallet_promotion.topup_terms')])));
}

/** A quoted bonus is conditional. A realized balance comes only from the
 * verified ledger projection, never from an advertised method choice. */
function quote(?array $fact): array {
    if ($fact===null) return [];
    return [L\facts([
        money(\achbotMessage('customer_views.topup_principal'),$fact['principal']),
        money(\achbotMessage('customer_views.topup_bonus'),$fact['bonus']),
        money(\achbotMessage('customer_views.topup_total'),$fact['principal']+$fact['bonus'],true),
    ]),conditions()];
}

function result(array $fact): array {
    if ($fact['state']!=='consumed') {
        return array_map(static fn($line)=>L\line(C\marked(L\generatedUnits($line))),
            explode("\n",\achbotWalletTopupResultText($fact)));
    }
    return [L\facts([
        money(\achbotMessage('customer_views.topup_recorded'),$fact['principal']),
        money(\achbotMessage('customer_views.topup_bonus'),$fact['bonus']),
        money(\achbotMessage('customer_views.topup_received'),$fact['principal']+$fact['bonus'],true),
        money(\achbotMessage('customer_views.topup_balance'),$fact['balance'],true),
    ])];
}

function comparison(array $offers): array {
    if (!$offers) return [];
    $rows=[[
        R\cell(L\persian(\achbotMessage('customer_views.topup_credit_column')),true),
        R\cell(L\persian(\achbotMessage('customer_views.topup_bonus_column')),true),
        R\cell(L\persian(\achbotMessage('customer_views.topup_method_column')),true,'right'),
    ]];
    foreach ($offers as [$method,$bonus,$total]) {
        $rows[]=[L\cell(C\bold($total),true),L\cell($bonus,true),L\cell(new RichLabel($method))];
    }
    return [L\title(new RichLabel(\achbotMessage('customer_views.topup_methods'))),L\facts($rows),conditions()];
}

function networks(string $intro,bool $wallet,?array $rows): ?array {
    return C\document(static function() use($intro,$wallet,$rows) {
        $blocks=array_map(static fn($line)=>L\line(C\marked($line)),templateLines($intro,3));
        if ($rows) array_push($blocks,...($wallet?comparison($rows):C\methodOffers($rows)));
        return $blocks;
    });
}

function selector(int $amount,?array $fact,array $offers,string $prompt): ?array {
    return C\document(static function() use($amount,$fact,$offers,$prompt) {
        $blocks=$fact!==null?quote($fact):[
            L\title(new RichLabel(\achbotMessage('customer_views.topup_info'))),
            L\facts([money(\achbotMessage('customer_views.payment_amount'),$amount,true)])];
        return [...$blocks,...comparison($offers),L\line(new RichLabel($prompt))];
    });
}

/** The lifecycle has already chosen the title, instruction, evidence and
 * deadline. Never reconstruct a payment state from the displayed text. */
function status(array $pay,string $title,string $next,string $subject,string $method,string $local,
    bool $hosted,?array $posted,?array $offer,?array $invoice): ?array {
    return C\document(static function() use($pay,$title,$next,$subject,$method,$local,$hosted,$posted,$offer,$invoice) {
        $blocks=[L\title(new RichLabel($title))];
        if ($posted!==null) array_push($blocks,...result($posted));
        else foreach (explode("\n",$next) as $line) {
            if (!preg_match('/\A\p{Extended_Pictographic}/u',$line))
                $line=$hosted?\achbotMessage('customer_views.payment_link',['text'=>$line]):
                    \achbotMessage('customer_views.payment_next',['text'=>$line]);
            $blocks[]=L\line(new RichLabel($line));
        }
        $rows=[L\row(new RichLabel(rtrim(\achbotMessage('payment.payment_lifecycle.pay_ux_status_text.text.d251ffde03'),': ')),$subject)];
        if ($posted===null && !$invoice)
            $rows[]=money(\achbotMessage('customer_views.payment_amount'),(int)$pay['price'],true);
        if ($method!=='')
            $rows[]=L\row(new RichLabel(trim(\achbotMessage('payment.pre_payment.text.c8886e46d5'),"\n: ")),$method);
        if ($invoice!==null) {
            [$price,$currency]=$invoice;
            $rows[]=$currency==='toman'?money(\achbotMessage('customer_views.payment_payable'),(int)$price,true):
                L\row(new RichLabel(\achbotMessage('customer_views.payment_invoice')),C\bold(L\quantity($price.' '.strtoupper($currency))),true);
        }
        $hash=(string)$pay['hash_id'];
        if (!\AchBot\Presentation\Customer\copyable($hash)) throw new \UnexpectedValueException();
        $blocks[]=L\facts([...$rows,...deadline($local),
            L\row(new RichLabel(\achbotMessage('customer_views.payment_order')),R\copyValue($hash),true),
            L\row(new RichLabel(\achbotMessage('customer_views.identity')),R\copyValue((string)(int)$pay['user_id']),true)]);
        return [...$blocks,...quote($offer)];
    });
}

/** Match only unbound catalogue lines. A newline in the holder or an
 * operator-provided destination must never create instructions or fields. */
function templateLines(string $template,int $count): array {
    $lines=preg_split('/\n+/',$template);
    if (count($lines)!==$count) throw new \UnexpectedValueException();
    return $lines;
}

function bank(string $template,array $intent,int $amount,string $local,?array $offer): ?array {
    return C\document(static function() use($template,$intent,$amount,$local,$offer) {
        [$intro,$warning,$toman,$rial,$label,$number,$holder,$time,$duplicate,$prompt]=templateLines($template,10);
        if ($number!=='<code>ACCOUNT-NUMBER</code>' || $time!=='PAYMENT-DEADLINE' ||
            !str_ends_with($holder,' HOLDER-NAME')) throw new \UnexpectedValueException();
        $rows=[];
        foreach ([[$toman,'PRICE-TOMAN',$amount],[$rial,'PRICE-RIAL',$amount*10]] as [$line,$token,$value]) {
            $suffix=' ← <code>'.$token.'</code>';
            if (!str_ends_with($line,$suffix)) throw new \UnexpectedValueException();
            $rows[]=L\row(new RichLabel(substr($line,0,-strlen($suffix))),R\copyValue((string)$value,number_format($value)),true);
        }
        $cards=[L\cell(new RichLabel($label))];
        foreach (preg_split('/\r\n?|\n/',$intent['account']) as $card) {
            if (trim($card)==='') continue;
            if (!\AchBot\Presentation\Customer\copyable($card)) throw new \UnexpectedValueException();
            $display=preg_match('/\A[0-9]{16}\z/D',$card)?implode(' ',str_split($card,4)):$card;
            $cards[]=L\literalCell(R\copyValue($card,$display));
        }
        if (count($cards)===1) throw new \UnexpectedValueException();
        $cards[]=L\cell([new RichLabel(substr($holder,0,-strlen(' HOLDER-NAME'))),' ',$intent['holder']]);
        return [L\compactRows([L\cell(C\marked($intro)),L\cell(C\marked($warning))]),
            L\facts([...$rows,...deadline($local)]),L\compactRows($cards),
            L\compactRows([L\cell(C\marked($duplicate)),L\cell(C\marked($prompt))]),...quote($offer)];
    });
}

function crypto(string $template,int $price,string $amount,string $asset,string $network,string $wallet,
    string $local,?array $offer): ?array {
    return C\document(static function() use($template,$price,$amount,$asset,$network,$wallet,$local,$offer) {
        [$order,$token,$chain,$address,$destination,$warning,$prompt]=templateLines($template,7);
        if ($destination!=='<code>'.$asset.'-WALLET</code>') throw new \UnexpectedValueException();
        $labels=[];
        $values=['<code>PRICE-TOMAN-ROUND</code>'.\achbotMessage('labels.currency_toman_suffix'),
            '<code>PRICE-'.$asset.' '.$asset.'</code>',$asset==='TRX'?'<b>TRON</b>':'<b>USDT-NETWORK</b>'];
        foreach ([$order,$token,$chain] as $i=>$line) {
            $suffix=': '.$values[$i];
            if (!str_ends_with($line,$suffix)) throw new \UnexpectedValueException();
            $labels[]=new RichLabel(substr($line,0,-strlen($suffix)));
        }
        $rows=[money($labels[0]->text,$price),
            L\row($labels[1],R\copyValue($amount,L\quantity($amount.' '.$asset)),true),
            L\row($labels[2],C\bold($network),true),...deadline($local)];
        return [L\facts($rows),L\compactRows([L\cell(new RichLabel($address)),
            L\literalCell(['type'=>'code','text'=>$wallet])]),
            L\compactRows([L\cell(C\marked($warning)),L\cell(C\marked($prompt))]),...quote($offer)];
    });
}

function gift(string $html,int $amount,string $local,?array $offer): ?array {
    return C\document(static function() use($html,$amount,$local,$offer) {
        [$intro,$instruction,$prompt]=templateLines($html,3);
        $parts=explode('<code>'.number_format($amount).'</code>',$intro);
        if (count($parts)!==2) throw new \UnexpectedValueException();
        // The unit follows the copy button and stays outside the copied digits.
        $tail=substr(L\quantity($amount.$parts[1]),strlen((string)$amount));
        $blocks=[L\line([C\marked($parts[0]),R\copyValue((string)$amount,number_format($amount)),C\content($tail)])];
        if ($local!=='') $blocks[]=L\facts(deadline($local));
        return [...$blocks,L\compactRows([L\cell(C\marked($instruction)),L\cell(C\marked($prompt))]),...quote($offer)];
    });
}
