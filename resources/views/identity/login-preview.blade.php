<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ $locale === 'ar' ? 'معاينة الدخول | Caesar CRM' : 'Login preview | Caesar CRM' }}</title>
        <style>
            :root {
                color-scheme: light;
                font-family: "Segoe UI", Tahoma, Arial, sans-serif;
                --ink: #1c2635;
                --muted: #566272;
                --border: #d9d9d5;
                --paper: #fff;
                --ground: #f6f5f2;
                --gold: #98773c;
            }
            * { box-sizing: border-box; }
            body { margin: 0; min-height: 100dvh; background: var(--ground); color: var(--ink); }
            a { color: inherit; }
            a:focus-visible, input:focus-visible { outline: 3px solid var(--gold); outline-offset: 3px; }
            .skip { position: absolute; inset-inline-start: 1rem; top: -5rem; padding: .5rem; background: var(--paper); }
            .skip:focus { top: 1rem; }
            .site-header { max-width: 72rem; margin: auto; padding: 1.5rem clamp(1rem, 3vw, 2rem); display: flex; align-items: center; justify-content: space-between; gap: 1rem; }
            .brand { display: flex; align-items: baseline; gap: .55rem; font-weight: 700; font-size: 1rem; letter-spacing: .01em; }
            .brand small { font-size: .65rem; font-weight: 700; color: var(--gold); letter-spacing: .12em; }
            .languages { display: flex; gap: .75rem; font-size: .85rem; }
            .languages a { padding: .35rem .15rem; color: var(--muted); text-decoration: none; }
            .languages a[aria-current="page"] { color: var(--ink); font-weight: 700; border-bottom: 2px solid var(--gold); }
            main { min-height: calc(100dvh - 9rem); display: grid; place-items: center; padding: 1rem 1rem 3rem; }
            .panel { width: min(100%, 26rem); padding: clamp(1.5rem, 5vw, 2rem); background: var(--paper); border: 1px solid var(--border); border-radius: .75rem; box-shadow: 0 .6rem 2rem rgba(28, 38, 53, .045); }
            .eyebrow { margin: 0 0 .5rem; color: var(--gold); font-size: .8rem; font-weight: 700; }
            h1 { margin: 0; font-size: clamp(1.5rem, 4vw, 1.8rem); line-height: 1.35; }
            .intro { margin: .55rem 0 1.6rem; color: var(--muted); font-size: .94rem; line-height: 1.65; }
            .field { margin: 0 0 1.15rem; }
            label { display: block; margin: 0 0 .45rem; font-size: .9rem; font-weight: 650; }
            input { display: block; width: 100%; height: 2.9rem; padding: .7rem .85rem; border: 1px solid #aeb6bf; border-radius: .4rem; background: #fff; color: var(--ink); font: inherit; font-size: 1rem; direction: ltr; text-align: start; }
            input::placeholder { color: #647180; }
            .hint { display: block; margin-top: .4rem; color: var(--muted); font-size: .79rem; line-height: 1.5; }
            .submit-preview { width: 100%; min-height: 2.9rem; margin-top: .35rem; border: 0; border-radius: .4rem; background: #a4abb3; color: #fff; font: inherit; font-weight: 700; cursor: not-allowed; }
            .help { margin: 1.2rem 0 0; color: var(--muted); font-size: .84rem; line-height: 1.6; text-align: center; }
            .notice { margin: 1.35rem 0 0; padding: .85rem 1rem; border: 1px solid #d7c59e; border-radius: .4rem; background: #faf7ee; color: #554324; font-size: .81rem; line-height: 1.65; }
            footer { padding: 0 1rem 1.5rem; color: var(--muted); font-size: .75rem; text-align: center; }
            @media (max-width: 420px) { .site-header { padding-block: 1rem; } .brand { font-size: .88rem; } .brand small { display: none; } main { min-height: auto; padding-top: 2rem; } }
        </style>
    </head>
    <body>
        <a class="skip" href="#content">{{ $locale === 'ar' ? 'انتقل إلى المحتوى' : 'Skip to content' }}</a>
        <header class="site-header">
            <div class="brand">{{ $locale === 'ar' ? 'طريق القيصر' : 'Caesar Road' }} <small>CRM</small></div>
            <nav class="languages" aria-label="{{ $locale === 'ar' ? 'اللغة' : 'Language' }}">
                <a lang="ar" href="{{ route('preview.login', ['lang' => 'ar']) }}" @if ($locale === 'ar') aria-current="page" @endif>العربية</a>
                <a lang="en" href="{{ route('preview.login', ['lang' => 'en']) }}" @if ($locale === 'en') aria-current="page" @endif>English</a>
            </nav>
        </header>
        <main id="content">
            <section class="panel" aria-labelledby="login-heading">
                <p class="eyebrow">Caesar CRM</p>
                <h1 id="login-heading">{{ $locale === 'ar' ? 'تسجيل الدخول' : 'Sign in' }}</h1>
                <p class="intro">{{ $locale === 'ar' ? 'ادخل إلى مساحة عملك برمز الموظف وكلمة المرور.' : 'Use your employee code and password to access your workspace.' }}</p>

                <div class="field">
                    <label for="account-code">{{ $locale === 'ar' ? 'رمز الموظف' : 'Employee code' }}</label>
                    <input id="account-code" type="text" autocomplete="username" placeholder="CR-0001" aria-describedby="code-hint">
                    <small class="hint" id="code-hint">{{ $locale === 'ar' ? 'الرمز المخصص لك من الإدارة، مثل CR-0001.' : 'Your employee code from administration, for example CR-0001.' }}</small>
                </div>
                <div class="field">
                    <label for="password">{{ $locale === 'ar' ? 'كلمة المرور' : 'Password' }}</label>
                    <input id="password" type="password" autocomplete="current-password">
                </div>

                <button class="submit-preview" type="button" disabled>{{ $locale === 'ar' ? 'تسجيل الدخول — غير مفعّل' : 'Sign in — not enabled' }}</button>
                <p class="help">{{ $locale === 'ar' ? 'مشكلة بالدخول؟ راجع الإدارة.' : 'Trouble signing in? Contact administration.' }}</p>
                <p class="notice" role="note">{{ $locale === 'ar' ? 'معاينة محلية للشكل فقط. لا تكتب بيانات دخول حقيقية؛ التطبيق لا يرسل ما تكتبه هنا ولا يخزّنه، وتسجيل الدخول لم يُفعّل بعد.' : 'Local visual preview only. Do not enter real credentials; the app does not send or store what you type here, and sign-in is not enabled yet.' }}</p>
            </section>
        </main>
        <footer>Caesar CRM · {{ $locale === 'ar' ? 'معاينة الواجهة' : 'Interface preview' }}</footer>
    </body>
</html>
