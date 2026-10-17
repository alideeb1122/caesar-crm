@extends('staff.layout')
@php
    $catalogTitle = __('visa_catalog.activity_title', ['name' => $item->name_ar]).' | '.__('visa_catalog.catalog_title');
    $listUrl = route('staff.visa-catalog.index', ['kind' => $kind, 'lang' => $locale, ...($country ? ['country_id' => $country->id] : [])]);
    // Only allowlisted scalar fields reach this view; each is shown as translated text, never as a raw payload.
    $shown = function (string $field, mixed $raw) use ($country): string {
        if ($raw === null || $raw === '') {
            return __('visa_catalog.no_value');
        }

        return match ($field) {
            'status' => __('visa_catalog.statuses.'.($raw === 'active' ? 'active' : 'inactive')),
            'requires_transport_route' => __('visa_catalog.route_values.'.((int) $raw === 1 ? '1' : '0')),
            'country_id' => $country !== null && (int) $raw === (int) $country->id ? $country->name_ar.($country->name_en ? ' — '.$country->name_en : '') : '#'.(int) $raw,
            default => (string) $raw,
        };
    };
@endphp
@section('content')
@include('visa.catalog._header', ['heading' => __('visa_catalog.activity_title', ['name' => $item->name_ar]), 'help' => __('visa_catalog.activity_help')])
<section class="card" aria-labelledby="catalog-activity-title">
    <div class="card-header visa-catalog-parent">
        <h2 id="catalog-activity-title" class="mb-0 h5"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('visa_catalog.history') }}</h2>
        @include('visa.catalog._names', ['row' => $item])
        <div class="visa-catalog-actions ms-auto">
            <a class="btn btn-sm btn-outline-primary" href="{{ route('staff.visa-catalog.edit', ['kind' => $kind, 'id' => $item->id, 'lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i>{{ __('visa_catalog.edit') }}</a>
            <a class="btn btn-sm btn-text-secondary" href="{{ $listUrl }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_catalog.back') }}</a>
        </div>
    </div>
    <div class="card-body">
        @if($events->isEmpty())
            <p class="mb-0" role="status">{{ __('visa_catalog.activity_empty') }}</p>
        @else
            {{-- Original Vuexy basic timeline markup (extended-ui-timeline-basic.html). --}}
            <ul class="timeline mb-0 visa-catalog-timeline">
                @foreach($events as $event)
                    @php
                        $actor = ($locale === 'ar' ? $event->actor_name_ar : $event->actor_name_en) ?: ($event->actor_name_ar ?: $event->actor_name_en);
                        $time = substr((string) $event->occurred_at, 0, 19);
                    @endphp
                    <li class="timeline-item timeline-item-transparent">
                        <span class="timeline-point timeline-point-{{ $event->action === 'created' ? 'success' : 'primary' }}"></span>
                        <div class="timeline-event">
                            <div class="timeline-header mb-2">
                                <h3 class="h6 mb-0"><i class="ti tabler-{{ $event->action === 'created' ? 'plus' : 'history' }}" aria-hidden="true"></i> {{ __('visa_catalog.events.'.$event->action) }}</h3>
                                <small class="text-body-secondary"><time datetime="{{ str_replace(' ', 'T', $time) }}Z" dir="ltr">{{ $time }}</time> {{ __('visa_catalog.utc') }}</small>
                            </div>
                            <p class="mb-2">{{ __('visa_catalog.by', ['name' => $actor ?: __('visa_catalog.unknown_actor')]) }}</p>
                            @if($event->changes !== [])
                                <div class="table-responsive">
                                    <table class="table table-sm visa-catalog-changes">
                                        <caption class="visually-hidden">{{ __('visa_catalog.events.'.$event->action) }} {{ $time }} {{ __('visa_catalog.utc') }}</caption>
                                        <thead><tr><th scope="col">{{ __('visa_catalog.field') }}</th><th scope="col">{{ __('visa_catalog.before') }}</th><th scope="col">{{ __('visa_catalog.after') }}</th></tr></thead>
                                        <tbody>
                                        @foreach($event->changes as $field => $change)
                                            <tr>
                                                <th scope="row">{{ __('visa_catalog.'.$field) }}</th>
                                                <td data-label="{{ __('visa_catalog.before') }}"><span dir="auto">{{ $event->action === 'created' ? __('visa_catalog.no_value') : $shown($field, $change['before']) }}</span></td>
                                                <td data-label="{{ __('visa_catalog.after') }}"><span dir="auto">{{ $shown($field, $change['after']) }}</span></td>
                                            </tr>
                                        @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
        @include('visa.catalog._pagination', ['paginator' => $events])
    </div>
</section>
@endsection
