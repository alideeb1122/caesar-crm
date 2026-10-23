{{--
    Recorded entry-correction rounds only (Vuexy basic timeline): who returned, resubmitted, handled and decided, with each
    selected field's approved value, resubmitted value and note. Accepting never changes the status, so no status line is invented.
--}}
@php
    $person = fn (object $round, string $who): string => (($locale === 'ar' ? $round->{$who.'_name_ar'} : $round->{$who.'_name_en'}) ?: ($round->{$who.'_name_ar'} ?: $round->{$who.'_name_en'})) ?: __('visa_request_ui.unknown_actor');
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $label = fn (string $field): string => __('visa_request_ui.fields.'.($field === 'passports' ? 'passport_lines' : $field));
    $pointColors = ['awaiting_employee' => 'warning', 'awaiting_head' => 'info', 'accepted' => 'success', 'rejected' => 'danger', 'cancelled_by_void' => 'secondary'];
@endphp
<section class="card visa-request-wide" aria-labelledby="entry-history-title">
    <div class="card-header"><h2 id="entry-history-title" class="h5 mb-1"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('visa_review_ui.history_title') }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_review_ui.history_help') }}</p></div>
    <div class="card-body">
        @if($rounds === [])
            <p class="mb-0" role="status">{{ __('visa_review_ui.history_empty') }}</p>
        @else
            <ul class="timeline mb-0 visa-request-timeline">
                @foreach($rounds as $round)
                    <li class="timeline-item timeline-item-transparent">
                        <span class="timeline-point timeline-point-{{ $pointColors[$round->state] ?? 'secondary' }}"></span>
                        <div class="timeline-event">
                            <div class="timeline-header mb-2">
                                <h3 class="h6 mb-0">{{ __('visa_review_ui.round', ['round' => $round->round_number]) }} <span class="badge bg-label-{{ $pointColors[$round->state] ?? 'secondary' }}">{{ __('visa_review_ui.round_states.'.$round->state) }}</span></h3>
                            </div>
                            <p class="mb-1 small">{{ __('visa_review_ui.returned_by', ['name' => $person($round, 'returned'), 'time' => $time($round->returned_at), 'version' => $round->base_version]) }}</p>
                            <p class="mb-2"><span class="fw-medium">{{ __('visa_request_ui.reason') }}:</span> <span class="visa-request-notes" dir="auto">{{ $round->return_reason }}</span></p>
                            @if($round->resubmitted_at !== null)<p class="mb-1 small">{{ __('visa_review_ui.resubmitted_at', ['time' => $time($round->resubmitted_at)]) }}</p>@endif
                            @if($round->claimed_at !== null)<p class="mb-1 small">{{ __('visa_review_ui.claimed_by', ['name' => $round->claimed_by_me ? __('visa_review_ui.you') : $person($round, 'claimed'), 'time' => $time($round->claimed_at)]) }}</p>@endif
                            @if($round->decided_at !== null)<p class="mb-1 small">{{ __('visa_review_ui.decided_by', ['name' => $person($round, 'decided'), 'time' => $time($round->decided_at)]) }}</p>@endif
                            @if($round->decision_reason !== null)<p class="mb-2"><span class="fw-medium">{{ __('visa_review_ui.decision_reason') }}:</span> <span class="visa-request-notes" dir="auto">{{ $round->decision_reason }}</span></p>@endif
                            <div class="table-responsive">
                                <table class="table table-sm visa-request-table mb-0">
                                    <caption class="visually-hidden">{{ __('visa_review_ui.round', ['round' => $round->round_number]) }}</caption>
                                    <thead><tr>@foreach(['field', 'before', 'proposed', 'note'] as $column)<th scope="col">{{ __('visa_review_ui.'.$column) }}</th>@endforeach</tr></thead>
                                    <tbody class="table-border-bottom-0">
                                    @foreach($round->fields as $field)
                                        <tr>
                                            <td class="fw-medium" data-label="{{ __('visa_review_ui.field') }}">{{ $label($field->key) }}</td>
                                            <td data-label="{{ __('visa_review_ui.before') }}">@include('visa.reviews._value', ['field' => $field->key, 'value' => $field->before, 'names' => $field->before_names ?? null, 'files' => $field->before_files ?? null])</td>
                                            <td data-label="{{ __('visa_review_ui.proposed') }}">@if($field->proposed_given)@include('visa.reviews._value', ['field' => $field->key, 'value' => $field->proposed, 'names' => $field->proposed_names ?? null, 'files' => $field->proposed_files ?? null])@else<span class="text-body-secondary">{{ __('visa_review_ui.not_resubmitted') }}</span>@endif</td>
                                            <td data-label="{{ __('visa_review_ui.note') }}">@if($field->note !== null)<span class="visa-request-notes" dir="auto">{{ $field->note }}</span>@else<span class="text-body-secondary">—</span>@endif</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
