@extends('staff.layout')
{{-- FIN-DAILY-REPORT: the Finance member is entitled, but the editor is off or the newest version is not usable yet. --}}
@php
    $catalogTitle = __('finance_daily.editor_title', ['date' => $date]);
@endphp
@section('content')
<div class="page-heading"><div><h1>{{ $catalogTitle }}</h1></div></div>
<div class="alert alert-warning" role="status" data-finance-daily-waiting><h2 class="h6">{{ __('finance_daily.waiting_title') }}</h2><p class="mb-0">{{ $message }}</p></div>
<a class="btn btn-sm btn-label-secondary" href="{{ route('staff.finance-daily-report.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('finance_daily.back') }}</a>
@endsection
