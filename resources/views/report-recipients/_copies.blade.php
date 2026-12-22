{{-- CRM-V5-22: how many private copies of one report reached the Owner's additional recipients; never an address. --}}
@if(($copies ?? null) !== null)
    <div class="small text-body-secondary" data-report-copies="{{ $copies['delivered'] }}/{{ $copies['total'] }}">{{ __('report_recipients.copies', ['delivered' => $copies['delivered'], 'total' => $copies['total']]) }}@if($copies['uncertain'] > 0) {{ __('report_recipients.copies_uncertain', ['count' => $copies['uncertain']]) }}@endif</div>
@endif
