{{-- One period's per-currency money rows: $rows is a list of [?label, currency, amounts]; $columns maps amount keys to labels. --}}
@if($rows === [])
    <p class="small text-body-secondary mb-0" role="status" data-dashboard-empty>{{ __('executive_dashboard.empty') }}</p>
@else
    <table class="table table-sm executive-dashboard-table mb-0">
        <caption class="visually-hidden">{{ $caption }}</caption>
        <thead><tr>
            @if($label !== null)<th scope="col">{{ $label }}</th>@endif
            <th scope="col">{{ __('executive_dashboard.currency') }}</th>
            <th scope="col">{{ __('executive_dashboard.count') }}</th>
            @foreach($columns as $title)<th scope="col">{{ $title }}</th>@endforeach
        </tr></thead>
        <tbody>
            @foreach($rows as [$rowLabel, $currency, $amounts])
                <tr>
                    @if($label !== null)<th scope="row" data-label="{{ $label }}">{{ $rowLabel }}</th>@endif
                    <td data-label="{{ __('executive_dashboard.currency') }}"><bdi dir="ltr">{{ $currency }}</bdi></td>
                    <td data-label="{{ __('executive_dashboard.count') }}"><bdi dir="ltr">{{ $amounts['count'] }}</bdi></td>
                    @foreach($columns as $key => $title)<td data-label="{{ $title }}"><bdi dir="ltr" data-money="{{ $key }}">{{ $amounts[$key] }}</bdi></td>@endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
