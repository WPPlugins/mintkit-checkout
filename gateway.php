<?php
namespace MintKit\Checkout;
defined('ABSPATH') || exit;

function available($k,$c){
    return valid_site($k)&&!empty($k['checked'])&&isset($k['currencies'][$c])&&
        (get_option('woocommerce_mintkit_settings')['enabled']??'no')==='yes'&&
        wc_get_price_decimals()===$k['currencies'][$c]['digits']&&function_exists('as_schedule_single_action');
}
function title(){return __('MintKit · Gift card or card','mintkit-checkout');}
function description(){return __('Continue to MintKit to pay by card, an eligible gift card, or both.','mintkit-checkout');}
final class Gateway extends \WC_Payment_Gateway {
    public function __construct(){
        $this->id='mintkit';
        $this->method_title='MintKit Checkout';
        $this->title=title();$this->description=description();
        $this->method_description=$this->description;
        $this->supports=['products'];
        $this->form_fields=['enabled'=>['title'=>__('Enable','mintkit-checkout'),'label'=>title(),'type'=>'checkbox','default'=>'no']];
        $this->init_settings();
        $this->enabled=$this->get_option('enabled');
        add_action('woocommerce_update_options_payment_gateways_mintkit',[$this,'process_admin_options']);
    }
    public function process_admin_options(){
        if(!current_user_can('manage_options')||!current_user_can('manage_woocommerce'))return false;
        check_admin_referer('woocommerce-settings');
        if(!empty($_POST['woocommerce_mintkit_enabled'])){
            try{
                $key=test_link(row(current_key()));
                ensure(isset($key['currencies'][get_woocommerce_currency()]));
            }catch(\Throwable $e){
                \WC_Admin_Settings::add_error(pending());return false;
            }
        }
        return parent::process_admin_options();
    }
    public function admin_options(){
        if(!current_user_can('manage_options'))return;
        $flash='mintkit_check_'.get_current_user_id();
        $error=get_transient($flash);
        if($error)delete_transient($flash);
        try{finish();}catch(\Throwable $e){$error=true;}
        $k=row(current_key());$currency=get_woocommerce_currency();
        $ok=valid_site($k)&&!empty($k['checked'])&&isset($k['currencies'][$currency])&&wc_get_price_decimals()===$k['currencies'][$currency]['digits'];
        echo '<h2>MintKit Checkout</h2><p>'.esc_html(site()).'</p>';
        if($error)echo '<p role="alert">'.esc_html__('Check HTTPS, REST access, your Stripe connection and store currency. Retry or reconnect.','mintkit-checkout').'</p>';
        if(valid_site($k))echo '<p>'.esc_html($k['name'].' · '.$k['business'].' · '.implode(', ',array_keys($k['currencies']))).'</p>';
        echo '<p>'.esc_html($ok?__('Connection verified. Enable the gateway below.','mintkit-checkout'):__('Connect a verified seller with a matching Stripe currency. Use HTTPS and working WordPress REST routes.','mintkit-checkout')).'</p>';
        echo '<p>'.esc_html__('For one-time orders only. WooCommerce manages shipping, stock, tax and order emails.','mintkit-checkout').'</p>';
        $buttons=['connect'=>__('Connect with MintKit','mintkit-checkout')];
        if(valid_site($k))$buttons+=['test'=>__('Test connection','mintkit-checkout'),'pause'=>__('Pause','mintkit-checkout'),'revoke'=>__('Revoke','mintkit-checkout')];
        controls($buttons);
        if($ok){$this->init_settings();echo '<table class="form-table">';$this->generate_settings_html();echo '</table>';}
    }
    public function is_available(){
        if(!available(row(current_key()),get_woocommerce_currency()))return false;
        if(WC()->cart){
            $lines=WC()->cart->get_cart();
            if(count($lines)>30)return false;
            foreach($lines as $item)if(!$item['data']->is_type(['simple','variation'])||$item['quantity']>99)return false;
        }
        return parent::is_available();
    }
    public function process_payment($order_id){
        try{
            $url=approve_order($order_id);
            if(WC()->session){
                $ref=record($order_id)->ref;
                WC()->session->set('mk_return',['ref'=>$ref,'nonce'=>wp_create_nonce('mintkit_return/'.$ref)]);
            }
            return ['result'=>'success','redirect'=>$url];
        }catch(\Throwable $e){
            wc_add_notice(pending(),'error');return ['result'=>'failure'];
        }
    }
}
