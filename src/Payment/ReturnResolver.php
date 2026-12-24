<?php

namespace Carbon\Pay\Payment;

use Carbon\Pay\Api\ApiException;
use Carbon\Pay\Order\OrderMeta;
use WC_Order;

/**
 * Decides the outcome of a callback. The result comes from verify only: carbon-service reports
 * `status=failed` for bank-paid orders (backend issue #8), so `?status=` is never trusted on its own.
 */
final class ReturnResolver
{
    /** @var TokenVerifier */
    private $verifier;

    /** @var int */
    private $tokenTtl;

    public function __construct(TokenVerifier $verifier, int $tokenTtl)
    {
        $this->verifier = $verifier;
        $this->tokenTtl = $tokenTtl;
    }

    public function resolve(?WC_Order $order, string $status, string $token, int $now): string
    {
        if ($order === null) {
            return ReturnOutcome::UNKNOWN_ORDER;
        }

        if (OrderMeta::needsReview($order)) {
            return ReturnOutcome::REVIEW;
        }

        // Not asking verify is deliberate: Carbon returns a payment nobody verifies, so a second
        // payment of a paid order, or one of a cancelled order, goes back to the payer.
        if ($order->is_paid() || !$order->needs_payment()) {
            return ReturnOutcome::ALREADY_DONE;
        }

        if (!OrderMeta::hasToken($order, $token)) {
            return ReturnOutcome::INVALID_TOKEN;
        }

        try {
            $check = $this->verifier->check($order, $token);
        } catch (ApiException $e) {
            return $e->kind() === ApiException::KIND_TOKEN ? ReturnOutcome::INVALID_TOKEN : ReturnOutcome::API_ERROR;
        }

        if ($check !== OrderMeta::CHECK_UNPAID) {
            return $check === OrderMeta::CHECK_PAID ? ReturnOutcome::PAID : ReturnOutcome::REVIEW;
        }

        if ($status === 'success') {
            return ReturnOutcome::PENDING;
        }

        $createdAt = (int) $order->get_meta(OrderMeta::TOKEN_CREATED_AT);
        if ($createdAt > 0 && $now - $createdAt >= $this->tokenTtl) {
            return ReturnOutcome::EXPIRED;
        }

        return $status === 'failed' ? ReturnOutcome::CANCELLED : ReturnOutcome::UNVERIFIED;
    }
}
