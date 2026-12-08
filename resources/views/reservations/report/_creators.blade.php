{{-- S18-RES-REPORTS C: one section's totals per creating employee then currency, over every matching row; never across currencies. --}}
<div class="table-responsive mb-4">
    <table class="table visa-request-table" data-report-creators="{{ $section }}">
        <caption class="small text-body-secondary">{{ __('reservation_report.creators_title') }} — {{ __('reservation_report.creators_note') }}</caption>
        <thead><tr><th scope="col">{{ __('reservation_report.columns.creator') }}</th><th scope="col">{{ __('reservation_report.currency') }}</th>@foreach([...$counts, ...$money] as $field)<th scope="col">{{ __('reservation_report.columns.'.$field) }}</th>@endforeach</tr></thead>
        <tbody class="table-border-bottom-0">
        @foreach($rows as $total)
            <tr data-creator="{{ $total['creator_id'] }}" data-currency="{{ $total['currency'] }}">
                <th scope="row" data-label="{{ __('reservation_report.columns.creator') }}">{{ \App\Identity\AccountName::display($total['creator_ar'], $total['creator_en'], $locale) ?: '#'.$total['creator_id'] }}</th>
                <td data-label="{{ __('reservation_report.currency') }}"><bdi dir="ltr">{{ $total['currency'] }}</bdi></td>
                @foreach($counts as $field)<td data-label="{{ __('reservation_report.columns.'.$field) }}" data-field="{{ $field }}">{{ $total[$field] }}</td>@endforeach
                @foreach($money as $field)<td data-label="{{ __('reservation_report.columns.'.$field) }}" data-field="{{ $field }}">{!! $amount($total[$field], $total['currency']) !!}</td>@endforeach
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
