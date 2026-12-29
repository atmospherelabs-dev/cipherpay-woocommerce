<?php
require __DIR__ . '/fixtures.php';
$gateway->process_payment(1);
check(count($requests) === 1, 'one invoice requested');
$payload = json_decode($requests[0]['body'], true);
check(array_keys($payload) === ['amount', 'currency', 'product_name', 'reference'], 'only these fields are sent');
check($payload['amount'] === 12.5 && $payload['reference'] === '1042', 'amount and order number');
check(strpos($requests[0]['headers']['Idempotency-Key'], 'wc_order_fixture') === false, 'the order key is not sent');
echo "Gateway payload verified: no buyer identity or address fields\n";
