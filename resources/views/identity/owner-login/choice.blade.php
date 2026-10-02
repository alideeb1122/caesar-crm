@extends('identity.owner-login.layout')
@section('content')
<h1>{{ __('login.choice_title') }}</h1>
<p>{{ __('login.choice_help') }}</p>
@forelse($sessions as $session)
    <section>
        <h2>{{ $session['device_name'] }}</h2>
        <p dir="ltr">{{ $session['user_agent_summary'] }}</p>
        <p>{{ __('owner.last_activity') }}: <time dir="ltr">{{ $session['last_activity_at'] }} UTC</time></p>
        <form method="post" action="{{ route('login.sessions.revoke', ['id' => $session['id'], 'lang' => $locale]) }}">
            @csrf<button class="secondary" type="submit">{{ __('login.revoke_and_restart') }}</button>
        </form>
    </section>
@empty
    <p>{{ __('login.restart_after_choice') }}</p>
@endforelse
<p><a href="{{ route('login', ['lang' => $locale]) }}">{{ __('login.restart') }}</a></p>
@endsection
