@extends('owner.layout')
@section('content')
{{-- Read-only: the Owner sees every department's recipient periods here and has no add or end form (D-087). --}}
<link rel="stylesheet" href="{{ asset('css/visa-request.css').'?v='.substr(hash_file('sha256', public_path('css/visa-request.css')), 0, 12) }}">
<div class="page-heading"><div><h1>{{ __('finance_recipients.owner_title') }}</h1><p>{{ __('finance_recipients.owner_help') }}</p></div></div>
<div class="alert alert-info" role="status"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('finance_recipients.not_sending') }}</div>
<section class="card" aria-labelledby="owner-finance-history-title">
    <div class="card-header"><h2 id="owner-finance-history-title" class="h5 mb-0"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('finance_recipients.history') }}</h2></div>
    <div class="card-body">
        <form method="get" action="{{ route('owner.finance-recipients') }}" class="visa-request-filters">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div>
                <label class="form-label" for="owner-finance-per-page">{{ __('finance_recipients.per_page') }}</label>
                <select class="form-select" id="owner-finance-per-page" name="per_page">@foreach(\App\Finance\FinanceRoutes::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $perPage)>{{ $size }}</option>@endforeach</select>
            </div>
            <button class="btn btn-outline-primary" type="submit">{{ __('finance_recipients.apply') }}</button>
        </form>
        @include('finance.recipients._history', ['paginator' => $routes, 'withDepartment' => true])
        @include('visa.requests._pagination', ['paginator' => $routes])
    </div>
</section>
@endsection
