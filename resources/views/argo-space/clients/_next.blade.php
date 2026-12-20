{{-- ARGO-CLOSE-20: a client's next follow-up, the earliest open task (next_due); a legacy profile date without a task is marked as such and never overdue. --}}
@if(($client->next_due ?? null) !== null)
    <span dir="ltr">{{ $client->next_due }}</span>@if($client->next_due < $today)<span class="badge argo-overdue">{{ __('argo_clients.late') }}</span>@endif
@elseif($client->followup_on)
    <span dir="ltr">{{ substr((string) $client->followup_on, 0, 10) }}</span> <span class="badge bg-label-secondary">{{ __('argo_clients.legacy_date') }}</span>
@else
    {{ __('argo_clients.no_followup') }}
@endif
