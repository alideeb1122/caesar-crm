{{--
    HR-WORKSPACE: the HR home's first section. $hrToday comes from StaffController::hrToday for the active HR account only:
    snapshot (AttendanceToday, or 'unavailable'), summaries (the account's latest sent ones, or 'unavailable') and the form key.
--}}
@php
    $snapshot = $hrToday['snapshot'];
    $local = fn (string $utc): string => \App\Attendance\AttendanceToday::local($utc);
    $time = fn (string $utc): string => substr($local($utc), 11, 5);
    $name = fn (array $row, string $prefix): string => \App\Attendance\AttendanceToday::name($row, $prefix, $locale);
    $result = session('summary_result');
    $resultState = is_array($result) ? ($result['state'] ?? 'unknown') : null;
@endphp
@push('workspace_styles')
    <link rel="stylesheet" href="{{ asset('css/visa-request.css').'?v='.substr(hash_file('sha256', public_path('css/visa-request.css')), 0, 12) }}">
    <link rel="stylesheet" href="{{ asset('css/hr-workspace.css').'?v='.substr(hash_file('sha256', public_path('css/hr-workspace.css')), 0, 12) }}">
@endpush
@if(is_array($result))
    @push('workspace_scripts')
        <script defer src="{{ asset('js/hr-summary-download.js').'?v='.substr(hash_file('sha256', public_path('js/hr-summary-download.js')), 0, 12) }}"></script>
    @endpush
@endif
<div class="page-heading hr-today-heading" id="hr-today">
    <div>
        <h1>{{ __('hr_workspace.home.title') }}</h1>
        @if(is_array($snapshot))
            <p data-hr-today-captured>{{ __('hr_workspace.home.captured', ['date' => $snapshot['work_date'], 'time' => $time($snapshot['captured_at'])]) }}</p>
        @endif
    </div>
    <div class="hr-today-actions">
        <a class="btn btn-label-secondary" href="{{ route('staff.home', ['lang' => $locale]) }}"><i class="ti tabler-refresh" aria-hidden="true"></i>{{ __('hr_workspace.home.refresh') }}</a>
        <form method="post" action="{{ route('staff.attendance-summaries.store') }}" data-busy-form data-hr-summary-form>
            @csrf
            <input type="hidden" name="lang" value="{{ $locale }}">
            <input type="hidden" name="idempotency_key" value="{{ $hrToday['key'] }}">
            <x-vuexy-submit :label="__('hr_workspace.summary.send')" :busy-label="__('hr_workspace.summary.sending')" icon="mail" aria-describedby="hr-summary-help" />
        </form>
    </div>
</div>
<p class="small text-body-secondary mb-4" id="hr-summary-help">{{ __('hr_workspace.summary.help') }}</p>
@if(session('summary_error'))
    <div class="alert alert-danger" role="alert" data-summary-error>{{ session('summary_error') }}</div>
@endif
@if(is_array($result))
    <div class="alert {{ $resultState === 'delivered' ? 'alert-success' : ($resultState === 'failed' ? 'alert-danger' : 'alert-warning') }}" role="status" data-summary-result="{{ $resultState }}">
        <p class="mb-1">{{ $result['replayed'] ? __('hr_workspace.summary.replayed') : __('hr_workspace.summary.result.'.$resultState) }}</p>
        @if(in_array($resultState, ['failed', 'unknown'], true) && is_string($result['error'] ?? null))
            <p class="mb-1 small" data-summary-error-code="{{ $result['error'] }}">{{ __('hr_workspace.summary.errors.'.$result['error']) }} {{ __('hr_workspace.summary.error_hint') }}</p>
        @endif
        @include('report-recipients._copies', ['copies' => $result['copies'] ?? null])
        <p class="mb-0 small">{{ __('hr_workspace.summary.download_again') }}
            <a class="alert-link" href="{{ route('staff.attendance-summaries.download', ['id' => $result['id'], 'lang' => $locale]) }}"{{ ($result['retried'] ?? false) ? '' : ' data-auto-download' }}><i class="ti tabler-device-floppy" aria-hidden="true"></i> {{ __('hr_workspace.summary.download') }}</a></p>
    </div>
@endif
@if($snapshot === 'unavailable')
    <div class="alert alert-warning" role="status" data-hr-today="unavailable">{{ __('hr_workspace.home.unavailable') }}</div>
@else
    <section class="card mb-6" aria-labelledby="hr-today-counts" data-hr-today>
        <h2 id="hr-today-counts" class="visually-hidden">{{ __('hr_workspace.home.title') }}</h2>
        <div class="card-body">
            <ul class="visa-workspace-counts hr-today-counts list-unstyled mb-0">
                @foreach($snapshot['counts'] as $key => $count)
                    <li><span class="visa-workspace-count {{ $count === 0 ? 'is-empty' : '' }}"><span class="visa-workspace-number" data-hr-count="{{ $key }}">{{ $count }}</span><span>{{ __('hr_workspace.home.counts.'.$key) }}</span></span></li>
                @endforeach
            </ul>
            @if($snapshot['truncated'])<p class="small text-warning-emphasis mb-0 mt-3">{{ __('hr_workspace.home.truncated', ['max' => \App\Attendance\AttendanceToday::MAX_SESSIONS]) }}</p>@endif
        </div>
    </section>
    <div class="hr-today-grid">
        <section class="card mb-6" aria-labelledby="hr-on-duty-title" data-hr-on-duty>
            <div class="card-header"><h2 id="hr-on-duty-title" class="h5 mb-1"><i class="ti tabler-user" aria-hidden="true"></i> {{ __('hr_workspace.home.on_duty_title') }} <span class="badge bg-label-success">{{ $snapshot['counts']['on_duty'] }}</span></h2>
                <p class="small text-body-secondary mb-0">{{ __('hr_workspace.home.on_duty_help') }}</p></div>
            <div class="card-body">
                @if($snapshot['on_duty'] === [])
                    <p class="mb-0 text-body-secondary" role="status" data-hr-on-duty-empty>{{ __('hr_workspace.home.on_duty_empty') }}</p>
                @else
                    <ul class="list-unstyled mb-0 hr-today-people">
                        @foreach($snapshot['on_duty'] as $row)
                            <li data-hr-on-duty-user="{{ $row['user_id'] }}">
                                <div><span class="fw-medium" dir="auto">{{ \App\Identity\AccountName::honorific($name($row, 'name'), $locale) }}</span> <bdi class="small text-body-secondary" dir="ltr">{{ $row['account_code'] }}</bdi></div>
                                <div class="small text-body-secondary"><span dir="auto">{{ $name($row, 'department') }}</span> · {{ __('hr_workspace.home.since', ['time' => $row['work_date'] === $snapshot['work_date'] ? $time($row['start_utc']) : $local($row['start_utc'])]) }}
                                    @if($row['type'] === 'overtime')· {{ __('hr_workspace.home.types.overtime') }}@endif</div>
                                @if($row['work_date'] !== $snapshot['work_date'])<span class="badge bg-label-info" data-hr-earlier-day>{{ __('hr_workspace.home.earlier_day') }}</span>@endif
                                @if($row['overdue'])<span class="badge bg-label-warning" data-hr-overdue>{{ __('hr_workspace.home.overdue') }}</span>@endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
        <section class="card mb-6" aria-labelledby="hr-activity-title" data-hr-activity>
            <div class="card-header"><h2 id="hr-activity-title" class="h5 mb-1"><i class="ti tabler-clock" aria-hidden="true"></i> {{ __('hr_workspace.home.today_title') }}</h2>
                <p class="small text-body-secondary mb-0">{{ __('hr_workspace.home.today_help') }}</p></div>
            <div class="card-body">
                @if($snapshot['today'] === [])
                    <p class="mb-0 text-body-secondary" role="status" data-hr-activity-empty>{{ __('hr_workspace.home.today_empty') }}</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm hr-today-table">
                            <thead><tr>@foreach(['name', 'department', 'start', 'end', 'status'] as $column)<th scope="col">{{ __('hr_workspace.home.columns.'.$column) }}</th>@endforeach</tr></thead>
                            <tbody>
                            @foreach($snapshot['today'] as $row)
                                <tr data-hr-session-state="{{ $row['state'] }}">
                                    <td><span dir="auto">{{ \App\Identity\AccountName::honorific($name($row, 'name'), $locale) }}</span>@if($row['type'] === 'overtime') <span class="badge bg-label-secondary">{{ __('hr_workspace.home.types.overtime') }}</span>@endif</td>
                                    <td dir="auto">{{ $name($row, 'department') }}</td>
                                    <td><span dir="ltr">{{ $time($row['start_utc']) }}</span></td>
                                    <td>@if($row['end_utc'] === null)<span class="badge bg-label-success" data-hr-shift-open>{{ __('hr_workspace.home.shift_open') }}</span>@else<span dir="ltr">{{ $time($row['end_utc']) }}</span>@endif</td>
                                    <td><span class="badge bg-label-{{ $row['state'] === 'open' ? 'success' : ($row['state'] === 'review' ? 'warning' : 'secondary') }}">{{ __('hr_workspace.home.states.'.$row['state']) }}</span></td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </section>
    </div>
@endif
<section class="card mb-6" aria-labelledby="hr-summaries-title" data-hr-summaries>
    <div class="card-header"><h2 id="hr-summaries-title" class="h6 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('hr_workspace.summary.recent_title') }}</h2></div>
    <div class="card-body">
        @if($hrToday['summaries'] === 'unavailable')
            <p class="mb-0 text-warning-emphasis" role="status">{{ __('hr_workspace.summary.recent_unavailable') }}</p>
        @elseif($hrToday['summaries'] === [])
            <p class="mb-0 text-body-secondary" role="status" data-hr-summaries-empty>{{ __('hr_workspace.summary.recent_empty') }}</p>
        @else
            <ul class="list-unstyled mb-0 hr-today-people">
                @foreach($hrToday['summaries'] as $summary)
                    <li data-hr-summary="{{ $summary->id }}">
                        <span dir="ltr">{{ $local($summary->captured_at) }}</span>
                        <span class="badge bg-label-{{ $summary->state === 'delivered' ? 'success' : ($summary->state === 'failed' ? 'danger' : 'warning') }}" data-hr-summary-state="{{ $summary->state }}">{{ __('hr_workspace.summary.states.'.$summary->state) }}</span>
                        <a class="btn btn-sm btn-label-primary" href="{{ route('staff.attendance-summaries.download', ['id' => $summary->id, 'lang' => $locale]) }}"><i class="ti tabler-device-floppy" aria-hidden="true"></i>{{ __('hr_workspace.summary.download') }}<span class="visually-hidden">: {{ $local($summary->captured_at) }}</span></a>
                        @if($summary->retryable ?? false)
                            <form method="post" action="{{ route('staff.attendance-summaries.retry', ['id' => $summary->id]) }}" class="d-inline" data-busy-form data-hr-summary-retry>
                                @csrf
                                <input type="hidden" name="lang" value="{{ $locale }}">
                                <button class="btn btn-sm btn-warning" type="submit"><i class="ti tabler-refresh" aria-hidden="true"></i>{{ __('hr_workspace.summary.retry') }}<span class="visually-hidden">: {{ $local($summary->captured_at) }}</span></button>
                            </form>
                        @endif
                        @include('report-recipients._copies', ['copies' => $summary->copies ?? null])
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
