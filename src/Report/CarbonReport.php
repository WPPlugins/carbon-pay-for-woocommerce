<?php

namespace Carbon\Pay\Report;

use Carbon\Pay\Order\OrderMeta;

/**
 * Turns order rows into the numbers on the «گزارش کربن» page. Pure: no WordPress, no clock.
 *
 * Amounts stay in the store currency. Revenue counts paid orders only (refunded ones are left out),
 * bucketed by the day the order was created, as WooCommerce Analytics does.
 */
final class CarbonReport
{
    /** Time-to-pay buckets: upper bound in seconds => label. */
    public const TTP_BUCKETS = [
        60 => 'کمتر از ۱ دقیقه',
        180 => '۱ تا ۳ دقیقه',
        300 => '۳ تا ۵ دقیقه',
        600 => '۵ تا ۱۰ دقیقه',
        1200 => '۱۰ تا ۲۰ دقیقه',
        PHP_INT_MAX => 'بیش از ۲۰ دقیقه',
    ];

    public const OUTCOME_LABELS = [
        ReportRow::PAID => 'پرداخت شد',
        ReportRow::PENDING => 'در انتظار پرداخت',
        ReportRow::FAILED => 'ناموفق',
        ReportRow::CANCELLED => 'لغو شد',
        ReportRow::REFUNDED => 'بازپرداخت شد',
    ];

    private const CHECK_LABELS = [
        OrderMeta::CHECK_PAID => 'پرداخت تایید شد',
        OrderMeta::CHECK_UNPAID => 'پرداختی ثبت نشده',
        OrderMeta::CHECK_REVIEW => 'مغایرت مبلغ',
        OrderMeta::CHECK_ERROR => 'پاسخی دریافت نشد',
    ];

    public static function checkLabel(string $result): string
    {
        return self::CHECK_LABELS[$result] ?? '';
    }

    /**
     * @param ReportRow[] $rows Every order (all gateways) created in $period or the one before it.
     */
    public static function build(array $rows, Period $period): array
    {
        $previous = $period->previous();
        $current = array_values(array_filter($rows, static function (ReportRow $row) use ($period) {
            return $period->contains($row->createdAt);
        }));
        $before = array_values(array_filter($rows, static function (ReportRow $row) use ($previous) {
            return $previous->contains($row->createdAt);
        }));

        $carbon = self::carbonOnly($current);

        return [
            'range' => [
                'days' => $period->days(),
                'from' => $period->dayKey($period->from()),
                'to' => $period->dayKey($period->to()),
            ],
            'kpis' => self::compare(self::kpis($current), self::kpis($before)),
            'series' => self::series($current, $period),
            'outcomes' => self::outcomes($carbon),
            'funnel' => self::funnel($carbon),
            'time_to_pay' => self::timeToPay($carbon),
            'hours' => self::hours($carbon, $period),
            'attempts' => self::attempts($carbon),
            'attention' => self::attention($carbon, 20),
            'recent' => self::recent($carbon, 15),
        ];
    }

    /**
     * @param ReportRow[] $rows
     * @return array<string, float|int|null>
     */
    public static function kpis(array $rows): array
    {
        $carbon = self::carbonOnly($rows);
        $paid = array_filter($carbon, static function (ReportRow $row) {
            return $row->isPaid();
        });
        $sent = count(array_filter($carbon, static function (ReportRow $row) {
            return $row->wasSent();
        }));

        $revenue = self::sum($paid);
        $storeRevenue = self::sum(array_filter($rows, static function (ReportRow $row) {
            return $row->isPaid();
        }));
        $ttp = array_values(array_filter(array_map(static function (ReportRow $row) {
            return $row->timeToPay();
        }, $paid), 'is_int'));

        return [
            'revenue' => $revenue,
            'paid_count' => count($paid),
            'average' => count($paid) > 0 ? $revenue / count($paid) : null,
            'conversion' => $sent > 0 ? count($paid) / $sent : null,
            'share' => $storeRevenue > 0 ? $revenue / $storeRevenue : null,
            'median_time_to_pay' => self::median($ttp),
            'failed_count' => self::countState($carbon, ReportRow::FAILED),
            'refunded' => self::sum(array_filter($carbon, static function (ReportRow $row) {
                return $row->state === ReportRow::REFUNDED;
            })),
        ];
    }

    /**
     * Relative change against the previous period; null when it cannot be computed.
     */
    public static function change(?float $current, ?float $previous): ?float
    {
        if ($current === null || $previous === null || $previous == 0) {
            return null;
        }

        return ($current - $previous) / abs($previous);
    }

    /**
     * @param ReportRow[] $rows
     */
    public static function series(array $rows, Period $period): array
    {
        $keys = $period->dayKeys();
        $zero = array_fill_keys($keys, 0);
        $carbon = $other = $paid = $failed = $zero;

        foreach ($rows as $row) {
            $day = $period->dayKey($row->createdAt);
            if (!isset($zero[$day])) {
                continue;
            }
            if ($row->isPaid()) {
                if ($row->carbon) {
                    $carbon[$day] += $row->total;
                    $paid[$day]++;
                } else {
                    $other[$day] += $row->total;
                }
            } elseif ($row->carbon && $row->state === ReportRow::FAILED) {
                $failed[$day]++;
            }
        }

        return [
            'days' => $keys,
            'carbon' => array_values($carbon),
            'other' => array_values($other),
            'paid' => array_values($paid),
            'failed' => array_values($failed),
        ];
    }

    /**
     * @param ReportRow[] $carbon
     * @return array<string, int>
     */
    public static function outcomes(array $carbon): array
    {
        $counts = array_fill_keys(array_keys(self::OUTCOME_LABELS), 0);
        foreach ($carbon as $row) {
            $counts[$row->state] = ($counts[$row->state] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Chose Carbon at checkout → reached Carbon (a token was issued) → paid.
     *
     * @param ReportRow[] $carbon
     */
    public static function funnel(array $carbon): array
    {
        return [
            'chosen' => count($carbon),
            'sent' => count(array_filter($carbon, static function (ReportRow $row) {
                return $row->wasSent();
            })),
            'paid' => count(array_filter($carbon, static function (ReportRow $row) {
                return $row->isPaid();
            })),
        ];
    }

    /**
     * @param ReportRow[] $carbon
     * @return array<string, int> label => paid orders
     */
    public static function timeToPay(array $carbon): array
    {
        $counts = array_fill_keys(array_values(self::TTP_BUCKETS), 0);
        foreach ($carbon as $row) {
            $seconds = $row->timeToPay();
            if ($seconds === null) {
                continue;
            }
            foreach (self::TTP_BUCKETS as $limit => $label) {
                if ($seconds < $limit) {
                    $counts[$label]++;
                    break;
                }
            }
        }

        return $counts;
    }

    /**
     * Paid Carbon orders per hour of the day (0–23, site time).
     *
     * @param ReportRow[] $carbon
     * @return int[]
     */
    public static function hours(array $carbon, Period $period): array
    {
        $hours = array_fill(0, 24, 0);
        foreach ($carbon as $row) {
            if ($row->isPaid()) {
                $hours[$period->hour($row->createdAt)]++;
            }
        }

        return $hours;
    }

    /**
     * Paid Carbon orders by how many payment attempts (tokens) they took.
     *
     * @param ReportRow[] $carbon
     * @return array<string, int>
     */
    public static function attempts(array $carbon): array
    {
        $counts = ['1' => 0, '2' => 0, '3+' => 0];
        foreach ($carbon as $row) {
            if (!$row->isPaid()) {
                continue;
            }
            $key = $row->attempts >= 3 ? '3+' : ($row->attempts === 2 ? '2' : '1');
            $counts[$key]++;
        }

        return $counts;
    }

    /**
     * @param ReportRow[] $carbon
     * @return ReportRow[] Newest first.
     */
    public static function attention(array $carbon, int $limit): array
    {
        return array_slice(self::newestFirst(array_filter($carbon, static function (ReportRow $row) {
            return $row->needsAttention();
        })), 0, $limit);
    }

    /**
     * @param ReportRow[] $carbon
     * @return ReportRow[] Newest first.
     */
    public static function recent(array $carbon, int $limit): array
    {
        return array_slice(self::newestFirst($carbon), 0, $limit);
    }

    /**
     * @param int[] $values
     */
    public static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : (int) round(($values[$middle - 1] + $values[$middle]) / 2);
    }

    /**
     * @param array<string, float|int|null> $current
     * @param array<string, float|int|null> $previous
     */
    private static function compare(array $current, array $previous): array
    {
        $out = [];
        foreach ($current as $key => $value) {
            $before = $previous[$key] ?? null;
            $out[$key] = [
                'value' => $value,
                'previous' => $before,
                'change' => self::change($value === null ? null : (float) $value, $before === null ? null : (float) $before),
            ];
        }

        return $out;
    }

    /**
     * @param ReportRow[] $rows
     * @return ReportRow[]
     */
    private static function carbonOnly(array $rows): array
    {
        return array_values(array_filter($rows, static function (ReportRow $row) {
            return $row->carbon;
        }));
    }

    /**
     * @param ReportRow[] $rows
     */
    private static function sum(array $rows): float
    {
        $total = 0.0;
        foreach ($rows as $row) {
            $total += $row->total;
        }

        return $total;
    }

    /**
     * @param ReportRow[] $rows
     */
    private static function countState(array $rows, string $state): int
    {
        return count(array_filter($rows, static function (ReportRow $row) use ($state) {
            return $row->state === $state;
        }));
    }

    /**
     * @param ReportRow[] $rows
     * @return ReportRow[]
     */
    private static function newestFirst(array $rows): array
    {
        $rows = array_values($rows);
        usort($rows, static function (ReportRow $a, ReportRow $b) {
            return [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id];
        });

        return $rows;
    }
}
