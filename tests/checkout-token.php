<?php
require __DIR__ . '/fixtures.php';
function redirect_for($value) {
    global $gateway, $order, $token, $invoices;
    $order = new FixtureOrder();
    $invoices = [];
    $token = $value;
    $result = $gateway->process_payment(1);
    check($result['result'] === 'success', 'payment starts');
    return $result['redirect'];
}

$base = 'https://cipherpay.app/pay/inv_1?return_url=' . urlencode('https://store.test/checkout/order-received/1/');
$valid = str_repeat('ab', 32);
check(redirect_for($valid) === $base . '#checkout=' . $valid, 'valid checkout token passed');
check($gateway->process_payment(1)['redirect'] === $base . '#checkout=' . $valid, 'token kept when the invoice is used again');
foreach ([null, strtoupper($valid), substr($valid, 1), $valid . '&x=1', ['array']] as $invalid) {
    check(redirect_for($invalid) === $base, 'invalid token dropped: ' . json_encode($invalid));
}
echo "Checkout token verified: valid tokens passed in the fragment, others dropped\n";
