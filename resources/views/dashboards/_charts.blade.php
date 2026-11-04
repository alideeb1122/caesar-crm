{{--
    Progressive charts over the already scoped ready summary: hidden until executive-dashboard.js draws them, so without
    JavaScript or on a refused value the numeric sections below stay the only reading. Creation counts per visible module and
    approved attendance seconds are drawn as period pairs; the visa queue, one unit in its current state, as a labelled
    composition. Finance state and money are never charted.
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
    // Only a reader who sees visa gets its queue; the stages are the summary's own, in its order.
    $queue = $summary['visa'] === null ? null : array_map(fn (string $stage, $count): array => ['label' => __('visa_workspace.stage_options.'.$stage), 'value' => $count],
        array_keys($summary['visa']['queue']), $summary['visa']['queue']);
    if ($queue !== null) {
        $chartData['queue'] = $queue;
    }
@endphp
<section class="executive-dashboard-charts mb-6" aria-labelledby="dashboard-charts-title" data-executive-charts hidden
    data-chart-empty="{{ __('executive_dashboard.empty') }}" data-chart-unavailable="{{ __('executive_dashboard.chart_unavailable') }}">
    <script type="application/json" data-executive-charts-data>@json($chartData)</script>
    <div class="executive-dashboard-charts-head">
        <h3 id="dashboard-charts-title" class="h6 mb-0">{{ __('executive_dashboard.charts') }}</h3>
        <ul class="executive-dashboard-legend list-unstyled small mb-0">
            <li><span class="executive-dashboard-swatch" data-series="current" aria-hidden="true"></span>{{ __('executive_dashboard.current') }}</li>
            <li><span class="executive-dashboard-swatch" data-series="comparison" aria-hidden="true"></span>{{ __('executive_dashboard.comparison') }}</li>
        </ul>
    </div>
    <p class="small text-body-secondary mb-4">{{ __('executive_dashboard.charts_help') }}</p>
    <div class="executive-dashboard-chart-grid" data-chart-count="{{ ($operations !== [] ? 1 : 0) + ($queue !== null ? 1 : 0) + 1 }}">
        @if($operations !== [])
            <figure class="card executive-dashboard-chart mb-0" data-executive-chart="operations">
                <figcaption class="card-title h6 mb-1">{{ __('executive_dashboard.chart_operations') }}</figcaption>
                <p class="card-subtitle small mb-2">{{ __('executive_dashboard.chart_operations_help') }}</p>
                <div class="executive-dashboard-chart-canvas" aria-hidden="true" data-chart-canvas></div>
                <p class="small mb-0" data-chart-status hidden></p>
            </figure>
        @endif
        @if($queue !== null)
            <figure class="card executive-dashboard-chart mb-0" data-executive-chart="queue" data-chart-total="{{ __('executive_dashboard.chart_queue_total') }}"
                data-chart-empty="{{ __('executive_dashboard.chart_queue_empty') }}">
                <figcaption class="card-title h6 mb-1">{{ __('executive_dashboard.chart_queue') }}</figcaption>
                <p class="card-subtitle small mb-2">{{ __('executive_dashboard.chart_queue_help') }}</p>
                <div class="executive-dashboard-chart-canvas executive-dashboard-donut" aria-hidden="true" data-chart-canvas></div>
                <p class="small mb-0" data-chart-status hidden></p>
                {{-- The visible legend is also the exact reading of the ring. --}}
                <ul class="executive-dashboard-composition list-unstyled small mb-0">
                    @foreach($queue as $index => $row)
                        <li><span class="executive-dashboard-swatch" data-composition="{{ $index + 1 }}" aria-hidden="true"></span><span>{{ $row['label'] }}</span><bdi dir="ltr" class="executive-dashboard-number">{{ $row['value'] }}</bdi></li>
                    @endforeach
                </ul>
            </figure>
        @endif
        <figure class="card executive-dashboard-chart mb-0" data-executive-chart="attendance">
            <figcaption class="card-title h6 mb-1">{{ __('executive_dashboard.chart_attendance') }}</figcaption>
            @if($attendance !== null)
                <p class="card-subtitle small mb-2">{{ __('executive_dashboard.chart_attendance_help') }}</p>
                <div class="executive-dashboard-chart-canvas" aria-hidden="true" data-chart-canvas></div>
                <p class="small mb-0" data-chart-status hidden></p>
            @else
                {{-- Not connected: no bars and never zero. --}}
                <p class="small mb-0" data-chart-status>{{ __('ui_reference.unavailable') }}</p>
            @endif
        </figure>
    </div>
</section>
