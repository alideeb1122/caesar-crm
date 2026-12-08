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
        const filters = Array.from(region.querySelectorAll('[data-owner-module]'));
        const status = region.querySelector('[data-owner-chart-status]');
        if (!canvas || filters.length === 0 || !status) return;
        const motion = environment.matchMedia(reducedQuery);
        let selected = filters.find(button => button.getAttribute('aria-pressed') === 'true') || filters[0];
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
            const series = payload.series?.[selected.getAttribute('data-owner-module')];
            if (!seriesReady(series) || typeof environment.ApexCharts !== 'function') { refuse(); return; }
            canvas.hidden = false;
            status.hidden = true;
            const fallbackLegend = region.querySelector('.owner-chart-key');
            if (fallbackLegend) fallbackLegend.hidden = true;
            const context = { font: environment.getComputedStyle(region).fontFamily, reduced: motion.matches,
                current: region.getAttribute('data-owner-current'), comparison: region.getAttribute('data-owner-comparison'),
                openModule: () => openOwnerLink(selected.getAttribute('data-owner-module-href'), environment) };
            // A failed optional chart must not hide the server-rendered figures or their links.
            try {
                chart = new environment.ApexCharts(canvas, activityOptions(series, context));
                Promise.resolve(chart.render()).catch(function () { if (rendering === generation) refuse(); });
            } catch (error) { refuse(); }
        }
        function choose(event) {
            const button = event.currentTarget;
            if (button === selected) return;
            selected = button;
            filters.forEach(filter => filter.setAttribute('aria-pressed', filter === selected ? 'true' : 'false'));
            draw();
        }
        filters.forEach(button => button.addEventListener('click', choose));
        motion.addEventListener('change', draw);
        environment.addEventListener('pagehide', function () {
            generation++;
            if (chart) chart.destroy();
            filters.forEach(button => button.removeEventListener('click', choose));
            motion.removeEventListener('change', draw);
        }, { once: true });
        draw();
    }

    function mountOverview(doc, environment) {
        const region = doc.querySelector('[data-owner-overview]');
        if (!region) return;
        region.querySelectorAll('[data-owner-count]').forEach(element => mountCounter(element, environment));
        mountPeriodForm(region);
        const source = region.querySelector('[data-owner-series]');
        if (!source) return;
        let payload;
        try { payload = JSON.parse(source.textContent); }
        catch (error) { return; }
        mountActivity(region, payload, environment);
    }

    function openOwnerLink(href, environment) {
        if (!href) return;
        const url = new URL(href, environment.location.href);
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

    if (typeof module !== 'undefined' && module.exports) module.exports = { counterFrame, seriesReady, activityOptions, mountCounter, mountActivity, mountOverview, enterOverview };
    if (typeof document !== 'undefined') {
        enterOverview(document, root);
        root.addEventListener('pageshow', event => { if (event.persisted) mountOverview(document, root); });
    }
}(typeof window !== 'undefined' ? window : this));
