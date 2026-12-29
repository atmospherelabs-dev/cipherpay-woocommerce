<?php
/** Calls to the CipherPay API with the store's settings. */
defined('ABSPATH') || exit;

class CipherPay_API {

    private $url;
    private $key;

    public function __construct($url, $key) {
        $this->url = rtrim($url, '/');
        $this->key = $key;
    }

    public static function from_settings() {
        $settings = get_option('woocommerce_cipherpay_settings', []);
        return new self($settings['api_url'] ?? 'https://api.cipherpay.app', preg_replace('/\s+/', '', $settings['api_key'] ?? ''));
    }

    /** Returns [status code, decoded body]. Status 0 means the API could not be reached. */
    private function result($response) {
        if (is_wp_error($response)) {
            return [0, ['error' => $response->get_error_message()]];
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        return [(int) wp_remote_retrieve_response_code($response), is_array($body) ? $body : []];
    }

    public function create($payload, $idempotency_key) {
        return $this->result(wp_remote_post($this->url . '/api/invoices', [
            'timeout' => 30,
            'headers' => [
                'Content-Type'    => 'application/json',
                'Authorization'   => 'Bearer ' . $this->key,
                'Idempotency-Key' => $idempotency_key,
            ],
            'body' => wp_json_encode($payload),
        ]));
    }

    public function get($invoice_id) {
        return $this->result(wp_remote_get($this->url . '/api/invoices/' . rawurlencode($invoice_id), ['timeout' => 15]));
    }

    /** True once the invoice can no longer be paid. False if a payment came first or the API is unreachable. */
    public function cancel($invoice_id) {
        list($code) = $this->result(wp_remote_post($this->url . '/api/invoices/' . rawurlencode($invoice_id) . '/cancel', [
            'timeout' => 15,
            'headers' => ['Authorization' => 'Bearer ' . $this->key],
        ]));
        return $code === 200;
    }

    public function qr_url($invoice_id) {
        return $this->url . '/api/invoices/' . rawurlencode($invoice_id) . '/qr';
    }
}
