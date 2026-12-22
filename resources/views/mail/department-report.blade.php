@php
    $emailDirection = $emailLocale === 'ar' ? 'rtl' : 'ltr';
    $emailAlign = $emailLocale === 'ar' ? 'right' : 'left';
    $copy = fn (string $key, array $replace = []): string => trans('department_reports.mail.'.$key, $replace, $emailLocale);
    // The same fixed layout as the HR summary and finance mail: long names stay inside a 320px screen.
    $table = 'width:100%;table-layout:fixed;border-collapse:collapse;';
    $wrap = 'word-wrap:break-word;overflow-wrap:anywhere;word-break:break-word;';
    $cell = 'padding:8px;border-bottom:1px solid #ece8df;font-size:14px;line-height:1.8;vertical-align:top;'.$wrap;
@endphp
<!doctype html>
<html lang="{{ $emailLocale }}" dir="{{ $emailDirection }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $subject }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f5f2eb;color:#1b3042;font-family:Tahoma,Arial,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="{{ $table }}background-color:#f5f2eb;">
    <tr><td align="center" style="padding:16px 8px;">
        <table role="presentation" cellpadding="0" cellspacing="0" style="{{ $table }}max-width:680px;">
            <tr><td dir="{{ $emailDirection }}" align="{{ $emailAlign }}" style="padding:20px 16px;background-color:#1b3042;border-radius:16px 16px 0 0;{{ $wrap }}">
                <img src="cid:{{ $logoCid }}" alt="" width="48" height="64" style="display:block;width:48px;height:64px;object-fit:contain;margin-bottom:12px;">
                <p style="margin:0;color:#d5b977;font-size:22px;font-weight:bold;">{{ $copy('brand') }}</p>
                <p style="margin:6px 0 0;color:#ece8df;font-size:13px;">{{ $copy('workspace') }}</p>
            </td></tr>
            <tr><td dir="{{ $emailDirection }}" align="{{ $emailAlign }}" style="padding:20px 12px;background-color:#fffefa;border-radius:0 0 16px 16px;{{ $wrap }}">
                <h1 dir="auto" style="margin:0 0 12px;font-size:20px;line-height:1.6;color:#1b3042;{{ $wrap }}">{{ $title }}</h1>
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="{{ $table }}">
                    @foreach($lines as [$label, $value])
                        <tr>
                            <th dir="{{ $emailDirection }}" align="{{ $emailAlign }}" width="40%" style="{{ $cell }}width:40%;color:#647385;font-weight:normal;">{{ $label }}</th>
                            <td dir="auto" align="{{ $emailAlign }}" style="{{ $cell }}color:#1b3042;font-weight:bold;">{{ $value }}</td>
                        </tr>
                    @endforeach
                </table>
                <h2 style="margin:20px 0 8px;font-size:17px;color:#735625;">{{ $copy('facts_title') }}</h2>
                <p style="margin:0 0 8px;font-size:13px;line-height:1.9;color:#465566;">{{ $note }}</p>
                @if($counts !== [])
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="{{ $table }}">
                        @foreach($counts as [$label, $value])
                            <tr>
                                <th dir="{{ $emailDirection }}" align="{{ $emailAlign }}" width="70%" style="{{ $cell }}width:70%;color:#647385;font-weight:normal;">{{ $label }}</th>
                                <td dir="ltr" align="{{ $emailAlign }}" style="{{ $cell }}color:#1b3042;font-weight:bold;">{{ $value }}</td>
                            </tr>
                        @endforeach
                    </table>
                @endif
                @if($url !== null)<p style="margin:20px 0 0;"><a href="{{ $url }}" style="display:inline-block;padding:10px 18px;background-color:#1b3042;color:#ffffff;border-radius:8px;text-decoration:none;font-weight:bold;">{{ $copy('open') }}</a></p>@endif
                <p style="margin:16px 0 0;font-size:13px;line-height:1.9;color:#465566;">{{ $attachments }}</p>
            </td></tr>
            <tr><td dir="{{ $emailDirection }}" align="{{ $emailAlign }}" style="padding:16px 8px;color:#647385;font-size:12px;line-height:1.9;{{ $wrap }}">{{ $copy('automatic') }}</td></tr>
        </table>
    </td></tr>
</table>
</body>
</html>
