{{-- One report payload as it goes out (preview) or went out (sent): the same content as the Word document. --}}
@php
    $summaryLines = \App\DepartmentReports\DepartmentReportPayload::paragraphs($payload['summary']);
    $obstacleLines = \App\DepartmentReports\DepartmentReportPayload::paragraphs($payload['obstacles']);
@endphp
<article class="card mb-6" aria-labelledby="report-title" data-report-payload>
    <div class="card-header">
        <p class="small text-body-secondary mb-1">{{ __('department_reports.document.kicker') }}</p>
        <h2 id="report-title" class="h4 mb-0" dir="auto">{{ $payload['title'] }}</h2>
    </div>
    <div class="card-body">
        <dl class="row mb-4">
            @foreach(\App\DepartmentReports\DepartmentReportPayload::lines($payload, $locale) as [$label, $value])
                <dt class="col-sm-4 col-lg-3 text-body-secondary fw-normal">{{ $label }}</dt><dd class="col-sm-8 col-lg-9"><bdi>{{ $value }}</bdi></dd>
            @endforeach
        </dl>
        <h3 class="h5">{{ __('department_reports.fields.summary') }}</h3>
        <div class="mb-4" dir="auto" data-report-summary>
            @forelse($summaryLines as $line)<p class="mb-2">{{ $line }}</p>@empty<p class="text-danger mb-2">{{ __('department_reports.validation.summary_required') }}</p>@endforelse
        </div>
        <h3 class="h5">{{ __('department_reports.fields.obstacles') }}</h3>
        <div class="mb-4" dir="auto" data-report-obstacles>
            @forelse($obstacleLines as $line)<p class="mb-2">{{ $line }}</p>@empty<p class="text-body-secondary mb-2">{{ __('department_reports.document.no_obstacles') }}</p>@endforelse
        </div>
        <h3 class="h5">{{ __('department_reports.fields.facts') }}</h3>
        @include('department-reports._facts', ['facts' => $payload['facts']])
    </div>
</article>
