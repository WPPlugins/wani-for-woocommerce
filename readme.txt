=== Wani for WooCommerce ===
Contributors: aiwni
Tags: woocommerce, whatsapp, abandoned cart, order notifications, ai agent
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WooCommerce to Wani: WhatsApp order messages, abandoned cart recovery, coupons and product sync for your AI sales agent.

== Description ==

Wani for WooCommerce links your store to your Wani account with a single connection code. There are no REST API keys to create and no webhooks to add by hand.

**What it does**

* **Order messages:** sends new, updated and deleted orders to Wani so it can confirm and update customers on WhatsApp.
* **Abandoned carts:** WooCommerce has no abandoned cart event, so the plugin captures the cart as soon as the customer types a phone number or email at checkout (classic checkout and the Cart & Checkout blocks) and creates a one-click recovery link that rebuilds the cart.
* **Products:** keeps the Wani AI sales agent in sync with your catalog, prices and stock.
* **Coupons:** shares your discount codes so Wani can use them in campaigns.
* **Cancel from WhatsApp:** when a customer taps Cancel on a Wani confirmation message, Wani asks the plugin to cancel that order. Only unpaid, on-hold and cash-on-delivery orders are cancelled; an order already paid online just gets a note for you to review and refund. You can turn this off under WooCommerce > Wani.
* **Reliable delivery:** events are queued and retried automatically if Wani is unreachable.
* Compatible with HPOS (custom order tables) and the Cart & Checkout blocks. Translation-ready.

A Wani account is required (https://aiwni.com).

== External services ==

This plugin connects your site to the Wani service (https://aiwni.com), operated by Wani. It is required for the plugin to work, and you need a Wani account to connect your store (see https://aiwni.com for plans).

**What is sent, and when**

* On connect and twice a day: site URL, site name, WordPress/WooCommerce/PHP versions, currency, country, timezone and plugin settings in use.
* When an order is confirmed, updated or deleted: the order details, including customer name, email, phone, billing and shipping address, items, totals and coupons.
* When a customer enters a phone number or email at checkout and has items in the cart: the contact details, cart contents and a recovery link.
* When products or coupons are created, changed or deleted: their public catalog data (name, description, price, stock, images, categories).

Data is sent over HTTPS and signed with a secret shared only between your site and Wani.

**What Wani can ask your site to do**

Wani can send your site two signed commands: start a product sync, and cancel an order that the customer cancelled from the WhatsApp message (only when "Cancel orders from WhatsApp" is on). Commands are verified with the shared secret, must be recent, and nothing else is accepted.

Terms of service: https://aiwni.com/terms
Privacy policy: https://aiwni.com/privacy

== Installation ==

1. Upload the plugin and activate it (WooCommerce must be active).
2. In your Wani dashboard open Channels > WooCommerce and generate a connection code.
3. In WordPress go to WooCommerce > Wani, paste the code and press Connect.

== Frequently Asked Questions ==

= Does it work with the Cart and Checkout blocks? =
Yes. Both the block-based and the classic shortcode checkout are supported.

= Does it need REST API keys or webhooks? =
No. Products and events are sent by the plugin itself.

= Can Wani change my orders? =
Only in one case: the customer taps Cancel on the Wani WhatsApp confirmation and the order is unpaid, on-hold or cash on delivery. The plugin cancels it and adds an order note. Orders paid online are never cancelled automatically. Turn the option off under WooCommerce > Wani if you prefer to handle cancellations yourself.

= When is a cart considered abandoned? =
Wani decides, based on your automation settings. The plugin only reports the cart and whether it was later converted into an order.

= Can I add a discount to the recovery link? =
Yes. Append &wani_coupon=CODE to the recovery link.

== Changelog ==

= 1.0.5 =
* Recovery links no longer touch a logged-in customer's account or session unless the cart belongs to them; customer details are only pre-filled for guests.

= 1.0.4 =
* Removed bundled translation files (translations are delivered by translate.wordpress.org), removed the notice on the Plugins screen, and hardened the command endpoint (signature checked before any work, replayed requests rejected).

= 1.0.3 =
* New: cancel an order from the Wani WhatsApp message (unpaid, on-hold and cash-on-delivery orders only; setting under WooCommerce > Wani).

= 1.0.2 =
* Plugin Check clean-up: prepared identifiers for custom tables, nonce checks inside each admin handler, shorter readme summary, tested up to WordPress 7.1.

= 1.0.1 =
* The connection code is pre-filled when you open this page from the Wani dashboard (one click to connect).

= 1.0.0 =
* First release.

