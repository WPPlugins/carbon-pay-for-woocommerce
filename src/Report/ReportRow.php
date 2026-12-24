<?php

namespace Carbon\Pay\Report;

use Carbon\Pay\GatewayId;
use Carbon\Pay\Order\OrderMeta;
use DateTimeInterface;
use WC_Order;

/**
 * The few order facts the reports need, read once so aggregation never touches WC_Order.
 */
final class ReportRow
{
    public const PAID = 'paid';
    public const PENDING = 'pending';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    public const REFUNDED = 'refunded';

    /** @var int */
    public $id;
    /** @var string */
    public $number;
    /** @var bool Paid with (or started with) Carbon. */
    public $carbon;
    /** @var string One of the state constants. */
    public $state;
    /** @var string WooCommerce status, e.g. "on-hold". */
    public $status;
    /** @var float In the store currency. */
    public $total;
    /** @var int */
    public $createdAt;
    /** @var int Creation time of the latest Carbon token, 0 if none. */
    public $tokenCreatedAt;
    /** @var int When Carbon verified the payment, 0 if not. */
    public $verifiedAt;
    /** @var int Carbon tokens issued for the order (payment attempts). */
    public $attempts;
    /** @var string Latest Carbon token. */
    public $token;
    /** @var int When Carbon was last asked about the order, 0 if never. */
    public $checkedAt;
    /** @var string OrderMeta::CHECK_*, or ''. */
    public $checkResult;

    public function __construct(array $props)
    {
        $this->id = (int) ($props['id'] ?? 0);
        $this->number = (string) ($props['number'] ?? $this->id);
        $this->carbon = (bool) ($props['carbon'] ?? true);
        $this->state = (string) ($props['state'] ?? self::PENDING);
        $this->status = (string) ($props['status'] ?? 'pending');
        $this->total = (float) ($props['total'] ?? 0);
        $this->createdAt = (int) ($props['createdAt'] ?? 0);
        $this->tokenCreatedAt = (int) ($props['tokenCreatedAt'] ?? 0);
        $this->verifiedAt = (int) ($props['verifiedAt'] ?? 0);
        $this->attempts = (int) ($props['attempts'] ?? 0);
        $this->token = (string) ($props['token'] ?? '');
        $this->checkedAt = (int) ($props['checkedAt'] ?? 0);
        $this->checkResult = (string) ($props['checkResult'] ?? '');
    }

    public static function fromOrder(WC_Order $order): self
    {
        $carbon = GatewayId::owns($order);
        $tokens = $carbon ? OrderMeta::tokens($order) : [];
        $check = $carbon ? OrderMeta::lastCheck($order) : null;

        return new self([
            'id' => $order->get_id(),
            'number' => (string) $order->get_order_number(),
            'carbon' => $carbon,
            'state' => self::stateOf($order),
            'status' => (string) $order->get_status(),
            'total' => (float) $order->get_total(),
            'createdAt' => self::timestamp($order->get_date_created()),
            'tokenCreatedAt' => $carbon ? (int) $order->get_meta(OrderMeta::TOKEN_CREATED_AT) : 0,
            'verifiedAt' => $carbon ? (int) $order->get_meta(OrderMeta::VERIFIED_AT) : 0,
            'attempts' => count($tokens),
            'token' => $carbon ? OrderMeta::token($order) : '',
            'checkedAt' => $check['at'] ?? 0,
            'checkResult' => $check['result'] ?? '',
        ]);
    }

    public static function stateOf(WC_Order $order): string
    {
        if ($order->has_status('refunded') || $order->get_meta(OrderMeta::STATUS) === OrderMeta::STATUS_REFUND) {
            return self::REFUNDED;
        }
        if ($order->is_paid()) {
            return self::PAID;
        }
        if ($order->has_status('failed')) {
            return self::FAILED;
        }
        if ($order->has_status('cancelled')) {
            return self::CANCELLED;
        }

        return self::PENDING;
    }

    public function isPaid(): bool
    {
        return $this->state === self::PAID;
    }

    /**
     * The payer reached Carbon: a token was issued (or the order was paid by a build that kept none).
     */
    public function wasSent(): bool
    {
        return $this->attempts > 0 || $this->isPaid();
    }

    /**
     * Seconds from the latest token to Carbon's verification, or null when unknown.
     */
    public function timeToPay(): ?int
    {
        if (!$this->isPaid() || $this->verifiedAt <= 0 || $this->tokenCreatedAt <= 0 || $this->verifiedAt < $this->tokenCreatedAt) {
            return null;
        }

        return $this->verifiedAt - $this->tokenCreatedAt;
    }

    /**
     * An unpaid Carbon order that reached Carbon: a late webhook may still have paid it.
     */
    public function needsAttention(): bool
    {
        return $this->carbon && $this->attempts > 0 && in_array($this->state, [self::PENDING, self::FAILED], true);
    }

    /**
     * Paid at Carbon, but not what the order costs: on hold until a person decides (OrderMeta::needsReview()).
     */
    public function needsReview(): bool
    {
        return $this->status === 'on-hold' && $this->checkResult === OrderMeta::CHECK_REVIEW;
    }

    /**
     * @param mixed $date WC_DateTime, string or null.
     */
    private static function timestamp($date): int
    {
        if ($date instanceof DateTimeInterface) {
            return $date->getTimestamp();
        }
        if (is_string($date) && $date !== '') {
            return (int) strtotime($date);
        }

        return 0;
    }
}
