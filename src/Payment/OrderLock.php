<?php

namespace Carbon\Pay\Payment;

use Automattic\WooCommerce\Caches\OrderCache;
use WC_Data_Store;
use WC_Order;

/**
 * One request at a time decides the payment of an order: the browser return, the webhook and the
 * background check can arrive together. Uses a MySQL named lock, which the server frees if PHP dies.
 */
final class OrderLock
{
    /**
     * @param int $wait Seconds to wait for another request to finish.
     */
    public static function acquire(string $name, int $wait): bool
    {
        global $wpdb;
        if (!is_object($wpdb)) {
            return true;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock cannot be cached.
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::key($name), $wait));

        // Null: the database has no named locks. Carry on without one, as before.
        return $got === null || (int) $got === 1;
    }

    public static function release(string $name): void
    {
        global $wpdb;
        if (is_object($wpdb)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock cannot be cached.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::key($name)));
        }
    }

    /**
     * The order as the database has it now. Call it after acquire(): a copy loaded earlier in this
     * request may predate the payment another request just recorded.
     */
    public static function freshOrder(int $orderId): ?WC_Order
    {
        clean_post_cache($orderId);
        if (class_exists(OrderCache::class)) {
            wc_get_container()->get(OrderCache::class)->remove($orderId);
        }
        if (class_exists(WC_Data_Store::class)) {
            $store = WC_Data_Store::load('order');
            if ($store->has_callable('clear_cached_data')) {
                $store->clear_cached_data([$orderId]);
            }
        }

        $order = wc_get_order($orderId);
        if (!$order instanceof WC_Order) {
            return null;
        }
        $order->read_meta_data(true);

        return $order;
    }

    private static function key(string $name): string
    {
        global $wpdb;

        // MySQL allows 64 characters, and named locks are shared by every site on the server.
        return 'carbon_pay_' . substr(md5(DB_NAME . $wpdb->prefix), 0, 12) . '_' . $name;
    }
}
