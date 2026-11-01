@php
    // Server UTC instant shown as Damascus wall time; the machine-readable value stays explicit UTC.
    $instant = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
@endphp
<time datetime="{{ $instant->format('Y-m-d\TH:i:s\Z') }}" dir="ltr">{{ $instant->setTimezone(new DateTimeZone(\App\Attendance\WorkDate::TIMEZONE))->format('Y-m-d H:i') }}</time>
