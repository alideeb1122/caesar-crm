@extends($shellLayout)
@php
    // Denied, missing/hidden (one shared 404) and unavailable calendar screens; nothing about the event is revealed.
    $catalogTitle = __('calendar_ui.title');
@endphp
@section('content')
<div class="page-heading"><div><h1>{{ __('calendar_ui.title') }}</h1></div></div>
<div class="alert alert-warning" role="alert">{{ __($messageKey) }}</div>
@if($messageKey !== 'calendar_ui.denied')
    <p><a href="{{ route($routes.'index', ['lang' => $locale]) }}">{{ __('calendar_ui.back') }}</a></p>
@endif
@endsection
