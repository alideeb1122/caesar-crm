@if($paginator->lastPage() > 1)
{{-- The position is plain text; only a usable previous/next is a button, an unavailable one is visibly disabled. --}}
<nav class="visa-request-pagination" aria-label="{{ __('visa_request_ui.pages') }}">
    <p class="text-body-secondary small mb-2">{{ __('visa_request_ui.page_of', ['current' => $paginator->currentPage(), 'last' => $paginator->lastPage(), 'total' => $paginator->total()]) }}</p>
    <div class="visa-request-actions">
        @if($paginator->onFirstPage())
            <span class="btn btn-sm btn-label-secondary disabled" aria-disabled="true"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_request_ui.previous') }}</span>
        @else
            <a class="btn btn-sm btn-outline-primary" href="{{ $paginator->previousPageUrl() }}" rel="prev"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_request_ui.previous') }}</a>
        @endif
        @if($paginator->hasMorePages())
            <a class="btn btn-sm btn-outline-primary" href="{{ $paginator->nextPageUrl() }}" rel="next">{{ __('visa_request_ui.next') }}<i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'left' : 'right' }}" aria-hidden="true"></i></a>
        @else
            <span class="btn btn-sm btn-label-secondary disabled" aria-disabled="true">{{ __('visa_request_ui.next') }}<i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'left' : 'right' }}" aria-hidden="true"></i></span>
        @endif
    </div>
</nav>
@elseif($paginator->total() > 0)
<p class="visa-request-total text-body-secondary small mb-0">{{ __('visa_request_ui.page_of', ['current' => 1, 'last' => 1, 'total' => $paginator->total()]) }}</p>
@endif
