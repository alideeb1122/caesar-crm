<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Caesar CRM</title>
        <style>
            :root { color-scheme: light; font-family: Arial, "Segoe UI", sans-serif; }
            * { box-sizing: border-box; }
            body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f7f4ed; color: #182233; }
            main { width: min(42rem, calc(100% - 2rem)); padding: clamp(2rem, 7vw, 4.5rem); background: #fff; border: 1px solid #e7dfcf; border-radius: 1.5rem; box-shadow: 0 1.5rem 4rem rgba(38, 30, 18, .08); }
            .mark { width: 3rem; height: .35rem; margin-bottom: 1.5rem; border-radius: 999px; background: #c9a34f; }
            h1 { margin: 0; font-size: clamp(2.2rem, 8vw, 4rem); line-height: 1; letter-spacing: -.04em; }
            p { margin: 1.25rem 0 0; color: #5c6573; font-size: 1.05rem; line-height: 1.8; }
            nav { margin-top: 2rem; display: flex; gap: .65rem; }
            a { color: #182233; padding: .55rem .85rem; border: 1px solid #d9d1c2; border-radius: .7rem; text-decoration: none; }
            a[aria-current="page"] { color: #fff; background: #182233; border-color: #182233; }
            small { display: block; margin-top: 2.5rem; color: #858c96; }
        </style>
    </head>
    <body>
        <main>
            <div class="mark" aria-hidden="true"></div>
            <h1>Caesar CRM</h1>

            @if ($locale === 'ar')
                <p>تم تجهيز الأساس التقني للمشروع. هذه صفحة تحقق مؤقتة وليست واجهة النظام النهائية.</p>
            @else
                <p>The technical foundation is ready. This is a temporary verification page, not the final product interface.</p>
            @endif

            <nav aria-label="{{ $locale === 'ar' ? 'اختيار اللغة' : 'Language selection' }}">
                <a href="{{ route('home', ['lang' => 'ar']) }}" @if ($locale === 'ar') aria-current="page" @endif>العربية</a>
                <a href="{{ route('home', ['lang' => 'en']) }}" @if ($locale === 'en') aria-current="page" @endif>English</a>
            </nav>

            <small>S-01 · Foundation</small>
        </main>
    </body>
</html>
