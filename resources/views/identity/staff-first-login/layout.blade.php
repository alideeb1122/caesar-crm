<!doctype html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('staff_first_login.title') }} | Caesar CRM</title>
    <link rel="stylesheet" href="{{ asset('css/onboarding.css') }}?v={{ hash_file('sha256', public_path('css/onboarding.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/staff-first-login.css') }}?v={{ hash_file('sha256', public_path('css/staff-first-login.css')) }}">
    <script src="{{ asset('js/form-feedback.js') }}?v={{ hash_file('sha256', public_path('js/form-feedback.js')) }}" defer></script>
    @yield('scripts')
</head>
<body class="staff-first-login">
<header>
    <span>Caesar CRM</span>
    <a class="icon-label" href="{{ route(request()->routeIs('staff-first-login.step') ? 'staff-first-login.step' : (request()->routeIs('staff-first-login.email.verify') ? 'staff-first-login.email.verify' : 'staff-first-login.login'), ['lang' => $locale === 'ar' ? 'en' : 'ar']) }}" hreflang="{{ $locale === 'ar' ? 'en' : 'ar' }}"><x-owner-icon name="language" />{{ $locale === 'ar' ? 'English' : 'العربية' }}</a>
</header>
<main>
    <p class="notice">{{ __('staff_first_login.notice') }}</p>
    @if ($errors->any())
        <div class="errors" role="alert" tabindex="-1"><x-owner-icon name="error" /><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if (session('status'))
        <p class="status icon-label" role="status"><x-owner-icon name="success" />{{ session('status') }}</p>
    @endif
    @yield('content')
    @if (request()->routeIs('staff-first-login.step'))
        <footer><form method="post" action="{{ route('staff-first-login.logout', ['lang' => $locale]) }}" data-busy-form>@csrf
            <x-submit-button :label="__('staff_first_login.logout')" :busy-label="__('staff_first_login.logging_out')" icon="logout" class="secondary" />
        </form></footer>
    @endif
</main>
</body>
</html>
