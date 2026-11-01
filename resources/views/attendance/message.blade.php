@extends($shellLayout)
@php
    // Denied and unavailable attendance screens; nothing about any record is revealed.
    $catalogTitle = __('attendance_ui.title');
@endphp
@section('content')
<div class="page-heading"><div><h1>{{ __('attendance_ui.title') }}</h1></div></div>
<div class="alert alert-warning" role="alert">{{ __($messageKey) }} @if($reference ?? null){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@if($messageKey !== 'attendance_ui.denied')
    <p><a href="{{ route($routes.'index', ['lang' => $locale]) }}">{{ __('attendance_ui.reload') }}</a></p>
@endif
@endsection
