<?php
defined('ABSPATH') || exit;

class WC_Gateway_CipherPay extends WC_Payment_Gateway {

    private $api_key;
    private $api_url;
    private $webhook_secret;

    public function __construct() {
        $this->id                 = 'cipherpay';
        $this->method_title       = __('CipherPay (Zcash)', 'cipherpay-for-woocommerce');
        $this->method_description = __('Accept shielded Zcash (ZEC) payments. Fully private, non-custodial.', 'cipherpay-for-woocommerce');
        $this->has_fields         = false;
        $this->icon               = plugin_dir_url(dirname(__FILE__)) . 'assets/zcash-icon.png';

        $this->init_form_fields();
        $this->init_settings();

        $this->title          = $this->get_option('title', __('Pay with Zcash (ZEC)', 'cipherpay-for-woocommerce'));
        $this->description    = $this->get_option('description', __('Pay privately with shielded Zcash (ZEC).', 'cipherpay-for-woocommerce'));
        $this->api_key        = preg_replace('/\s+/', '', $this->get_option('api_key'));
        $this->api_url        = rtrim($this->get_option('api_url', 'https://api.cipherpay.app'), '/');
        $this->webhook_secret = preg_replace('/[\s\x{2028}\x{2029}]+/u', '', $this->get_option('webhook_secret'));

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
    }

    public function init_form_fields() {
        $webhook_url = rest_url('cipherpay/v1/webhook');

        $this->form_fields = [
            'enabled' => [
                'title'   => __('Enable/Disable', 'cipherpay-for-woocommerce'),
                'type'    => 'checkbox',
                'label'   => __('Enable CipherPay payments', 'cipherpay-for-woocommerce'),
                'default' => 'no',
            ],
            'title' => [
                'title'       => __('Title', 'cipherpay-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Payment method title shown at checkout.', 'cipherpay-for-woocommerce'),
                'default'     => __('Pay with Zcash (ZEC)', 'cipherpay-for-woocommerce'),
                'desc_tip'    => true,
            ],
            'description' => [
                'title'       => __('Description', 'cipherpay-for-woocommerce'),
                'type'        => 'textarea',
                'description' => __('Payment method description shown at checkout.', 'cipherpay-for-woocommerce'),
                'default'     => __('Pay privately with shielded Zcash (ZEC).', 'cipherpay-for-woocommerce'),
                'desc_tip'    => true,
            ],
            'api_key' => [
                'title'       => __('API Key', 'cipherpay-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Your CipherPay API key (cpay_sk_...).', 'cipherpay-for-woocommerce'),
                'default'     => '',
            ],
            'api_url' => [
                'title'       => __('API URL', 'cipherpay-for-woocommerce'),
                'type'        => 'text',
                'description' => __('CipherPay API endpoint. Default: https://api.cipherpay.app', 'cipherpay-for-woocommerce'),
                'default'     => 'https://api.cipherpay.app',
            ],
            'webhook_secret' => [
                'title'       => __('Webhook Secret', 'cipherpay-for-woocommerce'),
                'type'        => 'password',
                'description' => sprintf(
                    /* translators: %s: webhook URL */
                    __('Your CipherPay webhook secret (whsec_...). Set this webhook URL in your CipherPay dashboard: %s', 'cipherpay-for-woocommerce'),
                    '<code>' . esc_html($webhook_url) . '</code>'
                ),
                'default'     => '',
            ],
            'checkout_url' => [
                'title'       => __('Checkout Page URL', 'cipherpay-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Base URL of the CipherPay hosted checkout page. Default: https://cipherpay.app', 'cipherpay-for-woocommerce'),
                'default'     => 'https://cipherpay.app',
            ],
        ];
    }

    public function payment_fields() {
        if ($this->description) {
            echo '<p>' . wp_kses_post($this->description) . '</p>';
        }
        if (CipherPay_Till::active()) {
            return;
        }
        echo '<p style="font-size: 12px; color: #666;">' . esc_html__('You will be redirected to a secure CipherPay checkout page to complete your payment with shielded ZEC.', 'cipherpay-for-woocommerce') . '</p>';
    }

    public function process_payment($order_id) {
        $order = wc_get_order($order_id);

        if (!$order) {
            wc_add_notice(__('Order not found.', 'cipherpay-for-woocommerce'), 'error');
            return ['result' => 'failure'];
        }

        // Two tabs paying for the same order must not make two invoices.
        $result = CipherPay_Orders::alone($order->get_id(), [$this, 'pay_alone'], 10);
        if (!$result) {
            wc_add_notice(__('This order is being updated. Try again in a moment.', 'cipherpay-for-woocommerce'), 'error');
        }
        return $result ?: ['result' => 'failure'];
    }

    /** @internal Called by process_payment() while no other request works on the order. */
    public function pay_alone($order) {
        $api = new CipherPay_API($this->api_url, $this->api_key);
        $reuse = $this->open_invoice($api, $order);
        if (is_string($reuse)) {
            wc_add_notice($reuse, 'error');
            return ['result' => 'failure'];
        }
        if ($reuse) {
            return $this->go_to_payment($order);
        }

        $items_summary = [];
        foreach ($order->get_items() as $item) {
            $items_summary[] = $item->get_name() . ' x' . $item->get_quantity();
        }

        $payload = [
            'amount'       => floatval($order->get_total()),
            'currency'     => $order->get_currency(),
            'product_name' => implode(', ', $items_summary),
            'reference'    => (string) $order->get_order_number(),
        ];

        // Asking twice for the same order, total and attempt gives the same invoice, for
        // example when the first answer was lost. Every invoice already made is an attempt.
        $attempt = count($order->get_meta(CipherPay_Orders::ANY, false));
        $key = 'wc-' . hash('sha256', $order->get_order_key() . '|' . wp_json_encode($payload) . '|' . $attempt);
        list($code, $body) = $api->create($payload, $key);

        if ($code < 200 || $code >= 300 || empty($body['invoice_id'])) {
            $error_msg = $body['error'] ?? __('Failed to create CipherPay invoice', 'cipherpay-for-woocommerce');
            wc_add_notice(
                /* translators: %s: error message */
                sprintf(__('CipherPay: %s', 'cipherpay-for-woocommerce'), esc_html($error_msg)),
                'error'
            );
            return ['result' => 'failure'];
        }

        $body['invoice_id'] = sanitize_text_field($body['invoice_id']);
        $memo_code = sanitize_text_field($body['memo_code'] ?? '');
        $token = $body['checkout_token'] ?? '';

        CipherPay_Orders::remember($order, $body);
        $order->update_meta_data('_cipherpay_memo_code', $memo_code);
        $order->update_meta_data('_cipherpay_price_zec', floatval($body['price_zec'] ?? 0));
        $order->update_meta_data('_cipherpay_price_zec_text', number_format(floatval($body['price_zec'] ?? 0), 8, '.', ''));
        $order->update_meta_data('_cipherpay_checkout_token', is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) ? $token : '');
        $order->save();

        $note = sprintf(
            /* translators: 1: invoice ID, 2: memo code */
            __('CipherPay invoice created: %1$s (memo: %2$s)', 'cipherpay-for-woocommerce'),
            esc_html($body['invoice_id']),
            esc_html($memo_code)
        );
        if (CipherPay_Orders::is_pos($order)) {
            // The till decides the status of an open sale.
            $order->add_order_note($note);
        } else {
            $order->update_status('pending', $note);
        }

        return $this->go_to_payment($order);
    }

    /**
     * Look at the order's current invoice before making another: true to keep using it, false
     * to make a new one, or a message for the buyer when neither is safe.
     */
    private function open_invoice($api, $order) {
        $id = $order->get_meta(CipherPay_Orders::CURRENT);
        if (!$id) {
            return false;
        }
        if (!CipherPay_Orders::has($order, CipherPay_Orders::ANY, $id)) {
            // Made before 1.1.0. A late payment must still find this order once it is replaced.
            $order->add_meta_data(CipherPay_Orders::ANY, $id);
            $order->save();
        }
        list($code, $invoice) = $api->get($id);
        if ($code === 404) {
            return false;
        }
        $status = $invoice['status'] ?? '';
        if ($code !== 200 || $status === '') {
            return __('CipherPay cannot be reached. Try again in a moment.', 'cipherpay-for-woocommerce');
        }

        $same = CipherPay_Orders::same_total($order, $id, $invoice);
        if ($status === 'pending' && !$same) {
            // Let go of it first, so that its `expired` event does not cancel the order.
            $order->update_meta_data(CipherPay_Orders::CURRENT, '');
            $order->save();
            if ($api->cancel($id)) {
                return false;
            }
            $order->update_meta_data(CipherPay_Orders::CURRENT, $id);
            $order->save();
        }
        if (in_array($status, ['pending', 'underpaid', 'detected', 'confirmed'], true)) {
            return $same ? true : __('A Zcash payment for an earlier total of this order may already be on its way. Contact the store before you pay again.', 'cipherpay-for-woocommerce');
        }
        $arrived = CipherPay_Orders::money($invoice);
        $told = $id . ' ' . CipherPay_Till::zec($arrived);
        if ($status === 'expired' && $arrived > 0 && $order->get_meta(CipherPay_Orders::TOLD) !== $told) {
            if (CipherPay_Till::active()) {
                // The till's page says it, until the cashier confirms having read it.
                return true;
            }
            // Say it once. Whoever goes on after that has settled it.
            $order->update_meta_data(CipherPay_Orders::TOLD, $told);
            $order->save();
            /* translators: %s: ZEC amount */
            return sprintf(__('%s ZEC arrived for this order, but too late or not in full. It does not count. Settle it with the store before you pay again. To pay the full amount anyway, try again.', 'cipherpay-for-woocommerce'), CipherPay_Till::zec($arrived));
        }
        return false;
    }

    private function go_to_payment($order) {
        if (CipherPay_Till::active()) {
            return ['result' => 'success', 'redirect' => CipherPay_Till::url($order)];
        }

        $checkout_base = rtrim(esc_url_raw($this->get_option('checkout_url', 'https://cipherpay.app')), '/');
        $return_url = urlencode($order->get_checkout_order_received_url());
        $redirect_url = $checkout_base . '/pay/' . urlencode($order->get_meta(CipherPay_Orders::CURRENT)) . '?return_url=' . $return_url;
        // Preserve the private checkout capability when using a custom checkout domain.
        $token = $order->get_meta('_cipherpay_checkout_token');
        if ($token) {
            $redirect_url .= '#checkout=' . $token;
        }

        return [
            'result'   => 'success',
            'redirect' => $redirect_url,
        ];
    }
}
