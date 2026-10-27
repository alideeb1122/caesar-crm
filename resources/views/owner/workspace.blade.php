@extends('owner.layout')
@section('content')
    <nav aria-label="{{ __('owner_workspace.breadcrumbs') }}" class="mb-4"><a href="{{ $overviewUrl }}">{{ __('owner_preview.overview') }}</a> / {{ __('owner_preview.'.$current) }}</nav>
    <div class="page-heading"><div><h1>{{ __('owner_preview.'.$current) }}</h1><p>{{ __('owner_workspace.'.$current.'_description') }}</p></div></div>
    @if($current === 'reservations')
    {{-- S-06-O1: only the air ticket list with its exceptional correction is connected; the Owner never creates tickets. --}}
    <section class="card"><div class="card-body">
        <h2 class="h5">{{ __('reservation_ticket_ui.list_title') }}</h2>
        <p>{{ __('reservation_ticket_ui.list_help_owner') }}</p>
        <a class="btn btn-primary" href="{{ route('owner.reservation-tickets.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('reservation_ticket_ui.owner_open_list') }}</a>
    </div></section>
    @else
    <section class="card"><div class="card-body unavailable-panel">
        <span class="avatar bg-label-primary rounded mb-4"><i class="ti tabler-plug-connected" aria-hidden="true"></i></span>
        <h2>{{ __('owner_workspace.connection_title') }}</h2>
        <p>{{ __('owner_workspace.unconnected') }}</p><p class="text-body-secondary mb-0">{{ __('owner_workspace.no_actions') }}</p>
    </div></section>
    @endif
@endsection
