{{-- CRM-PASSWORD-24: the signed-in user's own password. No value is ever echoed back; every error is linked to its field. --}}
@php
    $passwordFields = [
        'current_password' => ['label' => 'password_recovery.current_password', 'autocomplete' => 'current-password', 'help' => null],
        'password' => ['label' => 'password_recovery.new_password', 'autocomplete' => 'new-password', 'help' => 'account_password.help'],
        'password_confirmation' => ['label' => 'password_recovery.confirm_password', 'autocomplete' => 'new-password', 'help' => null],
    ];
@endphp
@push('workspace_scripts')
    <script defer src="{{ asset('js/reference-navigation.js').'?v='.substr(hash_file('sha256', public_path('js/reference-navigation.js')), 0, 12) }}"></script>
@endpush
<div class="page-heading"><div><h1 class="icon-heading"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('account_password.title') }}</h1><p>{{ __('account_password.intro') }}</p></div></div>
@if($errors->any())
    <div class="alert alert-danger" role="alert" tabindex="-1" autofocus data-error-summary><strong>{{ __('owner_ui.check_fields') }}</strong>
        <ul class="mb-0">
            @foreach($errors->getMessages() as $field => $messages)
                <li>@if(isset($passwordFields[$field]))<a class="alert-link" href="#{{ $field }}">{{ $messages[0] }}</a>@else{{ $messages[0] }}@endif</li>
            @endforeach
        </ul>
    </div>
@endif
<section class="card"><div class="card-body">
    <div class="alert alert-warning" id="password-sessions-notice" data-password-sessions-notice>
        <strong class="d-block">{{ __('account_password.sessions_title') }}</strong>
        <p class="mb-0">{{ __('account_password.sessions_warning') }}</p>
    </div>
    <form method="post" data-busy-form data-own-password-form action="{{ route($passwordRole.'.password.update', ['lang' => $locale]) }}">
        @csrf
        <div class="row"><div class="col-12 col-lg-8 col-xl-6">
            {{-- Password managers attach the new password to this account; the server ignores the field. --}}
            <input class="visually-hidden" type="text" value="{{ $passwordUser->account_code }}" autocomplete="username" readonly tabindex="-1" aria-hidden="true">
            @foreach($passwordFields as $field => $input)
                @php
                    $describedBy = trim(($input['help'] ? $field.'-help ' : '').($errors->has($field) ? $field.'-error' : ''));
                @endphp
                <div class="mb-4">
                    <label class="form-label" for="{{ $field }}">{{ __($input['label']) }}</label>
                    <div class="input-group">
                        <input class="form-control @if($errors->has($field)) is-invalid @endif" id="{{ $field }}" name="{{ $field }}" type="password" autocomplete="{{ $input['autocomplete'] }}" autocapitalize="none" spellcheck="false" maxlength="1024" dir="auto" required @if($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif @if($errors->has($field)) aria-invalid="true" @endif>
                        <button class="btn btn-outline-secondary btn-icon" type="button" data-password-toggle="{{ $field }}" aria-controls="{{ $field }}" aria-label="{{ __('ui_reference.show_password') }}: {{ __($input['label']) }}" data-show-label="{{ __('ui_reference.show_password') }}: {{ __($input['label']) }}" data-hide-label="{{ __('ui_reference.hide_password') }}: {{ __($input['label']) }}" aria-pressed="false" hidden><i class="ti tabler-eye" aria-hidden="true"></i></button>
                    </div>
                    @if($input['help'])<p class="form-text mb-0" id="{{ $field }}-help">{{ __($input['help']) }}</p>@endif
                    @if($errors->has($field))<p class="invalid-feedback d-block mb-0" id="{{ $field }}-error">{{ $errors->first($field) }}</p>@endif
                </div>
            @endforeach
        </div></div>
        <p class="text-body-secondary">{{ __('account_password.email_note') }}</p>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <x-vuexy-submit :label="__('account_password.submit')" :busy-label="__('account_password.busy')" icon="lock" aria-describedby="password-sessions-notice" />
            <a class="btn btn-label-secondary" href="{{ route($passwordRole.'.home', ['lang' => $locale]) }}">{{ __('account_password.cancel') }}</a>
        </div>
    </form>
</div></section>