@extends('identity.password-recovery.layout', ['recoveryRoute' => 'owner.recovery-codes', 'recoveryTitle' => __('password_recovery.codes_title')])
@php($issuedCodes = $issuedCodes ?? [])
@section('content')
<h1>{{ __('password_recovery.codes_title') }}</h1>
<p>{{ __('password_recovery.codes_intro') }}</p>
@if ($issuedCodes !== [])
    {{-- Raw codes exist only in this one response; password-recovery.js removes them when the page is hidden. --}}
    <div class="alert alert-warning d-block" data-recovery-codes>
        <h2>{{ __('password_recovery.codes_issued_title', ['version' => $issuedVersion ?? 0]) }}</h2>
        <p>{{ __('password_recovery.codes_once_warning') }}</p>
        <ol class="list-group list-group-numbered mb-4 user-select-all" aria-label="{{ __('password_recovery.codes_list') }}" data-recovery-code-list>
            @foreach ($issuedCodes as $code)
                <li class="list-group-item font-monospace text-break" dir="ltr">{{ $code }}</li>
            @endforeach
        </ol>
        <div class="d-flex flex-wrap gap-2 d-print-none">
            <button type="button" class="btn btn-outline-primary btn-sm" data-recovery-copy hidden>{{ __('password_recovery.codes_copy') }}</button>
            <button type="button" class="btn btn-outline-primary btn-sm" data-recovery-print hidden>{{ __('password_recovery.codes_print') }}</button>
        </div>
        {{-- Acknowledges only the set version; raw codes are never posted back. Rendered once the confirm route exists. --}}
        @if (\Illuminate\Support\Facades\Route::has('owner.recovery-codes.confirm'))
            <form method="post" class="d-print-none" data-busy-form data-recovery-codes-confirm action="{{ route('owner.recovery-codes.confirm', ['lang' => $locale]) }}">
                @csrf
                <input type="hidden" name="set_version" value="{{ $issuedVersion ?? 0 }}">
                <label class="remember"><input name="saved" type="checkbox" value="1" required> {{ __('password_recovery.codes_save_confirm') }}</label>
                <x-vuexy-submit :label="__('password_recovery.codes_saved_submit')" :busy-label="__('password_recovery.codes_saved_busy')" />
            </form>
        @endif
    </div>
    <p class="small text-body-secondary d-print-none" role="status" aria-live="polite" data-recovery-copy-status data-copied="{{ __('password_recovery.codes_copied') }}" data-failed="{{ __('password_recovery.codes_copy_failed') }}"></p>
    <p class="notice" data-recovery-codes-cleared hidden>{{ __('password_recovery.codes_cleared') }}</p>
@endif
<div class="d-print-none">
    <p>{{ __('password_recovery.codes_remaining', ['count' => $remaining ?? 0]) }}</p>
    <p class="notice">{{ __('password_recovery.codes_rotate_warning') }}</p>
    <form method="post" data-busy-form action="{{ route('owner.recovery-codes.issue', ['lang' => $locale]) }}">
        @csrf
        <div class="field"><label for="current_password">{{ __('password_recovery.current_password') }}</label><div class="input-wrap"><i class="ti tabler-lock" aria-hidden="true"></i><input id="current_password" name="current_password" type="password" autocomplete="current-password" maxlength="1024" required @if ($errors->any()) aria-invalid="true" @endif><button class="icon-button" type="button" data-password-toggle="current_password" aria-controls="current_password" aria-label="{{ __('ui_reference.show_password') }}" data-show-label="{{ __('ui_reference.show_password') }}" data-hide-label="{{ __('ui_reference.hide_password') }}" aria-pressed="false" hidden><i class="ti tabler-eye" aria-hidden="true"></i></button></div></div>
        <x-vuexy-submit :label="__('password_recovery.codes_issue')" :busy-label="__('password_recovery.codes_issue_busy')" icon="list-check" />
    </form>
    <p><a href="{{ route('owner.sessions', ['lang' => $locale]) }}">{{ __('password_recovery.codes_back') }}</a></p>
</div>
@endsection
