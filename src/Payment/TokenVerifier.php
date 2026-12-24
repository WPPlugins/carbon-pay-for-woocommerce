<?php

namespace Carbon\Pay\Payment;

use Carbon\Pay\Api\ApiException;
use Carbon\Pay\Api\CarbonApi;
use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Support\Money;
use WC_Order;

/**
 * Asks Carbon whether one token of an order was paid. Verify is called with the amount that token was
 * created with, because Carbon refuses any other; the answer is then compared with what the order costs now.
 */
final class TokenVerifier
{
    /** @var CarbonApi */
    private $api;

    public function __construct(CarbonApi $api)
    {
        $this->api = $api;
    }

    /**
     * @return string OrderMeta::CHECK_PAID, CHECK_UNPAID, or CHECK_REVIEW when the paid amount is not the order total.
     * @throws ApiException
     */
    public function check(WC_Order $order, string $token): string
    {
        $currency = (string) $order->get_currency();
        $due = Money::toRial($currency, $order->get_total());
        $sent = self::sentAmount($order, $token);

        $result = $this->api->verify($token, (string) $order->get_order_number(), $sent);
        if (!$result['is_paid']) {
            return OrderMeta::CHECK_UNPAID;
        }

        return $sent === $due ? OrderMeta::CHECK_PAID : OrderMeta::CHECK_REVIEW;
    }

    public static function sentAmount(WC_Order $order, string $token): int
    {
        return OrderMeta::sentAmount($order, $token) ?? Money::toRialAs10((string) $order->get_currency(), $order->get_total());
    }
}
