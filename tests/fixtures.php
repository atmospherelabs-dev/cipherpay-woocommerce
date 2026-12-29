<?php
/** Just enough of WordPress and WooCommerce to run the gateway, with a CipherPay API that keeps invoices in memory. */
define('ABSPATH', __DIR__);
class WC_Payment_Gateway { function get_option($key, $default = '') { return $default; } }
class FixtureOrder {
    public $meta = [], $stuck = false, $mute = false, $reopened = false, $cash = false, $status = 'pending', $total = '12.50', $notes = [], $txid = '', $method = 'cipherpay';
    function get_id() { return 1; }
    function get_order_key() { return 'wc_order_fixture'; }
    function get_order_number() { return '1042'; }
    function get_currency() { return 'USD'; }
    function get_payment_method() { return $this->method; }
    function set_payment_method($method) { $this->method = $method; }
    function get_transaction_id() { return $this->txid; }
    function get_items() { return [new class { function get_name() { return 'Fixture item'; } function get_quantity() { return 1; } }]; }
    function get_total() { return $this->total; }
    function get_meta($key, $single = true) { $rows = $this->meta[$key] ?? []; return $single ? ($rows ? end($rows) : '') : $rows; }
    function update_meta_data($key, $value) { $this->meta[$key] = [$value]; }
    function add_meta_data($key, $value) { $this->meta[$key][] = $value; }
    function save() {}
    function add_order_note($note) { if ($this->mute) return 0; $this->notes[] = $note; return count($this->notes); }
    function update_status($status, $note = '') { $this->status = $status; $this->notes[] = $note; }
    function get_date_paid() { return $this->reopened || $this->is_paid() ? new DateTime() : null; }
    function needs_payment() { return $this->status === 'pending'; }
    function is_paid() { return $this->status === 'processing'; }
    function payment_complete($txid) { if ($this->stuck) return false; if ($this->cash) { $this->status = 'processing'; $this->txid = 'cash'; return false; } $this->status = 'processing'; $this->txid = $txid; }
    function get_checkout_order_received_url() { return 'https://store.test/checkout/order-received/1/'; }
    // Names, emails and addresses must never be read, let alone sent.
    function __call($name, $args) { throw new Exception('Unexpected buyer data access: ' . $name); }
}
class FixtureDb {
    public $options = 'wp_options', $locked = false;
    function prepare($sql) { return $sql; }
    function query($sql) {
        if (strpos($sql, 'INSERT') === 0) { if ($this->locked) return 0; $this->locked = true; return 1; }
        if (strpos($sql, 'CAST') === false) $this->locked = false;
        return 1;
    }
}
$wpdb = new FixtureDb();
$order = new FixtureOrder();
$invoices = [];   // id => status, as the API would answer
$requests = [];
$token = null;
class WC_Order { static function generate_meta_cache_key($id, $group) { return "$group$id"; } }
class WC_Data_Store { static function load($type) { return new self(); } function has_callable($name) { return false; } }
function clean_post_cache($id) {}
function wp_cache_delete($key, $group) {}
function get_option($name, $default = false) { return $default; }
function wc_get_order($id) { return $GLOBALS['order']; }
function wc_get_price_decimals() { return 2; }
function wc_format_decimal($value, $decimals) { return number_format((float) $value, $decimals, '.', ''); }
function wc_add_notice($message, $type) { $GLOBALS['notice'] = $message; }
function wp_json_encode($value) { return json_encode($value); }
function wp_remote_post($url, $options) {
    global $invoices, $requests, $token;
    if (preg_match('~/invoices/(\w+)/cancel$~', $url, $m)) {
        if ($invoices[$m[1]] !== 'pending') return [400, []];
        $invoices[$m[1]] = 'expired';
        if (!empty($GLOBALS['onCancel'])) $GLOBALS['onCancel']();
        return [200, []];
    }
    $requests[] = $options;
    $id = 'inv_' . (count($invoices) + 1);
    $invoices[$id] = 'pending';
    return [201, ['invoice_id' => $id, 'memo_code' => 'CP-1', 'price_zec' => 0.25] + ($token === null ? [] : ['checkout_token' => $token])];
}
function wp_remote_get($url, $options) {
    $status = $GLOBALS['invoices'][basename($url)] ?? null;
    return $status ? [200, ['status' => $status, 'amount' => 12.5, 'currency' => 'USD'] + ($GLOBALS['money'] ?? [])] : [404, []];
}
function is_wp_error($value) { return false; }
function wp_remote_retrieve_response_code($response) { return $response[0]; }
function wp_remote_retrieve_body($response) { return json_encode($response[1]); }
function sanitize_text_field($value) { return $value; }
function esc_url_raw($value) { return $value; }
function esc_html($value) { return $value; }
function __($text, $domain = '') { return $text; }
foreach (['cipherpay-api', 'cipherpay-orders', 'cipherpay-till', 'wc-gateway-cipherpay'] as $file) {
    require __DIR__ . "/../includes/class-$file.php";
}
$gateway = (new ReflectionClass('WC_Gateway_CipherPay'))->newInstanceWithoutConstructor();
function check($ok, $what) { if (!$ok) { throw new Exception('Failed: ' . $what); } }
