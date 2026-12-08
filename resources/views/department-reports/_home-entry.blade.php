{{-- DEPARTMENT-DAILY-REPORTS: the writer's prominent home entry with today's state; DepartmentDailyReports re-checks on open. --}}
@php
    $entryState = $dailyReport['state'];
    $entryTone = match ($entryState) { 'submitted' => 'success', 'draft' => 'warning', 'unavailable' => 'secondary', default => 'primary' };
@endphp
<section class="card mb-6 border border-{{ $entryTone }}" aria-labelledby="daily-report-entry-title" data-daily-report-entry="{{ $entryState }}">
    <div class="card-body d-flex flex-wrap align-items-center gap-4">
        <span class="avatar avatar-lg bg-label-{{ $entryTone }} rounded"><i class="ti tabler-calendar-stats" aria-hidden="true"></i></span>
        <div class="flex-grow-1">
            <h2 id="daily-report-entry-title" class="h5 mb-1">{{ __('department_reports.menu') }}</h2>
            <p class="mb-0 text-body-secondary">{{ __('department_reports.entry.'.$entryState, ['date' => $dailyReport['date']]) }}</p>
        </div>
        <a class="btn btn-{{ $entryTone === 'secondary' ? 'primary' : $entryTone }}" href="{{ route('staff.daily-report.index', ['lang' => $locale]) }}">
            <i class="ti tabler-{{ $entryState === 'submitted' ? 'eye' : 'calendar-stats' }}" aria-hidden="true"></i>{{ __('department_reports.entry.open_'.($entryState === 'submitted' ? 'sent' : 'write')) }}
        </a>
    </div>
</section>
