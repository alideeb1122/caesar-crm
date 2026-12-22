{{-- The answers ArgoReports returned for this viewer; a private note reaches a head's page only. --}}
<section class="card mb-6" aria-labelledby="argo-report-messages-title">
    <div class="card-header"><h2 id="argo-report-messages-title" class="h5 mb-0"><i class="ti tabler-messages" aria-hidden="true"></i> {{ __('argo_reports.messages') }}</h2></div>
    <div class="card-body">
        @if($report->messages === [])
            <p class="mb-0 text-body-secondary" role="status" data-argo-report-no-messages>{{ __('argo_reports.no_messages') }}</p>
        @else
            <ol class="list-unstyled d-grid gap-3 mb-0">
                @foreach($report->messages as $message)
                    <li class="argo-outcome" data-argo-report-message="{{ $message->kind }}">
                        <p class="d-flex flex-wrap align-items-center gap-2 mb-2 small">
                            <span class="badge bg-label-{{ match ($message->kind) { 'solution' => 'success', 'note' => 'secondary', default => 'info' } }}">@if($message->kind === 'note')<i class="ti tabler-lock" aria-hidden="true"></i> @endif{{ __('argo_reports.kinds.'.$message->kind) }}</span>
                            <span>{{ \App\Identity\AccountName::display($message->author_ar, $message->author_en, $locale) }}</span>
                            <span class="text-body-secondary" dir="ltr">{{ \App\Argo\ArgoTickets::local($message->created_at) }}</span>
                        </p>
                        <p class="argo-description mb-0" dir="auto">{{ $message->body }}</p>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
</section>
