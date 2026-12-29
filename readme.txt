=== Breeze Payment Gateway ===
Contributors: breeze
Tags: breeze, payments, payment gateway, woocommerce, checkout
Requires at least: 5.8
Tested up to: 6.5
Requires PHP: 7.4
Stable tag: 2.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept payments through Breeze payment gateway for WooCommerce.

== Description ==

Breeze Payment Gateway adds a secure Breeze checkout option to WooCommerce. It sends each order's line items to Breeze, redirects customers to a Breeze payment page, and updates orders via webhooks.

**Don't have a Breeze merchant account yet?** [Contact our sales team](https://breeze.com/sales) to get started.

Features:

* Full Breeze API integration
* Automatic customer creation in Breeze
* Inline line items (no product pre-registration needed)
* Secure payment page redirects
* Optional modal/lightbox checkout — embed the Breeze payment page on your checkout page (supports legacy and WooCommerce Blocks checkout)
* Webhook support for payment notifications
* Partial and full refunds from WooCommerce
* Test mode and live mode support
* HPOS (High-Performance Order Storage) compatible
* Internationalization ready
* WooCommerce Blocks compatible
* Debug logging

== Installation ==

1. Upload the `breeze-payment-gateway` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to WooCommerce > Settings > Payments
4. Enable "Breeze Payment Gateway"
5. Click "Manage" to configure settings

== Configuration ==

Navigate to WooCommerce > Settings > Payments > Breeze Payment Gateway.

= General Settings =
* Enable/Disable: Enable or disable the payment gateway
* Title: The title customers see during checkout (default: "Breeze")
* Description: Payment method description shown at checkout

= API Credentials =
* Test Mode: Enable to use test API credentials
* Test API Key: Your Breeze test environment API key
* Live API Key: Your Breeze production API key
* Webhook Secret: Required to verify webhooks. All webhooks are rejected while it is empty

= Debug Options =
* Debug Log: Enable logging for troubleshooting (logs saved to WooCommerce logs)

= Getting Your API Key =
1. Log in to your Breeze Dashboard
2. Navigate to Developer > API Keys
3. Generate a new API key
4. Paste the key into the appropriate field (Test or Live)

== How It Works ==

= Payment Flow =
1. Customer adds items to cart and proceeds to checkout
2. Plugin looks up the customer in Breeze by email (new customers are sent with the payment page request)
3. Plugin generates a Breeze payment page with the order's line items
4. Customer is redirected to Breeze payment page
5. Customer completes payment on Breeze
6. Customer is redirected back to your store and the order is set to On Hold
7. The Breeze webhook confirms payment and WooCommerce marks the order as paid

= Webhooks =
Configure your Breeze account to send webhooks to:
`https://yoursite.com/?wc-api=breeze_payment_gateway`

Supported events:
* PAYMENT_SUCCEEDED (or payment.succeeded)
* PAYMENT_EXPIRED (or payment.failed)
* SUBSCRIPTION_STATUS_UPDATED
* INVOICE_STATUS_UPDATED

= Return URLs =
* Success: `https://yoursite.com/?wc-api=breeze_return&order_id={id}&status=success&token={token}`
* Failed: `https://yoursite.com/?wc-api=breeze_return&order_id={id}&status=failed&token={token}`

== Order Processing ==

For each one-time payment, the plugin creates a Breeze payment page containing:

1. Line items for the order's products, plus shipping if applicable
2. The customer's Breeze ID, or their details if they are new to Breeze
3. WooCommerce tax, only when "Merchant-Calculated Tax" is enabled

Order metadata stored includes:
* _breeze_payment_page_id

== Security ==

* Input sanitization using WordPress helpers
* Output escaping using WordPress helpers
* Direct file access prevention
* Secure API communication over HTTPS
* Base64 encoded API authentication
* WooCommerce nonce verification

== Requirements ==

* WordPress 5.8 or higher
* WooCommerce 6.0 or higher
* PHP 7.4 or higher
* SSL certificate (required for live payments)
* Active Breeze account

== Currency Support ==

The plugin supports all currencies supported by Breeze. The currency is taken from WooCommerce store settings.

== Refunds ==

Partial and full refunds of one-time payments can be issued from the WooCommerce order screen using "Refund via Breeze". Crypto payments cannot be refunded this way; process those from your Breeze dashboard. Refund subscription payments from the Breeze dashboard as well.

== Testing ==

1. Enable Test Mode in plugin settings
2. Add your Test API Key
3. Enable Debug Log
4. Place test orders
5. Check WooCommerce logs for errors
6. Verify orders in your Breeze dashboard

== Frequently Asked Questions ==

= Does this support HPOS? =
Yes. The plugin declares HPOS compatibility.

= Does this support WooCommerce Blocks? =
Yes. The plugin registers a WooCommerce Blocks payment method.

= Where are the logs? =
Enable Debug Log, then go to WooCommerce > Status > Logs.

= Can I refund from WooCommerce? =
Yes, for one-time payments made by card, Apple Pay or Google Pay. Crypto and subscription payments must be refunded from your Breeze dashboard.

== Screenshots ==

1. Plugin page screenshot 1
2. Plugin page screenshot 2
3. Plugin page screenshot 3

== Changelog ==

= 2.2.0 =
* New "Merchant-Calculated Tax" setting — send the tax WooCommerce calculates for each order to Breeze and show it on the payment page, with Breeze skipping its own location-based tax calculation (requires Breeze to enable merchant-calculated tax for your account)
* New "Preferred Crypto Network" and "Preferred Crypto Token" settings — passed through to the Breeze checkout for the crypto deposit flow
* Preferred Payment Methods now exposes Crypto Wallet and Crypto Deposit as separate options (the legacy `crypto` value is still honored)
* Breeze API errors are now logged regardless of debug mode, making failed checkouts easier to diagnose

= 2.1.0 =
* Fix: store all payment page IDs so webhooks reliably match the order across checkout retries
* Fix: refund the payment page that was actually paid, not the most recently created one
* Fix: accept return URLs from earlier payment pages when a customer retries checkout
* Fix: surface duplicate Breeze payments on orders that are already paid
* Fix: expire sibling payment pages once one is paid
* Build: exclude dev/test artifacts from the release zip via `.distignore`

= 2.0.1 =
* Fix: modal now accepts payment-page URLs on any subdomain of `breeze.cash` or `breeze.com` (previously rejected `pay.breeze.com`)
* Fix: cart is cleared when the customer dismisses the modal after a payment-confirmed event but before the iframe redirect lands — modal now follows the token-protected success return URL so `handle_return()` runs
* Fix: legacy shortcode modal now also validates the payment-page URL host before loading the iframe
* Filter renamed: `breeze_modal_origin` (single host) → `breeze_payment_page_domains` (array of base domains)

= 2.0.0 =
* New "Checkout Display" setting under WooCommerce → Settings → Payments → Breeze: choose between full-page redirect (default) or an embedded modal/lightbox checkout
* Modal flow supports both WooCommerce Checkout Blocks and the legacy shortcode checkout, with Apple Pay cross-domain support, 3DS auto-expansion, postMessage success overlay, and a nonce-protected cancellation path
* Folds the previously separate `breeze-woocommerce-modal-addon` into the main plugin — no second install required
* Gateway exposes a new public `create_payment_for_order( WC_Order )` API consumed by both the redirect and modal flows
* Security and robustness improvements over the standalone addon: origin-validated postMessage, hostname-parsed URL matching, removal of global `Location.prototype.href` overrides, token-protected failure recovery, ownership-checked cancel endpoint

= 1.2.0 =
* Multi-currency support — gateway now available for EUR, SGD, and CAD in addition to USD
* New "Flexible Amount (Crypto)" settings section — configure percentage and/or fixed-amount deduction (with optional cap) for crypto deposit payments
* Server-side validation on flexible amount fields with strict-positive bounds matching the Breeze API
* Filter `breeze_supported_currencies` still available to extend or override the supported currency list

= 1.1.1 =
* Constrain gateway icon to 24×24px on checkout (uses `woocommerce_gateway_icon` filter)
* New "Send product description" setting — optionally include product short descriptions in payment-page line items (off by default)

= 1.1.0 =
* Migrate payment page creation to `lineItems` with `clientProductId` (Inline Products)
* Customer data sent inline in the payment page request — eliminates separate customer creation round-trips
* PHP 8 compatibility — explicit float casts on monetary calculations
* Spec compliance in line-item construction (skip zero-amount items, truncate displayName/description, enforce 20-item limit)
* Fix `RESOURCE_ALREADY_EXISTS` for returning customers
* Docker dev setup auto-configures Breeze gateway settings from `.env`

= 1.0.2 =
* Setup script fixes for fresh installations

= 1.0.1 =
* Setup script fixes
* README and development filter documentation updates

= 1.0.0 =
* Initial release
* Breeze API integration
* Customer creation and management
* Product creation for order items
* Payment page generation
* Webhook support
* Return URL handling
* HPOS compatibility
* WooCommerce Checkout Blocks support
* Debug logging

== Upgrade Notice ==

= 2.0.1 =
Fixes modal rejecting `pay.breeze.com` URLs and the cart not being emptied when the customer dismisses the modal after payment confirmation. Recommended for all merchants on 2.0.0.

= 2.0.0 =
Adds an optional modal/lightbox checkout (default remains full-page redirect, so no behaviour change on upgrade). Folds in the standalone Breeze Modal Addon — uninstall it after upgrading.

= 1.2.0 =
Adds EUR/SGD/CAD currency support and a new Flexible Amount (Crypto) configuration section for crypto deposit payments.

= 1.1.1 =
Adds checkout icon sizing and an optional product-description toggle.

= 1.1.0 =
Major upgrade to inline lineItems and inline customer data. Recommended for all merchants.

= 1.0.0 =
Initial release.
