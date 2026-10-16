@extends('identity.password-recovery.layout', ['recoveryRoute' => 'password.forgot'])
@section('content')
<h1>{{ __('password_recovery.forgot_title') }}</h1>
<p>{{ __('password_recovery.forgot_intro') }}</p>
<form method="post" data-busy-form action="{{ route('password.request', ['lang' => $locale]) }}">
    @csrf
    <div class="field"><label for="account_code">{{ __('login.account_code') }}</label><div class="input-wrap"><i class="ti tabler-user" aria-hidden="true"></i><input id="account_code" name="account_code" dir="ltr" autocomplete="username" maxlength="64" value="{{ old('account_code') }}" required autofocus @error('account_code') aria-invalid="true" @enderror></div></div>
    <x-vuexy-submit :label="__('password_recovery.forgot_submit')" :busy-label="__('password_recovery.forgot_busy')" icon="mail" />
</form>
<p><a href="{{ route('login', ['lang' => $locale]) }}">{{ __('password_recovery.back_to_login') }}</a></p>
@endsection
