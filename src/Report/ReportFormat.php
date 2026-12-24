<?php

namespace Carbon\Pay\Report;

use Carbon\Pay\Support\Format;

/**
 * Persian display of report numbers: KPI tiles, changes, durations, CSV cells.
 */
final class ReportFormat
{
    /** KPIs where a rise is bad news. */
    private const LOWER_IS_BETTER = ['failed_count', 'refunded', 'median_time_to_pay'];

    public static function percent(?float $ratio, int $decimals = 0): string
    {
        if ($ratio === null) {
            return '—';
        }
        $text = number_format($ratio * 100, $decimals, '٫', '٬');

        return Format::persianDigits($text) . '٪';
    }

    /**
     * «۲ دقیقه و ۱۵ ثانیه»
     */
    public static function duration(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }
        if ($seconds < 60) {
            return Format::persianDigits((string) $seconds) . ' ثانیه';
        }
        $minutes = intdiv($seconds, 60);
        $rest = $seconds % 60;

        return Format::persianDigits((string) $minutes) . ' دقیقه' . ($rest > 0 ? ' و ' . Format::persianDigits((string) $rest) . ' ثانیه' : '');
    }

    /**
     * @return array{text: string, tone: string} tone: up|down|flat|none — "up" is always good news.
     */
    public static function change(string $kpi, ?float $change): array
    {
        if ($change === null) {
            return ['text' => 'بدون داده برای مقایسه', 'tone' => 'none'];
        }
        if (abs($change) < 0.005) {
            return ['text' => 'بدون تغییر', 'tone' => 'flat'];
        }
        $good = ($change > 0) !== in_array($kpi, self::LOWER_IS_BETTER, true);
        $arrow = $change > 0 ? '▲' : '▼';

        return [
            'text' => $arrow . ' ' . self::percent(abs($change)),
            'tone' => $good ? 'up' : 'down',
        ];
    }

    /**
     * KPI tiles in display order.
     *
     * @param array<string, array{value: float|int|null, previous: float|int|null, change: float|null}> $kpis
     * @return array<int, array{key: string, label: string, value: string, unit: string, change: array, icon: string}>
     */
    public static function tiles(array $kpis, string $unit): array
    {
        $defs = [
            'revenue' => ['درآمد کربن', 'ph-coins'],
            'paid_count' => ['پرداخت موفق', 'ph-check-circle'],
            'conversion' => ['نرخ موفقیت پرداخت', 'ph-shield-check'],
            'average' => ['میانگین سفارش', 'ph-wallet'],
            'share' => ['سهم کربن از فروش', 'ph-hand-coins'],
            'median_time_to_pay' => ['میانه زمان پرداخت', 'ph-timer'],
        ];

        $tiles = [];
        foreach ($defs as $key => [$label, $icon]) {
            $kpi = $kpis[$key] ?? ['value' => null, 'change' => null];
            $value = $kpi['value'];
            switch ($key) {
                case 'revenue':
                case 'average':
                    [$text, $tileUnit] = [$value === null ? '—' : Format::number($value), $value === null ? '' : $unit];
                    break;
                case 'paid_count':
                    [$text, $tileUnit] = [Format::number((int) $value), 'سفارش'];
                    break;
                case 'conversion':
                case 'share':
                    [$text, $tileUnit] = [self::percent($value === null ? null : (float) $value), ''];
                    break;
                default:
                    [$text, $tileUnit] = [self::duration($value === null ? null : (int) $value), ''];
            }
            $tiles[] = [
                'key' => $key,
                'label' => $label,
                'value' => $text,
                'unit' => $tileUnit,
                'change' => self::change($key, $kpi['change'] ?? null),
                'icon' => $icon,
            ];
        }

        return $tiles;
    }

    /**
     * «۱۴۰۵/۰۸/۱۰ ۱۴:۰۵» in the Persian calendar, like the charts. Without the intl extension, the
     * Gregorian date WordPress gives (as the order metabox shows).
     */
    public static function dateTime(int $timestamp, \DateTimeZone $tz): string
    {
        if ($timestamp <= 0) {
            return '';
        }
        if (class_exists(\IntlDateFormatter::class)) {
            $formatter = new \IntlDateFormatter('fa_IR@calendar=persian', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $tz, \IntlDateFormatter::TRADITIONAL, 'yyyy/MM/dd HH:mm');
            $text = $formatter->format($timestamp);
            if (is_string($text) && $text !== '') {
                return Format::persianDigits($text);
            }
        }

        return Format::persianDigits((new \DateTimeImmutable('@' . $timestamp))->setTimezone($tz)->format('Y/m/d H:i'));
    }

    /**
     * Neutralises spreadsheet formulas (CSV injection).
     *
     * @param mixed $value
     */
    public static function csvCell($value): string
    {
        $text = (string) $value;

        return $text !== '' && strpos('=+-@' . "\t\r", $text[0]) !== false ? "'" . $text : $text;
    }
}
