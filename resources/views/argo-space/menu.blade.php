    {{-- ARGO-SPACE-2: each entry appears only with the permission its screen checks again on the server. The Owner's access
         screens include this menu without a reader scope; the Owner reaches everything. --}}
    @php
        $reach ??= \App\ArgoWorkspace\Reach::owner((int) $workspaceUser->id);
    @endphp
    <ul class="menu-inner py-1" data-workspace-links="{{ $workspaceRole }}">
        @if($reach->mayClients('see'))
            @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route($workspaceRole.'.argo-space.sales', ['lang' => $locale]), 'label' => __('argo_home.sales.title'), 'icon' => 'smart-home',
                'active' => request()->routeIs($workspaceRole.'.argo-space.sales') || (request()->routeIs($workspaceRole.'.argo-space') && $reach->landing() === 'sales')]])
            @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route($workspaceRole.'.argo-space.clients', ['lang' => $locale]), 'label' => __('argo_clients.directory'), 'icon' => 'folder',
                'active' => request()->routeIs($workspaceRole.'.argo-space.clients', $workspaceRole.'.argo-space.clients.show', $workspaceRole.'.argo-space.clients.create', $workspaceRole.'.argo-space.clients.edit')]])
            @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route($workspaceRole.'.argo-space.clients.pipeline', ['lang' => $locale]), 'label' => __('argo_clients.pipeline'), 'icon' => 'trending-up',
                'active' => request()->routeIs($workspaceRole.'.argo-space.clients.pipeline')]])
            @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route($workspaceRole.'.argo-space.followups', ['lang' => $locale]), 'label' => __('argo_clients.followups.centre'), 'icon' => 'clock',
                'attention' => 'argo_followups', 'active' => request()->routeIs($workspaceRole.'.argo-space.followups*')]])
        @endif
        @if($reach->departments() !== [])
            @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route($workspaceRole.'.argo-space.daily', ['lang' => $locale]), 'label' => __('argo_home.daily.my_day'), 'icon' => 'calendar-stats',
                'active' => request()->routeIs($workspaceRole.'.argo-space.daily')]])
        @endif
        @if($workspaceRole === 'owner')
            @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route('owner.argo-access.index', ['lang' => $locale]), 'label' => __('argo_space.manage'), 'icon' => 'users', 'active' => request()->routeIs('owner.argo-access.*') && !request()->routeIs('owner.argo-access.history')]])
            @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route('owner.argo-access.history', ['lang' => $locale]), 'label' => __('argo_space.log'), 'icon' => 'list-check', 'active' => request()->routeIs('owner.argo-access.history')]])
        @else
            @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route('staff.argo-space.access', ['lang' => $locale]), 'label' => __('argo_space.my_access'), 'icon' => 'lock',
                'active' => request()->routeIs('staff.argo-space.access') || (request()->routeIs('staff.argo-space') && $reach->landing() === 'access')]])
        @endif
        @include('layouts.partials.workspace-nav-link', ['link' => ['url' => route($workspaceRole.'.home', ['lang' => $locale]), 'label' => __('argo_space.return'), 'icon' => 'arrow-left', 'active' => false, 'marker' => 'data-space-switch=caesar']])
    </ul>
