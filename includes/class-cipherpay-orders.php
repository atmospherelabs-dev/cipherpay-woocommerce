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
    /** Followed by an invoice ID: the order total and currency it was made for. */
    const TOTAL = '_cipherpay_total_';
    /** One row for every problem already written on the order, as events can be repeated. */
    const NOTED = '_cipherpay_noted';
    /** The invoice that paid the order. */
    const PAID = '_cipherpay_paid_invoice_id';
    /** The closed invoice and how much arrived for it, once staff or the buyer were told. */
    const TOLD = '_cipherpay_told_invoice_id';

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
        $order->update_meta_data(self::CURRENT, $id);
        $order->add_meta_data(self::ANY, $id);
        $order->update_meta_data(self::TOTAL . $id, self::total($order));
    }

    /**
     * Whether the order still has the total the invoice was made for. Orders from before 1.1.0
     * have no record of it, so there the invoice itself says what it asked for.
     */
    public static function same_total($order, $invoice_id, $invoice) {
        $made_for = $order->get_meta(self::TOTAL . $invoice_id);
        if (!$made_for && isset($invoice['amount'], $invoice['currency'])) {
            $made_for = self::invoice_total($invoice);
        }
        return $made_for === self::total($order);
    }

    private static function invoice_total($invoice) {
        return wc_format_decimal($invoice['amount'], wc_get_price_decimals()) . ' ' . $invoice['currency'];
    }

    public static function is_pos($order) {
        return function_exists('wcpos_is_pos_order') && wcpos_is_pos_order($order);
    }

    /**
     * Apply a payment event to its order. False means it could not be applied now, for example
     * because another request is working on the same order, and the sender should try again.
     */
    public static function apply($order, $invoice_id, $event, $txid) {
        return self::alone($order->get_id(), function ($order) use ($invoice_id, $event, $txid) {
            return !$order || self::apply_locked($order, $invoice_id, $event, $txid);
        });
    }

    /**
     * Run $work with the order as it is stored now, while no other request makes invoices for
     * it or applies payments to it. False if another request keeps it busy for $wait seconds.
     */
    public static function alone($order_id, $work, $wait = 0) {
        while (!self::lock($order_id)) {
            if ($wait-- <= 0) {
                return false;
            }
            sleep(1);
        }
        try {
            return $work(self::fresh($order_id));
        } finally {
            self::unlock($order_id);
        }
    }

    /** The stored order. WooCommerce may otherwise return the one this request read earlier. */
    public static function fresh($order_id) {
        clean_post_cache($order_id);
        wp_cache_delete(WC_Order::generate_meta_cache_key($order_id, 'orders'), 'orders');
        $store = WC_Data_Store::load('order');
        if ($store->has_callable('clear_cached_data')) {
            $store->clear_cached_data([$order_id]);
        }
        if (class_exists('Automattic\\WooCommerce\\Caches\\OrderCache')) {
            wc_get_container()->get('Automattic\\WooCommerce\\Caches\\OrderCache')->remove($order_id);
        }
        return wc_get_order($order_id);
    }

    /**
     * Also true for shops that move paid orders to a status of their own, but not for a paid
     * order that was opened again to be paid.
     */
    public static function is_paid($order) {
        return $order->is_paid() || ($order->get_date_paid() && !$order->needs_payment());
    }

    /** Write a problem on the order once, however often its event is repeated. */
    private static function note_once($order, $key, $note) {
        // Written down as done only when it is: a note twice is better than none.
        if (!self::has($order, self::NOTED, $key) && $order->add_order_note($note)) {
            $order->add_meta_data(self::NOTED, $key);
            $order->save();
        }
    }

    /** Whether one of the order's rows of this kind has this value. */
    public static function has($order, $key, $value) {
        return in_array($value, array_map(function ($row) {
            return is_object($row) ? $row->value : $row;
        }, $order->get_meta($key, false)), true);
    }

    public static function money($invoice) {
        return (int) ($invoice['received_zatoshis'] ?? 0) + (int) ($invoice['late_zatoshis'] ?? 0);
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
                self::note_once($order, "late $invoice_id $txid", sprintf(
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
        // Already dealt with. It must not pay the order again after a refund opened it.
        // Orders paid before 1.1.0 only have the transaction to show for it.
        $same_tx = $txid && !$paid_by && $order->get_date_paid() && $order->get_transaction_id() === $txid;
        if ($same_tx || $paid_by === $invoice_id || self::has($order, self::NOTED, "also $invoice_id")) {
            return true;
        }
        if (self::is_paid($order)) {
            $order->update_meta_data(self::PAID, $paid_by ?: $invoice_id);
            $order->save();
            // Orders paid before 1.1.0 have no paid invoice: the same event may just be repeated.
            if ($paid_by || $order->get_transaction_id() !== $txid) {
                self::note_once($order, "also $invoice_id", sprintf('CipherPay: Invoice %1$s was also paid (txid: %2$s), but this order was already paid. Refund it.', $invoice_id, $txid));
            }
            return true;
        }
        if (!$order->get_meta(self::TOTAL . $invoice_id)) {
            list($code, $invoice) = CipherPay_API::from_settings()->get($invoice_id);
            // The order may have been changed or paid while the API answered.
            $order = self::fresh($order->get_id());
            if ($code !== 200 || !isset($invoice['amount'], $invoice['currency']) || !$order) {
                return false;
            }
            $order->update_meta_data(self::TOTAL . $invoice_id, self::invoice_total($invoice));
            $order->save();
            return self::confirm($order, $invoice_id, $txid);
        }
        if (!self::same_total($order, $invoice_id, [])) {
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
        $order->set_payment_method('cipherpay');
        $order->payment_complete($txid);
        // Another plugin can stop WooCommerce here. Then it is tried again, not reported as done.
        $order = self::fresh($order->get_id());
        if (!$order || !self::is_paid($order)) {
            return false;
        }
        if ($txid && $order->get_transaction_id() !== $txid) {
            // Paid some other way in the meantime, so this payment is one too many.
            return self::confirm($order, $invoice_id, $txid);
        }
        $order->update_meta_data(self::PAID, $invoice_id);
        $order->save();
        $order->add_order_note('CipherPay: Payment confirmed on-chain.');
        return true;
    }

    /** Same approach as WordPress core's updater lock: one row, added by whoever comes first. */
    private static function lock($order_id) {
        global $wpdb;
        $name = 'cipherpay_lock_' . (int) $order_id;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- must bypass the options cache to be atomic
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $name, time() - 120));
        return 1 === (int) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time()));
        // phpcs:enable
    }

    private static function unlock($order_id) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", 'cipherpay_lock_' . (int) $order_id));
    }
}
