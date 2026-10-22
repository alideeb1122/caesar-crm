{{--
    Recorded change requests only (Vuexy basic timeline): each proposal with who sent, handled and decided it, the employee
    note, the head's reason, the compared rows, the version an approval produced and its real financial notification status.
--}}
@php
    $person = fn (object $row, string $who): string => (($locale === 'ar' ? $row->{$who.'_name_ar'} : $row->{$who.'_name_en'}) ?: ($row->{$who.'_name_ar'} ?: $row->{$who.'_name_en'})) ?: __('visa_request_ui.unknown_actor');
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $colors = ['pending' => 'info', 'awaiting_head' => 'info', 'rejected' => 'danger', 'approved' => 'success', 'cancelled_by_void' => 'secondary'];
@endphp
<section class="card visa-request-wide" aria-labelledby="change-history-title">
    <div class="card-header"><h2 id="change-history-title" class="h5 mb-1"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('visa_change_ui.history_title') }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_change_ui.history_help') }}</p></div>
    <div class="card-body">
        @if($changes === [])
            <p class="mb-0" role="status">{{ __('visa_change_ui.history_empty') }}</p>
        @else
            @foreach($changes as $number => $change)
                <h3 class="h6 mb-3 @if(! $loop->first) mt-6 @endif">{{ __('visa_change_ui.change', ['number' => $number + 1]) }} <span class="badge bg-label-{{ $colors[$change->state] ?? 'secondary' }}">{{ __('visa_change_ui.change_states.'.$change->state) }}</span></h3>
                @if($change->claimed_at !== null)<p class="mb-2 small">{{ __('visa_change_ui.claimed_by', ['name' => $change->claimed_by_me ? __('visa_change_ui.you') : $person($change, 'claimed'), 'time' => $time($change->claimed_at)]) }}</p>@endif
                <ul class="timeline mb-0 visa-request-timeline">
                    @foreach($change->proposals as $proposal)
                        <li class="timeline-item timeline-item-transparent">
                            <span class="timeline-point timeline-point-{{ $colors[$proposal->state] ?? 'secondary' }}"></span>
                            <div class="timeline-event">
                                <div class="timeline-header mb-2">
                                    <h4 class="h6 mb-0">{{ __('visa_change_ui.proposal', ['proposal' => $proposal->proposal_number]) }} <span class="badge bg-label-{{ $colors[$proposal->state] ?? 'secondary' }}">{{ __('visa_change_ui.proposal_states.'.$proposal->state) }}</span></h4>
                                </div>
                                <p class="mb-1 small">{{ __('visa_change_ui.sent_by', ['name' => $person($proposal, 'created'), 'time' => $time($proposal->submitted_at)]) }}</p>
                                @if($proposal->employee_note !== null)<p class="mb-2"><span class="fw-medium">{{ __('visa_change_ui.note_from_employee') }}:</span> <span class="visa-request-notes" dir="auto">{{ $proposal->employee_note }}</span></p>@endif
                                @if($proposal->decided_at !== null)<p class="mb-1 small">{{ __('visa_change_ui.decided_by', ['name' => $person($proposal, 'decided'), 'time' => $time($proposal->decided_at)]) }}</p>@endif
                                @if($proposal->decision_reason !== null)<p class="mb-2"><span class="fw-medium">{{ __('visa_change_ui.decision_reason') }}:</span> <span class="visa-request-notes" dir="auto">{{ $proposal->decision_reason }}</span></p>@endif
                                @if($proposal->version !== null)
                                    <p class="mb-1 small">{{ __('visa_change_ui.approved_version', ['version' => $proposal->version]) }}</p>
                                    <p class="mb-2 small"><span class="fw-medium">{{ __('visa_change_ui.finance') }}:</span>
                                        <span class="badge bg-label-{{ $proposal->finance_status === 'delivered' ? 'success' : 'secondary' }}">{{ $proposal->finance_status !== null && \Illuminate\Support\Facades\Lang::has('visa_change_ui.finance_statuses.'.$proposal->finance_status) ? __('visa_change_ui.finance_statuses.'.$proposal->finance_status) : __('visa_change_ui.finance_none') }}</span></p>
                                @endif
                                @include('visa.changes._comparison', ['proposal' => $proposal, 'caption' => __('visa_change_ui.proposal', ['proposal' => $proposal->proposal_number])])
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endforeach
        @endif
    </div>
</section>
