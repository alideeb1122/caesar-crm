@php
    // Inclusive all-day dates as stored; timed instants in Damascus wall time, never the reader's browser zone.
    $zone = new DateTimeZone(\App\Calendar\CalendarInput::TIMEZONE);
    $at = fn (string $utc): DateTimeImmutable => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone($zone);
@endphp
@if((int) $item->all_day === 1)
    <span dir="ltr">{{ $item->start_date }}@if($item->end_date !== $item->start_date) – {{ $item->end_date }}@endif</span> · {{ __('calendar_ui.all_day') }}
@else
    @php [$from, $to] = [$at($item->starts_at_utc), $at($item->ends_at_utc)]; @endphp
    <span dir="ltr">{{ $from->format('Y-m-d H:i') }} – {{ $to->format($to->format('Y-m-d') === $from->format('Y-m-d') ? 'H:i' : 'Y-m-d H:i') }}</span>
@endif
