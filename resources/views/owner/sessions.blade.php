@extends('owner.layout')
@section('content')
<div class="page-heading"><div><h1 class="icon-heading"><x-owner-icon name="sessions" />{{ __('owner.sessions') }}</h1><p>{{ __('owner.sessions_help') }}</p></div></div>
<section class="panel session-list">
    @foreach($sessions as $session)
        <article>
            <h2>{{ $session['device_name'] }} @if($session['current'])<span class="status">{{ __('owner.current') }}</span>@endif</h2>
            <dl>
                <dt>{{ __('owner.browser') }}</dt><dd dir="ltr">{{ $session['user_agent_summary'] }}</dd>
                <dt>{{ __('owner.ip') }}</dt><dd dir="ltr">{{ $session['ip_address'] }}</dd>
                <dt>{{ __('owner.created') }}</dt><dd dir="ltr">{{ $session['created_at'] }} UTC</dd>
                <dt>{{ __('owner.last_activity') }}</dt><dd dir="ltr">{{ $session['last_activity_at'] }} UTC</dd>
            </dl>
            @unless($session['current'])
                <form method="post" data-busy-form action="{{ route('owner.sessions.revoke', ['id' => $session['id'], 'lang' => $locale]) }}">
                    @csrf<x-submit-button :label="__('owner.revoke')" :busy-label="__('owner_ui.revoking')" icon="logout" />
                </form>
            @endunless
        </article>
    @endforeach
</section>
<details>
    <summary>{{ __('owner.revoke_all') }}</summary>
    <p>{{ __('owner.revoke_all_help') }}</p>
    <form method="post" data-busy-form action="{{ route('owner.sessions.revoke-all', ['lang' => $locale]) }}">@csrf<x-submit-button :label="__('owner.confirm_revoke_all')" :busy-label="__('owner_ui.revoking_all')" icon="logout" /></form>
</details>
@endsection
