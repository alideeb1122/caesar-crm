{{-- ARGO-SPACE-1: one branch or team with its archive or restore command, based on the version shown. --}}
<span class="d-inline-flex flex-wrap align-items-center gap-2">
    <span class="{{ $kind === 'branch' ? 'fw-semibold' : '' }}"><bdi>{{ $locale === 'ar' ? $place->name_ar : $place->name_en }}</bdi></span>
    @if($place->status === 'archived')<span class="badge bg-label-secondary">{{ __('argo_workspace.archived') }}</span>@endif
    <form method="post" action="{{ route('owner.argo-access.places.status', ['kind' => $kind, 'id' => $place->id, 'lang' => $locale]) }}" data-busy-form class="d-inline">
        @csrf
        <input type="hidden" name="version" value="{{ $place->version }}"><input type="hidden" name="active" value="{{ $place->status === 'archived' ? '1' : '0' }}">
        <button class="btn btn-sm btn-link p-0" type="submit">{{ __('argo_workspace.'.($place->status === 'archived' ? 'restore' : 'archive')) }}</button>
    </form>
</span>
