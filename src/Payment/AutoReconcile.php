<?php

namespace Carbon\Pay\Payment;

use Carbon\Pay\GatewayId;
use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Plugin;
use WC_Order;

/**
 * «بررسی با کربن» of recent unpaid Carbon orders every five minutes, so a payment whose callback was
 * lost is completed without the merchant noticing. It has to be this often: Carbon returns the money
 * when nobody verifies a payment in time (VERIFY_WINDOW). Turn off with `add_filter('carbon_pay_auto_reconcile', '__return_false')`.
 */
final class AutoReconcile
{
    public const HOOK = 'carbon_pay_reconcile';
    public const SCHEDULE = 'carbon_pay_five_minutes';
    public const INTERVAL = 5 * MINUTE_IN_SECONDS;

    /** Carbon reverses a payment not verified this long after its token was created (its default). */
    public const VERIFY_WINDOW = HOUR_IN_SECONDS;

    /** Orders older than this are left alone. */
    public const MAX_AGE = 3 * DAY_IN_SECONDS;

    /** A token younger than this may still be on Carbon's page; its callback will come. */
    public const MIN_TOKEN_AGE = 5 * MINUTE_IN_SECONDS;

    public const BATCH = 20;

    /** Give up on a run after this many errors in a row: Carbon is down, and each call may take 20 s. */
    private const MAX_ERRORS = 3;

    /** Seconds after which a run starts no further check. */
    private const TIME_LIMIT = 60;

    public function register(): void
    {
        // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- see VERIFY_WINDOW.
        add_filter('cron_schedules', [$this, 'addSchedule']);
        add_action(self::HOOK, [$this, 'run']);
        add_action('init', [$this, 'schedule']);
    }

    /**
     * @param array $schedules
     */
    public function addSchedule($schedules): array
    {
        $schedules[self::SCHEDULE] = ['interval' => self::INTERVAL, 'display' => 'هر ۵ دقیقه (کربن)'];

        return $schedules;
    }

    public function schedule(): void
    {
        $enabled = (bool) apply_filters('carbon_pay_auto_reconcile', true);
        $current = wp_get_schedule(self::HOOK);
        if ($current && (!$enabled || $current !== self::SCHEDULE)) {
            wp_clear_scheduled_hook(self::HOOK);
            $current = false;
        }
        if ($enabled && !$current) {
            wp_schedule_event(time() + self::INTERVAL, self::SCHEDULE, self::HOOK);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    public function run(): void
    {
        $reconciler = Plugin::instance()->reconciler();
        if ($reconciler === null) {
            return;
        }

        // A slow run can outlast the interval.
        if (!OrderLock::acquire(self::HOOK, 0)) {
            return;
        }
        try {
            $started = time();
            $errors = 0;
            foreach ($this->candidates($started) as $order) {
                $errors = $reconciler->reconcile($order, time()) === Reconciler::ERROR ? $errors + 1 : 0;
                if ($errors >= self::MAX_ERRORS || time() - $started >= self::TIME_LIMIT) {
                    break;
                }
            }
        } finally {
            OrderLock::release(self::HOOK);
        }
    }

    /**
     * @return WC_Order[]
     */
    public function candidates(int $now): array
    {
        $orders = wc_get_orders([
            'type' => 'shop_order',
            'payment_method' => GatewayId::ID,
            'status' => ['pending', 'failed'],
            'date_created' => '>' . ($now - self::MAX_AGE),
            'limit' => self::BATCH * 10,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        $orders = array_values(array_filter((array) $orders, static function ($order) use ($now) {
            return $order instanceof WC_Order && self::isCandidate($order, $now);
        }));
        // So orders that always fail cannot keep the rest waiting behind them.
        shuffle($orders);

        return array_slice($orders, 0, self::BATCH);
    }

    /**
     * Every run while Carbon would still accept the verification, then once more, and never again.
     */
    public static function isCandidate(WC_Order $order, int $now): bool
    {
        if (!GatewayId::owns($order) || !$order->needs_payment() || OrderMeta::tokens($order) === []) {
            return false;
        }
        $tokenCreatedAt = (int) $order->get_meta(OrderMeta::TOKEN_CREATED_AT);
        if ($now - $tokenCreatedAt < self::MIN_TOKEN_AGE) {
            return false;
        }

        return (int) $order->get_meta(OrderMeta::RECONCILED_AT) < $tokenCreatedAt + self::VERIFY_WINDOW;
    }
}
