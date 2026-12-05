@extends('owner.layout')
{{-- FIN-DAILY-REPORT Owner read-only viewer: the signed configuration fixes mode "view" with edit off and no callback. --}}
@section('content')
<div class="page-heading"><div><h1>{{ __('finance_daily.owner_view_title', ['date' => $date]) }}</h1><p>{{ __('finance_daily.owner_view_note') }}</p></div></div>
@if($version->unscanned)
    <div class="alert alert-warning" role="note"><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('department_files.editor_unscanned') }} {{ __('department_files.version_number', ['number' => $version->version_number]) }}</div>
@endif
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('owner.finance-reports.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('finance_daily.owner_back') }}</a>
<div style="height: 75vh"><div id="finance-daily-viewer"></div></div>
<script src="{{ $api }}"></script>
<script>
    new DocsAPI.DocEditor('finance-daily-viewer', @json($config));
</script>
@endsection
