<?php

namespace Carbon\Pay\Admin;

use Carbon\Pay\Plugin;
use Carbon\Pay\Report\ReportFormat;
use Carbon\Pay\Report\Reports;
use Carbon\Pay\Support\Format;
use Carbon\Pay\View\Template;

/**
 * «کربن در ۷ روز گذشته» on the WordPress dashboard.
 */
final class DashboardWidget
{
    public const ID = 'carbon_pay_dashboard';
    private const DAYS = 7;

    /** @var Reports */
    private $reports;

    public function __construct(Reports $reports)
    {
        $this->reports = $reports;
    }

    public function register(): void
    {
        add_action('wp_dashboard_setup', [$this, 'add']);
    }

    public function add(): void
    {
        if (current_user_can(ReportsPage::CAPABILITY)) {
            wp_add_dashboard_widget(self::ID, 'کربن در ۷ روز گذشته', [$this, 'render']);
        }
    }

    public function render(): void
    {
        Plugin::instance()->assets()->enqueueStyles();

        $data = $this->reports->data(self::DAYS);
        $kpis = $data['kpis'];
        $unit = ReportsPage::unit();

        $html = Template::render('admin/dashboard-widget', [
            'tiles' => array_values(array_filter(ReportFormat::tiles($kpis, $unit), static function (array $tile) {
                return in_array($tile['key'], ['revenue', 'paid_count', 'conversion'], true);
            })),
            'sparkline' => self::sparkline($data['series']['carbon'], 280, 48),
            'attention' => count($data['attention']),
            'report_url' => ReportsPage::url(self::DAYS),
            'attention_url' => ReportsPage::url(self::DAYS) . '#carbon-attention',
            'attention_label' => Format::persianDigits((string) count($data['attention'])),
        ]);
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the template.
    }

    /**
     * SVG polyline points for a small trend line; '' when there is nothing to draw.
     *
     * @param array<int, float|int> $values
     */
    public static function sparkline(array $values, int $width, int $height): string
    {
        $count = count($values);
        if ($count < 2) {
            return '';
        }
        $max = max($values);
        $min = min(0, min($values));
        $span = $max - $min ?: 1;
        $pad = 2;

        $points = [];
        foreach (array_values($values) as $i => $value) {
            $x = $pad + ($width - 2 * $pad) * $i / ($count - 1);
            $y = $height - $pad - ($height - 2 * $pad) * ($value - $min) / $span;
            $points[] = round($x, 1) . ',' . round($y, 1);
        }

        return implode(' ', $points);
    }
}
