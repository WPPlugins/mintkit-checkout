<?php
// WordPress transport, installation identity, proof and encrypted key storage.
// No WooCommerce classes or order hooks. Consumers supply their capability
// and endpoint. Product-specific operations remain in their own adapters.
namespace MintKit\Checkout;
defined('ABSPATH') || exit;
function ensure($ok){if(!$ok)throw new \RuntimeException('MintKit verification');}
function hexid($bytes=32){return bin2hex(random_bytes($bytes));}
function site(){return trailingslashit((string)get_option('home'));}
function callback(){return get_rest_url(null,'mintkit/v1/events');}
function current_key(){return (string)get_option('mintkit_active','');}
function row($id){return get_option('mintkit_key_'.$id,[]);}
function store_key($key){update_option('mintkit_key_'.$key['id'],$key,false);}
function valid_site($key){
    return $key&&$key['site']===site()&&$key['callback']===callback()&&$key['hub']===HUB&&wp_get_environment_type()==='production';
}
function wrapping_key($id){return hash_hmac('sha256','mintkit/'.HUB.'/'.site().$id,wp_salt('auth'),true);}
function secret($key){
    ensure(valid_site($key));
    $cipher=base64_decode($key['cipher'],true);
    $value=sodium_crypto_secretbox_open(substr($cipher,24),substr($cipher,0,24),wrapping_key($key['id']));
    ensure(is_string($value)&&strlen($value)===64);
    return $value;
}
function transport($action,$body){
    $r=wp_safe_remote_post(HUB.'/v1/checkout/'.$action,[
        'headers'=>['Content-Type'=>'application/json'],'body'=>wp_json_encode($body),
        'timeout'=>18,'redirection'=>0,'limit_response_size'=>100000,'sslverify'=>true,'cookies'=>[]
    ]);
    ensure(wp_remote_retrieve_response_code($r)===200);
    return json_decode(wp_remote_retrieve_body($r),true,20,JSON_THROW_ON_ERROR);
}
function sign_packet($key,$action,$body,$reply=''){
    $p=['merchant'=>$key['merchant'],'id'=>$key['id'],'route'=>'/v1/checkout/'.$action,'now'=>time()*1000,
        'nonce'=>hexid(),'reply'=>$reply,'raw'=>wp_json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)];
    $p['signature']=hash_hmac('sha256',implode("\n",$p),secret($key));
    return $p;
}
function unpack_packet($key,$action,$p,$reply=''){
    global $wpdb;
    ensure($key['id']===$p['id']&&$key['merchant']===$p['merchant']&&$p['route']==='/v1/checkout/'.$action&&
        $reply===$p['reply']&&is_int($p['now'])&&abs(time()*1000-$p['now'])<=60000&&preg_match('/^[a-f0-9]{64}$/D',$p['nonce'])&&
        is_string($p['raw'])&&strlen($p['raw'])<=65536);
    $parts=[];
    foreach(['merchant','id','route','now','nonce','reply','raw'] as $k)$parts[]=$p[$k];
    ensure(hash_equals(hash_hmac('sha256',implode("\n",$parts),secret($key)),$p['signature']));
    $table=$wpdb->prefix.'mk_checkout_proof';
    $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE expires<%d LIMIT 32",$table,time()));
    ensure(1===$wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i VALUES(%s,%d)",$table,$p['nonce'],time()+125)));
    return json_decode($p['raw'],true,20,JSON_THROW_ON_ERROR);
}
function call($key,$action,$body){
    $p=sign_packet($key,$action,$body);
    return unpack_packet($key,$action,transport($action,$p),$p['nonce']);
}
function admin_session(){
    return hash('sha256',wp_get_session_token());
}
function pair_installation($kind,$endpoint,$capability){
    ensure(current_user_can('manage_options')&&current_user_can($capability));
    $installation=get_option('mintkit_identity',[]);
    if(($installation['site']??'')!==site()){
        $installation=['site'=>site(),'id'=>hexid(16)];
        update_option('mintkit_identity',$installation,false);
    }
    $data=['site'=>site(),'callback'=>$endpoint,'kind'=>$kind,'install'=>$installation['id']];
    $r=transport('pair',$data);
    ensure(preg_match('/^web_[a-f0-9]{48}$/D',$r['id'])&&preg_match('/^[a-f0-9]{64}$/D',$r['challenge'])&&strlen($r['secret'])===64);
    $nonce=random_bytes(24);
    $cipher=$nonce.sodium_crypto_secretbox($r['secret'],$nonce,wrapping_key($r['id']));
    set_transient('mintkit_pair',$data+['hub'=>HUB,'id'=>$r['id'],'cipher'=>base64_encode($cipher),'challenge'=>hash('sha256',$r['challenge']),
        'capability'=>$capability,'user'=>get_current_user_id(),'session'=>admin_session(),'until'=>time()+600],600);
    return HUB.'/studio#mk-connect='.$r['challenge'];
}
function verify_installation($p){
    $k=get_transient('mintkit_pair');
    ensure($k&&$k['until']>=time()&&user_can($k['user'],$k['capability'])&&user_can($k['user'],'manage_options')&&
        preg_match('/^[a-f0-9]{64}$/D',$p['merchant']));
    $sessions=get_user_meta($k['user'],'session_tokens',true);
    ensure(($sessions[$k['session']]['expiration']??0)>time());
    $k['merchant']=$p['merchant'];
    $b=unpack_packet($k,'probe',$p);
    ensure($b['site']===site()&&$b['install']===$k['install']&&$b['challenge']===$k['challenge']&&
        hash('sha256','checkout/'.$b['business'])===$k['merchant']&&(!isset($k['business'])||$k['business']===$b['business']));
    return [$k,$b];
}
