{{--
    Progressive charts over the already scoped ready summary: hidden until executive-dashboard.js draws them, so without
    JavaScript or on a refused value the numeric sections below stay the only reading. Only creation counts per visible
    module and approved attendance seconds are charted; queues, finance state and money are never charted.
--}}
@php
    $chartRows = fn (array $rows): array => array_map(fn (string $key, array $values): array => ['label' => __('executive_dashboard.chart_categories.'.$key)] + $values, array_keys($rows), $rows);
    $operations = [];
    foreach (['visa' => fn ($period) => $period['requests'], 'tickets' => fn ($period) => $period['ordinary']['tickets'], 'ground' => fn ($period) => $period['orders']] as $module => $count) {
        if ($summary[$module] !== null) {
            $operations[$module] = ['current' => $count($summary[$module]['current']), 'comparison' => $count($summary[$module]['comparison'])];
        }
    }
    $attendance = ($summary['attendance']['status'] ?? null) === 'connected' ? $chartRows([
        'regular' => ['current' => $summary['attendance']['current']['regular_seconds'], 'comparison' => $summary['attendance']['comparison']['regular_seconds']],
        'overtime' => ['current' => $summary['attendance']['current']['overtime_seconds'], 'comparison' => $summary['attendance']['comparison']['overtime_seconds']],
    ]) : null;
    $chartData = ['labels' => ['current' => __('executive_dashboard.current'), 'comparison' => __('executive_dashboard.comparison')], 'operations' => $chartRows($operations), 'attendance' => $attendance];
@endphp
<section class="executive-dashboard-charts mb-4" aria-labelledby="dashboard-charts-title" data-executive-charts hidden
    data-chart-empty="{{ __('executive_dashboard.empty') }}" data-chart-unavailable="{{ __('executive_dashboard.chart_unavailable') }}">
    <script type="application/json" data-executive-charts-data>@json($chartData)</script>
    <h3 id="dashboard-charts-title" class="h6 mb-1">{{ __('executive_dashboard.charts') }}</h3>
    <p class="small text-body-secondary mb-2">{{ __('executive_dashboard.charts_help') }}</p>
    <ul class="executive-dashboard-legend list-unstyled small mb-3">
        <li><span class="executive-dashboard-swatch" data-series="current" aria-hidden="true"></span>{{ __('executive_dashboard.current') }}</li>
        <li><span class="executive-dashboard-swatch" data-series="comparison" aria-hidden="true"></span>{{ __('executive_dashboard.comparison') }}</li>
    </ul>
    <div class="executive-dashboard-chart-grid">
        @if($operations !== [])
            <figure class="executive-dashboard-chart mb-0" data-executive-chart="operations">
                <figcaption class="small fw-medium">{{ __('executive_dashboard.chart_operations') }}</figcaption>
                <p class="small text-body-secondary mb-1">{{ __('executive_dashboard.chart_operations_help') }}</p>
                <div class="executive-dashboard-chart-canvas" aria-hidden="true" data-chart-canvas></div>
                <p class="small mb-0" data-chart-status hidden></p>
            </figure>
        @endif
        <figure class="executive-dashboard-chart mb-0" data-executive-chart="attendance">
            <figcaption class="small fw-medium">{{ __('executive_dashboard.chart_attendance') }}</figcaption>
            @if($attendance !== null)
                <p class="small text-body-secondary mb-1">{{ __('executive_dashboard.chart_attendance_help') }}</p>
                <div class="executive-dashboard-chart-canvas" aria-hidden="true" data-chart-canvas></div>
                <p class="small mb-0" data-chart-status hidden></p>
            @else
                {{-- Not connected: no bars and never zero. --}}
                <p class="small mb-0" data-chart-status>{{ __('ui_reference.unavailable') }}</p>
            @endif
        </figure>
    </div>
</section>
