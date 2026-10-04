<nav class="breadcrumbs" aria-label="{{ __('owner_workspace.breadcrumbs') }}">
    <a href="{{ $overviewUrl }}">{{ __('owner_preview.overview') }}</a>
    <span aria-hidden="true">/</span>
    <span>{{ __('owner_preview.'.$current) }}</span>
</nav>
<div class="page-heading">
    <div><h1 class="icon-heading"><x-owner-icon :name="$current" />{{ __('owner_preview.'.$current) }}</h1><p>{{ __('owner_workspace.'.$current.'_description') }}</p></div>
    <span class="status">{{ __('owner_preview.not_connected') }}</span>
</div>
@if ($state === 'denied')
    <section class="panel denied" aria-labelledby="denied-title">
        <h2 id="denied-title">{{ __('owner_preview.denied_title') }}</h2>
        <p>{{ __('owner_preview.denied_hint') }}</p>
    </section>
@else
    <section class="panel workspace-panel" aria-labelledby="workspace-title">
        <div class="panel-heading"><h2 id="workspace-title">{{ __('owner_workspace.connection_title') }}</h2></div>
        @include('owner.partials.state', ['emptyTitle' => 'not_connected', 'emptyHint' => null])
        <p class="workspace-explanation">{{ __('owner_workspace.unconnected') }}</p>
        <p class="workspace-explanation">{{ __('owner_workspace.no_actions') }}</p>
    </section>
@endif
