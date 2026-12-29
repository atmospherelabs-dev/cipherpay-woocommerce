<?php
/**
 * Payment page for sales made in WooCommerce POS (WCPOS). The till shows the store's payment
 * page in a frame, which the CipherPay checkout does not allow, so the store shows the code
 * itself and sends the till to the order-received page once the payment is confirmed.
 */
defined('ABSPATH') || exit;

class CipherPay_Till {

    public static function init() {
        add_action('template_redirect', [__CLASS__, 'page'], 0);
        add_action('rest_api_init', function () {
            $args = ['permission_callback' => '__return_true'];
            register_rest_route('cipherpay/v1', '/till/(?P<order>\d+)', [
                ['methods' => 'GET', 'callback' => [__CLASS__, 'status']] + $args,
                ['methods' => 'POST', 'callback' => [__CLASS__, 'cancel']] + $args,
            ]);
        });
    }

    /** Whether this payment is being made on a till's own payment page. */
    public static function active() {
        return function_exists('wcpos_request') && function_exists('wcpos_checkout_url') && wcpos_request();
    }

    public static function url($order) {
        return add_query_arg([
            'cipherpay_till' => $order->get_id(),
            'key'            => $order->get_order_key(),
            'invoice'        => $order->get_meta(CipherPay_Orders::CURRENT),
        ], home_url('/'));
    }

    public static function received_url($order) {
        return add_query_arg('key', $order->get_order_key(), wcpos_checkout_url('order-received/' . $order->get_id()));
    }

    /**
     * The order key gives access, as on WooCommerce's own payment and order-received pages.
     * Only for sales made at a till, and only for the invoice the page was opened with: a page
     * left open must not show or cancel a newer one. While one is being replaced the order has
     * no current invoice, and nobody can say yet whether a payment came first.
     */
    private static function order($id, $key, $invoice) {
        $order = is_scalar($id) ? wc_get_order(absint($id)) : null;
        return $order && is_string($key) && $key !== '' && $order->key_is_valid($key)
            && function_exists('wcpos_checkout_url') && CipherPay_Orders::is_pos($order)
            && is_string($invoice) && $invoice !== '' && in_array($order->get_meta(CipherPay_Orders::CURRENT), ['', $invoice], true)
            && CipherPay_Orders::has($order, CipherPay_Orders::ANY, $invoice)
            ? $order : null;
    }

    /** What the cashier should see for the invoice and order as they are now. */
    private static function state($order, $code, $invoice) {
        $id = $order->get_meta(CipherPay_Orders::CURRENT);
        if (CipherPay_Orders::is_paid($order)) {
            return ['state' => 'paid', 'next' => self::received_url($order)];
        }
        if ($code !== 200 || empty($invoice['status'])) {
            return ['state' => 'offline'];
        }
        $status = $invoice['status'];
        if (in_array($status, ['pending', 'underpaid', 'detected', 'confirmed'], true) && !CipherPay_Orders::same_total($order, $id, $invoice)) {
            return ['state' => $status === 'pending' ? 'closed' : 'changed'];
        }
        if ($status === 'confirmed') {
            // The webhook normally does this. Doing it here too means a sale never hangs on a
            // webhook that is late or not set up.
            CipherPay_Orders::apply($order, $id, 'confirmed', sanitize_text_field($invoice['detected_txid'] ?? ''));
            $order = CipherPay_Orders::fresh($order->get_id());
            return CipherPay_Orders::is_paid($order)
                ? ['state' => 'paid', 'next' => self::received_url($order)]
                : ['state' => 'detected'];
        }
        if ($status === 'underpaid') {
            $left = max(0, (int) ($invoice['price_zatoshis'] ?? 0) - (int) ($invoice['received_zatoshis'] ?? 0));
            return ['state' => 'underpaid', 'left' => self::zec($left)];
        }
        if (in_array($status, ['pending', 'detected'], true)) {
            return ['state' => $status];
        }
        $arrived = CipherPay_Orders::money($invoice);
        return $status === 'expired' && $arrived > 0
            ? ['state' => 'late', 'left' => self::zec($arrived)]
            : ['state' => 'closed'];
    }

    public static function zec($zatoshis) {
        return sprintf('%d.%08d', intdiv($zatoshis, 100000000), $zatoshis % 100000000);
    }

    public static function status($request) {
        $order = self::order($request['order'], $request->get_param('key'), $request->get_param('invoice'));
        if (!$order) {
            return new WP_REST_Response(['error' => 'Order not found'], 404);
        }
        $id = $order->get_meta(CipherPay_Orders::CURRENT);
        list($code, $invoice) = $id ? CipherPay_API::from_settings()->get($id) : [0, []];
        $response = new WP_REST_Response(self::state($order, $code, $invoice));
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    public static function cancel($request) {
        $order = self::order($request['order'], $request->get_param('key'), $request->get_param('invoice'));
        if (!$order) {
            return new WP_REST_Response(['error' => 'Order not found'], 404);
        }
        $id = $order->get_meta(CipherPay_Orders::CURRENT);
        $api = CipherPay_API::from_settings();
        if ($request->get_param('read')) {
            // The cashier has read that this much arrived for this closed code.
            list($code, $invoice) = $id ? $api->get($id) : [0, []];
            $arrived = self::zec(CipherPay_Orders::money($invoice));
            $read = $code === 200 && ($invoice['status'] ?? '') === 'expired' && $request->get_param('read') === $arrived
                && CipherPay_Orders::alone($order->get_id(), function ($order) use ($id, $arrived) {
                    $order->update_meta_data(CipherPay_Orders::TOLD, $id . ' ' . $arrived);
                    $order->save();
                    return true;
                }, 5);
            return new WP_REST_Response(['read' => $read]);
        }
        $cancelled = $id && $api->cancel($id);
        return new WP_REST_Response(['cancelled' => $cancelled]);
    }

    public static function page() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- the order key gives access
        if (!isset($_GET['cipherpay_till'])) {
            return;
        }
        $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        $invoice = isset($_GET['invoice']) && is_string($_GET['invoice']) ? sanitize_text_field(wp_unslash($_GET['invoice'])) : '';
        $order = self::order(is_string($_GET['cipherpay_till']) ? wp_unslash($_GET['cipherpay_till']) : 0, $key, $invoice);
        // phpcs:enable
        if (!$order) {
            wp_die(esc_html__('Order not found.', 'cipherpay-for-woocommerce'), '', ['response' => 404]);
        }
        $api = CipherPay_API::from_settings();
        $data = [
            'status' => add_query_arg(['key' => $order->get_order_key(), 'invoice' => $invoice], rest_url('cipherpay/v1/till/' . $order->get_id())),
            'qr'     => $api->qr_url($invoice),
            'zec'    => $order->get_meta('_cipherpay_price_zec_text'),
            'text'   => [
                'starting'  => __('Preparing the payment…', 'cipherpay-for-woocommerce'),
                'pending'   => __('Scan to pay', 'cipherpay-for-woocommerce'),
                /* translators: %s: ZEC amount */
                'underpaid' => __('Part of the amount arrived. %s ZEC left to pay.', 'cipherpay-for-woocommerce'),
                'detected'  => __('Payment detected. Wait until it is confirmed, then hand over the goods.', 'cipherpay-for-woocommerce'),
                'leave'     => __('A payment is on its way. Do not take another one for this sale. To pick it up again, choose Zcash. Press again to go back.', 'cipherpay-for-woocommerce'),
                'paid'      => __('Payment confirmed', 'cipherpay-for-woocommerce'),
                'closed'    => __('This code can no longer be paid. Go back and choose Zcash again for a new one.', 'cipherpay-for-woocommerce'),
                'changed'   => __('A payment arrived, but the order total changed after the code was made. Check the order in WooCommerce before you go on.', 'cipherpay-for-woocommerce'),
                /* translators: %s: ZEC amount */
                'late'      => __('%s ZEC arrived, but not the full amount in time. It does not count for this sale. Settle it with the customer before you charge again.', 'cipherpay-for-woocommerce'),
                'offline'   => __('Connection lost. Trying again.', 'cipherpay-for-woocommerce'),
                'retry'     => __('Connection lost. Money arrived for this sale, so settle it with the customer. Press again to go back.', 'cipherpay-for-woocommerce'),
                'cancelled' => __('Payment canceled. Go back to choose another way to pay.', 'cipherpay-for-woocommerce'),
                'failed'    => __('This payment could not be canceled. Check whether the customer has paid.', 'cipherpay-for-woocommerce'),
            ],
        ];
        // Page caches look for this, not only for the headers.
        defined('DONOTCACHEPAGE') || define('DONOTCACHEPAGE', true);
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header('Content-Type: text/html; charset=utf-8');
        if (function_exists('header_remove')) {
            // Some security plugins forbid framing on every page, and the till frames this one.
            header_remove('X-Frame-Options');
        }
        include CIPHERPAY_WC_PLUGIN_DIR . 'templates/till.php';
        exit;
    }
}
