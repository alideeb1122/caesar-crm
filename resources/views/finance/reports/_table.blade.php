{{-- Finance report rows, newest first. $downloadRoute names the staff or Owner download route; nothing here writes. --}}
@php
    $local = fn (string $utc): string => \Illuminate\Support\Carbon::parse($utc, 'UTC')->setTimezone(\App\Finance\FinanceReportPeriod::TIMEZONE)->format('Y-m-d H:i');
@endphp
@if($rows->isEmpty())
    <p class="mb-0" role="status">{{ $emptyText }}</p>
@else
    <div class="table-responsive">
        <table class="table visa-request-table">
            <caption class="visually-hidden">{{ $caption }}</caption>
            <thead><tr>@foreach(['type', 'period', 'file', 'uploader', 'uploaded_at', 'size', 'download'] as $column)<th scope="col">{{ __('finance_reports.columns.'.$column) }}</th>@endforeach</tr></thead>
            <tbody class="table-border-bottom-0">
            @foreach($rows as $row)
                <tr>
                    <td data-label="{{ __('finance_reports.columns.type') }}">{{ __('finance_reports.types.'.$row->report_type) }}</td>
                    <td data-label="{{ __('finance_reports.columns.period') }}"><span dir="auto">{{ __('finance_reports.periods.'.$row->report_type, ['start' => $row->period_start, 'end' => $row->period_end, 'month' => substr($row->period_start, 0, 7)]) }}</span></td>
                    <td data-label="{{ __('finance_reports.columns.file') }}"><bdi>{{ $row->original_name }}</bdi></td>
                    <td data-label="{{ __('finance_reports.columns.uploader') }}">{{ ($locale === 'ar' ? $row->uploader_name_ar : $row->uploader_name_en) ?: $row->uploader_name_ar }} <span class="small text-body-secondary">({{ __('finance_reports.roles.'.$row->uploader_role_key) }})</span></td>
                    <td data-label="{{ __('finance_reports.columns.uploaded_at') }}"><time dir="ltr" datetime="{{ str_replace(' ', 'T', substr((string) $row->created_at, 0, 19)) }}Z">{{ $local((string) $row->created_at) }}</time></td>
                    <td data-label="{{ __('finance_reports.columns.size') }}"><bdi dir="ltr">{{ number_format($row->size_bytes / 1024, 1) }} KB</bdi></td>
                    <td data-label="{{ __('finance_reports.columns.download') }}"><a class="btn btn-sm btn-outline-primary" href="{{ route($downloadRoute, ['id' => $row->id, 'lang' => $locale]) }}">{{ __('finance_reports.download') }}</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
