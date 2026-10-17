@extends('owner.layout')
@section('content')
    @include('workspace.sessions', ['sessionRole' => 'owner'])
    <section class="card mt-6"><div class="card-body">
        <h2>{{ __('password_recovery.codes_link') }}</h2>
        <p>{{ __('password_recovery.codes_link_help') }}</p>
        <a class="btn btn-outline-primary" href="{{ route('owner.recovery-codes', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('password_recovery.codes_link') }}</a>
    </div></section>
@endsection
