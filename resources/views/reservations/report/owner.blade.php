@extends('owner.layout')
@section('content')
{{-- Read-only: the Owner reads every department's tickets and ground orders; there is no write or export action here. --}}
@include('reservations.report._report')
@endsection
