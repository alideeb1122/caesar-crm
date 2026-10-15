@extends('owner.layout')
@section('content')
<div class="page-heading"><div><h1 class="icon-heading"><x-workspace-icon name="success" />{{ __('owner_accounts.handoff_title') }}</h1><p>{{ __('owner_accounts.handoff_help') }}</p></div></div>
<section class="card account-handoff"><div class="card-body">
    <div class="alert alert-warning" role="status">{{ __('owner_accounts.handoff_next') }}</div>
    <dl>
        <dt>{{ __('owner_accounts.account_code') }}</dt><dd><code dir="ltr">{{ $temporaryCredentials['account_code'] }}</code></dd>
        <dt>{{ __('owner_accounts.temporary_password') }}</dt><dd><code dir="ltr">{{ $temporaryCredentials['temporary_password'] }}</code></dd>
    </dl>
    <a class="btn btn-primary" href="{{ route('owner.accounts', ['lang' => $locale]) }}">{{ __('owner_accounts.back') }}</a>
</div>
</section>
@endsection
