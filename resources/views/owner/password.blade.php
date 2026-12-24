@extends('owner.layout')
@php
    $hasLinkedErrorSummary = true;
@endphp
@section('content')
    @include('workspace.password', ['passwordRole' => 'owner', 'passwordUser' => $owner])
@endsection
