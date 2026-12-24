@extends('staff.layout')
@php
    $hasLinkedErrorSummary = true;
@endphp
@section('content')
    @include('workspace.password', ['passwordRole' => 'staff', 'passwordUser' => $user])
@endsection
