@extends('owner.layout')
@section('content')
{{-- Read-only: the Owner browses and downloads Finance reports by period; there is no upload here. --}}
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('finance_reports.owner_title') }}</h1><p>{{ __('finance_reports.owner_help') }}</p></div></div>
<div class="alert alert-info" role="note"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('finance_reports.not_scanned') }}</div>
@include('finance.reports._lists', ['listRoute' => 'owner.finance-reports.index', 'downloadRoute' => 'owner.finance-reports.download'])
@endsection
