@extends('owner.layout')
@section('content')
@include('owner.partials.welcome')
@include('owner.partials.executive', ['state' => 'empty'])
@endsection
