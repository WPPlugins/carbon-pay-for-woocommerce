<?php
/**
 * WooCommerce › «گزارش کربن» (Admin\ReportsPage). Charts are drawn by assets/js/reports.js into the
 * [data-cp-chart] boxes from window.carbonPayReport; everything else is rendered here.
 *
 * @var int    $days
 * @var array  $ranges          [{days, label, url}]
 * @var array  $tiles           ReportFormat::tiles()
 * @var int    $failed_count
 * @var float  $refunded
 * @var string $unit
 * @var array  $attention       ReportsPage::tableRow()[]
 * @var array  $recent          ReportsPage::tableRow()[]
 * @var array  $health          ApiHealth::summary() + connection
 * @var array  $health_kinds    [{label, count}]
 * @var bool   $can_reconcile
 * @var bool   $missing_merchant
 * @var string $settings_url
 * @var string $reconcile_nonce
 * @var string $export_url
 * @var string $generated_at
 */

use Carbon\Pay\Report\ReportFormat;
use Carbon\Pay\Support\Format;

defined('ABSPATH') || exit;

$carbon_pay_badges = [
    'paid' => ['success', 'ph-check-circle'],
    'pending' => ['warning', 'ph-clock'],
    'failed' => ['error', 'ph-warning-circle'],
    'review' => ['error', 'ph-warning-circle'],
    'cancelled' => ['neutral', 'ph-warning-circle'],
    'refunded' => ['brand', 'ph-arrow-u-up-left'],
];
$carbon_pay_badge = static function (array $row) use ($carbon_pay_badges) {
    $badge = $carbon_pay_badges[$row['state']] ?? $carbon_pay_badges['pending'];
    printf(
        '<span class="cp-badge cp-badge--%s"><i class="ph-fill %s" aria-hidden="true"></i>%s</span>',
        esc_attr($badge[0]),
        esc_attr($badge[1]),
        esc_html($row['state_label'])
    );
};
$carbon_pay_connection = $health['connection'];
?>
<div class="wrap">
<div class="carbon-pay cp-report" data-cp-report data-nonce="<?php echo esc_attr($reconcile_nonce); ?>" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">
    <header class="cp-report__head">
        <div class="cp-row">
            <span class="cp-tile cp-tile--ink"><span class="cp-mark" role="img" aria-label="کربن"></span></span>
            <span class="cp-row__text">
                <h1 class="cp-report__title">گزارش کربن</h1>
                <span class="cp-row__sub">فروش، پرداخت‌ها و وضعیت اتصال درگاه کربن · به‌روز شده در <?php echo esc_html($generated_at); ?></span>
            </span>
        </div>
        <div class="cp-report__tools">
            <nav class="cp-segmented" aria-label="بازه گزارش">
                <?php foreach ($ranges as $carbon_pay_range) : ?>
                    <a href="<?php echo esc_url($carbon_pay_range['url']); ?>" class="cp-segmented__item<?php echo $carbon_pay_range['days'] === $days ? ' is-active' : ''; ?>"<?php echo $carbon_pay_range['days'] === $days ? ' aria-current="page"' : ''; ?>><?php echo esc_html($carbon_pay_range['label']); ?></a>
                <?php endforeach; ?>
            </nav>
            <a class="cp-btn cp-btn--outline cp-btn--sm" href="<?php echo esc_url($export_url); ?>"><i class="ph ph-download-simple" aria-hidden="true"></i>خروجی CSV</a>
        </div>
    </header>
    <hr class="wp-header-end">

    <?php if ($missing_merchant) : ?>
        <div class="cp-alert cp-alert--warning"><i class="ph-fill ph-warning" aria-hidden="true"></i><div class="cp-alert__body"><span class="cp-alert__text">کد پذیرنده تنظیم نشده است؛ پرداخت با کربن و «بررسی با کربن» کار نمی‌کنند. <a class="cp-link" href="<?php echo esc_url($settings_url); ?>">تنظیمات کربن</a></span></div></div>
    <?php endif; ?>

    <section class="cp-kpis" aria-label="شاخص‌ها">
        <?php foreach ($tiles as $carbon_pay_tile) : ?>
            <div class="cp-kpi">
                <span class="cp-kpi__label"><i class="ph <?php echo esc_attr($carbon_pay_tile['icon']); ?>" aria-hidden="true"></i><?php echo esc_html($carbon_pay_tile['label']); ?></span>
                <span class="cp-kpi__value"><?php echo esc_html($carbon_pay_tile['value']); ?><?php if ($carbon_pay_tile['unit'] !== '') : ?> <span class="cp-kpi__unit"><?php echo esc_html($carbon_pay_tile['unit']); ?></span><?php endif; ?></span>
                <span class="cp-kpi__change cp-kpi__change--<?php echo esc_attr($carbon_pay_tile['change']['tone']); ?>"><?php echo esc_html($carbon_pay_tile['change']['text']); ?></span>
            </div>
        <?php endforeach; ?>
    </section>
    <p class="cp-muted cp-report__note">مقایسه با <?php echo esc_html(Format::persianDigits((string) $days)); ?> روز قبل از آن. پرداخت‌های ناموفق: <?php echo esc_html(Format::number($failed_count)); ?> · بازپرداخت‌شده: <?php echo esc_html(Format::money($refunded, $unit)); ?></p>

    <section class="cp-card cp-card--wide">
        <h2 class="cp-card__title">فروش روزانه</h2>
        <p class="cp-card__sub">سفارش‌های پرداخت‌شده بر اساس روز ثبت، به <?php echo esc_html($unit); ?></p>
        <div class="cp-chart" data-cp-chart="revenue" role="img" aria-label="نمودار فروش روزانه کربن و سایر روش‌ها"></div>
    </section>

    <div class="cp-grid">
        <section class="cp-card">
            <h2 class="cp-card__title">نتیجه پرداخت‌ها</h2>
            <p class="cp-card__sub">سفارش‌هایی که با کربن ثبت شدند</p>
            <div class="cp-chart" data-cp-chart="outcomes" role="img" aria-label="نمودار نتیجه پرداخت‌ها"></div>
        </section>
        <section class="cp-card">
            <h2 class="cp-card__title">قیف پرداخت</h2>
            <p class="cp-card__sub">از انتخاب کربن تا پرداخت موفق</p>
            <div class="cp-chart" data-cp-chart="funnel" role="img" aria-label="قیف پرداخت"></div>
        </section>
        <section class="cp-card">
            <h2 class="cp-card__title">پرداخت موفق و ناموفق در روز</h2>
            <p class="cp-card__sub">تعداد سفارش</p>
            <div class="cp-chart" data-cp-chart="daily" role="img" aria-label="پرداخت موفق و ناموفق روزانه"></div>
        </section>
        <section class="cp-card">
            <h2 class="cp-card__title">زمان پرداخت</h2>
            <p class="cp-card__sub">از رفتن به کربن تا تایید پرداخت</p>
            <div class="cp-chart" data-cp-chart="timeToPay" role="img" aria-label="توزیع زمان پرداخت"></div>
        </section>
        <section class="cp-card">
            <h2 class="cp-card__title">ساعت‌های خرید</h2>
            <p class="cp-card__sub">پرداخت‌های موفق در هر ساعت روز</p>
            <div class="cp-chart" data-cp-chart="hours" role="img" aria-label="پرداخت‌های موفق بر اساس ساعت"></div>
        </section>
        <section class="cp-card">
            <h2 class="cp-card__title">تلاش تا پرداخت</h2>
            <p class="cp-card__sub">چند بار خریدار به کربن رفت تا پرداخت کرد</p>
            <div class="cp-chart" data-cp-chart="attempts" role="img" aria-label="تعداد تلاش تا پرداخت"></div>
        </section>
    </div>

    <section class="cp-card cp-card--wide" id="carbon-attention">
        <div class="cp-card__head">
            <div>
                <h2 class="cp-card__title">نیازمند بررسی</h2>
                <p class="cp-card__sub">سفارش‌هایی که به کربن رفتند ولی پرداخت‌شده ثبت نشدند. اگر بازگشت از کربن به فروشگاه نرسیده باشد، «بررسی با کربن» پرداخت را پیدا و سفارش را تکمیل می‌کند. «مغایرت مبلغ» یعنی پرداخت انجام شده ولی مبلغ آن با سفارش یکی نیست؛ سفارش را باز کنید و تصمیم بگیرید. افزونه سفارش‌های تازه را هر ۵ دقیقه خودکار بررسی می‌کند.</p>
            </div>
            <?php if ($can_reconcile && $attention !== [] && !$missing_merchant) : ?>
                <button type="button" class="cp-btn cp-btn--secondary cp-btn--sm" data-cp-reconcile-all><i class="ph ph-arrows-clockwise" aria-hidden="true"></i>بررسی همه</button>
            <?php endif; ?>
        </div>
        <?php if ($attention === []) : ?>
            <div class="cp-empty"><i class="ph-fill ph-check-circle" aria-hidden="true"></i>سفارشی برای بررسی نیست.</div>
        <?php else : ?>
            <div class="cp-table-wrap">
                <table class="cp-table">
                    <thead><tr><th>سفارش</th><th>تاریخ</th><th>مبلغ (<?php echo esc_html($unit); ?>)</th><th>تلاش</th><th>آخرین استعلام</th><th>وضعیت</th><th><span class="cp-visually-hidden">بررسی</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($attention as $carbon_pay_row) : ?>
                        <tr data-cp-order="<?php echo esc_attr((string) $carbon_pay_row['id']); ?>">
                            <td><a class="cp-link" href="<?php echo esc_url($carbon_pay_row['url']); ?>">#<?php echo esc_html($carbon_pay_row['number']); ?></a></td>
                            <td><?php echo esc_html($carbon_pay_row['created']); ?></td>
                            <td class="cp-num"><?php echo esc_html($carbon_pay_row['total']); ?></td>
                            <td><?php echo esc_html($carbon_pay_row['attempts']); ?></td>
                            <td><?php echo esc_html($carbon_pay_row['checked']); ?></td>
                            <td data-cp-state><?php $carbon_pay_badge($carbon_pay_row); ?></td>
                            <td class="cp-table__action">
                                <?php if ($can_reconcile && !$missing_merchant && $carbon_pay_row['state'] !== 'review') : ?>
                                    <button type="button" class="cp-btn cp-btn--ghost cp-btn--sm" data-cp-reconcile><i class="ph ph-arrows-clockwise" aria-hidden="true"></i>بررسی با کربن</button>
                                <?php endif; ?>
                                <span class="cp-table__result" aria-live="polite"></span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <div class="cp-grid cp-grid--2">
        <section class="cp-card">
            <h2 class="cp-card__title">وضعیت اتصال به کربن</h2>
            <p class="cp-card__sub">درخواست‌های این فروشگاه به API کربن</p>
            <?php if (is_array($carbon_pay_connection)) : ?>
                <div class="cp-alert cp-alert--<?php echo esc_attr($carbon_pay_connection['status']); ?>"><i class="ph-fill <?php echo $carbon_pay_connection['status'] === 'success' ? 'ph-check-circle' : 'ph-warning-circle'; ?>" aria-hidden="true"></i><div class="cp-alert__body"><span class="cp-alert__title"><?php echo esc_html($carbon_pay_connection['title']); ?></span><span class="cp-alert__text">آخرین «بررسی اتصال»<?php echo (int) $carbon_pay_connection['checked_at'] > 0 ? '، ' . esc_html(ReportFormat::dateTime((int) $carbon_pay_connection['checked_at'], wp_timezone())) : ''; ?> · <a class="cp-link" href="<?php echo esc_url($settings_url); ?>">بررسی دوباره</a></span></div></div>
            <?php endif; ?>
            <dl class="cp-stats">
                <div><dt>درخواست‌ها</dt><dd><?php echo esc_html(Format::number($health['total_calls'])); ?></dd></div>
                <div><dt>نرخ خطا</dt><dd><?php echo esc_html(ReportFormat::percent($health['error_rate'], 1)); ?></dd></div>
                <div><dt>میانگین زمان پاسخ</dt><dd><?php echo $health['average_ms'] === null ? '—' : esc_html(Format::number($health['average_ms']) . ' میلی‌ثانیه'); ?></dd></div>
            </dl>
            <div class="cp-chart cp-chart--short" data-cp-chart="health" role="img" aria-label="درخواست‌ها و خطاهای روزانه API کربن"></div>
        </section>
        <section class="cp-card">
            <h2 class="cp-card__title">خطاهای API</h2>
            <p class="cp-card__sub">جزئیات در ووکامرس › وضعیت › گزارش‌ها، منبع <span dir="ltr">carbon-pay</span></p>
            <?php if ($health_kinds === []) : ?>
                <div class="cp-empty"><i class="ph-fill ph-check-circle" aria-hidden="true"></i>در این بازه خطایی ثبت نشده است.</div>
            <?php else : ?>
                <table class="cp-table">
                    <thead><tr><th>نوع خطا</th><th>تعداد</th></tr></thead>
                    <tbody>
                    <?php foreach ($health_kinds as $carbon_pay_kind) : ?>
                        <tr><td><?php echo esc_html($carbon_pay_kind['label']); ?></td><td class="cp-num"><?php echo esc_html($carbon_pay_kind['count']); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    </div>

    <section class="cp-card cp-card--wide">
        <h2 class="cp-card__title">آخرین سفارش‌های کربن</h2>
        <?php if ($recent === []) : ?>
            <div class="cp-empty"><i class="ph ph-wallet" aria-hidden="true"></i>در این بازه سفارشی با کربن ثبت نشده است.</div>
        <?php else : ?>
            <div class="cp-table-wrap">
                <table class="cp-table">
                    <thead><tr><th>سفارش</th><th>تاریخ</th><th>مبلغ (<?php echo esc_html($unit); ?>)</th><th>شناسه پرداخت</th><th>وضعیت</th></tr></thead>
                    <tbody>
                    <?php foreach ($recent as $carbon_pay_row) : ?>
                        <tr>
                            <td><a class="cp-link" href="<?php echo esc_url($carbon_pay_row['url']); ?>">#<?php echo esc_html($carbon_pay_row['number']); ?></a></td>
                            <td><?php echo esc_html($carbon_pay_row['created']); ?></td>
                            <td class="cp-num"><?php echo esc_html($carbon_pay_row['total']); ?></td>
                            <td><span class="cp-mono" dir="ltr" title="<?php echo esc_attr($carbon_pay_row['token']); ?>"><?php echo esc_html($carbon_pay_row['token_short'] !== '' ? $carbon_pay_row['token_short'] : '—'); ?></span></td>
                            <td><?php $carbon_pay_badge($carbon_pay_row); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
</div>
