@extends('identity.owner-login.layout')
@section('content')
<h1>{{ __('login.choice_title') }}</h1>
<p>{{ __('login.choice_help') }}</p>
@forelse($sessions as $session)
    <section>
        <h2 class="icon-label"><x-owner-icon name="sessions" />{{ $session['device_name'] }}</h2>
        <p dir="ltr">{{ $session['user_agent_summary'] }}</p>
        <p>{{ __('owner.last_activity') }}: <time dir="ltr">{{ $session['last_activity_at'] }} UTC</time></p>
        <form method="post" data-busy-form action="{{ route('staff.login.sessions.revoke', ['id' => $session['id'], 'lang' => $locale]) }}">
            @csrf<x-submit-button :label="__('login.revoke_and_restart')" :busy-label="__('owner_ui.revoking')" icon="logout" />
        </form>
    </section>
@empty
    <p>{{ __('login.restart_after_choice') }}</p>
@endforelse
<p><a href="{{ route('staff.login', ['lang' => $locale]) }}">{{ __('login.restart') }}</a></p>
@endsection
