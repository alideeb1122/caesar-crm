@extends('staff.layout')
{{-- FIN-WORKSPACE one handoff, read only: the frozen values in the finance mail's own wording and its delivery state. --}}
@php
    $catalogTitle = $sections['title'] ?? $entry->public_id;
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $back = $module === 'visa' ? 'staff.finance-inbox.visa' : 'staff.finance-inbox.tickets';
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div>
    <h1>{{ $catalogTitle }}</h1>
    <p><i class="ti tabler-{{ $module === 'visa' ? 'e-passport' : 'plane' }}" aria-hidden="true"></i> {{ __('finance_inbox.modules.'.$module) }} — {{ __('finance_inbox.events.'.$module.'.'.$entry->event_type) }} — <bdi dir="ltr">{{ $entry->public_id }}</bdi></p>
</div></div>
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route($back, ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('finance_inbox.back') }}</a>
<section class="card mb-6" aria-labelledby="finance-inbox-delivery-title">
    <div class="card-header"><h2 id="finance-inbox-delivery-title" class="h5 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('finance_inbox.delivery_title') }}</h2></div>
    <div class="card-body">
        <p>@include('finance.delivery._status', ['state' => \App\Finance\FinanceInbox::state($entry), 'help' => true])</p>
        <p class="mb-2">{{ __('finance_inbox.recipients', $recipients) }}</p>
        <p class="mb-2">{{ __('finance_inbox.columns.created') }}: <time dir="ltr" datetime="{{ str_replace(' ', 'T', $time($entry->created_at)) }}Z">{{ $time($entry->created_at) }}</time> UTC</p>
        @foreach(['related_previous' => $previous, 'related_superseded' => $supersededBy] as $label => $related)
            @if($related !== null)<p class="mb-2">{{ __('finance_inbox.'.$label) }}: <a href="{{ route('staff.finance-inbox.show', ['id' => $related->id, 'lang' => $locale]) }}"><bdi dir="ltr">{{ $related->public_id }}</bdi> — {{ __('finance_inbox.events.'.$module.'.'.$related->event_type) }}</a></p>@endif
        @endforeach
        <p class="small text-body-secondary mb-0">{{ __('finance_inbox.no_resend') }}</p>
    </div>
</section>
@if($sections === null)
    <div class="alert alert-info" role="note">{{ __('finance_inbox.details_unavailable') }}</div>
@else
    @if($sections['unscanned'] !== null)<div class="alert alert-warning" role="note">{{ $sections['unscanned'] }}</div>@endif
    @foreach([[$sections['context_title'], $sections['context']], [$sections['record_title'], $sections['rows']]] as [$heading, $rows])
        <section class="card mb-6">
            <div class="card-header"><h2 class="h5 mb-0">{{ $heading }}</h2></div>
            <div class="card-body">
                <dl class="finance-delivery-summary mb-0">
                    @foreach($rows as [$label, $value])
                        <div><dt class="small text-body-secondary">{{ $label }}</dt><dd class="mb-0" dir="auto">{!! nl2br(e($value), false) !!}</dd></div>
                    @endforeach
                </dl>
            </div>
        </section>
    @endforeach
    @if($sections['changes'] !== null && $sections['changes'] !== [])
        <section class="card mb-6">
            <div class="card-header"><h2 class="h5 mb-0"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('finance_inbox.changes_title') }}</h2></div>
            <div class="card-body">
                <dl class="finance-delivery-summary mb-0">
                    @foreach($sections['changes'] as [$label, $before, $after])
                        <div><dt>{{ $label }}</dt><dd class="mb-0"><span class="d-block text-body-secondary">{{ __('finance_inbox.before') }}: <span dir="auto">{!! nl2br(e($before), false) !!}</span></span><span class="d-block fw-medium">{{ __('finance_inbox.after') }}: <span dir="auto">{!! nl2br(e($after), false) !!}</span></span></dd></div>
                    @endforeach
                </dl>
            </div>
        </section>
    @endif
@endif
<p class="small text-body-secondary">{{ __('finance_inbox.files_note') }}</p>
@endsection
