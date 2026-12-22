{{-- A writer's actions on one sent report of their department: its stored files, and a deliberate retry only after a failure. --}}
@php($compact = $compact ?? false)
<div class="d-flex flex-wrap gap-2" data-report-actions="{{ $report->id }}">
    <a class="btn btn-sm btn-label-primary" href="{{ route('staff.daily-report.file', ['id' => $report->id, 'kind' => 'docx', 'lang' => $locale]) }}" data-report-file="docx"><i class="ti tabler-device-floppy" aria-hidden="true"></i>{{ __('department_reports.actions.docx') }}</a>
    @if($report->xlsx_key !== null)
        <a class="btn btn-sm btn-label-primary" href="{{ route('staff.daily-report.file', ['id' => $report->id, 'kind' => 'xlsx', 'lang' => $locale]) }}" data-report-file="xlsx"><i class="ti tabler-table" aria-hidden="true"></i>{{ __('department_reports.actions.xlsx') }}</a>
    @endif
    @if(! $compact)
        <a class="btn btn-sm btn-outline-secondary" href="{{ route('staff.daily-report.show', ['id' => $report->id, 'lang' => $locale]) }}"><i class="ti tabler-eye" aria-hidden="true"></i>{{ __('department_reports.actions.view') }}</a>
    @endif
    @if(in_array($report->state, ['failed', 'pending'], true) || ($report->copies['retryable'] ?? 0) > 0)
        <form data-busy-form method="post" action="{{ route('staff.daily-report.retry', ['id' => $report->id]) }}" class="d-inline" data-report-retry>
            @csrf
            <input type="hidden" name="lang" value="{{ $locale }}">
            <button class="btn btn-sm btn-warning" type="submit"><i class="ti tabler-refresh" aria-hidden="true"></i>{{ __('department_reports.actions.retry') }}</button>
        </form>
    @endif
</div>
