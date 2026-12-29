=== CipherPay for WooCommerce ===
Contributors: cipherpay, kenbak
Tags: zcash, payment, privacy, crypto, woocommerce
Requires at least: 5.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept shielded Zcash (ZEC) payments on your WooCommerce store via CipherPay.

== Description ==

CipherPay for WooCommerce enables your store to accept fully shielded Zcash payments. Every transaction is private — no transparent addresses, no leaked metadata.

**Features:**

* Non-custodial — payments go directly to your shielded address
* Real-time payment detection via mempool scanning
* Automatic order status updates via webhooks
* Hosted checkout page — no sensitive data touches your server
* HMAC webhook verification for security

**How it works:**

1. Customer selects "Pay with Zcash" at checkout
2. Plugin creates a CipherPay invoice via API
3. Customer is redirected to the CipherPay hosted checkout page
4. Customer scans the QR code and pays with their Zcash wallet
5. CipherPay detects and confirms the payment
6. Webhook fires and the WooCommerce order is marked as paid

**External Service**

This plugin connects to the [CipherPay](https://cipherpay.app) API to create payment invoices
and receive webhook notifications when payments are confirmed. The following data is sent to
CipherPay when a customer checks out:

* Order total and currency
* Order number, and the names and quantities of the items

No data is sent unless a customer actively initiates a Zcash payment.

* CipherPay website: [https://cipherpay.app](https://cipherpay.app)
* Terms of Service: [https://cipherpay.app/terms](https://cipherpay.app/terms)
* Privacy Policy: [https://cipherpay.app/privacy](https://cipherpay.app/privacy)

If you are self-hosting CipherPay, data is sent to your own instance instead.

== Installation ==

1. Upload the `cipherpay-for-woocommerce` folder to `/wp-content/plugins/`
2. Activate the plugin in WordPress
3. Go to WooCommerce > Settings > Payments > CipherPay
4. Enter your CipherPay API Key and Webhook Secret
5. Set the Webhook URL in your CipherPay dashboard to: `https://your-store.com/wp-json/cipherpay/v1/webhook`

== Configuration ==

**API Key:** Your CipherPay server-side API key (`cpay_sk_...`). Get it from the CipherPay dashboard.

**API URL:** The CipherPay API endpoint. Use `https://api.cipherpay.app` for production or your self-hosted instance URL.

**Webhook Secret:** Your CipherPay webhook secret (`whsec_...`). Used to verify webhook signatures.

**Checkout Page URL:** The base URL for the CipherPay hosted checkout (default: `https://cipherpay.app`).

== WooCommerce POS (WCPOS) ==

Zcash can be taken at a WCPOS till. WCPOS needs its Pro version to use gateways other than Cash and Card.

1. Set up this plugin as above
2. In WCPOS, open Settings > Checkout > Payment gateways and turn on CipherPay. Keep its order status on Completed
3. At the till, open Store checkout, choose Zcash and press Charge

The till shows a code for the customer to scan and finishes the sale once the payment is confirmed. If the sale is interrupted, choose Zcash again on the same order: the same payment is picked up. Refunds are sent from your own wallet.

This plugin is not made or certified by WCPOS. Self-hosted CipherPay servers must be up to date for part payments to show the right remaining amount in the code.

== Frequently Asked Questions ==

= Is this custodial? =
No. CipherPay never holds your funds. Payments go directly to your shielded Zcash address.

= Does it work with self-hosted CipherPay? =
Yes. Change the API URL and Checkout Page URL to point to your own CipherPay instance.

= What currencies are supported? =
Invoices are denominated in your store's configured currency and automatically converted to ZEC at the current market rate.

== Changelog ==

= 1.1.0 =
* Add: take Zcash at a WooCommerce POS (WCPOS) till
* Add: the CipherPay dashboard shows the order number
* Fix: opening the payment page again uses the same invoice instead of making another
* Fix: an old invoice that expires no longer cancels an order with a newer one
* Fix: a payment to an older invoice of the same order is found. If the order total changed since, the order is put on hold instead of marked as paid
* Fix: payments that arrive after an invoice closed are noted on the order
* Fix: invoices use the currency of the order
* Docs: correct the list of data sent to CipherPay

= 1.0.3 =
* Privacy: stop sending buyer shipping identity and address fields to CipherPay
* Add regression checks and a repeatable distribution build
* Fix: pass the invoice checkout token so buyers can pay from other chains

= 1.0.2 =
* Fix: sanitize webhook secret and API key to strip whitespace and invisible characters from copy-paste
* Fix: resolves webhook signature verification failures (HTTP 401) caused by trailing whitespace in stored secrets
* Fix: out-of-order webhook delivery no longer downgrades a paid order back to on-hold

= 1.0.1 =
* Add Requires Plugins header for WooCommerce 6.5+ dependency flow
* readme: contributors list for WordPress.org directory

= 1.0.0 =
* Initial release
* WooCommerce payment gateway with hosted checkout
* Webhook integration with HMAC verification
* Automatic order status management
