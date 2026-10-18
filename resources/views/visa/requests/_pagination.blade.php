@if($paginator->lastPage() > 1)
<nav class="visa-request-pagination" aria-label="{{ __('visa_request_ui.pages') }}">
    <ul class="pagination mb-0">
        <li class="page-item {{ $paginator->onFirstPage() ? 'disabled' : '' }}">@if($paginator->onFirstPage())<span class="page-link">{{ __('visa_request_ui.previous') }}</span>@else<a class="page-link" href="{{ $paginator->previousPageUrl() }}" rel="prev">{{ __('visa_request_ui.previous') }}</a>@endif</li>
        <li class="page-item active"><span class="page-link" aria-current="page">{{ __('visa_request_ui.page_of', ['current' => $paginator->currentPage(), 'last' => $paginator->lastPage(), 'total' => $paginator->total()]) }}</span></li>
        <li class="page-item {{ $paginator->hasMorePages() ? '' : 'disabled' }}">@if($paginator->hasMorePages())<a class="page-link" href="{{ $paginator->nextPageUrl() }}" rel="next">{{ __('visa_request_ui.next') }}</a>@else<span class="page-link">{{ __('visa_request_ui.next') }}</span>@endif</li>
    </ul>
</nav>
@elseif($paginator->total() > 0)
<p class="visa-request-total text-body-secondary small mb-0">{{ __('visa_request_ui.page_of', ['current' => 1, 'last' => 1, 'total' => $paginator->total()]) }}</p>
@endif
