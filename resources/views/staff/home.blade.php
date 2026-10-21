@extends('staff.layout')
@section('content')
<div class="page-heading"><div><h1>{{ __('staff.welcome', ['name' => $locale === 'ar' ? $user->display_name_ar : $user->display_name_en]) }}</h1><p>{{ __('staff.role') }}: {{ __('staff.'.$role) }}</p></div></div>
<section class="card">
    <div class="card-header"><h2 class="mb-0">{{ $locale === 'ar' ? $department->name_ar : $department->name_en }}</h2></div>
    <div class="card-body">
        <div class="alert {{ $department->status === 'active' ? 'alert-info' : 'alert-warning' }}" role="status"><h3>{{ __($department->status === 'active' ? 'staff.ready_title' : 'staff.waiting_title') }}</h3><p class="mb-0">{{ __($role === 'employee' && ($department->code ?? null) === 'VISA' && $department->status === 'active' ? 'visa_request_ui.staff_ready_help' : ($department->status === 'active' ? 'staff.ready_help' : 'staff.waiting_help')) }}</p></div>
        <a class="btn btn-primary" href="{{ route('staff.sessions', ['lang' => $locale]) }}"><i class="ti tabler-devices" aria-hidden="true"></i>{{ __('owner.sessions') }}</a>
        @if($role === 'department_head' && ($department->code ?? null) === 'VISA' && $department->status === 'active')<a class="btn btn-outline-primary" href="{{ route('staff.visa-catalog.index', ['kind' => 'country', 'lang' => $locale]) }}"><i class="ti tabler-e-passport" aria-hidden="true"></i>{{ __('visa_catalog.catalog_title') }}</a><a class="btn btn-outline-primary" href="{{ route('staff.visa-reviews.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('visa_review_ui.menu') }}</a><a class="btn btn-outline-primary" href="{{ route('staff.finance-recipients.index', ['lang' => $locale]) }}"><i class="ti tabler-mail" aria-hidden="true"></i>{{ __('finance_recipients.menu') }}</a>@endif
        @if($role === 'employee' && ($department->code ?? null) === 'VISA' && $department->status === 'active')<a class="btn btn-outline-primary" href="{{ route('staff.visa-requests.index', ['lang' => $locale]) }}"><i class="ti tabler-e-passport" aria-hidden="true"></i>{{ __('visa_request_ui.menu') }}</a>@endif
    </div>
</section>
@endsection
