<?php
/** What each payment event does to an order, and when a new invoice is made. */
require __DIR__ . '/fixtures.php';
function start($total = '12.50') {
    global $order, $invoices, $requests, $notice;
    $order = new FixtureOrder();
    $order->total = $total;
    $invoices = $requests = [];
    $notice = null;
}
function pay() { return $GLOBALS['gateway']->process_payment(1)['result']; }
function event($name, $id, $txid = 'tx') { return CipherPay_Orders::apply($GLOBALS['order'], $id, $name, $txid); }

start(); pay(); pay();
check(count($requests) === 1, 'an open invoice is used again');
event('detected', 'inv_1'); check($order->status === 'on-hold', 'detected holds the order');
event('confirmed', 'inv_1'); check($order->is_paid() && $order->txid === 'tx', 'confirmed pays the order');
$notes = count($order->notes); event('confirmed', 'inv_1'); check(count($order->notes) === $notes, 'a repeated event does nothing');
event('expired', 'inv_1'); check($order->is_paid(), 'a paid order is never canceled');

start(); pay(); $order->total = '20.00'; pay();
check($invoices === ['inv_1' => 'expired', 'inv_2' => 'pending'], 'a new total cancels the old invoice');
event('expired', 'inv_1'); check($order->status === 'pending', 'the old invoice cannot cancel the order');
event('late_payment', 'inv_1'); check(!$order->is_paid(), 'a late payment never pays the order');
event('confirmed', 'inv_1'); check($order->status === 'on-hold', 'a payment for the old total never pays the order');
event('confirmed', 'inv_2', 'tx2'); check($order->is_paid() && $order->txid === 'tx2', 'the current invoice still can');

foreach (['underpaid', 'detected', 'confirmed'] as $status) {
    start(); pay(); $invoices['inv_1'] = $status; $order->total = '20.00';
    check(pay() === 'failure' && $notice && count($requests) === 1, "no second payment is asked for while one is $status");
}

start(); pay(); $invoices['inv_1'] = 'expired'; pay();
check(count($requests) === 2 && $requests[0]['headers']['Idempotency-Key'] !== $requests[1]['headers']['Idempotency-Key'], 'an expired invoice is replaced');
event('confirmed', 'inv_1'); check($order->is_paid(), 'the earlier invoice still pays the order if its total matches');
event('confirmed', 'inv_2', 'tx2'); check(strpos(end($order->notes), 'already paid') !== false, 'a second payment is reported');

start(); pay(); $order->method = 'cod'; event('expired', 'inv_1');
check($order->status === 'pending', 'an order now paid another way is left alone');

start(); pay(); $order->stuck = true;
check(event('confirmed', 'inv_1') === false && !$order->is_paid(), 'an order WooCommerce does not complete is tried again');
$order->stuck = false;
check(event('confirmed', 'inv_1') === true && $order->is_paid(), 'and completes the next time');

start(); pay(); $order->total = '20.00';
$onCancel = function () { event('expired', 'inv_1'); }; pay(); $onCancel = null;
check($order->status === 'pending', 'canceling an old invoice does not cancel the order, even if its event comes first');

start(); pay(); unset($order->meta['_cipherpay_total_inv_1']); $order->total = '100.00';
event('confirmed', 'inv_1'); check(!$order->is_paid(), 'an invoice from before 1.1.0 does not pay a larger order');
$order->total = '12.50'; event('confirmed', 'inv_1'); check($order->is_paid(), 'but does pay the order it was made for');

start(); pay(); $order->stuck = true; event('confirmed', 'inv_1'); $order->status = 'processing'; $order->txid = 'cash';
event('confirmed', 'inv_1'); check(strpos(end($order->notes), 'already paid') !== false, 'a sale finished with cash after a failed completion is reported');

start(); pay(); event('late_payment', 'inv_1'); event('late_payment', 'inv_1');
check(count(preg_grep('/does not count/', $order->notes)) === 1, 'a repeated late payment asks for one refund only');

start(); pay(); $invoices['inv_1'] = 'expired'; $money = ['late_zatoshis' => 25000000];
check(pay() === 'failure' && strpos($notice, '0.25000000 ZEC') === 0, 'money for an expired invoice is shown first');
$money = ['late_zatoshis' => 100000000]; check(pay() === 'failure' && strpos($notice, '1.00000000 ZEC') === 0, 'and again when more arrives');
check(pay() === 'success' && count($requests) === 2, 'then a new one can be made');
$money = null;

start(); pay(); event('confirmed', 'inv_1'); $order->status = 'pending'; event('confirmed', 'inv_1');
check(!$order->is_paid(), 'a repeated confirmation does not pay an order opened again after a refund');
start(); pay(); $order->status = 'processing'; $order->txid = 'cash'; event('confirmed', 'inv_1'); $order->status = 'pending'; event('confirmed', 'inv_1');
check(!$order->is_paid(), 'nor does one that was one too many');

start(); pay(); $order->txid = 'tx'; $order->reopened = true; event('confirmed', 'inv_1');
check(!$order->is_paid(), 'nor one that paid the order before 1.1.0');

start(); pay(); $order->cash = true; event('confirmed', 'inv_1');
check(strpos(end($order->notes), 'already paid') !== false, 'cash taken at the same moment makes the Zcash payment one too many');

start(); pay(); $order->mute = true; event('late_payment', 'inv_1'); $order->mute = false; event('late_payment', 'inv_1');
check(count(preg_grep('/does not count/', $order->notes)) === 1, 'a note that could not be written is written the next time');

start(); $order->meta['_cipherpay_invoice_id'] = ['old']; $invoices['old'] = 'pending'; $order->total = '20.00'; pay();
check($invoices['old'] === 'expired' && CipherPay_Orders::has($order, CipherPay_Orders::ANY, 'old'), 'a replaced invoice from before 1.1.0 still finds its order');

start(); pay(); $wpdb->locked = true;
check(event('confirmed', 'inv_1') === false && !$order->is_paid(), 'a busy invoice asks the sender to try again');
echo "Order handling verified\n";
