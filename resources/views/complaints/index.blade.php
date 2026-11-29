@extends('staff.layout')
{{-- The submitter's own complaints only, from EmployeeComplaints::mine; the form never accepts a name, only the identity choice. --}}
@php
    $catalogTitle = __('complaints.title');
    $damascus = fn (?string $utc): string => $utc === null ? '' : \App\Reservations\GroundReminders::local($utc);
    $invalid = fn (string $field): string => $errors->has($field) ? ' is-invalid' : '';
    $identity = old('identity') === 'identified' ? 'identified' : 'anonymous';
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('complaints.title') }}</h1><p>{{ __('complaints.help') }}</p></div></div>
<section class="card mb-6" aria-labelledby="complaint-form-title">
    <div class="card-header"><h2 id="complaint-form-title" class="h5 mb-0"><i class="ti tabler-messages" aria-hidden="true"></i> {{ __('complaints.new') }}</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('staff.complaints.store') }}" class="d-grid gap-4" data-busy-form>
            @csrf
            <input type="hidden" name="lang" value="{{ $locale }}">
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            <div>
                <label class="form-label" for="complaint-subject">{{ __('complaints.field_subject') }}</label>
                <input class="form-control{{ $invalid('subject') }}" id="complaint-subject" name="subject" maxlength="190" required dir="auto" value="{{ old('subject') }}" @if($errors->has('subject')) aria-invalid="true" aria-describedby="complaint-subject-error" @endif>
                @if($errors->has('subject'))<div class="invalid-feedback" id="complaint-subject-error">{{ $errors->first('subject') }}</div>@endif
            </div>
            <div>
                <label class="form-label" for="complaint-body">{{ __('complaints.field_body') }}</label>
                <textarea class="form-control{{ $invalid('body') }}" id="complaint-body" name="body" rows="6" maxlength="5000" required dir="auto" @if($errors->has('body')) aria-invalid="true" aria-describedby="complaint-body-error" @endif>{{ old('body') }}</textarea>
                @if($errors->has('body'))<div class="invalid-feedback" id="complaint-body-error">{{ $errors->first('body') }}</div>@endif
            </div>
            <fieldset>
                <legend class="form-label">{{ __('complaints.field_identity') }}</legend>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="radio" name="identity" id="identity-anonymous" value="anonymous" aria-describedby="identity-anonymous-help" @checked($identity === 'anonymous')>
                    <label class="form-check-label" for="identity-anonymous">{{ __('complaints.identity_anonymous') }}</label>
                    <div class="form-text" id="identity-anonymous-help">{{ __('complaints.identity_anonymous_help') }}</div>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="identity" id="identity-identified" value="identified" aria-describedby="identity-identified-help" @checked($identity === 'identified')>
                    <label class="form-check-label" for="identity-identified">{{ __('complaints.identity_identified') }}</label>
                    <div class="form-text" id="identity-identified-help">{{ __('complaints.identity_identified_help') }}</div>
                </div>
                @if($errors->has('identity'))<div class="text-danger small mt-1" role="alert">{{ $errors->first('identity') }}</div>@endif
            </fieldset>
            <div class="alert alert-info mb-0" role="note" data-complaint-privacy-note>
                <p class="mb-1"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('complaints.privacy_note') }}</p>
                <p class="mb-0 small">{{ __('complaints.identity_final') }}</p>
            </div>
            <div><x-vuexy-submit :label="__('complaints.submit')" :busy-label="__('complaints.submitting')" /></div>
        </form>
    </div>
</section>
<section class="card mb-6" aria-labelledby="complaint-list-title">
    <div class="card-header"><h2 id="complaint-list-title" class="h5 mb-0">{{ __('complaints.mine') }}</h2></div>
    <div class="card-body">
        @if($items->isEmpty())
            <p class="mb-0 text-body-secondary" role="status" data-complaints-empty>{{ __('complaints.empty_mine') }}</p>
        @else
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">{{ __('complaints.reference') }}</th><th scope="col">{{ __('complaints.field_subject') }}</th><th scope="col">{{ __('complaints.field_identity') }}</th><th scope="col">{{ __('complaints.submitted_at') }}</th><th scope="col">{{ __('complaints.status') }}</th></tr></thead>
                    <tbody>
                    @foreach($items as $item)
                        <tr data-complaint="{{ $item->reference }}">
                            <td><a href="{{ route('staff.complaints.show', ['reference' => $item->reference, 'lang' => $locale]) }}" dir="ltr">{{ $item->reference }}</a></td>
                            <td dir="auto">{{ $item->subject }}</td>
                            <td>{{ __('complaints.identities.'.$item->identity_mode) }}</td>
                            <td><span dir="ltr">{{ $damascus($item->submitted_at) }}</span></td>
                            <td><span class="badge bg-label-{{ $item->status === 'closed' ? 'secondary' : ($item->status === 'responded' ? 'success' : 'info') }}" data-complaint-status="{{ $item->status }}">{{ __('complaints.states.'.$item->status) }}</span></td>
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
