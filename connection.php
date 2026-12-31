<?php
namespace MintKit\Checkout;
defined('ABSPATH') || exit;
function begin(){
    ensure(function_exists('sodium_crypto_secretbox')&&wp_get_environment_type()==='production'&&is_ssl());
    return pair_installation('woo',callback(),'manage_woocommerce');
}
// Authenticate the exact signed bytes in the REST permission callback.
// Only a still-live admin session can accept the one-use ownership probe.
function permission($req){
    try{
        ensure(strlen($req->get_body())<=8192);
        $p=json_decode($req->get_body(),true,12,JSON_THROW_ON_ERROR);
        ensure(preg_match('/^web_[a-f0-9]{48}$/D',$p['id']));
        if($p['route']==='/v1/checkout/probe'){
            [$k,$b]=verify_installation($p);
        }else{
            $k=row($p['id']);ensure($k);
            $b=unpack_packet($k,'notify',$p);
        }
        $req->set_attributes(array_merge($req->get_attributes(),['mintkit'=>[$k,$p,$b]]));
        return true;
    }catch(\Throwable $e){return false;}
}
function receive($req){
    try{
        [$k,$p,$b]=$req->get_attributes()['mintkit'];
        if($p['route']==='/v1/checkout/probe'){
            $k['business']=$b['business'];
            set_transient('mintkit_pair',$k,max(1,$k['until']-time()));
            $reply=sign_packet($k,'probe',['ok'=>true,'install'=>$k['install'],'business'=>$k['business'],'site'=>site()],$p['nonce']);
        }else{
            $record=by_ref($b['reference']);
            ensure($record&&$record->binding===$k['id']);
            wake($record->id);
            $reply=sign_packet($k,'notify',['ok'=>true],$p['nonce']);
        }
        return new \WP_REST_Response($reply,200,['Cache-Control'=>'no-store']);
    }catch(\Throwable $e){return new \WP_Error('mintkit','Pending',['status'=>409]);}
}
function test_link($key,$resume=false){
    $r=call($key,'test',['install'=>$key['install'],'site'=>site(),'resume'=>$resume]);
    ensure($r['ok']&&$r['business']===$key['business']&&$r['site']===site()&&$r['install']===$key['install']);
    $key['currencies']=$r['currencies'];$key['name']=$r['name'];$key['checked']=time();
    store_key($key);
    return $key;
}
function finish(){
    $p=get_transient('mintkit_pair');
    if(!isset($p['business'])||$p['user']!==get_current_user_id()||$p['session']!==admin_session()||$p['until']<time())return;
    unset($p['capability'],$p['user'],$p['session'],$p['challenge'],$p['until']);
    test_link($p);
    disable();
    update_option('mintkit_active',$p['id'],false);
    delete_transient('mintkit_pair');
}
function disable(){
    $opts=get_option('woocommerce_mintkit_settings',[]);
    $opts['enabled']='no';update_option('woocommerce_mintkit_settings',$opts);
}
function manage(){
    if(!current_user_can('manage_options')||!current_user_can('manage_woocommerce')||sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']??''))!=='POST')wp_die('Forbidden');
    check_admin_referer('mintkit_connect');
    $back=admin_url(SETTINGS);
    try{
        $cmd=sanitize_key($_POST['command']??'');
        if($cmd==='connect'){
            $target=begin();
            ensure(str_starts_with($target,HUB.'/studio#mk-connect='));
            add_filter('allowed_redirect_hosts',static fn($hosts)=>array_merge($hosts,['mintkit.co.uk']));
            wp_safe_redirect($target);exit;
        }
        if($cmd==='refresh'){
            $id=absint(wp_unslash($_POST['order']??0));wake($id);sync($id);
            $back=wc_get_order($id)->get_edit_order_url();
        }else{
            $key=row(current_key());ensure(valid_site($key));
            if($cmd==='test')test_link($key,true);
            else{
                ensure(in_array($cmd,['pause','revoke'],true));
                disable();
                $key['checked']=0;store_key($key);
                call($key,$cmd,['install'=>$key['install'],'site'=>site()]);
                if($cmd==='revoke')delete_option('mintkit_active');
            }
        }
    }catch(\Throwable $e){set_transient('mintkit_check_'.get_current_user_id(),1,60);}
    wp_safe_redirect($back);exit;
}
function controls($commands,$id=0){
    $fid='mk-action-'.absint($id);
    foreach($commands as $cmd=>$title)echo '<button type="submit" form="'.esc_attr($fid).'" name="command" class="button" value="'.esc_attr($cmd).'">'.esc_html($title).'</button> ';
    add_action('admin_footer',static function()use($fid,$id){
        echo '<form hidden method="post" id="'.esc_attr($fid).'" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('mintkit_connect');
        echo '<input name="action" value="mintkit_connect"><input name="order" value="'.absint($id).'"></form>';
    });
}
