@extends('owner.layout')
@section('content')
{{-- Read-only: the Owner reads every department's visa finance events; there is no write or export action here. --}}
@include('visa.finance-report._report')
@endsection
