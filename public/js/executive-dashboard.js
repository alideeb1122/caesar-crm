(function (root) {
    'use strict';

    // Charts are an enhancement over the numeric sections: anything but a safe non-negative integer refuses the chart.
    function safeValue(value) {
        return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0;
    }

    function chartState(rows) {
        if (!Array.isArray(rows) || rows.length === 0 || rows.length > 3) return 'unavailable';
        const valid = rows.every(function (row) {
            return row !== null && typeof row === 'object' && typeof row.label === 'string' && safeValue(row.current) && safeValue(row.comparison);
        });
        if (!valid) return 'unavailable';
        return rows.every(function (row) { return row.current === 0 && row.comparison === 0; }) ? 'empty' : 'ready';
    }

    // The same rounding down as the hours shown in the attendance section.
    function hours(seconds) {
        return Math.floor(seconds / 3600) + ':' + String(Math.floor((seconds % 3600) / 60)).padStart(2, '0');
    }

    // Up to this width the pairs are drawn as Vuexy horizontal bars: each period gets its own row, so labels never sit side by side.
    const COMPACT = '(max-width: 480px)';

    // Vuexy grouped bars without tooltip, toolbar, zoom or motion; numbers are labelled directly on every bar.
    function chartOptions(rows, options) {
        const compact = options.compact === true;
        const rtl = options.rtl === true;
        const theme = options.theme;
        // Rows read top to bottom when compact; columns are mirrored so the first module and current period read first in RTL.
        const mirrored = rtl && !compact;
        const ordered = mirrored ? rows.slice().reverse() : rows.slice();
        let series = [
            { name: options.labels.current, data: ordered.map(function (row) { return row.current; }), color: theme.current },
            { name: options.labels.comparison, data: ordered.map(function (row) { return row.comparison; }), color: theme.comparison },
        ];
        if (mirrored) series = series.reverse();
        const labelStyle = { colors: theme.text, fontSize: '12px' };
        const categories = ordered.map(function (row) { return row.label.split(' '); });
        const chart = {
            chart: { type: 'bar', height: 240, parentHeightOffset: 0, fontFamily: theme.font, toolbar: { show: false }, zoom: { enabled: false },
                animations: { enabled: false }, selection: { enabled: false }, redrawOnWindowResize: true },
            series: series.map(function (item) { return { name: item.name, data: item.data }; }),
            colors: series.map(function (item) { return item.color; }),
            plotOptions: { bar: { horizontal: false, columnWidth: '55%', borderRadius: 4, borderRadiusApplication: 'end', dataLabels: { position: 'top' } } },
            dataLabels: { enabled: true, offsetY: -20, formatter: function (value) { return options.format === 'hours' ? hours(value) : String(value); },
                style: { fontSize: '12px', fontWeight: 600, colors: [theme.text] }, background: { enabled: false } },
            stroke: { show: true, width: 2, colors: ['transparent'] },
            legend: { show: false },
            tooltip: { enabled: false },
            states: { hover: { filter: { type: 'none' } }, active: { filter: { type: 'none' } } },
            grid: { borderColor: theme.border, padding: { top: 8, left: 0, right: 0 }, yaxis: { lines: { show: false } } },
            xaxis: { categories: categories, axisBorder: { show: false }, axisTicks: { show: false },
                labels: { rotate: 0, trim: false, hideOverlappingLabels: false, style: labelStyle } },
            yaxis: { show: false, min: 0, max: function (max) { return max * 1.2; } },
            fill: { opacity: 1 },
        };
        if (!compact) return chart;
        // The value axis keeps room past the longest bar for its end label; categories sit on the reading-start side.
        const largest = Math.max.apply(null, rows.map(function (row) { return Math.max(row.current, row.comparison); }));
        chart.plotOptions.bar = { horizontal: true, barHeight: '70%', borderRadius: 4, borderRadiusApplication: 'end', dataLabels: { position: 'top' } };
        chart.dataLabels.offsetY = 0;
        chart.dataLabels.offsetX = 6;
        chart.dataLabels.textAnchor = 'start';
        chart.grid = { borderColor: theme.border, padding: { top: -8, bottom: -8, left: 4, right: 4 }, xaxis: { lines: { show: false } }, yaxis: { lines: { show: false } } };
        chart.xaxis = { categories: categories, min: 0, max: Math.ceil(largest * 1.6), axisBorder: { show: false }, axisTicks: { show: false }, labels: { show: false } };
        // Categories follow the language; the numeric axis grows left to right so end labels stay outside the bars in RTL too.
        chart.yaxis = { show: true, opposite: rtl, reversed: false, labels: { maxWidth: 112, style: labelStyle } };
        return chart;
    }

    // One unit split by its current stage (the visa queue): every part a safe count, the labelled total itself safe.
    function compositionState(rows) {
        if (!Array.isArray(rows) || rows.length === 0 || rows.length > 4) return 'unavailable';
        const valid = rows.every(function (row) {
            return row !== null && typeof row === 'object' && typeof row.label === 'string' && safeValue(row.value);
        });
        if (!valid) return 'unavailable';
        const total = rows.reduce(function (sum, row) { return sum + row.value; }, 0);
        if (!safeValue(total)) return 'unavailable';
        return total === 0 ? 'empty' : 'ready';
    }

    // The Vuexy statistics donut without tooltip, legend or motion; the card's own list is the legend and exact reading.
    function donutOptions(rows, options) {
        const theme = options.theme;
        const total = rows.reduce(function (sum, row) { return sum + row.value; }, 0);
        return {
            chart: { type: 'donut', height: 240, parentHeightOffset: 0, fontFamily: theme.font, toolbar: { show: false }, animations: { enabled: false },
                selection: { enabled: false }, redrawOnWindowResize: true },
            series: rows.map(function (row) { return row.value; }),
            labels: rows.map(function (row) { return row.label; }),
            colors: theme.composition.slice(0, rows.length),
            stroke: { width: 4, colors: [theme.paper] },
            dataLabels: { enabled: false },
            legend: { show: false },
            tooltip: { enabled: false },
            states: { hover: { filter: { type: 'none' } }, active: { filter: { type: 'none' } } },
            plotOptions: { pie: { expandOnClick: false, donut: { size: '72%', labels: { show: true,
                name: { show: true, offsetY: 22, color: theme.text, fontSize: '13px' },
                value: { show: true, offsetY: -14, color: theme.current, fontSize: '26px', fontWeight: 600, formatter: function (value) { return String(value); } },
                total: { show: true, showAlways: true, label: options.totalLabel, color: theme.text, fontSize: '13px', formatter: function () { return String(total); } } } } } },
        };
    }

    function chartTheme(view, element) {
        const style = view && view.getComputedStyle ? view.getComputedStyle(element) : null;
        const read = function (name, fallback) { return (style && style.getPropertyValue(name).trim()) || fallback; };
        return { current: read('--bs-heading-color', '#1b2d40'), comparison: read('--bs-primary', '#a98243'), text: read('--bs-body-color', '#5e6a78'),
            border: read('--bs-border-color', '#e2dfd7'), paper: read('--bs-paper-bg', '#fffefa'), font: (style && style.fontFamily) || 'inherit',
            composition: [read('--executive-composition-1', '#1b2d40'), read('--executive-composition-2', '#a98243'),
                read('--executive-composition-3', '#446b83'), read('--executive-composition-4', '#d7c19b')] };
    }

    function mountCharts(doc, view, Apex) {
        const region = doc.querySelector('[data-executive-charts]');
        if (!region) return [];
        let payload;
        try {
            payload = JSON.parse(region.querySelector('[data-executive-charts-data]').textContent);
        } catch (error) {
            return [];
        }
        region.hidden = false;
        const rtl = doc.documentElement.getAttribute('dir') === 'rtl';
        const media = view && typeof view.matchMedia === 'function' ? view.matchMedia(COMPACT) : null;
        const charts = [];
        region.querySelectorAll('[data-executive-chart]').forEach(function (figure) {
            const canvas = figure.querySelector('[data-chart-canvas]');
            const status = figure.querySelector('[data-chart-status]');
            if (!canvas || !status) return;
            const refuse = function (state) {
                canvas.hidden = true;
                canvas.textContent = '';
                // A figure may word its own empty state (the queue is a current state, not a period).
                const message = state === 'empty' ? (figure.getAttribute('data-chart-empty') || region.getAttribute('data-chart-empty')) : region.getAttribute('data-chart-unavailable');
                status.textContent = message;
                status.hidden = false;
            };
            const key = figure.getAttribute('data-executive-chart');
            const rows = payload[key];
            const composition = key === 'queue';
            const state = typeof Apex !== 'function' ? 'unavailable' : (composition ? compositionState(rows) : chartState(rows));
            if (state !== 'ready') return refuse(state);
            const draw = function () {
                try {
                    const theme = chartTheme(view, region);
                    const drawn = new Apex(canvas, composition ? donutOptions(rows, { theme: theme, totalLabel: figure.getAttribute('data-chart-total') || '' })
                        : chartOptions(rows, { labels: payload.labels, format: key === 'attendance' ? 'hours' : 'count',
                            theme: theme, rtl: rtl, compact: media !== null && media.matches }));
                    Promise.resolve(drawn.render()).catch(function () { refuse('unavailable'); });
                    return drawn;
                } catch (error) {
                    refuse('unavailable');
                    return null;
                }
            };
            let chart = draw();
            if (chart === null) return;
            charts.push(chart);
            // Crossing the compact width redraws the bars in the other layout; a refused chart stays refused, a ring needs no redraw.
            if (!composition && media !== null && typeof media.addEventListener === 'function') {
                media.addEventListener('change', function () {
                    if (chart === null || canvas.hidden) return;
                    chart.destroy();
                    chart = draw();
                });
            }
        });
        return charts;
    }

    function mountFilters(doc) {
        doc.querySelectorAll('.executive-dashboard-filters').forEach(function (form) {
            const period = form.querySelector('[name="period"]');
            const dates = form.querySelectorAll('[name="from"], [name="to"]');
            const more = form.querySelector('[data-dashboard-more]');
            // Without this script the dates stay plain fields in the disclosure; with it they appear for a custom range only.
            const custom = form.querySelectorAll('[data-dashboard-custom]');
            // A disclosure holding only the dates (the head's) has nothing to offer outside a custom range.
            const datesOnly = more !== null && more.querySelector('[data-dashboard-fixed]') === null;
            function updateDates() {
                const chosen = period.value === 'custom';
                dates.forEach(function (field) { field.disabled = !chosen; });
                // A refused date stays in sight with its period, so the reader can see what to correct.
                const refused = Array.prototype.some.call(dates, function (field) { return (field.className || '').indexOf('is-invalid') !== -1; });
                custom.forEach(function (field) { field.hidden = !chosen && !refused; });
                if (datesOnly) more.hidden = !chosen && !refused;
            }
            period.addEventListener('change', function () {
                updateDates();
                if (period.value === 'custom' && more) more.open = true;
            });
            updateDates();
        });
    }

    root.CaesarExecutiveDashboard = { chartState: chartState, chartOptions: chartOptions, hours: hours, mountCharts: mountCharts, mountFilters: mountFilters };
    if (typeof document === 'undefined') return;
    // Filters first, so a chart failure can never leave the date fields in the wrong state.
    mountFilters(document);
    try {
        mountCharts(document, root, root.ApexCharts);
    } catch (error) {
        // The numeric sections remain the reading.
    }
}(typeof window !== 'undefined' ? window : this));
