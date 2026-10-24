{{--
    Current review stage of one VisaRequestSearch row: from the active guard and the recorded initial-approval notice only, so
    "initially approved" is an administrative stage beside the stored business status, never a status change. $claims shows
    which head handles a claimed round (head view only).
--}}
@php
    $stageKey = $row->stage === 'awaiting_head' && ($claims ?? false) && $row->claimed_at !== null ? ((int) $row->claimed_by_me === 1 ? 'claimed_by_me' : 'claimed_by_other') : $row->stage;
    $tone = ['new' => 'primary', 'awaiting_employee' => 'warning', 'awaiting_head' => 'info', 'claimed_by_me' => 'info', 'claimed_by_other' => 'secondary',
        'change_request' => 'info', 'approved' => 'success', 'none' => 'secondary'][$stageKey];
@endphp
<span class="badge visa-request-stage bg-label-{{ $tone }}">{{ __((in_array($stageKey, ['new', 'approved'], true) ? 'visa_workspace' : 'visa_review_ui').'.stages.'.$stageKey, ['round' => $row->round_number]) }}</span>
@if($row->files_ready === null && in_array($row->stage, ['new', 'awaiting_head'], true))<span class="badge visa-request-stage bg-label-warning">{{ __('visa_workspace.files_pending') }}</span>@endif
