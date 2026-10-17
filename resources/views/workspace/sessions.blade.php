<div class="page-heading"><div><h1 class="icon-heading"><x-workspace-icon name="sessions" />{{ __('owner.sessions') }}</h1><p>{{ __('owner.sessions_help') }}</p></div></div>
<div class="session-grid">
    @foreach($sessions as $session)
        <section class="card"><div class="card-body">
            <h2>{{ $session['device_name'] }} @if($session['current'])<span class="session-current">{{ __('owner.current') }}</span>@endif</h2>
            <dl>
                <dt>{{ __('owner.browser') }}</dt><dd dir="ltr">{{ $session['user_agent_summary'] }}</dd>
                <dt>{{ __('owner.ip') }}</dt><dd dir="ltr">{{ $session['ip_address'] }}</dd>
                <dt>{{ __('owner.created') }}</dt><dd dir="ltr">{{ $session['created_at'] }} UTC</dd>
                <dt>{{ __('owner.last_activity') }}</dt><dd dir="ltr">{{ $session['last_activity_at'] }} UTC</dd>
            </dl>
            @unless($session['current'])
                <form method="post" data-busy-form action="{{ route($sessionRole.'.sessions.revoke', ['id' => $session['id'], 'lang' => $locale]) }}">@csrf<x-vuexy-submit :label="__('owner.revoke')" :busy-label="__('owner_ui.revoking')" icon="logout" /></form>
            @endunless
        </div></section>
    @endforeach
</div>
<details class="card session-confirm"><summary>{{ __('owner.revoke_all') }}</summary><p>{{ __('owner.revoke_all_help') }}</p>
    <form method="post" data-busy-form action="{{ route($sessionRole.'.sessions.revoke-all', ['lang' => $locale]) }}">@csrf<x-vuexy-submit :label="__('owner.confirm_revoke_all')" :busy-label="__('owner_ui.revoking_all')" icon="logout" /></form>
</details>
