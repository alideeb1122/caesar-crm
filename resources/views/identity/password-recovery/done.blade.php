@extends('identity.password-recovery.layout', ['recoveryRoute' => 'password.done'])
@section('content')
<h1 class="icon-label"><i class="ti tabler-circle-check" aria-hidden="true"></i>{{ __('password_recovery.done_title') }}</h1>
<p>{{ __('password_recovery.done_message') }}</p>
<a class="btn btn-primary submit-button" href="{{ route('login', ['lang' => $locale]) }}"><i class="ti tabler-{{ $locale === 'ar' ? 'arrow-left' : 'arrow-right' }}" aria-hidden="true"></i><span>{{ __('password_recovery.sign_in') }}</span></a>
@endsection
