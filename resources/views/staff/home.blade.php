@extends('staff.layout')
@section('content')
<div class="page-heading"><div><h1>{{ __('staff.welcome', ['name' => $locale === 'ar' ? $user->display_name_ar : $user->display_name_en]) }}</h1><p dir="ltr">{{ $user->account_code }}</p></div></div>
<section class="panel">
    <header class="panel-heading"><h2 class="icon-heading"><x-owner-icon name="departments" />{{ $locale === 'ar' ? $department->name_ar : $department->name_en }}</h2></header>
    <div class="department-empty">
        <p>{{ __('staff.role') }}: {{ __('staff.'.$role) }}</p>
        <h3>{{ __($department->status === 'active' ? 'staff.ready_title' : 'staff.waiting_title') }}</h3>
        <p>{{ __($department->status === 'active' ? 'staff.ready_help' : 'staff.waiting_help') }}</p>
        <a class="section-link" href="{{ route('staff.sessions', ['lang' => $locale]) }}"><x-owner-icon name="sessions" />{{ __('owner.sessions') }}</a>
    </div>
</section>
@endsection
