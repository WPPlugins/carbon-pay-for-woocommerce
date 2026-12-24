<?php

namespace Carbon\Pay\Report;

use Carbon\Pay\Admin\ConnectionCheck;
use Carbon\Pay\Settings;

/**
 * Report data for wp-admin, cached per range. Any order status change starts a new cache generation.
 */
final class Reports
{
    public const VERSION_OPTION = 'carbon_pay_report_version';
    private const TTL = 15 * MINUTE_IN_SECONDS;

    public function register(): void
    {
        add_action('woocommerce_order_status_changed', [self::class, 'flush']);
        add_action('woocommerce_new_order', [self::class, 'flush']);
    }

    public static function flush(): void
    {
        update_option(self::VERSION_OPTION, (int) get_option(self::VERSION_OPTION, 0) + 1);
    }

    public static function period(int $days): Period
    {
        return Period::lastDays($days, time(), wp_timezone());
    }

    /**
     * Everything the reports page and dashboard widget show for the last $days days.
     */
    public function data(int $days): array
    {
        $key = sprintf('carbon_pay_report_%d_%d', $days, (int) get_option(self::VERSION_OPTION, 0));
        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }

        $period = self::period($days);
        $rows = (new WcOrderSource())->rows($period->previous()->from(), $period->to());
        $data = CarbonReport::build($rows, $period);
        $data['generated_at'] = time();

        set_transient($key, $data, self::TTL);

        return $data;
    }

    /**
     * Not cached: counters change with every API call.
     */
    public function health(int $days): array
    {
        $log = get_option(ApiHealth::OPTION, []);
        $summary = ApiHealth::summary(is_array($log) ? $log : [], self::period($days));
        $summary['connection'] = ConnectionCheck::lastResult(Settings::load()->merchantCode());

        return $summary;
    }

    /**
     * Rows for the CSV export: Carbon orders created in the range.
     *
     * @return ReportRow[]
     */
    public function exportRows(int $days): array
    {
        $period = self::period($days);

        return array_values(array_filter((new WcOrderSource())->rows($period->from(), $period->to()), static function (ReportRow $row) {
            return $row->carbon;
        }));
    }
}
