<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('onboarding.title') }} | Caesar CRM</title>
    <link rel="stylesheet" href="{{ asset('css/onboarding.css') }}">
    @yield('scripts')
</head>
<body>
    <a class="skip" href="#content">{{ __('onboarding.skip') }}</a>
    <header>
        <span>Caesar CRM</span>
        <nav aria-label="{{ $locale === 'ar' ? 'اللغة' : 'Language' }}">
            @php($languageRoute = request()->routeIs('onboarding.login', 'onboarding.email.verify') ? request()->route()->getName() : 'onboarding.step')
            <a href="{{ route($languageRoute, ['lang' => 'ar']) }}" lang="ar" @if($locale === 'ar') aria-current="page" @endif>العربية</a>
            <a href="{{ route($languageRoute, ['lang' => 'en']) }}" lang="en" @if($locale === 'en') aria-current="page" @endif>English</a>
        </nav>
    </header>
    <main id="content" tabindex="-1">
        <p class="notice" role="note">{{ __(app()->environment('staging') ? 'onboarding.staging_notice' : 'onboarding.local_notice') }}</p>
        @if($errors->any())
            <div class="errors" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif
        @if(session('status'))<p class="status" role="status">{{ session('status') }}</p>@endif
        @yield('content')
        @unless(request()->routeIs('onboarding.login'))
            <form class="footer-action" method="post" action="{{ route('onboarding.logout', ['lang' => $locale]) }}">
                @csrf
                <button class="secondary" type="submit">{{ __('onboarding.logout') }}</button>
            </form>
        @endunless
    </main>
</body>
</html>
