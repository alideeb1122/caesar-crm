@php
    // Rows come only from AttendanceReads, already scoped to this viewer; names only label identifiers those rows returned.
    $duration = fn (int $seconds): string => __('attendance_ui.duration', ['hours' => intdiv($seconds, 3600), 'minutes' => sprintf('%02d', intdiv($seconds % 3600, 60))]);
    $column = fn (string $key): string => __('attendance_ui.columns.'.$key);
@endphp
<table class="table attendance-table">
    <caption class="visually-hidden">{{ $caption }}</caption>
    <thead>
        <tr>
            <th scope="col">{{ $column('work_date') }}</th>
            <th scope="col">{{ $column($showPerson ? 'person' : 'department') }}@if($showPerson)<br><small class="text-body-secondary">{{ $column('department') }}</small>@endif</th>
            <th scope="col">{{ $column('type') }} / {{ $column('status') }}</th>
            <th scope="col">{{ $column('start') }} / {{ $column('end') }}</th>
            <th scope="col">{{ $column('counted') }}</th>
            @if($dayLinks)<th scope="col"><span class="visually-hidden">{{ $column('day') }}</span></th>@endif
        </tr>
    </thead>
    <tbody>
        @foreach($rows as $row)
            @php
                $department = $names['departments'][$row['department_id']] ?? null;
                // Open and review-pending sessions count zero until closed or reviewed; never shown as a duration.
                $counted = match ($row['status']) {
                    'completed' => $duration($row['approved_seconds']), 'open' => __('attendance_ui.in_progress'),
                    'pending_review' => __('attendance_ui.not_counted'), default => __('attendance_ui.none'),
                };
            @endphp
            <tr>
                <td data-label="{{ $column('work_date') }}"><time datetime="{{ $row['work_date'] }}" dir="ltr">{{ $row['work_date'] }}</time></td>
                <td data-label="{{ $column($showPerson ? 'person' : 'department') }}" class="attendance-name attendance-person-cell">
                    <div>
                        @if($showPerson)<div dir="auto">{{ \App\Http\Controllers\AttendanceController::label($names['users'][$row['user_id']] ?? null, $locale) }}</div>@endif
                        <div class="{{ $showPerson ? 'small text-body-secondary mt-1' : '' }}" dir="auto">
                            @if($department !== null)
                                <span>{{ ($locale === 'ar' ? $department->name_ar : $department->name_en) ?: ($department->name_ar ?: $department->name_en) }}</span>
                                <bdi class="attendance-code">{{ $department->code }}</bdi>
                            @else{{ __('attendance_ui.unknown') }}@endif
                        </div>
                        @if($department !== null && $department->status !== 'active')<span class="badge bg-label-secondary">{{ __('attendance_ui.department_inactive') }}</span>@endif
                    </div>
                </td>
                <td data-label="{{ $column('type') }} / {{ $column('status') }}">
                    <div class="attendance-session-state">
                        <span>{{ __('attendance_ui.type_labels.'.$row['session_type']) }}</span>
                        <span class="badge bg-label-{{ ['open' => 'success', 'completed' => 'secondary', 'pending_review' => 'warning'][$row['status']] ?? 'secondary' }}">{{ __('attendance_ui.statuses.'.$row['status']) }}</span>
                        @if($row['auto_closed'])<span class="badge bg-label-warning">{{ __('attendance_ui.auto_closed') }}</span>@endif
                    </div>
                </td>
                <td data-label="{{ $column('start') }} / {{ $column('end') }}" class="attendance-interval">
                    <div>
                        <div><small class="text-body-secondary">{{ $column('start') }}</small> @include('attendance.partials.time', ['utc' => $row['opened_at_utc']])</div>
                        <div class="mt-1"><small class="text-body-secondary">{{ $column('end') }}</small> @if($row['closed_at_utc'] !== null)@include('attendance.partials.time', ['utc' => $row['closed_at_utc']])@else{{ __('attendance_ui.none') }}@endif</div>
                    </div>
                </td>
                <td data-label="{{ $column('counted') }}">{{ $counted }}
                    @if(($viewRole ?? null) === 'hr')
                        <div class="mt-1"><a href="{{ route('staff.attendance-hr.session', ['lang' => $locale, 'id' => $row['id']]) }}">{{ __('attendance_hr_ui.title') }}</a></div>
                    @endif
                </td>
                @if($dayLinks)
                    <td data-label="{{ $column('day') }}"><a href="{{ route($routes.'day', ['lang' => $locale, 'work_date' => $row['work_date']] + ($scope === 'mine' ? [] : ['user' => $row['user_id']]) + ($scope === 'team' ? ['view' => 'team'] : [])) }}">{{ __('attendance_ui.day_summary') }}</a></td>
                @endif
            </tr>
        @endforeach
    </tbody>
</table>
