{{-- Arabic and optional English name; every value is escaped. --}}
<span class="fw-medium d-block" lang="ar" dir="rtl">{{ $ar }}</span>@if($en !== null && $en !== '')<span class="d-block text-body-secondary small" lang="en" dir="ltr">{{ $en }}</span>@endif
