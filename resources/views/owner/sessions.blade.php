@extends('owner.layout')
@section('content')
    @include('workspace.sessions', ['sessionRole' => 'owner'])
@endsection
