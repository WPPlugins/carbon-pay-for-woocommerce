/**
 * WooCommerce › «گزارش کربن» (Admin\ReportsPage): dependency-free SVG charts drawn from
 * window.carbonPayReport, and «بررسی با کربن» (Payment\Reconciler over admin-ajax).
 *
 * Charts read left to right (time flows like the axis of every Persian banking app); labels are Persian.
 */
(function (root, factory) {
    var api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    } else if (root.document) {
        api.init(root);
    }
})(typeof self !== 'undefined' ? self : this, function () {
    var SVG = 'http://www.w3.org/2000/svg';
    var COLORS = {
        carbon: '#f25623',
        other: '#94a3b8',
        paid: '#16a34a',
        failed: '#dc2626',
        pending: '#d97706',
        cancelled: '#9ca3af',
        refunded: '#7c3aed',
        calls: '#cbd5e1',
        errors: '#dc2626'
    };
    var DIGITS = '۰۱۲۳۴۵۶۷۸۹';

    // ---------- pure helpers (tested in tests/js/reports.test.mjs) ----------

    function faDigits(value) {
        return String(value).replace(/[0-9]/g, function (d) { return DIGITS[d]; });
    }

    /** «۱۲٬۳۴۵» */
    function faNumber(value) {
        var rounded = Math.round(Number(value) || 0);
        var text = String(Math.abs(rounded)).replace(/\B(?=(\d{3})+(?!\d))/g, '٬');
        return (rounded < 0 ? '-' : '') + faDigits(text);
    }

    /** Short axis labels: «۲۱ میلیون», «۱٫۵ میلیارد». */
    function faCompact(value) {
        var n = Number(value) || 0;
        var abs = Math.abs(n);
        var units = [[1e12, 'هزار میلیارد'], [1e9, 'میلیارد'], [1e6, 'میلیون'], [1e3, 'هزار']];
        for (var i = 0; i < units.length; i++) {
            if (abs >= units[i][0]) {
                var scaled = n / units[i][0];
                var text = (Math.round(scaled * 10) / 10).toString().replace('.', '٫');
                return faDigits(text) + ' ' + units[i][1];
            }
        }
        return faNumber(n);
    }

    /** A round maximum and evenly spaced ticks from 0 to it. */
    function niceScale(max, count) {
        count = count || 4;
        if (!(max > 0)) {
            return { max: count, ticks: range(count + 1) };
        }
        var rough = max / count;
        var magnitude = Math.pow(10, Math.floor(Math.log(rough) / Math.LN10));
        var steps = [1, 2, 2.5, 5, 10];
        var step = magnitude;
        for (var i = 0; i < steps.length; i++) {
            if (steps[i] * magnitude >= rough) {
                step = steps[i] * magnitude;
                break;
            }
        }
        if (max < count && step < 1) {
            step = 1; // whole counts only
        }
        var top = Math.ceil(max / step) * step;
        var ticks = [];
        for (var v = 0; v <= top + step / 2; v += step) {
            ticks.push(Math.round(v * 1e6) / 1e6);
        }
        return { max: top, ticks: ticks };
    }

    function range(n) {
        var out = [];
        for (var i = 0; i < n; i++) out.push(i);
        return out;
    }

    /** Indexes of at most `max` evenly spread labels, always including the last one. */
    function labelIndexes(length, max) {
        if (length <= max) return range(length);
        var step = Math.ceil(length / max);
        var out = [];
        for (var i = length - 1; i >= 0; i -= step) out.unshift(i);
        return out;
    }

    /** «۱۲ آبان» from "2026-11-03" (Persian calendar where Intl supports it). */
    function formatDay(key, long) {
        var date = new Date(key + 'T12:00:00Z');
        try {
            return new Intl.DateTimeFormat('fa-IR', long
                ? { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }
                : { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(date);
        } catch (e) {
            return faDigits(key);
        }
    }

    /** SVG path of a donut segment between two angles (radians, 0 = top, clockwise). */
    function arcPath(cx, cy, r, inner, start, end) {
        if (end - start >= Math.PI * 2 - 1e-9) {
            end = start + Math.PI * 2 - 1e-4; // a full circle cannot be one arc
        }
        var large = end - start > Math.PI ? 1 : 0;
        var p = function (radius, angle) {
            return [cx + radius * Math.sin(angle), cy - radius * Math.cos(angle)].map(function (n) {
                return Math.round(n * 100) / 100;
            }).join(' ');
        };
        return 'M ' + p(r, start) + ' A ' + r + ' ' + r + ' 0 ' + large + ' 1 ' + p(r, end) +
            ' L ' + p(inner, end) + ' A ' + inner + ' ' + inner + ' 0 ' + large + ' 0 ' + p(inner, start) + ' Z';
    }

    /** Share of each value in the sum, 0 when the sum is 0. */
    function shares(values) {
        var total = values.reduce(function (a, b) { return a + b; }, 0);
        return values.map(function (v) { return total > 0 ? v / total : 0; });
    }

    function percent(ratio) {
        return faDigits(String(Math.round(ratio * 100))) + '٪';
    }

    // ---------- DOM ----------

    function el(doc, name, attrs, text) {
        var node = doc.createElementNS(SVG, name);
        Object.keys(attrs || {}).forEach(function (k) { node.setAttribute(k, attrs[k]); });
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function html(doc, tag, className, text) {
        var node = doc.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function empty(doc, box, message) {
        box.textContent = '';
        box.appendChild(html(doc, 'div', 'cp-chart__empty', message || 'در این بازه داده‌ای نیست.'));
    }

    function legend(doc, items) {
        var list = html(doc, 'ul', 'cp-legend');
        items.forEach(function (item) {
            var li = html(doc, 'li');
            var swatch = html(doc, 'span', 'cp-legend__swatch');
            swatch.style.background = item.color;
            li.appendChild(swatch);
            li.appendChild(doc.createTextNode(item.label));
            if (item.value !== undefined) {
                li.appendChild(html(doc, 'span', 'cp-legend__value', item.value));
            }
            list.appendChild(li);
        });
        return list;
    }

    function tooltip(doc, box) {
        var tip = html(doc, 'div', 'cp-tooltip');
        tip.hidden = true;
        tip.setAttribute('role', 'status');
        box.appendChild(tip);
        return {
            show: function (x, y, title, rows) {
                tip.textContent = '';
                tip.appendChild(html(doc, 'div', 'cp-tooltip__title', title));
                rows.forEach(function (row) {
                    var line = html(doc, 'div', 'cp-tooltip__row');
                    var swatch = html(doc, 'span', 'cp-legend__swatch');
                    swatch.style.background = row.color;
                    line.appendChild(swatch);
                    line.appendChild(doc.createTextNode(row.label));
                    line.appendChild(html(doc, 'b', '', row.value));
                    tip.appendChild(line);
                });
                tip.style.left = x + 'px';
                tip.style.top = y + 'px';
                tip.hidden = false;
            },
            hide: function () { tip.hidden = true; }
        };
    }

    /**
     * Time series or category chart: `series` drawn as lines/areas or (stacked) bars over shared x labels.
     * opts: { labels, series: [{label, color, values, type: 'area'|'line'|'bar'}], format, stacked, height, tipTitle }
     */
    function xyChart(doc, box, opts) {
        var series = opts.series;
        var n = opts.labels.length;
        var hasData = series.some(function (s) { return s.values.some(function (v) { return v > 0; }); });
        box.textContent = '';
        if (!n || !hasData) {
            empty(doc, box, opts.emptyText);
            return;
        }
        if (opts.legend !== false && series.length > 1) {
            box.appendChild(legend(doc, series));
        }

        var width = Math.max(280, box.clientWidth || 600);
        var height = opts.height || 220;
        var pad = { top: 10, right: 12, bottom: 26, left: 64 };
        var plotW = width - pad.left - pad.right;
        var plotH = height - pad.top - pad.bottom;
        var bars = series.filter(function (s) { return s.type === 'bar'; });
        var maxValue = 0;
        for (var i = 0; i < n; i++) {
            var stack = 0;
            series.forEach(function (s) {
                var v = s.values[i] || 0;
                if (s.type === 'bar' && opts.stacked) stack += v; else maxValue = Math.max(maxValue, v);
            });
            maxValue = Math.max(maxValue, stack);
        }
        var scale = niceScale(maxValue, 4);
        var y = function (v) { return pad.top + plotH - (v / scale.max) * plotH; };
        var band = plotW / n;
        var x = function (idx) { return pad.left + band * idx + band / 2; };
        var format = opts.format || faNumber;

        var svg = el(doc, 'svg', { viewBox: '0 0 ' + width + ' ' + height, width: width, height: height, direction: 'ltr' });
        scale.ticks.forEach(function (t) {
            svg.appendChild(el(doc, 'line', { x1: pad.left, x2: width - pad.right, y1: y(t), y2: y(t), 'class': t === 0 ? 'cp-chart__base' : 'cp-chart__grid' }));
            // Chart text is RTL (CSS), so `start` is the right edge: labels end 8px left of the plot.
            svg.appendChild(el(doc, 'text', { x: pad.left - 8, y: y(t) + 3, 'text-anchor': 'start', 'class': 'cp-chart__axis' }, opts.axisFormat ? opts.axisFormat(t) : faCompact(t)));
        });
        labelIndexes(n, opts.maxLabels || Math.max(2, Math.floor(plotW / 70))).forEach(function (idx) {
            svg.appendChild(el(doc, 'text', { x: x(idx), y: height - 8, 'text-anchor': 'middle', 'class': 'cp-chart__axis' }, opts.labelFormat ? opts.labelFormat(opts.labels[idx]) : opts.labels[idx]));
        });

        // Bars (grouped, or stacked when opts.stacked).
        var barW = Math.max(2, Math.min(36, band * 0.7 / (opts.stacked ? 1 : Math.max(1, bars.length))));
        for (var b = 0; b < n; b++) {
            var base = 0;
            bars.forEach(function (s, k) {
                var v = s.values[b] || 0;
                if (v <= 0) return;
                var bx = opts.stacked ? x(b) - barW / 2 : x(b) - (barW * bars.length) / 2 + barW * k;
                var top = y(base + v);
                svg.appendChild(el(doc, 'rect', { x: bx, y: top, width: barW, height: Math.max(1, y(base) - top), rx: Math.min(3, barW / 3), fill: s.color }));
                if (opts.stacked) base += v;
            });
        }

        // Lines and areas.
        series.forEach(function (s) {
            if (s.type !== 'area' && s.type !== 'line') return;
            var points = s.values.map(function (v, idx) { return x(idx) + ',' + y(v || 0); });
            if (s.type === 'area') {
                svg.appendChild(el(doc, 'polygon', {
                    points: x(0) + ',' + y(0) + ' ' + points.join(' ') + ' ' + x(n - 1) + ',' + y(0),
                    fill: s.color, 'fill-opacity': 0.12
                }));
            }
            svg.appendChild(el(doc, 'polyline', {
                points: points.join(' '), fill: 'none', stroke: s.color, 'stroke-width': 2,
                'stroke-linejoin': 'round', 'stroke-linecap': 'round', 'stroke-dasharray': s.dashed ? '4 4' : ''
            }));
            if (n <= 31) {
                s.values.forEach(function (v, idx) {
                    if (v > 0) svg.appendChild(el(doc, 'circle', { cx: x(idx), cy: y(v), r: 2.5, fill: s.color }));
                });
            }
        });

        box.appendChild(svg);
        var tip = tooltip(doc, box);
        for (var h = 0; h < n; h++) {
            (function (idx) {
                var hit = el(doc, 'rect', { x: pad.left + band * idx, y: pad.top, width: band, height: plotH, 'class': 'cp-chart__hit' });
                var show = function () {
                    var rows = series.map(function (s) { return { label: s.label, color: s.color, value: format(s.values[idx] || 0) }; });
                    var scaleX = (box.clientWidth || width) / width;
                    tip.show(x(idx) * scaleX, pad.top + svg.getBoundingClientRect().top - box.getBoundingClientRect().top + 8,
                        opts.tipTitle ? opts.tipTitle(opts.labels[idx]) : opts.labels[idx], rows);
                    hit.classList.add('is-active');
                };
                var hide = function () { tip.hide(); hit.classList.remove('is-active'); };
                hit.addEventListener('mouseenter', show);
                hit.addEventListener('mouseleave', hide);
                svg.appendChild(hit);
            })(h);
        }
    }

    function donut(doc, box, items, caption) {
        var values = items.map(function (i) { return i.value; });
        var total = values.reduce(function (a, b) { return a + b; }, 0);
        box.textContent = '';
        if (total === 0) {
            empty(doc, box);
            return;
        }
        var wrap = html(doc, 'div', 'cp-donut');
        var svg = el(doc, 'svg', { viewBox: '0 0 170 170' });
        var angle = 0;
        var parts = shares(values);
        items.forEach(function (item, i) {
            if (!item.value) return;
            var end = angle + parts[i] * Math.PI * 2;
            var path = el(doc, 'path', { d: arcPath(85, 85, 80, 54, angle, end), fill: item.color });
            path.appendChild(el(doc, 'title', {}, item.label + ': ' + faNumber(item.value) + ' (' + percent(parts[i]) + ')'));
            svg.appendChild(path);
            angle = end;
        });
        svg.appendChild(el(doc, 'text', { x: 85, y: 88, 'text-anchor': 'middle', 'class': 'cp-donut__total' }, faNumber(total)));
        svg.appendChild(el(doc, 'text', { x: 85, y: 108, 'text-anchor': 'middle', 'class': 'cp-donut__caption' }, caption));
        wrap.appendChild(svg);
        wrap.appendChild(legend(doc, items.map(function (item, i) {
            return { label: item.label, color: item.color, value: faNumber(item.value) + ' · ' + percent(parts[i]) };
        })));
        box.appendChild(wrap);
    }

    function funnel(doc, box, steps) {
        box.textContent = '';
        var first = steps.length ? steps[0].value : 0;
        if (!first) {
            empty(doc, box);
            return;
        }
        var list = html(doc, 'div', 'cp-funnel');
        steps.forEach(function (step, i) {
            var row = html(doc, 'div', 'cp-funnel__row');
            var label = html(doc, 'div', 'cp-funnel__label');
            var name = html(doc, 'span');
            name.appendChild(doc.createTextNode(step.label + ' '));
            name.appendChild(html(doc, 'b', '', faNumber(step.value)));
            label.appendChild(name);
            var previous = i > 0 ? steps[i - 1].value : 0;
            label.appendChild(html(doc, 'span', '', i === 0 ? '' : percent(previous ? step.value / previous : 0) + ' از مرحله قبل'));
            var bar = html(doc, 'div', 'cp-funnel__bar');
            var fill = html(doc, 'div', 'cp-funnel__fill');
            fill.style.width = Math.max(1, (step.value / first) * 100) + '%';
            fill.style.opacity = String(1 - i * 0.2);
            bar.appendChild(fill);
            row.appendChild(label);
            row.appendChild(bar);
            list.appendChild(row);
        });
        box.appendChild(list);
    }

    /** Horizontal bars for categories: label, bar, count and share. Flows right to left with the page. */
    function hbars(doc, box, pairs, noun) {
        var values = pairs.map(function (p) { return p.value; });
        var max = Math.max.apply(null, values.concat([0]));
        box.textContent = '';
        if (max === 0) {
            empty(doc, box);
            return;
        }
        var parts = shares(values);
        var list = html(doc, 'div', 'cp-hbars');
        pairs.forEach(function (pair, i) {
            var row = html(doc, 'div', 'cp-hbars__row');
            row.title = pair.label + ': ' + faNumber(pair.value) + ' ' + noun + ' (' + percent(parts[i]) + ')';
            row.appendChild(html(doc, 'span', 'cp-hbars__label', pair.label));
            var bar = html(doc, 'span', 'cp-hbars__bar');
            var fill = html(doc, 'span', 'cp-hbars__fill');
            fill.style.width = (pair.value > 0 ? Math.max(2, (pair.value / max) * 100) : 0) + '%';
            bar.appendChild(fill);
            row.appendChild(bar);
            row.appendChild(html(doc, 'span', 'cp-hbars__value', faNumber(pair.value) + ' · ' + percent(parts[i])));
            list.appendChild(row);
        });
        box.appendChild(list);
    }

    function render(doc, data) {
        var unit = data.unit || '';
        var money = function (v) { return faNumber(v) + ' ' + unit; };
        var count = function (v) { return faNumber(v) + ' سفارش'; };
        var dayTitle = function (key) { return formatDay(key, true); };
        var charts = {
            revenue: function (box) {
                xyChart(doc, box, {
                    labels: data.days, labelFormat: formatDay, tipTitle: dayTitle, format: money, height: 260,
                    series: [
                        { label: 'کربن', color: COLORS.carbon, values: data.revenue.carbon, type: 'area' },
                        { label: 'سایر روش‌های پرداخت', color: COLORS.other, values: data.revenue.other, type: 'line', dashed: true }
                    ]
                });
            },
            daily: function (box) {
                xyChart(doc, box, {
                    labels: data.days, labelFormat: formatDay, tipTitle: dayTitle, format: count, stacked: true, axisFormat: faNumber,
                    series: [
                        { label: 'موفق', color: COLORS.paid, values: data.daily.paid, type: 'bar' },
                        { label: 'ناموفق', color: COLORS.failed, values: data.daily.failed, type: 'bar' }
                    ]
                });
            },
            outcomes: function (box) {
                donut(doc, box, data.outcomes.map(function (o) {
                    return { label: o.label, value: o.value, color: COLORS[o.key] || COLORS.other };
                }), 'سفارش');
            },
            funnel: function (box) {
                funnel(doc, box, data.funnel);
            },
            timeToPay: function (box) {
                categoryBars(box, data.timeToPay, 'پرداخت');
            },
            attempts: function (box) {
                categoryBars(box, data.attempts, 'پرداخت');
            },
            hours: function (box) {
                xyChart(doc, box, {
                    labels: range(24), labelFormat: function (h) { return faDigits(h); }, maxLabels: 12,
                    tipTitle: function (h) { return 'ساعت ' + faDigits(h) + ' تا ' + faDigits(h + 1); },
                    format: count, axisFormat: faNumber, legend: false,
                    series: [{ label: 'پرداخت موفق', color: COLORS.carbon, values: data.hours, type: 'bar' }]
                });
            },
            health: function (box) {
                xyChart(doc, box, {
                    labels: data.days, labelFormat: formatDay, tipTitle: dayTitle, stacked: true, height: 150, axisFormat: faNumber,
                    emptyText: 'در این بازه درخواستی به کربن ثبت نشده است.',
                    series: [
                        { label: 'موفق', color: COLORS.calls, values: data.health.calls.map(function (c, i) { return c - (data.health.errors[i] || 0); }), type: 'bar' },
                        { label: 'خطا', color: COLORS.errors, values: data.health.errors, type: 'bar' }
                    ]
                });
            }
        };

        function categoryBars(box, pairs, noun) {
            hbars(doc, box, pairs, noun);
        }

        var boxes = doc.querySelectorAll('[data-cp-chart]');
        Array.prototype.forEach.call(boxes, function (box) {
            var draw = charts[box.getAttribute('data-cp-chart')];
            if (draw) draw(box);
        });
    }

    // ---------- «بررسی با کربن» ----------

    var RESULT_CLASS = { paid: 'is-paid', error: 'is-error', review: 'is-error' };

    function reconcile(win, report, rows, buttons) {
        var ids = rows.map(function (row) { return row.getAttribute('data-cp-order'); });
        var body = new win.URLSearchParams();
        body.append('action', 'carbon_pay_reconcile');
        body.append('_ajax_nonce', report.getAttribute('data-nonce'));
        ids.forEach(function (id) { body.append('orders[]', id); });

        buttons.forEach(function (b) { b.disabled = true; b.setAttribute('aria-busy', 'true'); });
        rows.forEach(function (row) { setResult(row, '', 'در حال بررسی…'); });

        return win.fetch(report.getAttribute('data-ajax'), { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    var message = json && json.data && json.data.message ? json.data.message : 'بررسی انجام نشد.';
                    rows.forEach(function (row) { setResult(row, 'error', message); });
                    return;
                }
                json.data.results.forEach(function (result) {
                    var row = rows.filter(function (r) { return r.getAttribute('data-cp-order') === String(result.id); })[0];
                    if (row) setResult(row, result.result, result.message);
                });
            }, function () {
                rows.forEach(function (row) { setResult(row, 'error', 'ارتباط با سرور برقرار نشد.'); });
            })
            .then(function () {
                buttons.forEach(function (b) { b.disabled = false; b.removeAttribute('aria-busy'); });
            });
    }

    function setResult(row, result, message) {
        var out = row.querySelector('.cp-table__result');
        if (out) {
            out.className = 'cp-table__result' + (RESULT_CLASS[result] ? ' ' + RESULT_CLASS[result] : '');
            out.textContent = message;
        }
        if (result === 'paid') {
            var button = row.querySelector('[data-cp-reconcile]');
            if (button) button.parentNode.removeChild(button);
            var state = row.querySelector('[data-cp-state]');
            if (state) {
                state.innerHTML = '<span class="cp-badge cp-badge--success"><i class="ph-fill ph-check-circle" aria-hidden="true"></i>پرداخت شد</span>';
            }
        }
    }

    function initReconcile(win) {
        var doc = win.document;
        doc.addEventListener('click', function (event) {
            var target = event.target;
            var report = target.closest && target.closest('[data-cp-report]');
            if (!report) return;
            var one = target.closest('[data-cp-reconcile]');
            var all = target.closest('[data-cp-reconcile-all]');
            if (one && !one.disabled) {
                reconcile(win, report, [one.closest('[data-cp-order]')], [one]);
            } else if (all && !all.disabled) {
                var rows = Array.prototype.slice.call(report.querySelectorAll('[data-cp-order]')).filter(function (row) {
                    return row.querySelector('[data-cp-reconcile]');
                });
                if (rows.length) {
                    reconcile(win, report, rows, [all].concat(rows.map(function (r) { return r.querySelector('[data-cp-reconcile]'); })));
                }
            }
        });
    }

    function init(win) {
        var doc = win.document;
        initReconcile(win);
        var draw = function () {
            if (win.carbonPayReport) render(doc, win.carbonPayReport);
        };
        if (doc.readyState === 'loading') {
            doc.addEventListener('DOMContentLoaded', draw);
        } else {
            draw();
        }
        var timer;
        win.addEventListener('resize', function () {
            win.clearTimeout(timer);
            timer = win.setTimeout(draw, 150);
        });
    }

    return {
        init: init,
        render: render,
        reconcile: reconcile,
        faDigits: faDigits,
        faNumber: faNumber,
        faCompact: faCompact,
        niceScale: niceScale,
        labelIndexes: labelIndexes,
        formatDay: formatDay,
        arcPath: arcPath,
        shares: shares
    };
});
