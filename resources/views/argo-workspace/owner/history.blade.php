@extends('owner.layout')
@section('content')
{{-- ARGO-SPACE-1: every recorded Argo access change, newest first, 30 per page, with the guarded undo. --}}
<div class="page-heading"><div><h1>{{ __('argo_workspace.history.title') }}</h1><p>{{ __('argo_workspace.history.help') }}</p></div>
    <a class="btn btn-outline-secondary" href="{{ route('owner.argo-access.index', ['lang' => $locale]) }}">{{ __('argo_workspace.back') }}</a></div>
@include('argo-workspace.owner._messages')
<section class="card mb-6" aria-label="{{ __('argo_workspace.history.title') }}">
    <div class="card-body">
        @include('argo-workspace.owner._changes')
        <nav class="d-flex gap-3 mt-4" aria-label="{{ __('argo_workspace.history.title') }}">
            @if($page > 1)<a href="{{ route('owner.argo-access.history', ['page' => $page - 1, 'lang' => $locale]) }}">{{ __('argo_workspace.history.previous') }}</a>@endif
            @if($more)<a href="{{ route('owner.argo-access.history', ['page' => $page + 1, 'lang' => $locale]) }}">{{ __('argo_workspace.history.next') }}</a>@endif
        </nav>
    </div>
</section>
@endsection
