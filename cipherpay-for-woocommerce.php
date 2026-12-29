<?php
/**
 * Plugin Name: CipherPay for WooCommerce
 * Plugin URI: https://github.com/atmospherelabs-dev/cipherpay-woocommerce
 * Description: Accept shielded Zcash (ZEC) payments via CipherPay — fully private, non-custodial.
 * Version: 1.1.0
 * Author: CipherPay
 * Author URI: https://cipherpay.app
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: cipherpay-for-woocommerce
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 5.0
 * WC tested up to: 10.6
 */

defined('ABSPATH') || exit;

define('CIPHERPAY_WC_VERSION', '1.1.0');
define('CIPHERPAY_WC_PLUGIN_DIR', plugin_dir_path(__FILE__));

add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', 'cipherpay_wc_init');

add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
        return;
    }
    require_once CIPHERPAY_WC_PLUGIN_DIR . 'includes/class-wc-gateway-cipherpay-blocks.php';
    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function ($registry) {
            $registry->register(new WC_Gateway_CipherPay_Blocks());
        }
    );
});

function cipherpay_wc_init() {
    if (!class_exists('WC_Payment_Gateway')) {
        add_action('admin_notices', function () {
            echo '<div class="error"><p>' . esc_html(
                sprintf(
                    /* translators: %s: plugin name */
                    __('%s requires WooCommerce to be installed and active.', 'cipherpay-for-woocommerce'),
                    'CipherPay'
                )
            ) . '</p></div>';
        });
        return;
    }

    require_once CIPHERPAY_WC_PLUGIN_DIR . 'includes/class-cipherpay-api.php';
    require_once CIPHERPAY_WC_PLUGIN_DIR . 'includes/class-cipherpay-orders.php';
    require_once CIPHERPAY_WC_PLUGIN_DIR . 'includes/class-cipherpay-till.php';
    require_once CIPHERPAY_WC_PLUGIN_DIR . 'includes/class-wc-gateway-cipherpay.php';
    CipherPay_Till::init();

    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'WC_Gateway_CipherPay';
        return $gateways;
    });
}

add_action('rest_api_init', function () {
    if (!class_exists('CipherPay_Orders')) {
        return;
    }
    register_rest_route('cipherpay/v1', '/webhook', [
        'methods'  => 'POST',
        'callback' => 'cipherpay_handle_webhook',
        'permission_callback' => '__return_true',
    ]);
});

function cipherpay_handle_webhook(WP_REST_Request $request) {
    $settings = get_option('woocommerce_cipherpay_settings', []);
    $webhook_secret = preg_replace('/[\s\x{2028}\x{2029}]+/u', '', $settings['webhook_secret'] ?? '');

    if (empty($webhook_secret)) {
        return new WP_REST_Response(['error' => 'Webhook secret not configured'], 400);
    }

    $body = $request->get_body();
    $signature = $request->get_header('X-CipherPay-Signature');
    $timestamp = $request->get_header('X-CipherPay-Timestamp');

    if (empty($signature) || empty($timestamp)) {
        return new WP_REST_Response(['error' => 'Missing signature headers'], 401);
    }

    $signed_payload = $timestamp . '.' . $body;
    $expected = hash_hmac('sha256', $signed_payload, $webhook_secret);

    if (!hash_equals($expected, $signature)) {
        return new WP_REST_Response(['error' => 'Invalid signature'], 401);
    }

    $ts = strtotime($timestamp);
    if ($ts === false || abs(time() - $ts) > 300) {
        return new WP_REST_Response(['error' => 'Timestamp too old'], 401);
    }

    $data = json_decode($body, true);
    if (!$data || empty($data['invoice_id']) || empty($data['event'])) {
        return new WP_REST_Response(['error' => 'Invalid payload'], 400);
    }

    $invoice_id = sanitize_text_field($data['invoice_id']);
    $event = sanitize_text_field($data['event']);

    $txid = is_string($data['txid'] ?? null) ? sanitize_text_field($data['txid']) : '';

    $order = CipherPay_Orders::find($invoice_id);
    if (!$order) {
        return new WP_REST_Response(['error' => 'Order not found'], 404);
    }
    if (!CipherPay_Orders::apply($order, $invoice_id, $event, $txid)) {
        return new WP_REST_Response(['error' => 'Order is being updated, try again'], 503);
    }

    return new WP_REST_Response(['status' => 'ok']);
}
