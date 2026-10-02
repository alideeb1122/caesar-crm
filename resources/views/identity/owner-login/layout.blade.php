<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('login.title') }} | Caesar CRM</title>
    <link rel="stylesheet" href="{{ asset('css/onboarding.css') }}">
</head>
<body>
    <a class="skip" href="#content">{{ __('onboarding.skip') }}</a>
    <header><span>Caesar CRM</span><nav aria-label="{{ __('login.language') }}">
        @foreach(['ar' => 'العربية', 'en' => 'English'] as $language => $label)
            <a href="{{ route(request()->route()->getName(), ['lang' => $language]) }}" lang="{{ $language }}" @if($locale === $language) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav></header>
    <main id="content" tabindex="-1">
        @if($errors->any())<div class="errors" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        @if(session('status'))<p class="status" role="status">{{ session('status') }}</p>@endif
        @yield('content')
    </main>
</body>
</html>
