{{-- The Owner mail outcome of one sent report: delivered, failed, uncertain or in progress, never shown as sent unless accepted. --}}
<span class="badge bg-label-{{ match ($report->state) { 'delivered' => 'success', 'failed' => 'danger', default => 'warning' } }}" data-report-delivery="{{ $report->state }}">{{ __('department_reports.delivery.'.$report->state) }}</span>
@if(in_array($report->state, ['failed', 'unknown'], true) && $report->delivery_error !== null)
    <div class="small text-body-secondary" data-report-delivery-error="{{ $report->delivery_error }}">{{ __('department_reports.errors.'.$report->delivery_error) }}</div>
@endif
@include('report-recipients._copies', ['copies' => $report->copies ?? null])
