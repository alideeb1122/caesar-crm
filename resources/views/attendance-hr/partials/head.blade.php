{{-- Heading, assets, the stored unknown request (check or same-request retry only) and the command error summary. --}}
@include('attendance.partials.assets', ['withScript' => $withScript ?? false])
<link rel="stylesheet" href="{{ asset('css/attendance-hr.css').'?v='.substr(hash_file('sha256', public_path('css/attendance-hr.css')), 0, 12) }}">
<div class="page-heading">
    <div><h1>{{ $heading }}</h1><p>{{ __('attendance_hr_ui.help') }}</p></div>
</div>
@if(is_array($pending ?? null))
    <div class="alert alert-warning attendance-pending" role="alert">
        <h2 class="h6 mb-2">{{ __('attendance_hr_ui.pending_title') }}</h2>
        <p class="mb-3">{{ __('attendance_hr_ui.pending_text') }}</p>
        <div class="attendance-actions">
            @foreach(['check' => ['search', 'attendance_ui.check_outcome', 'btn-warning'], 'retry' => ['history', 'attendance_ui.retry_same', 'btn-outline-warning']] as $action => [$icon, $label, $class])
                <form data-busy-form method="post" action="{{ route('staff.attendance-hr.pending', ['lang' => $locale]) }}">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $pending['key'] }}">
                    <input type="hidden" name="action" value="{{ $action }}">
                    <button type="submit" class="btn {{ $class }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i><span>{{ __($label) }}</span></button>
                </form>
            @endforeach
            <a class="btn btn-outline-secondary" href="{{ $pending['back'] }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i><span>{{ __('attendance_hr_ui.pending_open') }}</span></a>
        </div>
    </div>
@endif
@if($commandErrors->any())
    <div class="alert alert-danger" role="alert" tabindex="-1" data-error-summary>
        <strong>{{ __('attendance_ui.check_fields') }}</strong>
        <ul class="mb-0">
            @foreach($commandErrors->getMessages() as $field => $messages)
                @foreach($messages as $message)<li>@if(isset($fieldPrefix) && in_array($field, ['start_at', 'end_at', 'reason', 'confirm', 'attest', 'department_id', 'type'], true))<a href="#{{ $fieldPrefix }}{{ $field }}">{{ $message }}</a>@else{{ $message }}@endif</li>@endforeach
            @endforeach
        </ul>
    </div>
@endif
<p class="small text-body-secondary">{{ __('attendance_hr_ui.timezone_note') }}</p>
