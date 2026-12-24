<?php

namespace Carbon\Pay\Payment;

use Carbon\Pay\Api\ApiException;
use Carbon\Pay\GatewayId;
use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Plugin;
use WC_Order;

/**
 * «بررسی با کربن»: asks Carbon about every token an unpaid order has, to catch payments whose
 * callback and webhook never arrived. Verify is the only source of truth, as in ReturnResolver.
 * A "not paid" answer changes nothing: the order keeps its status and can still be paid.
 */
final class Reconciler
{
    public const PAID = 'paid';
    public const UNPAID = 'unpaid';
    public const ERROR = 'error';
    public const SKIPPED = 'skipped';
    public const REVIEW = 'review';
    public const BUSY = 'busy';

    public const LABELS = [
        self::PAID => 'پرداخت در کربن تایید شد و سفارش پرداخت‌شده ثبت شد.',
        self::UNPAID => 'کربن پرداختی برای این سفارش ثبت نکرده است.',
        self::ERROR => 'پاسخ کربن دریافت نشد؛ کمی بعد دوباره بررسی کنید.',
        self::SKIPPED => 'این سفارش پرداخت کربنِ باز ندارد.',
        self::REVIEW => 'مبلغ پرداخت‌شده در کربن با مبلغ سفارش یکی نیست؛ سفارش را بررسی کنید.',
        self::BUSY => 'این سفارش همین حالا در حال بررسی است.',
    ];

    /** @var TokenVerifier */
    private $verifier;

    /** @var ReturnHandler */
    private $handler;

    public function __construct(TokenVerifier $verifier, ReturnHandler $handler)
    {
        $this->verifier = $verifier;
        $this->handler = $handler;
    }

    public function reconcile(WC_Order $order, int $now): string
    {
        $lock = 'order_' . $order->get_id();
        if (!OrderLock::acquire($lock, 0)) {
            return self::BUSY;
        }
        try {
            // The list this order came from may be minutes old.
            $order = OrderLock::freshOrder($order->get_id());

            return $order === null ? self::SKIPPED : $this->check($order, $now);
        } finally {
            OrderLock::release($lock);
        }
    }

    private function check(WC_Order $order, int $now): string
    {
        if (OrderMeta::needsReview($order)) {
            return self::REVIEW;
        }

        $tokens = OrderMeta::tokens($order);
        if (!GatewayId::owns($order) || $order->is_paid() || !$order->needs_payment() || $tokens === []) {
            return self::SKIPPED;
        }

        $failed = false;
        // Newest first: the latest attempt is the most likely to have been paid.
        foreach (array_reverse($tokens) as $token) {
            try {
                $check = $this->verifier->check($order, $token);
            } catch (ApiException $e) {
                if (!in_array($e->kind(), [ApiException::KIND_TOKEN, ApiException::KIND_AMOUNT_MISMATCH], true)) {
                    $failed = true;
                    Plugin::logApiError('reconcile', $e, $order);
                }
                continue;
            }

            if ($check !== OrderMeta::CHECK_UNPAID) {
                $order->add_order_note('این پرداخت در «بررسی با کربن» پیدا شد؛ بازگشت از کربن به فروشگاه نرسیده بود.');
                $paid = $check === OrderMeta::CHECK_PAID;
                $this->handler->apply($order, $paid ? ReturnOutcome::PAID : ReturnOutcome::REVIEW, $token, $now);

                return $paid ? self::PAID : self::REVIEW;
            }
        }

        OrderMeta::rememberCheck($order, $failed ? OrderMeta::CHECK_ERROR : OrderMeta::CHECK_UNPAID, $now);
        if (!$failed) {
            // Only a definite "not paid" counts as checked; after an error the next run asks again.
            $order->update_meta_data(OrderMeta::RECONCILED_AT, $now);
        }
        $order->save();

        return $failed ? self::ERROR : self::UNPAID;
    }
}
