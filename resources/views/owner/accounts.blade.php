@extends('owner.layout')
@section('content')
<div class="page-heading"><div><h1 class="icon-heading"><x-workspace-icon name="employees" />{{ __('owner_accounts.title') }}</h1><p>{{ __('owner_accounts.help') }}</p></div></div>
<div class="department-management">
    <section class="card department-list" aria-labelledby="accounts-list-title">
        <header class="card-header"><h2 id="accounts-list-title" class="icon-heading"><x-workspace-icon name="employees" />{{ __('owner_accounts.list') }}</h2></header>
        @forelse($accounts as $account)
            <article class="department-row">
                <div><h3>{{ \App\Identity\AccountName::display($account->display_name_ar, $account->display_name_en, $locale) }}</h3><span dir="ltr">{{ $account->account_code }}</span>
                    <p>{{ __('owner_accounts.'.$account->role) }} · {{ $locale === 'ar' ? $account->department_ar : $account->department_en }}</p>
                </div>
                <span class="record-status"><x-workspace-icon :name="$account->status === 'active' ? 'success' : 'pending'" />{{ __('owner_accounts.'.$account->status) }}</span>
            </article>
        @empty
            <x-motion-scene />
            <p class="department-empty">{{ __($accounts->total() === 0 ? 'owner_accounts.empty' : 'owner_accounts.empty_page') }}</p>
        @endforelse
        <nav class="department-pagination" aria-label="{{ __('owner_accounts.pages') }}">
            @if($accounts->previousPageUrl())<a href="{{ $accounts->previousPageUrl() }}">{{ __('owner_accounts.previous') }}</a>@endif
            @if($accounts->nextPageUrl())<a href="{{ $accounts->nextPageUrl() }}">{{ __('owner_accounts.next') }}</a>@endif
        </nav>
    </section>
    <section class="card department-create" aria-labelledby="accounts-create-title">
        <header class="card-header"><h2 id="accounts-create-title" class="icon-heading"><x-workspace-icon name="add" />{{ __('owner_accounts.add') }}</h2></header>
        @if($departments->isEmpty())
            <p class="department-empty"><a href="{{ $departmentsUrl }}">{{ __('owner_departments.add') }}</a></p>
        @else
        <form method="post" data-busy-form action="{{ route('owner.accounts.create', ['lang' => $locale]) }}">
            @csrf
            @foreach(['display_name_ar' => 'rtl', 'display_name_en' => 'ltr', 'recovery_email' => 'ltr'] as $field => $fieldDirection)
                <div class="mb-5">
                <label class="form-label" for="account-{{ $field }}">{{ __('owner_accounts.'.$field) }}</label>
                <input class="form-control" id="account-{{ $field }}" name="{{ $field }}" value="{{ old($field) }}" dir="{{ $fieldDirection }}" type="{{ $field === 'recovery_email' ? 'email' : 'text' }}" required maxlength="{{ $field === 'recovery_email' ? 254 : 160 }}" @if($errors->has($field)) aria-invalid="true" aria-describedby="account-{{ $field }}-error" @endif>
                @error($field)<p id="account-{{ $field }}-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
                @if($field === 'recovery_email')<p class="form-text">{{ __('owner_accounts.email_help') }}</p>@endif
                </div>
            @endforeach
            <div class="mb-5">
            <label class="form-label" for="account-department">{{ __('owner_accounts.department_id') }}</label>
            <select class="form-select" id="account-department" name="department_id" required aria-invalid="{{ $errors->has('department_id') ? 'true' : 'false' }}" aria-describedby="account-department-help{{ $errors->has('department_id') ? ' account-department-error' : '' }}">
                <option value="">{{ __('owner_accounts.choose') }}</option>
                @foreach($departments as $department)
                    <option value="{{ $department->id }}" @selected((string) old('department_id') === (string) $department->id)>{{ $locale === 'ar' ? $department->name_ar : $department->name_en }} ({{ $department->code }}) · {{ __('owner_departments.'.$department->status) }}</option>
                @endforeach
            </select>
            @error('department_id')<p id="account-department-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
            <p id="account-department-help" class="form-text">{{ __('owner_accounts.department_help') }}</p>
            </div>
            <div class="mb-5">
            <label class="form-label" for="account-role">{{ __('owner_accounts.role') }}</label>
            <select class="form-select" id="account-role" name="role" required @if($errors->has('role')) aria-invalid="true" aria-describedby="account-role-error" @endif>
                @foreach($staffRoles as $role)<option value="{{ $role }}" @selected(old('role', 'department_head') === $role)>{{ __('owner_accounts.'.$role) }}</option>@endforeach
            </select>
            @error('role')<p id="account-role-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
            </div>
            <div class="mb-5">
            <label class="form-label" for="account-locale">{{ __('owner_accounts.preferred_locale') }}</label>
            <select class="form-select" id="account-locale" name="preferred_locale" required @if($errors->has('preferred_locale')) aria-invalid="true" aria-describedby="account-locale-error" @endif><option value="ar" @selected(old('preferred_locale', 'ar') === 'ar')>العربية</option><option value="en" @selected(old('preferred_locale', 'ar') === 'en')>English</option></select>
            @error('preferred_locale')<p id="account-locale-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
            </div>
            <x-vuexy-submit :label="__('owner_accounts.save')" :busy-label="__('owner_accounts.saving')" icon="plus" />
        </form>
        @endif
    </section>
</div>
@endsection
