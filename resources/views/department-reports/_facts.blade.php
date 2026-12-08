{{-- The facts of one payload (DepartmentReportFacts::present): the date meaning, the counts and the first detail rows. --}}
@php
    $presented = \App\DepartmentReports\DepartmentReportFacts::present($facts, $locale);
    $shown = 50;
@endphp
<div data-report-facts="{{ $facts['state'] }}">
    <p class="text-body-secondary mb-3" data-report-facts-note>{{ $presented['note'] }}</p>
    @if($presented['counts'] !== [])
        <div class="row g-3 mb-4">
            @foreach($presented['counts'] as [$label, $value])
                <div class="col-6 col-md-4 col-xl-3">
                    <div class="border rounded p-3 h-100">
                        <div class="small text-body-secondary">{{ $label }}</div>
                        <div class="h4 mb-0" data-report-count="{{ array_keys($facts['counts'])[$loop->index] }}">{{ $value }}</div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
    @foreach($presented['tables'] as $table)
        @continue($table['rows'] === [])
        <h3 class="h6 mt-4">{{ $table['title'] }} <span class="badge bg-label-secondary">{{ count($table['rows']) }}</span></h3>
        <div class="table-responsive">
            <table class="table table-sm" data-report-table="{{ $table['key'] }}">
                <thead><tr>@foreach($table['headings'] as $heading)<th scope="col">{{ $heading }}</th>@endforeach</tr></thead>
                <tbody>
                @foreach(array_slice($table['rows'], 0, $shown) as $cells)
                    <tr>@foreach($cells as $cell)<td><bdi>{{ $cell }}</bdi></td>@endforeach</tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @if(count($table['rows']) > $shown)
            <p class="small text-body-secondary">{{ __('department_reports.more_in_file', ['count' => count($table['rows']) - $shown]) }}</p>
        @endif
    @endforeach
</div>
