<?php

namespace Carbon\Pay\Report;

use Carbon\Pay\Admin\ConnectionCheck;

/**
 * Daily counters of the plugin's calls to the Carbon API: calls, failures by error kind, total latency.
 * Kept in one non-autoloaded option, trimmed to KEEP_DAYS. No request data is stored.
 */
final class ApiHealth
{
    public const OPTION = 'carbon_pay_api_health';
    public const KEEP_DAYS = 400;

    public function register(): void
    {
        add_action('carbon_pay_api_request', [$this, 'onRequest'], 10, 4);
    }

    /**
     * @param string      $path
     * @param string|null $errorKind Null on success.
     * @param int         $ms
     * @param string      $token     Payment token of a verify call ('' otherwise).
     */
    public function onRequest($path, $errorKind, $ms, $token = ''): void
    {
        // «بررسی اتصال» verifies a made-up token on purpose; its expected "unknown token" is not a failure.
        if ($token === ConnectionCheck::PROBE_TOKEN) {
            return;
        }
        $log = get_option(self::OPTION, []);
        $log = self::record(is_array($log) ? $log : [], wp_date('Y-m-d'), $errorKind === null ? null : (string) $errorKind, (int) $ms);
        update_option(self::OPTION, $log, false);
    }

    /**
     * @param array<string, array> $log
     * @return array<string, array>
     */
    public static function record(array $log, string $day, ?string $errorKind, int $ms): array
    {
        $entry = $log[$day] ?? [];
        $entry = [
            'calls' => (int) ($entry['calls'] ?? 0) + 1,
            'errors' => (int) ($entry['errors'] ?? 0) + ($errorKind === null ? 0 : 1),
            'ms' => (int) ($entry['ms'] ?? 0) + max(0, $ms),
            'kinds' => is_array($entry['kinds'] ?? null) ? $entry['kinds'] : [],
        ];
        if ($errorKind !== null) {
            $entry['kinds'][$errorKind] = (int) ($entry['kinds'][$errorKind] ?? 0) + 1;
        }
        $log[$day] = $entry;

        ksort($log);

        return array_slice($log, -self::KEEP_DAYS, null, true);
    }

    /**
     * @param array<string, array> $log
     */
    public static function summary(array $log, Period $period): array
    {
        $calls = $errors = [];
        $totalCalls = $totalErrors = $totalMs = 0;
        $kinds = [];

        foreach ($period->dayKeys() as $day) {
            $entry = isset($log[$day]) && is_array($log[$day]) ? $log[$day] : [];
            $dayCalls = (int) ($entry['calls'] ?? 0);
            $dayErrors = (int) ($entry['errors'] ?? 0);
            $calls[] = $dayCalls;
            $errors[] = $dayErrors;
            $totalCalls += $dayCalls;
            $totalErrors += $dayErrors;
            $totalMs += (int) ($entry['ms'] ?? 0);
            foreach ((array) ($entry['kinds'] ?? []) as $kind => $count) {
                $kinds[$kind] = ($kinds[$kind] ?? 0) + (int) $count;
            }
        }
        arsort($kinds);

        return [
            'calls' => $calls,
            'errors' => $errors,
            'total_calls' => $totalCalls,
            'total_errors' => $totalErrors,
            'error_rate' => $totalCalls > 0 ? $totalErrors / $totalCalls : null,
            'average_ms' => $totalCalls > 0 ? (int) round($totalMs / $totalCalls) : null,
            'kinds' => $kinds,
        ];
    }

    /**
     * Persian description of an Api\ApiException kind.
     */
    public static function kindLabel(string $kind): string
    {
        $labels = [
            'network' => 'قطع ارتباط با کربن',
            'merchant' => 'کد پذیرنده نامعتبر',
            'ip' => 'IP سرور ثبت نشده',
            'gateway_inactive' => 'درگاه غیرفعال',
            'not_allowed' => 'درخواست مجاز نبود',
            'rate_limited' => 'درخواست‌های زیاد',
            'validation' => 'خطای اطلاعات خریدار',
            'token' => 'شناسه پرداخت ناشناخته',
            'invalid_status' => 'وضعیت پرداخت نامعتبر',
            'amount_mismatch' => 'مغایرت مبلغ',
            'server' => 'خطای سرور کربن',
            'malformed' => 'پاسخ نامعتبر',
        ];

        return $labels[$kind] ?? $kind;
    }
}
