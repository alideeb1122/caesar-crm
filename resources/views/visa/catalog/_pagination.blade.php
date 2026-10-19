@if($paginator->lastPage() > 1)
<nav class="visa-catalog-pagination" aria-label="{{ __('visa_catalog.pages') }}">
    <ul class="pagination mb-0">
        <li class="page-item {{ $paginator->onFirstPage() ? 'disabled' : '' }}">@if($paginator->onFirstPage())<span class="page-link" aria-disabled="true">{{ __('visa_catalog.previous') }}</span>@else<a class="page-link" href="{{ $paginator->previousPageUrl() }}" rel="prev">{{ __('visa_catalog.previous') }}</a>@endif</li>
        <li class="page-item {{ $paginator->hasMorePages() ? '' : 'disabled' }}">@if($paginator->hasMorePages())<a class="page-link" href="{{ $paginator->nextPageUrl() }}" rel="next">{{ __('visa_catalog.next') }}</a>@else<span class="page-link" aria-disabled="true">{{ __('visa_catalog.next') }}</span>@endif</li>
    </ul>
    <p class="text-body-secondary small mt-3 mb-0" aria-live="polite">{{ __('visa_catalog.page_of', ['current' => $paginator->currentPage(), 'last' => $paginator->lastPage(), 'total' => $paginator->total()]) }}</p>
</nav>
@endif
