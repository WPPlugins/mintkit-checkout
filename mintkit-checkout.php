<?php
/**
 * Plugin Name: MintKit Checkout for WooCommerce
 * Description: Accept an eligible MintKit gift card, card or both at hosted checkout.
 * Version: 1.0.3
 * Requires at least: 6.8
 * Requires PHP: 8.1
 * WC requires at least: 10.0
 * WC tested up to: 11.4
 * Requires Plugins: woocommerce
 * Author: MintKit
 * Plugin URI: https://mintkit.co.uk/integrations/woocommerce
 * License: GPL-2.0-or-later
 * Text Domain: mintkit-checkout
 * Domain Path: /languages
 */
namespace MintKit\Checkout;
defined('ABSPATH') || exit;
const VERSION='1.0.3';
const SCHEMA='2';
const HUB='https://mintkit.co.uk';
const SETTINGS='admin.php?page=wc-settings&tab=checkout&section=mintkit';
require_once __DIR__.'/wordpress/connection.php';
require_once __DIR__.'/connection.php';
require_once __DIR__.'/orders.php';

function install(){
    global $wpdb;
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    $table=$wpdb->prefix.'mk_checkout';
    dbDelta("CREATE TABLE $table (
        id bigint unsigned NOT NULL,
        ref varchar(64) NOT NULL,
        snapshot longtext NOT NULL,
        binding varchar(64) NOT NULL,
        attempt char(64) DEFAULT NULL,
        cancelling tinyint DEFAULT 0,
        oid varchar(64) DEFAULT NULL,
        commitment varchar(64) DEFAULT NULL,
        version bigint unsigned DEFAULT 0,
        returned bigint unsigned DEFAULT 0,
        state varchar(32) NOT NULL,
        due bigint DEFAULT NULL,
        attempts int DEFAULT 0,
        PRIMARY KEY  (id),
        UNIQUE KEY ref (ref),
        UNIQUE KEY attempt (attempt),
        KEY due (due)
    ) ".$wpdb->get_charset_collate().";");
    dbDelta("CREATE TABLE {$table}_proof (
        nonce char(64) NOT NULL,
        expires bigint NOT NULL,
        PRIMARY KEY  (nonce),
        KEY expires (expires)
    ) ".$wpdb->get_charset_collate().";");
    update_option('mintkit_checkout_schema',SCHEMA,false);
}
register_activation_hook(__FILE__,__NAMESPACE__.'\install');
add_action('before_woocommerce_init',static function(){
    $class=\Automattic\WooCommerce\Utilities\FeaturesUtil::class;
    if(class_exists($class))foreach(['custom_order_tables','cart_checkout_blocks'] as $key)$class::declare_compatibility($key,__FILE__,true);
});
add_action('plugins_loaded',static function(){
    if(!class_exists('WC_Payment_Gateway'))return;
    if(get_option('mintkit_checkout_schema')!==SCHEMA)install();
    require_once __DIR__.'/gateway.php';
    add_action('woocommerce_before_order_object_save',__NAMESPACE__.'\guard_order',5);
    add_action('woocommerce_cart_emptied',static function(){
        if(WC()->session)WC()->session->set('mk_round',hexid(16));
    });
    add_filter('woocommerce_payment_gateways',static function($list){$list[]=Gateway::class;return $list;});
    add_filter('plugin_action_links_'.plugin_basename(__FILE__),static function($links){
        array_unshift($links,'<a href="'.esc_url(admin_url(SETTINGS)).'">'.esc_html__('Settings','mintkit-checkout').'</a>');
        return $links;
    });
    add_action('rest_api_init',static function(){
        register_rest_route('mintkit/v1','/events',[
            'methods'=>'POST','permission_callback'=>__NAMESPACE__.'\permission','callback'=>__NAMESPACE__.'\receive'
        ]);
    });
    add_action('admin_post_mintkit_connect',__NAMESPACE__.'\manage');
    add_action('template_redirect',__NAMESPACE__.'\return_page',1);
    add_action('woocommerce_admin_order_data_after_order_details',__NAMESPACE__.'\panel');
    add_action('mintkit_recover',__NAMESPACE__.'\recover');
    add_action('action_scheduler_init',__NAMESPACE__.'\resume');
    add_filter('woocommerce_cancel_unpaid_order',static fn($cancel,$order)=>locked($order->get_id())?false:$cancel,10,2);
    add_filter('woocommerce_valid_order_statuses_for_payment',static fn($states,$order)=>locked($order->get_id())?[]:$states,10,2);
    add_filter('woocommerce_email_enabled_customer_on_hold_order',static fn($ok,$o)=>$o&&locked($o->get_id())?false:$ok,10,2);
    add_filter('woocommerce_email_enabled_customer_processing_order',static fn($ok,$o)=>$o&&transition($o)?false:$ok,10,2);
    // Woo can dispatch transition hooks after a failed database save.
    // Stop those side effects until the cancellation can be read back.
    add_action('woocommerce_order_status_cancelled',static function($id,$o){
        if($o->get_payment_method()==='mintkit'&&record($id))ensure(wc_get_order($id)->has_status('cancelled'));
    },1,2);
    add_action('woocommerce_order_status_cancelled',__NAMESPACE__.'\cancel');
    add_action('woocommerce_before_pay_action',static function($order){
        if(locked($order->get_id()))throw new \Exception(esc_html(pending()));
    });
    add_action('woocommerce_checkout_order_processed',static function($id){
        if(blocked($id))throw new \Exception(esc_html(pending()));
    },1);
    add_action('woocommerce_store_api_checkout_order_processed',static function($o){
        if(blocked($o->get_id()))throw new \Exception(esc_html(pending()));
    },1);
},15);
add_action('woocommerce_blocks_loaded',static function(){
    if(!class_exists(\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class))return;
    require_once __DIR__.'/block.php';
    add_action('woocommerce_blocks_payment_method_type_registration',static fn($registry)=>$registry->register(new Block()));
});
