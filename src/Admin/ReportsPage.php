<?php

namespace Carbon\Pay\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Carbon\Pay\Currency\Currencies;
use Carbon\Pay\Payment\Reconciler;
use Carbon\Pay\Plugin;
use Carbon\Pay\Report\CarbonReport;
use Carbon\Pay\Report\ApiHealth;
use Carbon\Pay\Report\Period;
use Carbon\Pay\Report\ReportFormat;
use Carbon\Pay\Report\ReportRow;
use Carbon\Pay\Report\Reports;
use Carbon\Pay\Settings;
use Carbon\Pay\Support\Format;
use Carbon\Pay\View\Template;
use WC_Order;

/**
 * WooCommerce › «گزارش کربن»: Carbon revenue, payment outcomes, API health, unpaid orders to
 * check with Carbon, and a CSV export.
 */
final class ReportsPage
{
    public const SLUG = 'carbon-pay-reports';
    public const CAPABILITY = 'view_woocommerce_reports';
    public const RECONCILE_ACTION = 'carbon_pay_reconcile';
    public const EXPORT_ACTION = 'carbon_pay_export';
    public const MAX_RECONCILE = 20;

    /** @var Reports */
    private $reports;

    /**
     * Screen hook from add_submenu_page(). Never hard-code it: WordPress builds it from the translated
     * WooCommerce menu title, so a Persian admin gets a different one.
     *
     * @var string
     */
    private $hook = '';

    public function __construct(Reports $reports)
    {
        $this->reports = $reports;
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenu'], 60);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
        add_action('wp_ajax_' . self::RECONCILE_ACTION, [$this, 'reconcile']);
        add_action('admin_post_' . self::EXPORT_ACTION, [$this, 'export']);
    }

    public static function url(int $days = Period::DEFAULT_RANGE): string
    {
        $args = ['page' => self::SLUG];
        if ($days !== Period::DEFAULT_RANGE) {
            $args['range'] = $days;
        }

        return add_query_arg($args, admin_url('admin.php'));
    }

    public function addMenu(): void
    {
        $this->hook = (string) add_submenu_page('woocommerce', 'گزارش کربن', 'گزارش کربن', self::CAPABILITY, self::SLUG, [$this, 'render']);
    }

    /**
     * @param string $hook
     */
    public function enqueue($hook): void
    {
        if ($this->hook === '' || $hook !== $this->hook) {
            return;
        }
        $assets = Plugin::instance()->assets();
        $assets->enqueueStyles();
        $assets->enqueueReports();
    }

    public function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('اجازه دسترسی به این صفحه را ندارید.', 403);
        }

        $days = self::requestedRange();
        $data = $this->reports->data($days);
        $health = $this->reports->health($days);
        $unit = self::unit();

        wp_add_inline_script('carbon-pay-reports', 'window.carbonPayReport = ' . wp_json_encode(self::chartData($data, $health, $unit)) . ';', 'before');

        $html = Template::render('admin/reports', [
            'days' => $days,
            'ranges' => array_map(static function (int $range) {
                return ['days' => $range, 'label' => self::rangeLabel($range), 'url' => self::url($range)];
            }, Period::RANGES),
            'tiles' => ReportFormat::tiles($data['kpis'], $unit),
            'failed_count' => (int) $data['kpis']['failed_count']['value'],
            'refunded' => (float) $data['kpis']['refunded']['value'],
            'unit' => $unit,
            'attention' => array_map([self::class, 'tableRow'], $data['attention']),
            'recent' => array_map([self::class, 'tableRow'], $data['recent']),
            'health' => $health,
            'health_kinds' => self::kindRows($health['kinds']),
            'can_reconcile' => current_user_can('manage_woocommerce'),
            'missing_merchant' => Settings::load()->merchantCode() === '',
            'settings_url' => SettingsPage::url(),
            'reconcile_nonce' => wp_create_nonce(self::RECONCILE_ACTION),
            'export_url' => wp_nonce_url(add_query_arg(['action' => self::EXPORT_ACTION, 'range' => $days], admin_url('admin-post.php')), self::EXPORT_ACTION),
            'generated_at' => Format::persianDigits(wp_date('H:i', (int) $data['generated_at'])),
        ]);
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the template.
    }

    /**
     * POST order ids → «بررسی با کربن» on each, at most MAX_RECONCILE per request.
     */
    public function reconcile(): void
    {
        check_ajax_referer(self::RECONCILE_ACTION);
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => 'اجازه این کار را ندارید.'], 403);
        }

        $reconciler = Plugin::instance()->reconciler();
        if ($reconciler === null) {
            wp_send_json_error(['message' => 'کد پذیرنده تنظیم نشده است.'], 400);
        }

        $ids = isset($_POST['orders']) ? (array) wp_unslash($_POST['orders']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint below.
        $ids = array_slice(array_unique(array_filter(array_map('absint', $ids))), 0, self::MAX_RECONCILE);

        $now = time();
        $results = [];
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            $result = $order instanceof WC_Order ? $reconciler->reconcile($order, $now) : Reconciler::SKIPPED;
            $results[] = ['id' => $id, 'result' => $result, 'message' => Reconciler::LABELS[$result]];
        }
        Reports::flush();

        wp_send_json_success(['results' => $results]);
    }

    public function export(): void
    {
        check_admin_referer(self::EXPORT_ACTION);
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('اجازه دسترسی به این صفحه را ندارید.', 403);
        }

        $days = self::requestedRange();
        $rows = $this->reports->exportRows($days);
        $currency = (string) get_woocommerce_currency();

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header(sprintf('Content-Disposition: attachment; filename="carbon-report-%s-%dd.csv"', wp_date('Y-m-d'), $days));

        echo "\xEF\xBB\xBF"; // UTF-8 BOM so Excel shows Persian text.
        $out = fopen('php://output', 'w');
        foreach (self::csvLines($rows, $currency, static function (int $ts) {
            return $ts > 0 ? wp_date('Y-m-d H:i:s', $ts) : '';
        }) as $line) {
            fputcsv($out, $line, ',', '"', ''); // PHP 8.4 requires the escape argument.
        }
        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /**
     * @param ReportRow[] $rows
     * @param callable(int): string $date
     * @return array<int, string[]>
     */
    public static function csvLines(array $rows, string $currency, callable $date): array
    {
        $lines = [['order', 'created_at', 'state', 'wc_status', 'total', 'currency', 'carbon_token', 'attempts', 'verified_at', 'seconds_to_pay']];
        foreach ($rows as $row) {
            $ttp = $row->timeToPay();
            $lines[] = array_map([ReportFormat::class, 'csvCell'], [
                $row->number,
                $date($row->createdAt),
                $row->state,
                $row->status,
                (string) $row->total,
                $currency,
                $row->token,
                (string) $row->attempts,
                $date($row->verifiedAt),
                $ttp === null ? '' : (string) $ttp,
            ]);
        }

        return $lines;
    }

    /**
     * Data for assets/js/reports.js.
     */
    public static function chartData(array $data, array $health, string $unit): array
    {
        $labels = CarbonReport::OUTCOME_LABELS;

        return [
            'unit' => $unit,
            'days' => $data['series']['days'],
            'revenue' => ['carbon' => $data['series']['carbon'], 'other' => $data['series']['other']],
            'daily' => ['paid' => $data['series']['paid'], 'failed' => $data['series']['failed']],
            'outcomes' => array_map(static function ($key) use ($data, $labels) {
                return ['key' => $key, 'label' => $labels[$key], 'value' => (int) $data['outcomes'][$key]];
            }, array_keys($labels)),
            'funnel' => [
                ['label' => 'کربن را انتخاب کردند', 'value' => $data['funnel']['chosen']],
                ['label' => 'به صفحه پرداخت کربن رفتند', 'value' => $data['funnel']['sent']],
                ['label' => 'پرداخت کردند', 'value' => $data['funnel']['paid']],
            ],
            'timeToPay' => self::pairs($data['time_to_pay']),
            'hours' => $data['hours'],
            'attempts' => self::pairs([
                'یک تلاش' => $data['attempts']['1'],
                'دو تلاش' => $data['attempts']['2'],
                'سه تلاش و بیشتر' => $data['attempts']['3+'],
            ]),
            'health' => ['calls' => $health['calls'], 'errors' => $health['errors']],
        ];
    }

    /**
     * @param array<string, int> $map
     * @return array<int, array{label: string, value: int}>
     */
    private static function pairs(array $map): array
    {
        $out = [];
        foreach ($map as $label => $value) {
            $out[] = ['label' => (string) $label, 'value' => (int) $value];
        }

        return $out;
    }

    /**
     * @param array<string, int> $kinds
     */
    private static function kindRows(array $kinds): array
    {
        $rows = [];
        foreach ($kinds as $kind => $count) {
            $rows[] = ['label' => ApiHealth::kindLabel((string) $kind), 'count' => Format::number($count)];
        }

        return $rows;
    }

    public static function tableRow(ReportRow $row): array
    {
        return [
            'id' => $row->id,
            'number' => Format::persianDigits($row->number),
            'url' => self::editUrl($row->id),
            'state' => $row->needsReview() ? 'review' : $row->state,
            'state_label' => $row->needsReview() ? CarbonReport::checkLabel($row->checkResult) : (CarbonReport::OUTCOME_LABELS[$row->state] ?? $row->state),
            'total' => Format::number($row->total),
            'created' => ReportFormat::dateTime($row->createdAt, wp_timezone()),
            'attempts' => Format::persianDigits((string) $row->attempts),
            'checked' => $row->checkedAt > 0 ? CarbonReport::checkLabel($row->checkResult) . ' · ' . ReportFormat::dateTime($row->checkedAt, wp_timezone()) : 'هنوز بررسی نشده',
            'token' => $row->token,
            'token_short' => Format::shortToken($row->token),
        ];
    }

    public static function unit(): string
    {
        $currency = (string) get_woocommerce_currency();
        $labels = (new Currencies())->addCurrencies([]);

        return $labels[$currency] ?? html_entity_decode((string) get_woocommerce_currency_symbol($currency));
    }

    public static function rangeLabel(int $days): string
    {
        return $days === 365 ? '۱۲ ماه' : Format::persianDigits((string) $days) . ' روز';
    }

    private static function requestedRange(): int
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only range selector.
        return Period::sanitizeRange(isset($_GET['range']) ? absint($_GET['range']) : Period::DEFAULT_RANGE);
    }

    private static function editUrl(int $id): string
    {
        if (class_exists(OrderUtil::class) && method_exists(OrderUtil::class, 'get_order_admin_edit_url')) {
            return OrderUtil::get_order_admin_edit_url($id);
        }

        return admin_url('post.php?post=' . $id . '&action=edit');
    }
}
