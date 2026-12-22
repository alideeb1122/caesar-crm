@php
    $inSpace = request()->routeIs('*.argo-space', '*.argo-space.*', 'owner.argo-access.*');
    $spaceUrl = route($workspaceRole.'.argo-space', ['lang' => $locale]);
    $caesarUrl = route($workspaceRole.'.home', ['lang' => $locale]);
@endphp
<button type="button" class="app-brand-link space-trigger" popovertarget="space-choice" aria-label="{{ __('argo_space.switch') }}">
    @if($inSpace)
        <img class="space-logo" src="{{ asset('ui/vuexy/brand/argo.png') }}" alt="Argo Fly">
    @else
        <img class="caesar-logo" src="{{ asset('ui/vuexy/brand/emblem.webp') }}" width="45" height="48" alt="{{ __('caesar_ui.brand') }}">
        <span class="app-brand-text demo menu-text fw-bold ms-3">{{ __('caesar_ui.brand') }}</span>
    @endif
    <i class="ti tabler-chevron-down menu-text ms-2" aria-hidden="true"></i>
</button>
<section popover id="space-choice" aria-labelledby="space-heading">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 mb-0" id="space-heading">{{ __('argo_space.switch') }}</h2>
        <button type="button" class="btn-close" aria-label="{{ __('caesar_ui.dismiss') }}" popovertarget="space-choice" popovertargetaction="hide"></button>
    </div>
    {{-- CRM-MOTION-21: data-space-switch asks workspace-motion.js for the V5 plane reveal when the link changes space. --}}
    <a class="space-option" href="{{ $caesarUrl }}" @if(!$inSpace) aria-current="true" @else data-space-switch="caesar" @endif>
        <img width="46" height="42" src="{{ asset('ui/vuexy/brand/emblem.webp') }}" alt="">
        {{ $inSpace ? __('argo_space.return') : __('caesar_ui.brand') }}
    </a>
    <a class="space-option" href="{{ $spaceUrl }}" @if($inSpace) aria-current="true" @else data-space-switch="argo" @endif>
        <img width="46" height="42" src="{{ asset('ui/vuexy/brand/argo.png') }}" alt="">
        {{ $inSpace ? __('argo_space.title') : __('argo_space.enter') }}
        @if(! $inSpace)@include('notifications._nav-attention', ['attention' => 'argo_followups'])@endif
    </a>
</section>
