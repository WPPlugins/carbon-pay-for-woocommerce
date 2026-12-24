<?php

namespace Carbon\Pay\Report;

use WC_Order;

/**
 * Reads orders of every gateway through wc_get_orders (HPOS and legacy storage), in pages.
 */
final class WcOrderSource
{
    private const PAGE_SIZE = 250;

    /**
     * @return ReportRow[]
     */
    public function rows(int $from, int $to): array
    {
        $statuses = array_keys(wc_get_order_statuses());
        $rows = [];

        for ($page = 1; ; $page++) {
            $orders = wc_get_orders([
                'type' => 'shop_order',
                'status' => $statuses,
                'date_created' => $from . '...' . $to,
                'limit' => self::PAGE_SIZE,
                'paged' => $page,
                'orderby' => 'ID',
                'order' => 'ASC',
            ]);
            foreach ((array) $orders as $order) {
                if ($order instanceof WC_Order) {
                    $rows[] = ReportRow::fromOrder($order);
                }
            }
            if (count((array) $orders) < self::PAGE_SIZE) {
                return $rows;
            }
        }
    }
}
