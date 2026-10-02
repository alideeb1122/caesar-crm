@extends('owner.layout')
@section('content')
<div class="page-heading"><div><h1>{{ __('owner.sessions') }}</h1><p>{{ __('owner.sessions_help') }}</p></div></div>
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
                <form method="post" action="{{ route('owner.sessions.revoke', ['id' => $session['id'], 'lang' => $locale]) }}">
                    @csrf<button type="submit">{{ __('owner.revoke') }}</button>
                </form>
            @endunless
        </article>
    @endforeach
</section>
<details>
    <summary>{{ __('owner.revoke_all') }}</summary>
    <p>{{ __('owner.revoke_all_help') }}</p>
    <form method="post" action="{{ route('owner.sessions.revoke-all', ['lang' => $locale]) }}">@csrf<button type="submit">{{ __('owner.confirm_revoke_all') }}</button></form>
</details>
@endsection
