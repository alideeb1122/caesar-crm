(function (root) {
    'use strict';

    const duration = 800;
    const reducedQuery = '(prefers-reduced-motion: reduce)';

    function integerCount(count) {
        return Number.isSafeInteger(count) && count >= 0;
    }

    function counterFrame(target, elapsed) {
        const progress = Math.min(1, Math.max(0, elapsed / duration));
        return Math.round(target * (1 - Math.pow(1 - progress, 4)));
    }

    function mountCounter(element, environment) {
        const target = Number(element.getAttribute('data-owner-count'));
        if (!integerCount(target) || element.hasAttribute('data-owner-counted')) return;
        element.setAttribute('data-owner-counted', '');
        const motion = environment.matchMedia(reducedQuery);
        if (target === 0 || motion.matches) return;
        const visual = element.querySelector('[data-owner-count-visual]');
        if (!visual) return;
        let frame;
        let start;
        function finish() {
            environment.cancelAnimationFrame(frame);
            visual.textContent = element.getAttribute('data-owner-final');
        }
        function draw(now) {
            if (start === undefined) start = now;
            visual.textContent = String(counterFrame(target, now - start));
            if (now - start < duration && !motion.matches) frame = environment.requestAnimationFrame(draw);
            else finish();
        }
        function stopMotion(event) { if (event.matches) finish(); }
        motion.addEventListener('change', stopMotion);
        environment.addEventListener('pagehide', function cleanup() {
            finish();
            motion.removeEventListener('change', stopMotion);
        }, { once: true });
        frame = environment.requestAnimationFrame(draw);
    }

    function seriesReady(series) {
        if (!series || !Array.isArray(series.current) || !Array.isArray(series.comparison)) return false;
        if (series.current.length < 1 || series.current.length > 366 || series.current.length !== series.comparison.length) return false;
        return [series.current, series.comparison].every(function (days) {
            return days.every(function (day) { return day && /^\d{4}-\d{2}-\d{2}$/.test(day.date) && integerCount(day.count); });
        });
    }

    function activityOptions(series, context) {
        return {
            chart: { type: 'line', height: 295, fontFamily: context.font, toolbar: { show: false }, zoom: { enabled: false },
                events: { dataPointSelection: function () { if (context.openModule) context.openModule(); } },
                animations: { enabled: !context.reduced, speed: 700, animateGradually: { enabled: false }, dynamicAnimation: { speed: 250 } } },
            series: [{ name: context.current, type: 'column', data: series.current.map(day => day.count) },
                { name: context.comparison, type: 'line', data: series.comparison.map(day => day.count) }],
            colors: ['#ff9c42', '#243a50'],
            plotOptions: { bar: { columnWidth: '26%', borderRadius: 5 } },
            stroke: { width: [0, 3], curve: 'smooth' },
            markers: { size: [0, 4], strokeWidth: 2 },
            dataLabels: { enabled: false },
            legend: { show: true, position: 'top', horizontalAlign: 'left', fontFamily: context.font },
            grid: { borderColor: '#eeeae3', strokeDashArray: 5 },
            xaxis: { categories: series.current.map(day => day.date), axisBorder: { show: false }, axisTicks: { show: false },
                labels: { style: { colors: '#70727d', fontSize: '11px' }, rotate: 0, hideOverlappingLabels: true } },
            yaxis: { min: 0, forceNiceScale: true, decimalsInFloat: 0, labels: { style: { colors: '#70727d' } } },
            tooltip: { shared: true, intersect: false, theme: 'light',
                x: { formatter: function (_index, point) {
                    const days = point.seriesIndex === 1 ? series.comparison : series.current;
                    return days[point.dataPointIndex]?.date || '';
                } } },
        };
    }

    function mountActivity(region, payload, environment) {
        const canvas = region.querySelector('[data-owner-activity]');
        const select = region.querySelector('[data-owner-module]');
        const status = region.querySelector('[data-owner-chart-status]');
        if (!canvas || !select || !status) return;
        const motion = environment.matchMedia(reducedQuery);
        let chart = null;
        let generation = 0;
        function refuse() {
            canvas.hidden = true;
            status.hidden = false;
            status.textContent = region.getAttribute('data-owner-chart-unavailable');
        }
        function draw() {
            const rendering = ++generation;
            if (chart) { chart.destroy(); chart = null; }
            const series = payload.series?.[select.value];
            if (!seriesReady(series) || typeof environment.ApexCharts !== 'function') { refuse(); return; }
            canvas.hidden = false;
            status.hidden = true;
            const fallbackLegend = region.querySelector('.owner-chart-key');
            if (fallbackLegend) fallbackLegend.hidden = true;
            const context = { font: environment.getComputedStyle(region).fontFamily, reduced: motion.matches,
                current: region.getAttribute('data-owner-current'), comparison: region.getAttribute('data-owner-comparison'),
                openModule: () => openOwnerLink(region.querySelector('[data-owner-stat="' + select.value + '"]'), environment) };
            // A failed optional chart must not hide the server-rendered figures or their links.
            try {
                chart = new environment.ApexCharts(canvas, activityOptions(series, context));
                Promise.resolve(chart.render()).catch(function () { if (rendering === generation) refuse(); });
            } catch (error) { refuse(); }
        }
        select.addEventListener('change', draw);
        motion.addEventListener('change', draw);
        environment.addEventListener('pagehide', function () {
            generation++;
            if (chart) chart.destroy();
            select.removeEventListener('change', draw);
            motion.removeEventListener('change', draw);
        }, { once: true });
        draw();
    }

    function queueReady(rows) {
        return Array.isArray(rows) && rows.length > 0 && rows.length <= 4
            && rows.every(row => row && typeof row.label === 'string' && integerCount(row.value))
            && integerCount(rows.reduce((total, row) => total + row.value, 0));
    }

    function donutOptions(rows, context) {
        const total = rows.reduce((count, row) => count + row.value, 0);
        return {
            chart: { type: 'donut', height: 225, fontFamily: context.font, toolbar: { show: false },
                events: { dataPointSelection: function (_event, _chart, point) { if (context.openStage) context.openStage(point.dataPointIndex); } },
                animations: { enabled: !context.reduced, speed: 700, animateGradually: { enabled: false } } },
            series: rows.map(row => row.value), labels: rows.map(row => row.label),
            colors: ['#243a50', '#ac8549', '#209a91', '#ff9c42'],
            dataLabels: { enabled: false }, legend: { show: false }, stroke: { width: 5, colors: ['#fffefa'] },
            tooltip: { enabled: true, theme: 'light' },
            plotOptions: { pie: { donut: { size: '80%', labels: { show: true,
                name: { offsetY: 24, fontSize: '11px' }, value: { offsetY: -15, fontSize: '31px', fontWeight: 500 },
                total: { show: true, showAlways: true, label: context.totalLabel, formatter: () => String(total) } } } } },
        };
    }

    function hoursShare(regular, overtime) {
        const total = regular + overtime;
        if (!integerCount(regular) || !integerCount(overtime) || !integerCount(total) || total === 0) return null;
        return Math.round(regular / total * 1000) / 10;
    }

    function chartThousandths(amount) {
        if (typeof amount !== 'string' || !/^-?\d+\.\d{3}$/.test(amount)) return null;
        const scaled = BigInt(amount.replace('.', ''));
        if (scaled > BigInt(Number.MAX_SAFE_INTEGER) || scaled < BigInt(Number.MIN_SAFE_INTEGER)) return null;
        return Number(scaled);
    }

    function mountProfit(region, payload, environment) {
        const canvas = region.querySelector('[data-owner-profit]');
        if (!canvas || payload.financial?.module !== 'tickets') return;
        const currency = canvas.getAttribute('data-profit-currency');
        const points = payload.financial.by_currency?.[currency]?.current;
        if (!Array.isArray(points) || points.length < 1 || points.length > 366) return;
        const scaled = points.map(point => chartThousandths(point.result));
        if (scaled.some(amount => amount === null)) return;
        renderSupplement(canvas, {
            chart: { type: 'line', height: 90, fontFamily: environment.getComputedStyle(region).fontFamily, sparkline: { enabled: true },
                animations: { enabled: !environment.matchMedia(reducedQuery).matches, speed: 700 } },
            series: [{ name: currency, data: scaled }], colors: ['#209a91'],
            stroke: { width: 2.5, curve: 'straight' }, markers: { size: 3, strokeWidth: 2 },
            tooltip: { theme: 'light', x: { formatter: (_value, point) => points[point.dataPointIndex]?.date || '' },
                y: { formatter: (_value, point) => (points[point.dataPointIndex]?.result || '') + ' ' + currency } },
        }, environment);
    }

    function mountSupplementary(region, environment) {
        const motion = environment.matchMedia(reducedQuery);
        const context = { font: environment.getComputedStyle(region).fontFamily, reduced: motion.matches,
            totalLabel: region.getAttribute('data-owner-total-label'),
            openStage: index => openOwnerLink(region.querySelectorAll('[data-owner-stage]')[index], environment) };
        const queueSource = region.querySelector('[data-owner-queue]');
        const queueCanvas = region.querySelector('[data-owner-donut]');
        if (queueSource && queueCanvas) {
            let rows;
            try { rows = JSON.parse(queueSource.textContent); }
            catch (error) { rows = null; }
            if (queueReady(rows) && rows.some(row => row.value > 0)) {
                renderSupplement(queueCanvas, donutOptions(rows, context), environment);
            }
        }
        const hoursCanvas = region.querySelector('[data-owner-hours]');
        if (!hoursCanvas) return;
        const share = hoursShare(Number(hoursCanvas.getAttribute('data-regular-seconds')), Number(hoursCanvas.getAttribute('data-overtime-seconds')));
        if (share === null) return;
        renderSupplement(hoursCanvas, {
            chart: { type: 'radialBar', height: 160, fontFamily: context.font, toolbar: { show: false }, animations: { enabled: !context.reduced, speed: 700 } },
            series: [share], colors: ['#ac8549'], tooltip: { enabled: false },
            plotOptions: { radialBar: { startAngle: -110, endAngle: 110, hollow: { size: '68%' }, track: { background: '#eeebe4' },
                dataLabels: { name: { show: false }, value: { offsetY: 8, fontSize: '28px', fontWeight: 500, color: '#243a50', formatter: count => count + '%' } } } },
            stroke: { lineCap: 'round' },
        }, environment);
    }

    function renderSupplement(canvas, options, environment) {
        if (typeof environment.ApexCharts !== 'function') { canvas.hidden = true; return; }
        canvas.hidden = false;
        let chart;
        try {
            chart = new environment.ApexCharts(canvas, options);
            Promise.resolve(chart.render()).catch(function () { canvas.hidden = true; });
        } catch (error) { canvas.hidden = true; return; }
        const motion = environment.matchMedia(reducedQuery);
        const stopMotion = event => { if (event.matches) chart.updateOptions({ chart: { animations: { enabled: false } } }); };
        motion.addEventListener('change', stopMotion);
        environment.addEventListener('pagehide', function () {
            motion.removeEventListener('change', stopMotion);
            chart.destroy();
        }, { once: true });
    }

    function mountOverview(doc, environment) {
        const region = doc.querySelector('[data-owner-overview]');
        if (!region) return;
        region.querySelectorAll('[data-owner-count]').forEach(element => mountCounter(element, environment));
        mountPeriodForm(region);
        mountSupplementary(region, environment);
        const source = region.querySelector('[data-owner-series]');
        if (!source) return;
        let payload;
        try { payload = JSON.parse(source.textContent); }
        catch (error) { return; }
        mountActivity(region, payload, environment);
        mountProfit(region, payload, environment);
    }

    function openOwnerLink(link, environment) {
        if (!link || !link.hasAttribute('href')) return;
        const url = new URL(link.getAttribute('href'), environment.location.href);
        if (url.origin === environment.location.origin && url.pathname.startsWith('/owner/')) environment.location.assign(url.href);
    }

    function mountPeriodForm(region) {
        const period = region.querySelector('[name="period"]');
        if (!period || period.hasAttribute('data-owner-period-ready')) return;
        period.setAttribute('data-owner-period-ready', '');
        const form = period.form;
        const dates = form.querySelectorAll('[name="from"], [name="to"]');
        const more = form.querySelector('details');
        const apply = form.querySelector('[type="submit"]');
        const updateDates = () => dates.forEach(field => { field.disabled = period.value !== 'custom'; });
        const updateApply = () => { if (apply) apply.hidden = !more?.open && period.value !== 'custom'; };
        form.classList.add('is-enhanced');
        updateDates();
        updateApply();
        if (more) more.addEventListener('toggle', updateApply);
        period.addEventListener('change', () => {
            updateDates();
            updateApply();
            if (period.value === 'custom') { if (more) more.open = true; }
            else form.requestSubmit();
        });
    }

    async function enterOverview(doc, environment) {
        const loader = doc.querySelector('[data-owner-loader]');
        const release = () => { doc.dispatchEvent(new Event('owner-overview-ready')); };
        if (!loader || !doc.fonts || doc.fonts.status === 'loaded') { release(); mountOverview(doc, environment); return; }
        let deadline;
        try {
            await Promise.race([doc.fonts.ready, new Promise(resolve => { deadline = environment.setTimeout(resolve, 4000); })]);
        } finally {
            environment.clearTimeout(deadline);
            loader.hidden = true;
            release();
            mountOverview(doc, environment);
        }
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = { counterFrame, seriesReady, activityOptions, queueReady, donutOptions, hoursShare, chartThousandths, mountCounter, mountOverview, enterOverview };
    if (typeof document !== 'undefined') {
        enterOverview(document, root);
        root.addEventListener('pageshow', event => { if (event.persisted) mountOverview(document, root); });
    }
}(typeof window !== 'undefined' ? window : this));
