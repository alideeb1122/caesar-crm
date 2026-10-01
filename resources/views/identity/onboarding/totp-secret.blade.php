@extends('identity.onboarding.layout')
@section('content')
<h1>{{ __('onboarding.totp_title') }}</h1>
<p>{{ __('onboarding.totp_help') }}</p>
<h2>{{ __('onboarding.secret') }}</h2>
<code class="secret" dir="ltr">{{ $secret }}</code>
<h2>{{ __('onboarding.uri') }}</h2>
<code class="configuration" dir="ltr">{{ $uri }}</code>
<form method="post" action="{{ route('onboarding.totp.confirm', ['lang' => $locale]) }}">
    @csrf
    @include('identity.onboarding.code-field')
    <button type="submit">{{ __('onboarding.confirm') }}</button>
</form>
<p><a href="{{ route('onboarding.step', ['lang' => $locale]) }}">{{ __('onboarding.back') }}</a></p>
@endsection
