{{-- Recorded recipient periods, newest first; display only. $paginator holds the rows, $withDepartment adds the department column. --}}
@php
    $name = fn (object $row, string $who): string => (($locale === 'ar' ? $row->{$who.'_name_ar'} : $row->{$who.'_name_en'}) ?: ($row->{$who.'_name_ar'} ?: $row->{$who.'_name_en'})) ?: __('finance_recipients.unknown_user');
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $columns = [...($withDepartment ? ['department'] : []), 'event', 'email', 'from', 'until', 'by'];
@endphp
@if($paginator->isEmpty())
    <p class="mb-0" role="status">{{ __('finance_recipients.history_empty') }}</p>
@else
    <div class="table-responsive">
        <table class="table visa-request-table">
            <caption class="visually-hidden">{{ __('finance_recipients.history') }}</caption>
            <thead><tr>@foreach($columns as $column)<th scope="col">{{ __('finance_recipients.columns.'.$column) }}</th>@endforeach</tr></thead>
            <tbody class="table-border-bottom-0">
            @foreach($paginator as $row)
                <tr>
                    @if($withDepartment)<td data-label="{{ __('finance_recipients.columns.department') }}">{{ ($locale === 'ar' ? $row->department_name_ar : $row->department_name_en) ?: $row->department_name_ar }}</td>@endif
                    <td data-label="{{ __('finance_recipients.columns.event') }}">{{ __('finance_recipients.events.'.$row->event_type) }}</td>
                    <td data-label="{{ __('finance_recipients.columns.email') }}"><span dir="ltr" class="text-break">{{ $row->email_address }}</span></td>
                    <td data-label="{{ __('finance_recipients.columns.from') }}"><time dir="ltr" datetime="{{ str_replace(' ', 'T', $time($row->effective_from)) }}Z">{{ $time($row->effective_from) }}</time></td>
                    <td data-label="{{ __('finance_recipients.columns.until') }}">@if($row->effective_until === null)<span class="badge bg-label-success">{{ __('finance_recipients.open') }}</span>@else<time dir="ltr" datetime="{{ str_replace(' ', 'T', $time($row->effective_until)) }}Z">{{ $time($row->effective_until) }}</time>@endif</td>
                    <td data-label="{{ __('finance_recipients.columns.by') }}">{{ $name($row, 'created') }}@if($row->effective_until !== null) / {{ $name($row, 'ended') }}@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
