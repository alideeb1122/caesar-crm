@extends('staff.layout')
@section('content')
    @include('workspace.sessions', ['sessionRole' => 'staff'])
@endsection
