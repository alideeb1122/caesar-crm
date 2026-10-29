@php
    $emailDirection = $emailLocale === 'ar' ? 'rtl' : 'ltr';
    $emailAlign = $emailLocale === 'ar' ? 'right' : 'left';
    $copy = fn (string $key): string => trans('finance_mail.'.$key, [], $emailLocale);
    // Fixed layout plus breaking anywhere keeps long names, passports and addresses inside a 320px screen.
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
    <title>{{ $title }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f5f2eb;color:#1b3042;font-family:Tahoma,Arial,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="{{ $table }}background-color:#f5f2eb;">
    <tr><td align="center" style="padding:16px 8px;">
        <table role="presentation" cellpadding="0" cellspacing="0" style="{{ $table }}max-width:680px;">
            <tr><td dir="{{ $emailDirection }}" align="{{ $emailAlign }}" style="padding:20px 16px;background-color:#1b3042;border-radius:16px 16px 0 0;{{ $wrap }}">
                <img src="cid:{{ $logoCid }}" alt="" width="48" height="64" style="display:block;width:48px;height:64px;object-fit:contain;margin-bottom:12px;">
                <p style="margin:0;color:#d5b977;font-size:22px;font-weight:bold;">{{ $copy('brand') }}</p>
                <p style="margin:6px 0 0;color:#ece8df;font-size:13px;">{{ $workspace ?? $copy('workspace') }}</p>
            </td></tr>
            <tr><td dir="{{ $emailDirection }}" align="{{ $emailAlign }}" style="padding:20px 12px;background-color:#fffefa;border-radius:0 0 16px 16px;{{ $wrap }}">
                <h1 style="margin:0 0 12px;font-size:20px;line-height:1.6;color:#1b3042;{{ $wrap }}">{{ $title }}</h1>
                @if($resent)
                    <p style="margin:0 0 16px;padding:12px;background-color:#f0e8d7;border-radius:8px;color:#735625;font-size:14px;line-height:1.9;">{{ $copy('resend_notice') }}</p>
                @endif
                <p style="margin:0 0 16px;font-size:15px;line-height:1.9;color:#465566;">{{ $intro }}</p>
                @if(($unscanned ?? null) !== null)
                    <p style="margin:0 0 16px;padding:12px;background-color:#f0e8d7;border-radius:8px;color:#735625;font-size:14px;line-height:1.9;{{ $wrap }}">{{ $unscanned }}</p>
                @endif
                @foreach([[$contextTitle ?? 'approval_title', $approval], [$recordTitle ?? 'record_title', $rows]] as [$heading, $section])
                    <h2 style="margin:20px 0 8px;font-size:17px;color:#735625;">{{ $copy($heading) }}</h2>
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="{{ $table }}">
                        @foreach($section as [$label, $value])
                            <tr>
                                <th dir="{{ $emailDirection }}" align="{{ $emailAlign }}" width="36%" style="{{ $cell }}width:36%;color:#647385;font-weight:normal;">{{ $label }}</th>
                                <td dir="auto" align="{{ $emailAlign }}" style="{{ $cell }}color:#1b3042;">{!! nl2br(e($value), false) !!}</td>
                            </tr>
                        @endforeach
                    </table>
                @endforeach
                {{-- A new request notice has no previous version, so it has no changed values. --}}
                @if($changes !== null)
                <h2 style="margin:20px 0 8px;font-size:17px;color:#735625;">{{ $copy('changes_title') }}</h2>
                {{-- One stacked block per change: field, then before and after on their own rows, readable at any width. --}}
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="{{ $table }}">
                    @foreach($changes as [$label, $before, $after])
                        <tr><td dir="{{ $emailDirection }}" align="{{ $emailAlign }}" style="padding:8px;background-color:#1b3042;color:#d5b977;font-size:14px;font-weight:bold;{{ $wrap }}">{{ $label }}</td></tr>
                        <tr><td dir="{{ $emailDirection }}" align="{{ $emailAlign }}" style="{{ $cell }}color:#465566;"><span style="color:#647385;">{{ $copy('before') }}:</span> <span dir="auto">{!! nl2br(e($before), false) !!}</span></td></tr>
                        <tr><td dir="{{ $emailDirection }}" align="{{ $emailAlign }}" style="{{ $cell }}color:#1b3042;font-weight:bold;"><span style="color:#735625;">{{ $copy('after') }}:</span> <span dir="auto">{!! nl2br(e($after), false) !!}</span></td></tr>
                    @endforeach
                </table>
                @endif
                <p style="margin:20px 0 0;font-size:13px;line-height:1.9;color:#465566;">{{ $copy($attachmentsNote ?? 'attachments') }}</p>
            </td></tr>
            <tr><td dir="{{ $emailDirection }}" align="{{ $emailAlign }}" style="padding:16px 8px;color:#647385;font-size:12px;line-height:1.9;{{ $wrap }}">{{ $copy('automatic') }}</td></tr>
        </table>
    </td></tr>
</table>
</body>
</html>
