<?php

namespace Carbon\Pay\Order;

use WC_Order;

/**
 * Order meta written by the plugin. Always read and written through the order object (HPOS-safe).
 */
final class OrderMeta
{
    public const TOKEN = 'carbon_token';
    public const TOKENS = 'carbon_tokens';
    public const REDIRECT_URL = 'carbon_redirect_url';
    /** token => Rial amount sent to Carbon. Missing for payments started by 1.0.0. */
    public const TOKEN_AMOUNTS = 'carbon_token_amounts';
    public const TOKEN_CREATED_AT = 'carbon_token_created_at';
    public const VERIFIED_AT = 'carbon_verified_at';
    public const STATUS = 'carbon_status';
    /** Last «بررسی با کربن» that found no payment. */
    public const RECONCILED_AT = 'carbon_reconciled_at';
    /** ['at' => timestamp, 'result' => CHECK_*] of the last answer from Carbon's verify. */
    public const LAST_CHECK = 'carbon_last_check';
    public const PAYER_MOBILE = 'payer_mobile';
    public const PAYER_NATIONAL_CODE = 'payer_national_code';

    public const STATUS_PAID = 'paid';
    /** Carbon received an amount other than the order total; a person must decide. */
    public const STATUS_REVIEW = 'review';
    /** Written by refunds in pre-1.0 builds; still read so those orders show as refunded. */
    public const STATUS_REFUND = 'refund';

    public const CHECK_PAID = 'paid';
    public const CHECK_UNPAID = 'unpaid';
    public const CHECK_REVIEW = 'review';
    public const CHECK_ERROR = 'error';

    public static function token(WC_Order $order): string
    {
        return (string) $order->get_meta(self::TOKEN);
    }

    /**
     * Every token issued for this order. A payer who abandons a payment and pays again
     * gets a new token, but the earlier Carbon order may still be completed (and called back).
     *
     * @return string[]
     */
    public static function tokens(WC_Order $order): array
    {
        $tokens = $order->get_meta(self::TOKENS);
        $tokens = is_array($tokens) ? $tokens : [];

        $current = self::token($order);
        if ($current !== '') {
            $tokens[] = $current;
        }

        return array_values(array_unique(array_filter(array_map('strval', $tokens))));
    }

    public static function rememberToken(WC_Order $order, string $token, string $redirectUrl, int $amount, int $now): void
    {
        $amounts = $order->get_meta(self::TOKEN_AMOUNTS);
        $amounts = is_array($amounts) ? $amounts : [];
        $amounts[$token] = $amount;

        $tokens = self::tokens($order);
        $tokens[] = $token;

        $order->update_meta_data(self::TOKEN, $token);
        $order->update_meta_data(self::TOKENS, array_values(array_unique($tokens)));
        $order->update_meta_data(self::TOKEN_AMOUNTS, $amounts);
        $order->update_meta_data(self::REDIRECT_URL, $redirectUrl);
        $order->update_meta_data(self::TOKEN_CREATED_AT, $now);
    }

    public static function hasToken(WC_Order $order, string $token): bool
    {
        if ($token === '') {
            return false;
        }
        foreach (self::tokens($order) as $known) {
            if (hash_equals($known, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rial amount sent to Carbon when $token was created, or null when it was not recorded.
     */
    public static function sentAmount(WC_Order $order, string $token): ?int
    {
        $amounts = $order->get_meta(self::TOKEN_AMOUNTS);

        return is_array($amounts) && isset($amounts[$token]) ? (int) $amounts[$token] : null;
    }

    public static function needsReview(WC_Order $order): bool
    {
        return $order->get_meta(self::STATUS) === self::STATUS_REVIEW && $order->has_status('on-hold');
    }

    public static function rememberCheck(WC_Order $order, string $result, int $now): void
    {
        $order->update_meta_data(self::LAST_CHECK, ['at' => $now, 'result' => $result]);
    }

    /**
     * @return array{at: int, result: string}|null
     */
    public static function lastCheck(WC_Order $order): ?array
    {
        $check = $order->get_meta(self::LAST_CHECK);

        return is_array($check) && isset($check['at'], $check['result'])
            ? ['at' => (int) $check['at'], 'result' => (string) $check['result']]
            : null;
    }

    public static function forgetRedirect(WC_Order $order): void
    {
        $order->delete_meta_data(self::REDIRECT_URL);
    }
}
