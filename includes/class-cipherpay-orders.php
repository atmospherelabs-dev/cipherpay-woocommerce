<?php
/**
 * Links WooCommerce orders to CipherPay invoices and decides what a payment does to an order.
 */
defined('ABSPATH') || exit;

class CipherPay_Orders {

    /** The invoice the buyer is paying now. */
    const CURRENT = '_cipherpay_invoice_id';
    /** One row for every invoice this order ever had, so a payment to an older one is still found. */
    const ANY = '_cipherpay_any_invoice_id';
    /** Invoice ID => the order total and currency it was made for. */
    const TOTALS = '_cipherpay_invoice_totals';
    /** The invoice that paid the order. */
    const PAID = '_cipherpay_paid_invoice_id';

    public static function find($invoice_id) {
        foreach ([self::ANY, self::CURRENT] as $key) {
            // phpcs:ignore WordPress.DB.SlowDBQuery -- required to look up order by invoice ID
            $orders = wc_get_orders(['meta_key' => $key, 'meta_value' => $invoice_id, 'limit' => 1]);
            if (!empty($orders)) {
                return $orders[0];
            }
        }
        return null;
    }

    public static function total($order) {
        return wc_format_decimal($order->get_total(), wc_get_price_decimals()) . ' ' . $order->get_currency();
    }

    public static function remember($order, $invoice) {
        $id = $invoice['invoice_id'];
        $totals = $order->get_meta(self::TOTALS);
        $totals = is_array($totals) ? $totals : [];
        $totals[$id] = self::total($order);
        $order->update_meta_data(self::CURRENT, $id);
        $order->add_meta_data(self::ANY, $id);
        $order->update_meta_data(self::TOTALS, $totals);
    }

    /** Whether the order still has the total the invoice was made for. Orders from before 1.1.0 have no record. */
    public static function same_total($order, $invoice_id) {
        $totals = $order->get_meta(self::TOTALS);
        return !is_array($totals) || !isset($totals[$invoice_id]) || $totals[$invoice_id] === self::total($order);
    }

    public static function is_pos($order) {
        return function_exists('wcpos_is_pos_order') && wcpos_is_pos_order($order);
    }

    /**
     * Apply a payment event to its order. False means it could not be applied now, for example
     * because another request is working on the same order, and the sender should try again.
     */
    public static function apply($order, $invoice_id, $event, $txid) {
        // By order, not by invoice: two invoices of one order must not both pay it.
        $id = $order->get_id();
        if (!self::lock($id)) {
            return false;
        }
        try {
            // Read again: the order may have changed while another request held the lock.
            $order = wc_get_order($id);
            return !$order || self::apply_locked($order, $invoice_id, $event, $txid);
        } finally {
            self::unlock($id);
        }
    }

    /** Also true for shops that move paid orders to a status of their own. */
    public static function is_paid($order) {
        return $order->is_paid() || $order->get_date_paid();
    }

    private static function apply_locked($order, $invoice_id, $event, $txid) {
        // Only the invoice being paid now may hold or cancel an order, and only while the
        // order is still to be paid with Zcash. A sale at a till stays open for the cashier.
        $steers = !self::is_paid($order) && !self::is_pos($order)
            && $order->get_payment_method() === 'cipherpay'
            && $order->get_meta(self::CURRENT) === $invoice_id;

        switch ($event) {
            case 'detected':
                $order->add_order_note(sprintf('CipherPay: Payment detected in mempool (txid: %s)', $txid ?: 'unknown'));
                if ($steers) {
                    $order->update_status('on-hold', 'CipherPay payment detected, awaiting confirmation.');
                }
                break;

            case 'underpaid':
                $order->add_order_note(sprintf('CipherPay: Part of the amount arrived for invoice %s. The order is not paid yet.', $invoice_id));
                break;

            case 'confirmed':
                return self::confirm($order, $invoice_id, $txid);

            case 'late_payment':
                $order->add_order_note(sprintf(
                    'CipherPay: A payment arrived after invoice %1$s was closed (txid: %2$s). It does not count towards this order. Refund it or settle it with the customer.',
                    $invoice_id,
                    $txid ?: 'unknown'
                ));
                break;

            case 'expired':
                if ($steers) {
                    $order->update_status('cancelled', 'CipherPay: Payment expired.');
                }
                break;
        }
        return true;
    }

    private static function confirm($order, $invoice_id, $txid) {
        $paid_by = $order->get_meta(self::PAID);
        if (self::is_paid($order)) {
            if ($paid_by === $invoice_id) {
                return true;
            }
            $order->update_meta_data(self::PAID, $paid_by ?: $invoice_id);
            $order->save();
            // Orders paid before 1.1.0 have no paid invoice: the same event may just be repeated.
            if ($paid_by || $order->get_transaction_id() !== $txid) {
                $order->add_order_note(sprintf('CipherPay: Invoice %1$s was also paid (txid: %2$s), but this order was already paid. Refund it.', $invoice_id, $txid));
            }
            return true;
        }
        if (!self::same_total($order, $invoice_id)) {
            $note = sprintf(
                'CipherPay: Invoice %1$s was paid (txid: %2$s), but the order total changed after it was made. The order is not marked as paid. Check the amount.',
                $invoice_id,
                $txid
            );
            if (self::is_pos($order)) {
                $order->add_order_note($note);
            } else {
                $order->update_status('on-hold', $note);
            }
            return true;
        }
        $order->update_meta_data(self::PAID, $invoice_id);
        $order->set_payment_method('cipherpay');
        $order->save();
        $order->payment_complete($txid);
        // Another plugin can stop WooCommerce here. Then it is tried again, not reported as done.
        $order = wc_get_order($order->get_id());
        if (!$order || !self::is_paid($order)) {
            return false;
        }
        $order->add_order_note('CipherPay: Payment confirmed on-chain.');
        return true;
    }

    /** Same approach as WordPress core's updater lock: one row, added by whoever comes first. */
    private static function lock($order_id) {
        global $wpdb;
        $name = 'cipherpay_lock_' . (int) $order_id;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- must bypass the options cache to be atomic
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $name, time() - 60));
        return 1 === (int) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time()));
        // phpcs:enable
    }

    private static function unlock($order_id) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", 'cipherpay_lock_' . (int) $order_id));
    }
}
