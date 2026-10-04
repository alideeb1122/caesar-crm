@extends('identity.staff-first-login.layout')
@section('content')
@if ($needsPassword)
<h1 class="icon-label"><x-owner-icon name="settings" />{{ __('staff_first_login.change_password') }}</h1>
<p id="password-help">{{ __('staff_first_login.password_help') }}</p>
<form method="post" action="{{ route('staff-first-login.password', ['lang' => $locale]) }}" data-busy-form>
    @csrf
    <label for="temporary_password">{{ __('staff_first_login.temporary_password') }}</label>
    <input id="temporary_password" name="temporary_password" type="password" autocomplete="current-password" maxlength="1024" required>
    <label for="password">{{ __('staff_first_login.new_password') }}</label>
    <input id="password" name="password" type="password" autocomplete="new-password" aria-describedby="password-help" maxlength="1024" required>
    <x-submit-button :label="__('staff_first_login.save_password')" :busy-label="__('staff_first_login.saving')" />
</form>
@else
<h1 class="icon-label"><x-owner-icon name="success" />{{ __('staff_first_login.password_saved') }}</h1>
<p class="notice">{{ __('staff_first_login.next_pending') }}</p>
@endif
@endsection
