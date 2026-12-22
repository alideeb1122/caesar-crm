{{-- The heads' two Argo inboxes: tickets sent to Argo, and the employees' internal reports with their live waiting count. --}}
<nav class="nav nav-pills gap-2 mb-6 flex-wrap" aria-label="{{ __('argo_reports.views') }}" data-argo-tabs>
    <a @class(['nav-link', 'active' => $tab === 'tickets']) href="{{ route('staff.argo.index', ['lang' => $locale]) }}" @if($tab === 'tickets') aria-current="page" @endif><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('argo_reports.tab_tickets') }}</a>
    <a @class(['nav-link d-inline-flex align-items-center gap-1', 'active' => $tab === 'reports']) href="{{ route('staff.argo.reports.index', ['lang' => $locale]) }}" @if($tab === 'reports') aria-current="page" @endif><i class="ti tabler-messages" aria-hidden="true"></i> {{ __('argo_reports.tab_reports') }} @include('notifications._nav-attention', ['attention' => 'argo_reports'])</a>
</nav>
