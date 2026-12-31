=== MintKit Checkout – Gift Card Payments for WooCommerce ===
Contributors: mintkit
Tags: gift cards, woocommerce, payment gateway, split payments, checkout
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.3
Requires Plugins: woocommerce
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept eligible MintKit gift cards at WooCommerce checkout. Shoppers can pay by bank card, use a gift card or split the payment between the two.

== Description ==

Customers can redeem their MintKit gift cards in your existing WooCommerce shop. Add MintKit alongside your other payment methods and keep your products, stock, tax and delivery settings in WooCommerce.

With split payments, a shopper with £20 left on a gift card can put it towards a £50 order and pay the remaining £30 by bank card through Stripe.

= How checkout works =

1. The shopper chooses MintKit at your WooCommerce checkout. Both classic checkout and the Checkout block are supported.
2. On the MintKit payment page, the shopper can pay by bank card, use an eligible MintKit gift card or combine the two.
3. MintKit verifies the payment and reports the result to your shop, even if the shopper closes the page. WooCommerce manages stock, tax, delivery and order emails.

= Shop requirements =

* A verified MintKit seller account, a connected Stripe account ready to take payments and a supported currency that matches your shop.
* WooCommerce 10 or later, HTTPS, WordPress REST access, PHP 8.1 or later with Sodium and mbstring, and Action Scheduler.
* One-time orders of simple products or product variations.

Back up your site, database and WordPress keys. Keep scheduled actions running. On low-traffic sites, configure server cron for WordPress scheduled tasks. Check pending orders after maintenance. Pause and reconcile open orders before disabling MintKit. Uninstalling the plugin preserves records.

= External services =

Connecting a site sends its URL, installation identifier and REST callback to MintKit. Confirm your business and charges in Studio to authorise use. Checkout sends line IDs, titles, quantities, discounts, taxes, fees, delivery type, postage and order totals. Delivery addresses stay in WooCommerce. Use ordinary product titles without personal data. MintKit hosts checkout, verifies gift cards, collects payment through Stripe and reports order and refund status. The seller pays MintKit on the card portion including shipping. Free 1.50%, Creator 1.00%, Plus 0.75%, Pro 0.50%. Gift card value is excluded. Stripe processing fees apply separately. The connector is free to install.

= Support =

For help, contact support@mintkit.co.uk with your plugin version and a description of the problem. Never include payment information, private links, order details or keys.

[Setup and pricing](https://mintkit.co.uk/integrations/woocommerce)
[MintKit terms](https://mintkit.co.uk/about/terms)
[MintKit privacy](https://mintkit.co.uk/about/privacy)
[Stripe terms](https://stripe.com/legal)
[Stripe privacy](https://stripe.com/privacy)


== Installation ==

1. Install WooCommerce. In Plugins > Add New Plugin, search for "MintKit Checkout" and install and activate the plugin by MintKit.
2. Open WooCommerce > Settings > Payments > MintKit. Choose Connect with MintKit.
3. Sign in, review the shop, choose the correct business and approve. Return to the shop for the non-charging test.
4. Check your currency and enable MintKit. Other payment methods can remain active.

== Frequently Asked Questions ==

= Can a customer pay with a gift card and a bank card on the same order? =

Yes. The shopper can use the balance on an eligible MintKit gift card and pay the difference by bank card in the same checkout.

= Which gift cards can customers use? =

Customers can redeem eligible MintKit gift cards for your business. MintKit checks the card at checkout. The plugin does not issue gift cards or accept gift cards from other providers.

= Can I keep my other WooCommerce payment methods? =

Yes. You decide when to enable the MintKit payment gateway. Customers can still choose your other enabled payment methods.

= Do fees apply to the full order when a customer uses a gift card? =

MintKit charges only on the amount paid by bank card, including any shipping paid by card. On a £50 order paid with £20 in gift card credit and £30 by bank card, the MintKit fee applies to £30. Stripe processing fees apply separately.

= How do I refund an order? =

Open the original payment in MintKit Sales. Preview the refund, check the amounts and confirm it there. Recording a refund in WooCommerce alone does not return funds. Check the refund status in MintKit Sales before trying again.

= Do I need a MintKit storefront? =

No. Use your existing WooCommerce shop. Do not copy a paired database to a new site. Reconnect after a change to your domain, keys or Stripe account.

= How do I upgrade? =

Back up the store. Use the update channel for the installed edition. For a direct upload, verify the version and SHA-256, upload the newer ZIP and choose Replace. Keep the original database and WordPress keys. Test the connection again and check pending orders.

= What if an order stays on hold? =

Check the original transaction in MintKit Sales. Resolve any review there and use Check payment on the Woo order. Keep stock on hold if the card reversal or gift release is uncertain. Contact support with the order reference if they cannot be confirmed. A cancelled attempt needs a fresh order. Check partial refunds with the buyer before fulfilment. A hold you placed yourself remains yours to release.

== Screenshots ==

1. The shopper selects MintKit at WooCommerce checkout to pay with a gift card, a bank card or both.
2. The seller reviews the shop, business, currency and fees in MintKit Studio before approving the connection.
3. The seller tests the connection and enables MintKit in WooCommerce payment settings.

== Changelog ==

= 1.0.3 =
* Keep the order on hold when a refund update or cancellation arrives during payment checks, including when resuming fulfilment.
* Recheck the latest status before releasing a hold. Preserve merchant holds and scheduled recovery.

= 1.0.2 =
* Record a confirmed full refund even when a cancellation request arrived before the payment.
* Check the original order after a refused cancellation. Recover expired orders after pausing, reconnecting or revoking a shop.
* Hold orders while a refund is pending. Keep scheduled actions running so the shop can receive Checkout updates.

= 1.0.1 =
* Recover interrupted cancellations, confirm split reversals and show verified refunds even when notifications arrive out of order.

= 1.0.0 =
* Initial release with signed connections, hosted payment, scheduled order reconciliation and confirmed refund updates.

== Upgrade Notice ==

= 1.0.3 =
Prevents fulfilment from an outdated payment check. Keep scheduled actions running and review held orders in MintKit Sales before dispatch.

= 1.0.2 =
Fixes stuck cancellations and missing refund updates. Check any held order in MintKit Sales before dispatch.
