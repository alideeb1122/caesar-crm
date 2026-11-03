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

    function chartTheme(view, element) {
        const style = view && view.getComputedStyle ? view.getComputedStyle(element) : null;
        const read = function (name, fallback) { return (style && style.getPropertyValue(name).trim()) || fallback; };
        return { current: read('--bs-heading-color', '#1b2d40'), comparison: read('--bs-primary', '#a98243'), text: read('--bs-body-color', '#5e6a78'),
            border: read('--bs-border-color', '#e2dfd7'), font: (style && style.fontFamily) || 'inherit' };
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
                status.textContent = region.getAttribute(state === 'empty' ? 'data-chart-empty' : 'data-chart-unavailable');
                status.hidden = false;
            };
            const key = figure.getAttribute('data-executive-chart');
            const rows = payload[key];
            const state = typeof Apex === 'function' ? chartState(rows) : 'unavailable';
            if (state !== 'ready') return refuse(state);
            const draw = function () {
                try {
                    const drawn = new Apex(canvas, chartOptions(rows, { labels: payload.labels, format: key === 'attendance' ? 'hours' : 'count',
                        theme: chartTheme(view, region), rtl: rtl, compact: media !== null && media.matches }));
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
            // Crossing the compact width redraws in the other layout; a refused chart stays refused.
            if (media !== null && typeof media.addEventListener === 'function') {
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
            function updateDates() {
                dates.forEach(function (field) { field.disabled = period.value !== 'custom'; });
            }
            period.addEventListener('change', updateDates);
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
