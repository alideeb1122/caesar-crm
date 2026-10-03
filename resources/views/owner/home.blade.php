@extends('owner.layout')
@section('content')
<div class="page-heading">
    <div>
        <h1>{{ __('owner_preview.executive') }}</h1>
        <p>{{ $locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en }} <span dir="ltr">{{ $owner->account_code }}</span></p>
    </div>
    @include('owner.partials.period')
</div>
<p class="connection-note">{{ __('owner_workspace.unconnected') }}</p>
@include('owner.partials.executive', ['state' => 'empty'])
@endsection
