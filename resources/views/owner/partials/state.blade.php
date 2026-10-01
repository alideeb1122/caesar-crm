@if ($state === 'loading')
    <div class="state loading" aria-busy="true">
        <p>{{ __('owner_preview.loading_hint') }}</p>
        <div class="skeleton" aria-hidden="true"></div>
        <div class="skeleton short" aria-hidden="true"></div>
    </div>
@elseif ($state === 'failure')
    <div class="state failure" role="status">
        <strong>{{ __('owner_preview.failure_title') }}</strong>
        <p>{{ __('owner_preview.failure_hint') }}</p>
        <button type="button" disabled>{{ __('owner_preview.retry') }}</button>
    </div>
@else
    <div class="state empty">
        <strong>{{ __('owner_preview.'.$emptyTitle) }}</strong>
        @isset($emptyHint)<p>{{ __('owner_preview.'.$emptyHint) }}</p>@endisset
    </div>
@endif
