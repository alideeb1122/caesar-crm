{{--
    One top statistic: $value is a proven non-negative integer. The transparent copy keeps the final width and is what
    assistive technology reads; the overlay is the only part the overview script animates, so the layout never shifts.
--}}
<bdi dir="ltr" class="owner-count" data-owner-count="{{ $value }}" data-owner-final="{{ $value }}" aria-label="{{ $value }}"><span class="owner-count-final">{{ $value }}</span><span class="owner-count-visual" data-owner-count-visual aria-hidden="true">{{ $value }}</span></bdi>
