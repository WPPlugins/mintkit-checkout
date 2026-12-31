<?php
namespace MintKit\Checkout;
defined('ABSPATH') || exit;
function pending(){return __('Payment needs verification. Please check the order before trying again.','mintkit-checkout');}
function table(){global $wpdb;return $wpdb->prefix.'mk_checkout';}
function by_ref($ref){global $wpdb;return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE ref=%s',table(),$ref));}
function record($id){global $wpdb;return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',table(),$id));}
function closed_attempt($r){
    return in_array($r->state,['expired','cancelled','failed','withdrawn','compensated'],true);
}
function locked($id){
    $r=$id?record($id):null;
    return $r&&!closed_attempt($r);
}
// A shopper can submit the same basket twice and receive two different
// WC order IDs. Reserve this basket atomically before opening either session.
function attempt(){
    if(!WC()->session||!WC()->cart||WC()->cart->is_empty())return null;
    return hash_hmac('sha256',wp_json_encode([WC()->session->get_customer_id(),
        WC()->session->get('mk_round',''),WC()->cart->get_cart_hash()]),wp_salt('auth'));
}
function blocked($id){
    global $wpdb;
    $key=attempt();
    return locked($id)||($key&&$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE attempt=%s',table(),$key)));
}
// Defer cancellation until MintKit has confirmed that no charge can settle.
// Do not let a checkout retry change the method on an uncertain order.
// Permit only our own verified transition, for this exact object.
function transition($o,$status=null,$note=''){
    static $active=null;
    if($status===null)return $o===$active;
    $previous=$active;
    $active=$o;
    try{ensure($o->update_status($status,$note));}
    finally{$active=$previous;}
    ensure(wc_get_order($o->get_id())->has_status($status));
}
function guard_order($o){
    $changes=$o->get_changes();
    if(!$o->get_id()||(!isset($changes['status'])&&!isset($changes['payment_method'])))return;
    $r=record($o->get_id());
    if(!$r||closed_attempt($r))return;
    if(isset($changes['payment_method'])&&$changes['payment_method']!=='mintkit')throw new \Exception(esc_html(pending()));
    if(transition($o))return;
    if(isset($changes['status'])){
        $o->delete_meta_data('_mintkit_resume');
        if($changes['status']==='on-hold')$o->update_meta_data('_mintkit_manual','yes');
        else $o->delete_meta_data('_mintkit_manual');
    }
    if(($changes['status']??'')==='cancelled'){
        $request=!$o->get_transaction_id();
        wake($r->id,$request);
        if($request)throw new \Exception(esc_html(pending()));
    }elseif(($changes['status']??'')==='on-hold')wake($r->id);
}
function write($id,$values){
    global $wpdb;ensure(false!==$wpdb->update(table(),$values,['id'=>$id]));
}
// Each HTTP request holds a per-order DB mutex. Disconnects automatically
// release it. All irreversible operations have durable recovery markers.
function serial($id,$fn,$wait=0){
    global $wpdb;
    $name=hash('sha256',table().':'.$id);
    ensure(1===(int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)',$name,$wait)));
    try{return $fn();}
    finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));}
}
function units($value,$rule){
    ensure(preg_match('/^(-?)([0-9]{1,12})(?:\.([0-9]*))?$/D',(string)$value,$m));
    $places=strlen((string)$rule['scale'])-1;
    $fraction=str_pad($m[3]??'',$places+1,'0');
    $n=(int)$m[2]*$rule['scale']+(int)substr($fraction,0,$places)+((int)$fraction[$places]>=5?1:0);
    ensure($n<=$rule['max']&&$n%$rule['step']===0);
    return $m[1]==='-'?-$n:$n;
}
function decimal($n,$rule){
    $places=strlen((string)$rule['scale'])-1;
    return intdiv($n,$rule['scale']).($places?'.'.str_pad((string)($n%$rule['scale']),$places,'0',STR_PAD_LEFT):'');
}
function label($text){
    return mb_substr(trim(preg_replace('/[<>\p{C}]/u',' ',wp_strip_all_tags($text))),0,48);
}
function snapshot($o,$key,$revision,$saved=null){
    $currency=$o->get_currency();
    $rule=$key['currencies'][$currency]??null;
    ensure($rule&&$o->get_type()==='shop_order'&&!$o->get_meta('_subscription_renewal')&&
        (!function_exists('wcs_order_contains_subscription')||!wcs_order_contains_subscription($o)));
    $money=static fn($v)=>units($v,$rule);
    $total=$money($o->get_total());
    $tax=$money($o->get_total_tax());
    $fees=$net=$gross=0;$items=[];$physical=false;
    foreach($o->get_items() as $item){
        ensure(count($items)<30);
        if(!$saved){
            $product=$item->get_product();
            ensure($product&&$product->is_type(['simple','variation']));
            $physical=$physical||$product->needs_shipping();
        }else $physical=$saved['delivery']!=='virtual';
        $count=$item->get_quantity();
        ensure(is_int($count)&&$count>=1&&$count<=99);
        $price=$money($item->get_subtotal());$line=$money($item->get_total());
        ensure($price>=$line&&$line>=0);
        $gross+=$price;$net+=$line;
        $items[]=['id'=>(string)$item->get_id(),'title'=>label($item->get_name()),'count'=>$count,
            'product'=>(string)$item->get_product_id(),'variation'=>(string)$item->get_variation_id(),'price'=>$price,'line'=>$line];
    }
    foreach($o->get_fees() as $fee)$fees+=$money($fee->get_total());
    $shipping=$money($o->get_shipping_total());
    $postageTax=$money($o->get_shipping_tax());
    $delivery=$physical?'collection':'virtual';
    foreach($o->get_shipping_methods() as $method)if(!in_array($method->get_method_id(),['local_pickup','pickup_location'],true))$delivery='delivery';
    $order=(string)$o->get_id();
    $discount=$gross-$net;
    ensure($items&&$total>0&&$total===$net+$fees+$tax+$shipping&&$money($o->get_discount_total())===$discount);
    $reference=$key['install'].'_'.$order;
    // Bind coupons and the Woo cart without sharing coupon codes or addresses.
    $stamp=hash_hmac('sha256',wp_json_encode([$o->get_coupon_codes(),$o->get_cart_hash(),$o->get_order_key()]),secret($key));
    $version=2;
    $woo=compact('version','order','fees','tax','delivery','postageTax','stamp');
    $terms='WooCommerce #'.$order;
    return compact('reference','revision','currency','terms','total','items','discount','shipping','woo');
}
function schedule($due){
    if(!function_exists('as_schedule_single_action'))return;
    $next=as_next_scheduled_action('mintkit_recover',[],'mintkit');
    if(!$next||$next>$due)as_schedule_single_action($due,'mintkit_recover',[],'mintkit');
}
function resume(){
    global $wpdb;
    $next=$wpdb->get_var($wpdb->prepare('SELECT MIN(due) FROM %i WHERE due IS NOT NULL',table()));
    if($next)schedule((int)$next);
}
// The long reconciliation mutex must not stop a callback from invalidating
// an in-flight read. Only the final Woo transition shares this shorter lock.
function wake($id,$cancel=false){
    serial('apply:'.$id,static function()use($id,$cancel){
        $values=['due'=>time(),'attempts'=>0];
        if($cancel)$values['cancelling']=1;
        write($id,$values);
    },5);
    schedule(time());
}
function fulfil($id,$next,$apply){
    serial('apply:'.$id,static function()use($id,$next,$apply){
        $current=record($id);
        ensure($current&&!$current->cancelling&&$current->attempts>0&&(int)$current->due===$next);
        $apply();
    });
}
function recover(){
    global $wpdb;
    foreach($wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE due<=%d ORDER BY due LIMIT 6',table(),time())) as $id){
        try{sync((int)$id);}catch(\Throwable $e){/* The next backoff is durable. */}
    }
    resume();
}
function cancel($id){
    $r=record($id);
    if($r&&$r->state!=='closing'&&locked($id))wake($id);
}
// Keep the attempt and scheduled recovery across both sides of the Woo
// save. Woo records whether stock was reduced, so replay can also finish
// a cancellation interrupted between saving the order and its stock hook.
function close_attempt($o,$state,$next){
    $id=$o->get_id();
    ensure(!$o->get_transaction_id()&&!$o->get_date_paid()&&!$o->get_meta('_mintkit_manual')&&
        $o->has_status(['pending','failed','on-hold','cancelled']));
    write($id,['state'=>'closing']);
    if(!$o->has_status('cancelled'))transition($o,'cancelled');
    $saved=wc_get_order($id);
    ensure($saved->has_status('cancelled')&&!$saved->get_transaction_id()&&!$saved->get_date_paid());
    wc_maybe_increase_stock_levels($id);
    wc_release_stock_for_order($saved);
    write($id,['state'=>$state,'attempt'=>null,'cancelling'=>0]);
    finish_sync($id,$state,$next,true);
}
function finish_sync($id,$state,$next,$terminal){
    global $wpdb;
    // An intervening authenticated notification resets attempts to zero.
    ensure(false!==$wpdb->query($wpdb->prepare('UPDATE %i SET state=%s,due=IF(due=%d AND attempts>0 AND %d=1,NULL,due) WHERE id=%d',table(),$state,$next,(int)$terminal,$id)));
}
function approve_order($id){
    global $wpdb;
    return serial($id,static function()use($id,$wpdb){
        $o=wc_get_order($id);
        ensure($o&&$o->get_payment_method()==='mintkit'&&!$o->is_paid()&&!$o->get_transaction_id()&&$o->has_status(['pending','failed','on-hold']));
        $r=record($id);
        if(!$r||!locked($id)){
            $key=row(current_key());
            ensure(available($key,$o->get_currency()));
            ensure(!$r||($r->oid&&!in_array($r->state,['withdrawn','compensated'],true)));
            $revision=$r?json_decode($r->snapshot,true)['revision']+1:1;
            ensure(!$r||$r->binding===$key['id']);
            $b=snapshot($o,$key,$revision);
            $values=['id'=>$id,'ref'=>$b['reference'],'binding'=>$key['id'],'snapshot'=>wp_json_encode($b),
                'attempt'=>attempt(),'cancelling'=>0,'state'=>'creating','version'=>0,'due'=>time()+60,'commitment'=>null,'oid'=>null];
            if(!$r)ensure(1===$wpdb->insert(table(),$values));else write($id,$values);
            schedule(time()+60);
        }
        // Woo's normal hold transition owns stock. No timed release while
        // the provider might still have a payable session.
        if(!$o->has_status('on-hold'))transition($o,'on-hold',pending());
        $s=reconcile($id,true);
        if(!empty($s['paidAt']))return $o->get_checkout_order_received_url();
        ensure(isset($s['handoff'])&&preg_match('/^[a-f0-9]{64}$/D',$s['handoff']));
        return HUB.'/checkout#'.$s['handoff'];
    });
}
function sync($id){return serial($id,static fn()=>reconcile($id,false));}
function reconcile($id,$create){
    [$r,$next]=serial('apply:'.$id,static function()use($id){
        $r=record($id);ensure($r);
        $next=time()+min(3600,30*(2**min(7,(int)$r->attempts)));
        write($id,['due'=>$next,'attempts'=>min(10,$r->attempts+1)]);
        return [$r,$next];
    });
    schedule($next);
    $k=row($r->binding);$o=wc_get_order($id);
    $b=json_decode($r->snapshot,true,20,JSON_THROW_ON_ERROR);
    // A closed local attempt has already passed the signed, unpaid checks.
    // A late wake or Check payment must not reissue the cancellation.
    if(!$create&&closed_attempt($r)&&!$r->attempt&&!$r->cancelling&&$o&&$o->has_status('cancelled')&&
        !$o->get_transaction_id()&&!$o->get_date_paid()){
        finish_sync($id,$r->state,$next,true);
        return;
    }
    ensure($o&&valid_site($k));
    if($create)ensure($r->state!=='closing');
    if($create)ensure(snapshot($o,$k,$b['revision'])===$b&&$r->binding===current_key());
    $body=['reference'=>$r->ref,'revision'=>$b['revision']];
    // A lost create response may precede pause, rotation or revocation.
    // Status remains readable under the original credential.
    if(!$create&&!$r->oid){
        $s=call($k,'status',$body+['withdrawMissing'=>true]);
        if(!empty($s['withdrawn'])){
            ensure($s['reference']===$r->ref&&$s['revision']===$b['revision']&&$s['install']===$k['install']);
            ensure($o->get_payment_method()==='mintkit'&&snapshot($o,$k,$b['revision'],$b['woo'])===$b);
            close_attempt($o,'withdrawn',$next);
            return $s;
        }
    }elseif($create){
        ensure(!$r->cancelling);
        $s=call($k,'create',$b);
    }elseif(!closed_attempt($r)&&$r->state!=='closing'&&($r->cancelling||$o->has_status('cancelled'))){
        // A paused or retired binding can still read the original order.
        // A refused write or lost reply is never proof that funds are free.
        try{$s=call($k,'cancel',$body);}
        catch(\Throwable $e){$s=call($k,'status',$body);}
    }else $s=call($k,'status',$body);
    ensure($s['merchant']===$k['merchant']&&$s['install']===$k['install']&&$s['source']==='external'&&
        is_int($s['version'])&&$s['version']>=(int)$r->version&&$s['currency']===$b['currency']&&$s['total']===$b['total']&&
        $s['reference']===$r->ref&&$s['revision']===$b['revision']&&$s['discount']===$b['discount']&&
        $s['terms']===$b['terms']&&$s['shipping']===$b['shipping']+$b['woo']['postageTax']&&
        $s['woo']===$b['woo']&&count($s['items'])===count($b['items'])&&
        preg_match('/^[a-f0-9-]{36}$/D',$s['id'])&&preg_match('/^[a-f0-9]{64}$/D',$s['commitment'])&&
        (!$r->oid||($s['id']===$r->oid&&$s['commitment']===$r->commitment)));
    foreach($b['items'] as $i=>$item)foreach($item as $name=>$value)ensure($s['items'][$i][$name]===$value);
    $state=$s['state'];
    write($id,['oid'=>$s['id'],'commitment'=>$s['commitment'],'version'=>$s['version']]);
    $o=wc_get_order($id);
    $paid=!empty($s['paidAt'])&&$s['committed']===true&&$s['bank']>=0&&$s['gift']>=0&&$s['bank']+$s['gift']===$b['total'];
    $terminal=false;
    // Never start or resume fulfilment from a read overtaken by a new wake.
    if($state==='paid'){
        $current=record($id);
        ensure($current&&$current->attempts>0);
    }
    if($o->get_payment_method()!=='mintkit'||($o->get_transaction_id()&&$o->get_transaction_id()!==$s['id'])||
        snapshot($o,$k,$b['revision'],$b['woo'])!==$b||
        ($paid&&$r->cancelling&&($state!=='refunded'||!empty($s['awaitingGift'])))||
        (!$paid&&in_array($state,['paid','partial','refunded'],true))||
        ($paid&&($o->has_status('cancelled')||!empty($s['notice'])||!empty($s['sellerCancelled'])))){
        $state='conflict';
    }elseif($paid&&in_array($state,['paid','partial','refunded'],true)){
        $sum=$s['returnedBank']+$s['returnedGift'];
        $rule=$k['currencies'][$b['currency']];
        $local=units($o->get_total_refunded(),$rule);
        ensure(is_int($s['paidAt'])&&$s['paidAt']>0&&is_int($s['bank'])&&is_int($s['gift'])&&
            is_int($s['returnedBank'])&&is_int($s['returnedGift'])&&is_int($sum)&&
            $s['returnedBank']>=0&&$s['returnedBank']<=$s['bank']&&$s['returnedGift']>=0&&$s['returnedGift']<=$s['gift']&&
            $sum>=(int)$r->returned&&$sum<=$b['total']&&$state===(!$sum?'paid':($sum===$b['total']?'refunded':'partial')));
        $paidTime=intdiv($s['paidAt'],1000);
        if(($r->cancelling&&$o->get_date_paid()&&$o->get_date_paid()->getTimestamp()!==$paidTime)||
            $local>$sum||$local<(int)$r->returned||
            ($local>(int)$r->returned&&!mirrored($o,$s['id'],$local))){
            $state='conflict';
        }else{
            // A refund may be the first notification. Record history without
            // firing payment_complete, granting downloads or starting fulfilment.
            if(!$o->get_transaction_id()||($r->cancelling&&!$o->get_date_paid())){
                ensure($o->has_status(['on-hold','refunded']));
                if($sum||$o->get_meta('_mintkit_manual')){
                    $o->set_transaction_id($s['id']);
                    $o->set_date_paid($paidTime);
                    ensure($o->save());
                }else{
                    ensure($o->has_status('on-hold'));
                    fulfil($id,$next,static fn()=>ensure($o->payment_complete($s['id'])));
                }
                $o=wc_get_order($id);
                ensure($o->get_transaction_id()===$s['id']);
            }
            if($r->cancelling)ensure($o->get_date_paid()&&$o->get_date_paid()->getTimestamp()===$paidTime);
            if($sum>$local){
                $refund=wc_create_refund(['order_id'=>$id,'amount'=>decimal($sum-$local,$rule),
                    'reason'=>'MintKit '.$s['id'].' / '.$sum,'refund_payment'=>false,'restock_items'=>false]);
                ensure(!is_wp_error($refund));
                $o=wc_get_order($id);
                ensure(units($o->get_total_refunded(),$rule)===$sum&&mirrored($o,$s['id'],$sum));
            }
            if($state==='refunded'&&!$o->has_status('refunded'))transition($o,'refunded');
            if($state==='paid'&&$o->has_status('on-hold')&&$o->get_meta('_mintkit_resume')===$s['id']&&!$o->get_meta('_mintkit_manual')){
                fulfil($id,$next,static function()use($o){
                    $o->delete_meta_data('_mintkit_resume');
                    transition($o,'processing');
                });
            }
            // Only a persisted full refund can supersede a cancellation
            // that raced payment. A retry may find the Woo refund already saved.
            if($r->cancelling){
                $saved=wc_get_order($id);
                $date=$saved->get_date_paid();
                ensure($state==='refunded'&&$saved->has_status('refunded')&&
                    $saved->get_transaction_id()===$s['id']&&$date&&
                    $date->getTimestamp()===$paidTime&&
                    units($saved->get_total_refunded(),$rule)===$sum&&mirrored($saved,$s['id'],$sum));
                write($id,['returned'=>$sum,'attempt'=>null,'cancelling'=>0]);
            }else write($id,['returned'=>$sum]);
            $terminal=true;
        }
    }elseif(in_array($state,['expired','failed','cancelled','compensated'],true)){
        $reversed=$state==='compensated';
        if(empty($s['paidAt'])&&$s['committed']===false&&empty($s['fulfilled'])&&empty($s['awaitingGift'])&&
            !$s['gift']&&!$s['returnedGift']&&!$r->returned&&
            ($reversed?($s['bank']>0&&$s['returnedBank']===$s['bank']&&($s['giftReleased']??false)===true):(!$s['bank']&&!$s['returnedBank']))){
            close_attempt($o,$state,$next);
            return $s;
        }
        $state='review';
    }
    if(in_array($state,['review','conflict','refund_pending','partial'],true)&&!$o->has_status(['completed','cancelled','refunded'])){
        if(!$o->has_status('on-hold')){
            if($o->has_status('processing')&&$o->get_transaction_id()===$s['id'])$o->update_meta_data('_mintkit_resume',$s['id']);
            transition($o,'on-hold');
        }
        if($state!==$r->state)$o->add_order_note(pending().' ('.$state.')');
    }
    if($terminal&&!$r->cancelling&&$r->attempt)write($id,['attempt'=>null]);
    // Don't clear an intervening notification when finishing a stale read.
    finish_sync($id,$state,$next,$terminal);
    return $s;
}
function mirrored($o,$oid,$amount){
    foreach($o->get_refunds() as $r)if($r->get_reason()==='MintKit '.$oid.' / '.$amount)return true;
    return false;
}
function return_page(){
    if(!isset($_GET['mintkit_return']))return;
    nocache_headers();
    $ticket=WC()->session ? WC()->session->get('mk_return') : null;
    if(!is_array($ticket)||!wp_verify_nonce($ticket['nonce'],'mintkit_return/'.$ticket['ref']))
        wp_die(esc_html(pending()),'MintKit',['response'=>202]);
    $r=by_ref($ticket['ref']);
    if($r&&hash_equals($r->ref,sanitize_text_field(wp_unslash($_GET['mintkit_return'])))){
        $o=wc_get_order($r->id);
        if($o&&(!$o->get_user_id()||$o->get_user_id()===get_current_user_id())){
            if(in_array($r->state,['withdrawn','compensated','cancelled','expired','failed'],true)&&$o->has_status('cancelled'))
                wp_die(esc_html(__('Order cancelled. You can check out again.','mintkit-checkout')),'MintKit',['response'=>200]);
            if($r->oid&&$o->get_transaction_id()===$r->oid&&in_array($r->state,['partial','refunded'],true)){
                $message=$r->state==='partial'?__('Payment partially refunded. Contact the shop about your order.','mintkit-checkout'):__('Payment refunded in full.','mintkit-checkout');
                wp_die(esc_html($message),'MintKit',['response'=>200]);
            }
            if($r->state!=='paid'||!$r->oid||$o->get_transaction_id()!==$r->oid)wp_die(esc_html(pending()),'MintKit',['response'=>202]);
            wp_safe_redirect($o->get_checkout_order_received_url());exit;
        }
    }
    wp_die(esc_html(pending()),'MintKit',['response'=>202]);
}
function panel($o){
    $r=record($o->get_id());
    if(!$r||!current_user_can('manage_woocommerce'))return;
    echo '<p><strong>MintKit</strong> '.esc_html($r->state).'</p>';
    if($r->due)echo '<p>'.esc_html(pending().' '.wp_date('Y-m-d H:i',(int)$r->due)).'</p>';
    echo '<p>'.esc_html__('Use MintKit Sales to preview and confirm refunds. A local refund alone does not return funds.','mintkit-checkout').'</p>';
    if($r->oid)echo '<a href="'.esc_url(HUB.'/dashboard?view=sales#mk-order='.$r->oid).'">'.esc_html__('Review in MintKit Sales','mintkit-checkout').'</a> ';
    controls(['refresh'=>__('Check payment','mintkit-checkout')],$o->get_id());
}
