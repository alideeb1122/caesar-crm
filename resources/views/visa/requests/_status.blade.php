{{--
    The stored business status of one request as a Vuexy label badge. The tone only echoes the written label; an unknown key is
    shown as stored, never translated into another status.
--}}
@php
    $statusTone = ['submitted' => 'primary', 'under_review' => 'warning', 'issued' => 'success', 'rejected' => 'danger',
        'rejected_non_refundable' => 'danger', 'cancelled' => 'secondary'][$status] ?? 'secondary';
@endphp
<span class="badge visa-request-stage bg-label-{{ $statusTone }}">{{ \Illuminate\Support\Facades\Lang::has('visa_request_ui.statuses.'.$status) ? __('visa_request_ui.statuses.'.$status) : $status }}</span>
