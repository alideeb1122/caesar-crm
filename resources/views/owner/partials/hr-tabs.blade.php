{{-- HR-WORKSPACE: the Owner's two read-only HR sections. --}}
<nav class="nav nav-pills gap-2 mb-6 flex-wrap" aria-label="{{ __('hr_workspace.owner.tabs_label') }}" data-owner-hr-tabs>
    @foreach(['summaries' => ['owner.hr.summaries.index', 'mail'], 'complaints' => ['owner.hr.complaints.index', 'messages']] as $tab => [$tabRoute, $tabIcon])
        <a class="nav-link {{ $hrTab === $tab ? 'active' : '' }}" href="{{ route($tabRoute, ['lang' => $locale]) }}" @if($hrTab === $tab) aria-current="page" @endif><i class="ti tabler-{{ $tabIcon }}" aria-hidden="true"></i> {{ __('hr_workspace.owner.tabs.'.$tab) }}</a>
    @endforeach
</nav>
