@php
    $copy = fn (string $key, array $replace = []): string => trans('argo.mail.'.$key, $replace, 'en');
    // The same fixed layout as the other CRM mail: long text stays inside a 320px screen.
    $table = 'width:100%;table-layout:fixed;border-collapse:collapse;';
    $wrap = 'word-wrap:break-word;overflow-wrap:anywhere;word-break:break-word;';
    $cell = 'padding:8px;border-bottom:1px solid #e3ebf3;font-size:14px;line-height:1.8;vertical-align:top;'.$wrap;
@endphp
<!doctype html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $subject }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f3f6f8;color:#1b2d40;font-family:Tahoma,Arial,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="{{ $table }}background-color:#f3f6f8;">
    <tr><td align="center" style="padding:16px 8px;">
        <table role="presentation" cellpadding="0" cellspacing="0" style="{{ $table }}max-width:680px;">
            <tr><td dir="ltr" align="left" style="padding:18px 16px;background-color:#1a6cbf;border-radius:16px 16px 0 0;{{ $wrap }}">
                <p style="margin:0;color:#ffffff;font-size:20px;font-weight:bold;">{{ $copy('brand') }}</p>
                <p style="margin:6px 0 0;color:#eaf2fb;font-size:13px;">{{ $copy('intro') }}</p>
            </td></tr>
            <tr><td dir="ltr" align="left" style="padding:20px 12px;background-color:#ffffff;border-radius:0 0 16px 16px;{{ $wrap }}">
                <p style="margin:0 0 4px;font-size:14px;font-weight:bold;color:#145392;">{{ $copy('title') }}</p>
                <h1 dir="auto" style="margin:0 0 18px;font-size:22px;line-height:1.4;color:#142d46;{{ $wrap }}">{{ $title }}</h1>
                <h2 style="margin:0 0 6px;font-size:15px;color:#145392;">{{ $copy('description') }}</h2>
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="{{ $table }}">
                    <tr><td dir="auto" style="padding:14px;background-color:#f0f6fc;border-left:4px solid #1a6cbf;font-size:16px;line-height:1.6;color:#142d46;{{ $wrap }}">{{ new \Illuminate\Support\HtmlString(nl2br(e($description), false)) }}</td></tr>
                    <tr><td height="16" style="height:16px;font-size:1px;">&nbsp;</td></tr>
                </table>
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="{{ $table }}">
                    @foreach($lines as [$label, $value])
                        <tr>
                            <th dir="ltr" align="left" width="40%" style="{{ $cell }}width:40%;color:#5e6a78;font-weight:normal;">{{ $label }}</th>
                            <td dir="auto" align="left" style="{{ $cell }}color:#1b2d40;font-weight:bold;">{{ $value }}</td>
                        </tr>
                    @endforeach
                </table>
                <p style="margin:20px 0 0;font-size:13px;line-height:1.9;color:#465566;">{{ $copy('reply') }}</p>
            </td></tr>
        </table>
    </td></tr>
</table>
</body>
</html>
