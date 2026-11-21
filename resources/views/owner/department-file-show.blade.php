@extends('owner.layout')
@section('content')
{{-- Read-only file detail for the Owner: versions with clean downloads and the file's audit history; nothing is changed here. --}}
@include('finance.delivery._assets')
@php
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
@endphp
<div class="page-heading"><div>
    <h1><bdi>{{ $file->title }}</bdi></h1>
    <p>{{ ($locale === 'ar' ? $file->department_name_ar : $file->department_name_en) ?: $file->department_name_ar }} — <bdi>{{ $file->folder_name }}</bdi> — {{ ($locale === 'ar' ? $file->owner_name_ar : $file->owner_name_en) ?: $file->owner_name_ar }}</p>
</div></div>
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('owner.department-files.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('department_files.back') }}</a>
@include('finance.files._versions', ['downloadRoute' => 'owner.department-files.download'])
<section class="card mb-6" aria-labelledby="department-file-audit-title">
    <div class="card-header"><h2 id="department-file-audit-title" class="h5 mb-0"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('department_files.audit') }}</h2></div>
    <div class="card-body">
        <ul class="list-unstyled mb-0">
            @foreach($audit as $event)
                @php
                    $after = json_decode((string) $event->after_json, true) ?: [];
                    $note = isset($after['version']) ? implode(' — ', array_filter([__('department_files.version_number', ['number' => $after['version']]),
                        isset($after['result']) ? __('department_files.states.'.$after['result']) : null, ($after['unscanned'] ?? false) === true ? __('department_files.unscanned_label') : null])) : null;
                @endphp
                <li class="mb-2">
                    <time dir="ltr" datetime="{{ str_replace(' ', 'T', $time($event->occurred_at)) }}Z">{{ $time($event->occurred_at) }}</time> —
                    {{ __('department_files.audit_events.'.$event->event_type) }} —
                    {{ $event->actor_name_ar === null ? __('department_files.system') : (($locale === 'ar' ? $event->actor_name_ar : $event->actor_name_en) ?: $event->actor_name_ar) }}
                    @if($note !== null)<span class="text-body-secondary">({{ $note }})</span>@endif
                </li>
            @endforeach
        </ul>
    </div>
</section>
@endsection
