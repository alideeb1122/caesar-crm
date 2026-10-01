@extends('identity.onboarding.layout')
@section('content')
<h1>{{ __('onboarding.recovery_title') }}</h1>
<p>{{ __('onboarding.recovery_help') }}</p>
<ol class="recovery-codes" dir="ltr">@foreach($codes as $code)<li>{{ $code }}</li>@endforeach</ol>
<form method="post" action="{{ route('onboarding.totp.acknowledge', ['lang' => $locale]) }}">
    @csrf
    <input type="hidden" name="set_version" value="{{ $set_version }}">
    <button type="submit">{{ __('onboarding.saved') }}</button>
</form>
@endsection
