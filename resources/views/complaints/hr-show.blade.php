@extends('staff.layout')
{{-- HR's view of one complaint from EmployeeComplaints::handle, with the four HR steps; a sender name exists only when the employee chose to show it. --}}
@php
    $catalogTitle = $complaint->reference;
    $can = fn (string $command): bool => in_array($complaint->status, \App\Complaints\EmployeeComplaints::COMMANDS[$command], true);
    $mine = $complaint->assignee_user_id !== null && $complaint->assignee_user_id === (int) $user->id;
    $hasLinkedErrorSummary = true;
@endphp
@section('content')
@include('finance.delivery._assets')
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('staff.complaints.hr.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('complaints.hr_back') }}</a>
@if($errors->any())
    <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
@endif
@include('complaints._handled', ['attachmentUrl' => route('staff.complaints.hr.attachment', ['reference' => $complaint->reference, 'lang' => $locale])])
<section class="card mb-6" aria-labelledby="complaint-actions-title" data-complaint-actions>
    <div class="card-header"><h2 id="complaint-actions-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('complaints.actions_title') }}</h2></div>
    <div class="card-body d-grid gap-5">
        @if($can('take'))
            @if($mine && $complaint->status !== 'submitted')
                <p class="mb-0 small text-body-secondary" data-complaint-mine><i class="ti tabler-user" aria-hidden="true"></i> {{ __('complaints.take_mine') }}</p>
            @else
                <form method="post" action="{{ route('staff.complaints.hr.step', ['reference' => $complaint->reference, 'command' => 'take']) }}" data-busy-form>
                    @csrf
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <p class="small text-body-secondary mb-2">{{ __('complaints.take_help') }}</p>
                    <x-vuexy-submit :label="__('complaints.actions.take')" :busy-label="__('complaints.actions.take')" icon="user" />
                </form>
            @endif
        @endif
        @foreach([['clarify', 'message', 3, 'clarify_help', 'alert-circle', 'btn-label-warning'], ['note', 'message', 2, 'note_help', 'edit', 'btn-label-secondary'],
            ['close', 'outcome', 4, 'close_help', 'circle-check', 'btn-label-primary']] as [$command, $input, $rows, $help, $icon, $class])
            @if($can($command))
                <form method="post" action="{{ route('staff.complaints.hr.step', ['reference' => $complaint->reference, 'command' => $command]) }}" class="d-grid gap-2" data-busy-form data-complaint-command="{{ $command }}">
                    @csrf
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <label class="form-label mb-0 fw-medium" for="complaint-{{ $command }}">{{ __('complaints.actions.'.$command) }}</label>
                    <textarea class="form-control" id="complaint-{{ $command }}" name="{{ $input }}" rows="{{ $rows }}" maxlength="5000" required dir="auto" aria-describedby="complaint-{{ $command }}-help"></textarea>
                    <div class="form-text" id="complaint-{{ $command }}-help">{{ __('complaints.'.$help) }}</div>
                    <div><x-vuexy-submit :class="$class" :label="__('complaints.actions.'.$command)" :busy-label="__('complaints.actions.'.$command)" :icon="$icon" /></div>
                </form>
            @endif
        @endforeach
    </div>
</section>
@endsection
