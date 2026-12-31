<?php
namespace MintKit\Checkout;
defined('ABSPATH') || exit;
final class Block extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
    protected $name='mintkit';
    public function initialize(){$this->settings=get_option('woocommerce_mintkit_settings',[]);}
    public function is_active(){return class_exists(Gateway::class)&&(new Gateway())->is_available();}
    public function get_payment_method_script_handles(){
        wp_register_script('wc-mintkit-checkout',plugins_url('block.js',__FILE__),['wc-blocks-registry','wc-settings','wp-element'],VERSION,true);
        return ['wc-mintkit-checkout'];
    }
    public function get_payment_method_data(){
        return ['title'=>title(),'description'=>description(),'currency'=>get_woocommerce_currency()];
    }
}
