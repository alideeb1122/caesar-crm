{{-- ARGO-SPACE-1: recorded access changes ($changes from AccessLog::page, $latest from AccessUndo::latest), newest first. --}}
@php
    $local = fn (string $utc): string => \Illuminate\Support\Carbon::parse($utc, 'UTC')->setTimezone(\App\Attendance\WorkDate::TIMEZONE)->format('Y-m-d H:i');
    $label = function (object $change) use ($locale): string {
        $state = $change->after;
        if ($change->subject_type === 'grant') {
            return '#'.$change->subject_id;
        }

        return (string) ($state['name_'.$locale] ?? '#'.$change->subject_id);
    };
@endphp
@if($changes === [])
    <p class="mb-0 text-body-secondary" data-argo-history-empty>{{ __('argo_workspace.history.empty') }}</p>
@else
    <div class="table-responsive">
        <table class="table" data-argo-history>
            <thead><tr><th scope="col">{{ __('argo_workspace.history.when') }}</th><th scope="col">{{ __('argo_workspace.history.actor') }}</th>
                <th scope="col">{{ __('argo_workspace.history.subject') }}</th><th scope="col">{{ __('argo_workspace.history.action') }}</th>
                <th scope="col">{{ __('argo_workspace.reason') }}</th><th scope="col"><span class="visually-hidden">{{ __('argo_workspace.history.undo') }}</span></th></tr></thead>
            <tbody>
            @foreach($changes as $change)
                <tr data-argo-change="{{ $change->id }}" data-argo-change-action="{{ $change->action }}">
                    <td dir="ltr"><span class="space-field" aria-hidden="true">{{ __('argo_workspace.history.when') }}</span>{{ $local($change->created_at) }}</td>
                    <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.history.actor') }}</span><bdi>{{ \App\Identity\AccountName::display($change->actor_name_ar, $change->actor_name_en, $locale) }}</bdi></td>
                    <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.history.subject') }}</span>{{ __('argo_workspace.history.subjects.'.$change->subject_type) }}:
                        @if($change->subject_type === 'grant')
                            <a href="{{ route('owner.argo-access.staff', ['user' => $change->after['user_id'], 'lang' => $locale]) }}">{{ $label($change) }}</a>
                        @elseif($change->subject_type === 'role')
                            <a href="{{ route('owner.argo-access.roles.edit', ['id' => $change->subject_id, 'lang' => $locale]) }}"><bdi>{{ $label($change) }}</bdi></a>
                        @else
                            <bdi>{{ $label($change) }}</bdi>
                        @endif
                    </td>
                    <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.history.action') }}</span>{{ __('argo_workspace.history.actions.'.$change->action) }}
                        @if($change->undone_by_change_id !== null)<span class="badge bg-label-secondary ms-1">{{ __('argo_workspace.history.undone_label') }}</span>@endif
                    </td>
                    <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.reason') }}</span>{{ $change->reason ?? '' }}</td>
                    <td>
                        @if(\App\ArgoWorkspace\AccessUndo::offered($change, $latest))
                            <form method="post" action="{{ route('owner.argo-access.history.undo', ['id' => $change->id, 'lang' => $locale]) }}" data-busy-form>
                                @csrf
                                <button class="btn btn-sm btn-outline-secondary" type="submit" data-argo-undo="{{ $change->id }}"><i class="ti tabler-history" aria-hidden="true"></i>{{ __('argo_workspace.history.undo') }}</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
