@extends($shellLayout)
@php
    $catalogTitle = __('attendance_hr_ui.title');
    $label = fn (?string $ar, ?string $en): string => ($locale === 'ar' ? $ar : $en) ?: ($ar ?: $en);
    $pageUrl = fn (int $page): string => route('staff.attendance-hr.index', ['lang' => $locale, 'page' => $page]);
@endphp
@section('content')
@include('attendance-hr.partials.head', ['heading' => __('attendance_hr_ui.title')])
<p><a href="{{ route('staff.attendance-hr.exceptions', ['lang' => $locale]) }}">{{ __('attendance_exceptions.title') }}</a> · <a href="{{ route('staff.attendance-hr.reminders', ['lang' => $locale]) }}">{{ __('attendance_reminders.title') }}</a></p>
<p><a class="btn btn-outline-primary" href="{{ route('staff.attendance-hr.add', ['lang' => $locale]) }}"><i class="ti tabler-plus" aria-hidden="true"></i><span>{{ __('attendance_hr_ui.add_title') }}</span></a></p>
<section class="card" aria-labelledby="attendance-hr-queue-title">
    <div class="card-header"><h2 class="h5 mb-0" id="attendance-hr-queue-title">{{ __('attendance_hr_ui.queue_title') }}</h2></div>
    <div class="card-body">
        @if($list === null)
            <div class="alert alert-warning mb-0" role="alert">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
        @elseif($list['rows'] === [])
            <x-motion-scene />
            <p class="text-body-secondary mb-0">{{ __('attendance_hr_ui.queue_empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table attendance-table">
                    <caption class="visually-hidden">{{ __('attendance_hr_ui.queue_title') }}</caption>
                    <thead><tr>
                        <th scope="col">{{ __('attendance_ui.columns.work_date') }}</th><th scope="col">{{ __('attendance_ui.columns.person') }}</th>
                        <th scope="col">{{ __('attendance_ui.columns.department') }}</th><th scope="col">{{ __('attendance_ui.columns.type') }}</th>
                        <th scope="col">{{ __('attendance_ui.columns.start') }}</th><th scope="col"><span class="visually-hidden">{{ __('attendance_hr_ui.open') }}</span></th>
                    </tr></thead>
                    <tbody>
                        @foreach($list['rows'] as $row)
                            <tr>
                                <td data-label="{{ __('attendance_ui.columns.work_date') }}"><time datetime="{{ $row->effective_work_date }}" dir="ltr">{{ $row->effective_work_date }}</time></td>
                                <td class="attendance-person-cell" data-label="{{ __('attendance_ui.columns.person') }}"><span class="attendance-name" dir="auto">{{ \App\Identity\AccountName::display($row->display_name_ar, $row->display_name_en, $locale) }}</span> <span class="attendance-code" dir="ltr">{{ $row->account_code }}</span></td>
                                <td data-label="{{ __('attendance_ui.columns.department') }}"><span dir="auto">{{ $label($row->department_name_ar, $row->department_name_en) }}</span></td>
                                <td data-label="{{ __('attendance_ui.columns.type') }}">{{ __('attendance_ui.type_labels.'.$row->session_type) }}</td>
                                <td data-label="{{ __('attendance_ui.columns.start') }}">@include('attendance.partials.time', ['utc' => $row->effective_start_at_utc])</td>
                                <td data-label="{{ __('attendance_hr_ui.open') }}"><a href="{{ route('staff.attendance-hr.session', ['lang' => $locale, 'id' => $row->id]) }}"><i class="ti tabler-eye" aria-hidden="true"></i> {{ __('attendance_hr_ui.open') }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($list['page'] > 1 || $list['has_more'])
                <nav class="attendance-pages" aria-label="{{ __('attendance_ui.pages') }}">
                    @if($list['page'] > 1)<a class="btn btn-sm btn-outline-secondary" href="{{ $pageUrl($list['page'] - 1) }}" rel="prev">{{ __('attendance_ui.previous_page') }}</a>@endif
                    <span>{{ __('attendance_ui.page', ['page' => $list['page']]) }}</span>
                    @if($list['has_more'] && $list['page'] < 1000)<a class="btn btn-sm btn-outline-secondary" href="{{ $pageUrl($list['page'] + 1) }}" rel="next">{{ __('attendance_ui.next_page') }}</a>@endif
                </nav>
            @endif
        @endif
    </div>
</section>
@endsection
