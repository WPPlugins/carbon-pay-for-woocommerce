<?php

namespace Carbon\Pay\Support;

/**
 * Carbon receives every amount in Rial. Store amounts are in the WooCommerce currency.
 */
final class Money
{
    private const RIAL_FACTORS = [
        'IRR' => 1,
        'IRT' => 10,
        'IRHR' => 1000,
        'IRHT' => 10000,
    ];

    /** Factors 1.0.0 used by mistake: a tenth of «هزار ریال» and «هزار تومان». */
    private const RIAL_FACTORS_1_0 = [
        'IRHR' => 100,
        'IRHT' => 1000,
    ];

    /**
     * @param float|int|string $amount
     */
    public static function toRial(string $currency, $amount): int
    {
        return (int) round((float) $amount * self::factor($currency));
    }

    /**
     * The amount 1.0.0 sent to Carbon for the same total. Needed to verify payments it started.
     *
     * @param float|int|string $amount
     */
    public static function toRialAs10(string $currency, $amount): int
    {
        return (int) round((float) $amount * (self::RIAL_FACTORS_1_0[strtoupper($currency)] ?? self::factor($currency)));
    }

    /**
     * Splits an amount over $units as evenly as whole Rials allow: the first `$total % $units`
     * units get one Rial more. The parts always add up to $total.
     *
     * @return array{0: int, 1: int} Base amount, and how many units get one more.
     */
    public static function split(int $total, int $units): array
    {
        return [intdiv($total, $units), $total % $units];
    }

    public static function fromRial(string $currency, int $rial): float
    {
        return $rial / self::factor($currency);
    }

    public static function isSupported(string $currency): bool
    {
        return isset(self::RIAL_FACTORS[strtoupper($currency)]);
    }

    private static function factor(string $currency): int
    {
        return self::RIAL_FACTORS[strtoupper($currency)] ?? 1;
    }
}
