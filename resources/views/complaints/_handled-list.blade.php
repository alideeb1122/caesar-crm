{{--
    HR's and the Owner's list (EmployeeComplaints::inbox / ownerInbox): reference, category, subject, identity choice,
    reviewer, date and status only; no sender data. $indexRoute and $showRoute are the reader's own routes.
--}}
@php
    $badge = fn (string $status): string => match ($status) { 'closed' => 'secondary', 'submitted', 'clarification' => 'warning', default => 'info' };
    $name = fn (?string $ar, ?string $en): string => (string) (($locale === 'ar' ? $ar : $en) ?: ($ar ?: $en));
@endphp
<nav class="nav nav-pills gap-2 mb-6 flex-wrap" aria-label="{{ __('complaints.hr_filter') }}">
    @foreach([null, ...\App\Complaints\EmployeeComplaints::STATUSES] as $option)
        <a class="nav-link {{ $status === $option ? 'active' : '' }}" href="{{ route($indexRoute, ['lang' => $locale] + ($option === null ? [] : ['status' => $option])) }}" @if($status === $option) aria-current="page" @endif>{{ $option === null ? __('complaints.hr_all') : __('complaints.states.'.$option) }}</a>
    @endforeach
</nav>
<section class="card mb-6" aria-labelledby="complaint-hr-list-title">
    <div class="card-header"><h2 id="complaint-hr-list-title" class="h5 mb-0">{{ __('complaints.hr_title') }}</h2></div>
    <div class="card-body">
        @if($items->isEmpty())
            <p class="mb-0 text-body-secondary" role="status" data-complaints-empty>{{ __('complaints.hr_empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">{{ __('complaints.reference') }}</th><th scope="col">{{ __('complaints.field_subject') }}</th><th scope="col">{{ __('complaints.submitter') }}</th><th scope="col">{{ __('complaints.reviewer') }}</th><th scope="col">{{ __('complaints.submitted_at') }}</th><th scope="col">{{ __('complaints.status') }}</th></tr></thead>
                    <tbody>
                    @foreach($items as $item)
                        <tr data-complaint="{{ $item->reference }}">
                            <td><a href="{{ route($showRoute, ['reference' => $item->reference, 'lang' => $locale]) }}" dir="ltr">{{ $item->reference }}</a></td>
                            <td><span dir="auto">{{ $item->subject }}</span><br><span class="small text-body-secondary">{{ $item->category === null ? __('complaints.category_legacy') : __('complaints.categories.'.$item->category) }}</span></td>
                            <td>{{ __('complaints.identities.'.$item->identity_mode) }}</td>
                            <td>@if($name($item->reviewer_ar, $item->reviewer_en) !== '')<bdi>{{ $name($item->reviewer_ar, $item->reviewer_en) }}</bdi>@else<span class="text-body-secondary">{{ __('complaints.unassigned') }}</span>@endif</td>
                            <td class="text-nowrap"><span dir="ltr">{{ $item->submitted_on }}</span></td>
                            <td><span class="badge bg-label-{{ $badge($item->status) }}" data-complaint-status="{{ $item->status }}">{{ __('complaints.states.'.$item->status) }}</span>
                                @if($item->last_kind === 'employee_reply' && $item->status === 'acknowledged')<span class="badge bg-label-primary" data-complaint-replied>{{ __('complaints.employee_replied') }}</span>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>
@include('visa.requests._pagination', ['paginator' => $items])
