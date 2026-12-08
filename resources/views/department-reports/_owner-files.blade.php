{{-- The Owner's downloads of one sent report: the stored Word document, and the spreadsheet only when one was sent. --}}
<div class="d-flex flex-wrap gap-2" data-owner-report-files="{{ $report->id }}">
    <a class="btn btn-sm btn-label-primary" href="{{ route('owner.department-reports.file', ['id' => $report->id, 'kind' => 'docx', 'lang' => $locale]) }}" data-report-file="docx"><i class="ti tabler-device-floppy" aria-hidden="true"></i>{{ __('department_reports.actions.docx') }}</a>
    @if($report->xlsx_key !== null)
        <a class="btn btn-sm btn-label-primary" href="{{ route('owner.department-reports.file', ['id' => $report->id, 'kind' => 'xlsx', 'lang' => $locale]) }}" data-report-file="xlsx"><i class="ti tabler-table" aria-hidden="true"></i>{{ __('department_reports.actions.xlsx') }}</a>
    @endif
</div>
