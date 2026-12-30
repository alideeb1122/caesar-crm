@extends('owner.layout')
@push('workspace_styles')
    @include('finance.workspace._assets')
@endpush
@section('content')
@include('finance.workspace._copy')
@endsection
