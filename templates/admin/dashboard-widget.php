<?php
/**
 * «کربن در ۷ روز گذشته» dashboard widget (Admin\DashboardWidget).
 *
 * @var array  $tiles           ReportFormat::tiles() subset
 * @var string $sparkline       SVG polyline points, '' for none
 * @var int    $attention
 * @var string $attention_label
 * @var string $report_url
 * @var string $attention_url
 */
defined('ABSPATH') || exit;
?>
<div class="carbon-pay cp-widget">
    <div class="cp-widget__tiles">
        <?php foreach ($tiles as $carbon_pay_tile) : ?>
            <div class="cp-kpi cp-kpi--sm">
                <span class="cp-kpi__label"><?php echo esc_html($carbon_pay_tile['label']); ?></span>
                <span class="cp-kpi__value"><?php echo esc_html($carbon_pay_tile['value']); ?><?php if ($carbon_pay_tile['unit'] !== '') : ?> <span class="cp-kpi__unit"><?php echo esc_html($carbon_pay_tile['unit']); ?></span><?php endif; ?></span>
                <span class="cp-kpi__change cp-kpi__change--<?php echo esc_attr($carbon_pay_tile['change']['tone']); ?>"><?php echo esc_html($carbon_pay_tile['change']['text']); ?></span>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if ($sparkline !== '') : ?>
        <svg class="cp-spark" viewBox="0 0 280 48" preserveAspectRatio="none" role="img" aria-label="روند فروش روزانه کربن"><polyline points="<?php echo esc_attr($sparkline); ?>" fill="none" vector-effect="non-scaling-stroke"/></svg>
    <?php endif; ?>
    <?php if ($attention > 0) : ?>
        <div class="cp-alert cp-alert--warning"><i class="ph-fill ph-warning" aria-hidden="true"></i><div class="cp-alert__body"><span class="cp-alert__text"><?php echo esc_html($attention_label); ?> سفارش به کربن رفته ولی پرداخت‌شده ثبت نشده است. <a class="cp-link" href="<?php echo esc_url($attention_url); ?>">بررسی با کربن</a></span></div></div>
    <?php endif; ?>
    <a class="cp-link" href="<?php echo esc_url($report_url); ?>">گزارش کامل کربن</a>
</div>
