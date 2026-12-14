{{-- The day's grouped Argo follow-up popup, returned once per head and Damascus day by ArgoController::reminder. --}}
<dialog class="argo-reminder" aria-labelledby="argo-reminder-title" aria-describedby="argo-reminder-intro" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}" data-argo-reminder-dialog>
    <div class="argo-reminder-head">
        <h2 id="argo-reminder-title" class="h5 mb-0"><i class="ti tabler-clock" aria-hidden="true"></i> {{ __('argo.reminder.title') }}</h2>
    </div>
    <p id="argo-reminder-intro" class="mb-3">{{ __('argo.reminder.intro', ['count' => $reminder['count']]) }}</p>
    <ul class="list-unstyled argo-reminder-list mb-3">
        @foreach($reminder['tickets'] as $ticket)
            <li data-argo-reminder-ticket="{{ $ticket->reference }}">
                <a href="{{ route('staff.argo.show', ['reference' => $ticket->reference, 'lang' => $locale]) }}"><span dir="ltr">{{ $ticket->reference }}</span> · <span dir="auto">{{ $ticket->title }}</span></a>
                <span class="small text-body-secondary d-block">{{ __('argo.statuses.'.$ticket->status) }} · {{ __('argo.reminder.since', ['time' => \App\Argo\ArgoTickets::local($ticket->submitted_at)]) }}</span>
            </li>
        @endforeach
    </ul>
    @if($reminder['count'] > count($reminder['tickets']))<p class="small mb-3">{{ __('argo.reminder.more', ['count' => $reminder['count'] - count($reminder['tickets'])]) }}</p>@endif
    <div class="argo-reminder-actions">
        <a class="btn btn-primary" href="{{ route('staff.argo.index', ['lang' => $locale]) }}">{{ __('argo.reminder.open_list') }}</a>
        <button type="button" class="btn btn-label-secondary" data-argo-reminder-close>{{ __('argo.reminder.close') }}</button>
    </div>
</dialog>
