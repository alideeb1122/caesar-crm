@extends('owner.layout')
@section('content')
{{-- Read-only: every daily attendance summary sent to the Owner, from AttendanceDaySummaries::forOwner; download only. --}}
@include('finance.delivery._assets')
@php
    $local = fn (string $utc): string => \App\Attendance\AttendanceToday::local($utc);
@endphp
<div class="page-heading"><div><h1>{{ __('hr_workspace.owner.summaries_title') }}</h1><p>{{ __('hr_workspace.owner.summaries_help') }}</p></div>
    <a class="btn btn-label-primary" href="{{ route('owner.report-recipients.index', ['lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i>{{ __('report_recipients.manage') }}</a></div>
@include('owner.partials.hr-tabs')
<section class="card mb-6" aria-labelledby="owner-summaries-title" data-owner-summaries>
    <div class="card-header"><h2 id="owner-summaries-title" class="h5 mb-0">{{ __('hr_workspace.owner.summaries_title') }}</h2></div>
    <div class="card-body">
        @if($items->isEmpty())
            <x-motion-scene />
            <p class="mb-0 text-body-secondary" role="status" data-owner-summaries-empty>{{ __('hr_workspace.owner.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table">
                    <thead><tr>
                        <th scope="col">{{ __('hr_workspace.summary.captured_at') }}</th><th scope="col">{{ __('hr_workspace.owner.work_date') }}</th>
                        <th scope="col">{{ __('hr_workspace.owner.on_duty') }}</th><th scope="col">{{ __('hr_workspace.owner.people') }}</th>
                        <th scope="col">{{ __('hr_workspace.owner.requester') }}</th><th scope="col">{{ __('hr_workspace.owner.delivery') }}</th><th scope="col"><span class="visually-hidden">{{ __('hr_workspace.summary.download') }}</span></th>
                    </tr></thead>
                    <tbody>
                    @foreach($items as $summary)
                        <tr data-owner-summary="{{ $summary->id }}">
                            <td><span dir="ltr">{{ $local($summary->captured_at) }}</span></td>
                            <td><span dir="ltr">{{ $summary->work_date }}</span></td>
                            <td>{{ $summary->on_duty_count }}</td>
                            <td>{{ $summary->people_count }}</td>
                            <td><bdi>{{ \App\Identity\AccountName::display($summary->requester_ar, $summary->requester_en, $locale) }}</bdi></td>
                            <td><span class="badge bg-label-{{ $summary->state === 'delivered' ? 'success' : ($summary->state === 'failed' ? 'danger' : 'warning') }}" data-owner-summary-state="{{ $summary->state }}">{{ __('hr_workspace.summary.states.'.$summary->state) }}</span>
                                @if(in_array($summary->state, ['failed', 'unknown'], true) && $summary->delivery_error !== null)<div class="small text-body-secondary">{{ __('hr_workspace.summary.errors.'.$summary->delivery_error) }}</div>@endif
                                @include('report-recipients._copies', ['copies' => $summary->copies ?? null])</td>
                            <td><a class="btn btn-sm btn-label-primary" href="{{ route('owner.hr.summaries.download', ['id' => $summary->id, 'lang' => $locale]) }}"><i class="ti tabler-device-floppy" aria-hidden="true"></i>{{ __('hr_workspace.summary.download') }}<span class="visually-hidden">: {{ $local($summary->captured_at) }}</span></a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>
@include('visa.requests._pagination', ['paginator' => $items])
@endsection
