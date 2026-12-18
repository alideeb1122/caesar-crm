    <ul class="menu-inner py-1" data-workspace-links="{{ $workspaceRole }}">
        @include('layouts.partials.workspace-nav-link', ['link' => ['url' => $workspaceHomeUrl, 'label' => __('argo_space.overview'), 'icon' => 'smart-home', 'active' => request()->routeIs('*.argo-space')]])
        @if($workspaceRole === 'owner')
            @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route('owner.argo-access.index', ['lang' => $locale]), 'label' => __('argo_space.manage'), 'icon' => 'users', 'active' => request()->routeIs('owner.argo-access.*') && !request()->routeIs('owner.argo-access.history')]])
            @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route('owner.argo-access.history', ['lang' => $locale]), 'label' => __('argo_space.log'), 'icon' => 'list-check', 'active' => request()->routeIs('owner.argo-access.history')]])
        @endif
        @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route($workspaceRole.'.home', ['lang' => $locale]), 'label' => __('argo_space.return'), 'icon' => 'arrow-left', 'active' => false]])
    </ul>
