<?php

namespace Carbon\Pay\Payment;

use Carbon\Pay\Order\OrderMeta;
use WC_Order;

/**
 * Handles GET {callback_url}?wc_order=ID&key=…&status=…&token=… from two callers:
 *  - the payer's browser, redirected back by the hosted CPG page → redirect to the page that shows the
 *    result card (StatusView). No WooCommerce notice: it only repeated the card;
 *  - carbon-service's `orders:webhook`, server to server → plain JSON, no session.
 *
 * Two separate permissions:
 *  - to have a payment checked: the order key, or a token this order was given (a return can
 *    arrive without the key). Whether it was paid is still decided by verify only;
 *  - to be sent to the order's private page: the order key, or being logged in as its customer.
 */
final class ReturnHandler
{
    public const RESULT_ARG = 'carbon_result';
    public const STATUS_ARG = 'carbon_status';

    /** Seconds to wait for another request that is deciding the same order. */
    private const LOCK_WAIT = 10;

    private const FAILED_NOTES = [
        ReturnOutcome::CANCELLED => 'پرداخت در کربن لغو شد یا ناموفق بود.',
        ReturnOutcome::UNVERIFIED => 'پرداخت توسط کربن تایید نشد.',
        ReturnOutcome::EXPIRED => 'مهلت پرداخت با کربن تمام شد.',
    ];

    /** What Carbon's verify said, for outcomes that asked it. */
    private const CHECKS = [
        ReturnOutcome::PAID => OrderMeta::CHECK_PAID,
        ReturnOutcome::REVIEW => OrderMeta::CHECK_REVIEW,
        ReturnOutcome::PENDING => OrderMeta::CHECK_UNPAID,
        ReturnOutcome::CANCELLED => OrderMeta::CHECK_UNPAID,
        ReturnOutcome::UNVERIFIED => OrderMeta::CHECK_UNPAID,
        ReturnOutcome::EXPIRED => OrderMeta::CHECK_UNPAID,
        ReturnOutcome::API_ERROR => OrderMeta::CHECK_ERROR,
    ];

    /** @var ReturnResolver */
    private $resolver;

    public function __construct(ReturnResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    /**
     * @param array $query  $_GET
     * @param bool  $isBrowser False for the server-to-server webhook.
     */
    public function handle(array $query, bool $isBrowser, int $now): ReturnResponse
    {
        $orderId = absint(self::text($query, 'wc_order'));
        if ($orderId === 0) {
            return $this->respond(null, ReturnOutcome::UNKNOWN_ORDER, $query, $isBrowser);
        }

        $lock = 'order_' . $orderId;
        $locked = OrderLock::acquire($lock, self::LOCK_WAIT);
        try {
            $order = $this->authorisedOrder(OrderLock::freshOrder($orderId), $query);
            if ($order !== null && !$locked) {
                // Another request is still asking Carbon about this order; its answer will do.
                return $this->respond($order, $order->is_paid() ? ReturnOutcome::ALREADY_DONE : ReturnOutcome::PENDING, $query, $isBrowser);
            }

            $token = sanitize_text_field(self::text($query, 'token'));
            $outcome = $this->resolver->resolve($order, sanitize_key(self::text($query, 'status')), $token, $now);
            if ($order !== null) {
                $this->apply($order, $outcome, $token, $now);
            }
        } finally {
            if ($locked) {
                OrderLock::release($lock);
            }
        }

        return $this->respond($order, $outcome, $query, $isBrowser);
    }

    public function apply(WC_Order $order, string $outcome, string $token, int $now): void
    {
        if ($outcome === ReturnOutcome::REVIEW && OrderMeta::needsReview($order)) {
            return;
        }

        if (isset(self::CHECKS[$outcome])) {
            OrderMeta::rememberCheck($order, self::CHECKS[$outcome], $now);
        }

        if ($outcome === ReturnOutcome::PAID) {
            $order->update_meta_data(OrderMeta::TOKEN, $token);
            $order->update_meta_data(OrderMeta::VERIFIED_AT, $now);
            $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_PAID);
            OrderMeta::forgetRedirect($order);
            $order->add_order_note(sprintf('پرداخت با کربن تایید شد. شناسه پرداخت: %s', $token));
            $order->payment_complete($token);

            return;
        }

        if ($outcome === ReturnOutcome::REVIEW) {
            $order->update_meta_data(OrderMeta::TOKEN, $token);
            $order->update_meta_data(OrderMeta::VERIFIED_AT, $now);
            $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_REVIEW);
            OrderMeta::forgetRedirect($order);
            $order->set_transaction_id($token);
            // on-hold: no second payment, and nothing ships until the merchant has looked.
            $order->update_status('on-hold', sprintf(
                'کربن پرداختی به مبلغ %s ریال را تایید کرد که با مبلغ فعلی سفارش یکی نیست. پیش از ارسال کالا سفارش را بررسی کنید. شناسه پرداخت: %s',
                number_format(TokenVerifier::sentAmount($order, $token)),
                $token
            ));

            return;
        }

        if (ReturnOutcome::marksFailed($outcome)) {
            // Never `cancelled`: a cancelled order no longer needs payment, so a late webhook or a
            // pay-again could never complete it (backend issue #9 keeps the Carbon order payable).
            OrderMeta::forgetRedirect($order);
            if (!$order->has_status('failed')) {
                $order->update_status('failed', self::FAILED_NOTES[$outcome]);

                return;
            }
        }

        if (isset(self::CHECKS[$outcome])) {
            $order->save();
        }
    }

    /**
     * View-order for a logged-in owner; order-received (keyed URL) for guests.
     */
    public static function statusPageUrl(WC_Order $order): string
    {
        return self::isOwner($order) ? $order->get_view_order_url() : $order->get_checkout_order_received_url();
    }

    /**
     * Null unless the request carries the order key, or a token of this order and no key at all.
     */
    private function authorisedOrder(?WC_Order $order, array $query): ?WC_Order
    {
        if ($order === null) {
            return null;
        }
        if (isset($query['key'])) {
            return self::hasKey($order, $query) ? $order : null;
        }

        return OrderMeta::hasToken($order, sanitize_text_field(self::text($query, 'token'))) ? $order : null;
    }

    private function respond(?WC_Order $order, string $outcome, array $query, bool $isBrowser): ReturnResponse
    {
        if (!$isBrowser) {
            if ($order === null) {
                return ReturnResponse::json(404, ['outcome' => $outcome]);
            }

            // 503 makes the caller try again; carbon-service only retries after a non-2xx answer.
            return ReturnResponse::json(ReturnOutcome::isTemporary($outcome) ? 503 : 200, ['outcome' => $outcome]);
        }

        if ($order === null) {
            return ReturnResponse::redirect(wc_get_checkout_url(), [['اطلاعات بازگشت از کربن معتبر نیست.', 'error']]);
        }

        if (!self::hasKey($order, $query) && !self::isOwner($order)) {
            return ReturnResponse::redirect(wc_get_page_permalink('shop'), [self::neutralNotice($order)]);
        }

        if ($order->is_paid()) {
            return ReturnResponse::redirect($this->returnUrl($order));
        }

        return ReturnResponse::redirect(add_query_arg(
            [self::RESULT_ARG => $outcome, self::STATUS_ARG => sanitize_key(self::text($query, 'status'))],
            self::statusPageUrl($order)
        ));
    }

    /**
     * For a payer who may not see the order here: the result, with nothing that identifies the order.
     *
     * @return array{0: string, 1: string}
     */
    private static function neutralNotice(WC_Order $order): array
    {
        return $order->is_paid()
            ? ['پرداخت شما با کربن تایید شد. جزئیات سفارش در ایمیل شما و در حساب کاربری‌تان در دسترس است.', 'success']
            : ['بازگشت از کربن دریافت شد. وضعیت سفارش را در حساب کاربری یا ایمیل خود ببینید.', 'notice'];
    }

    private static function hasKey(WC_Order $order, array $query): bool
    {
        $key = self::text($query, 'key');

        return $key !== '' && hash_equals($order->get_order_key(), $key);
    }

    private static function isOwner(WC_Order $order): bool
    {
        $customerId = (int) $order->get_customer_id();

        return $customerId > 0 && get_current_user_id() === $customerId;
    }

    private static function text(array $query, string $name): string
    {
        return isset($query[$name]) && is_scalar($query[$name]) ? (string) $query[$name] : '';
    }

    private function returnUrl(WC_Order $order): string
    {
        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        $gateway = $gateways[$order->get_payment_method()] ?? null;

        return $gateway ? $gateway->get_return_url($order) : $order->get_checkout_order_received_url();
    }
}
