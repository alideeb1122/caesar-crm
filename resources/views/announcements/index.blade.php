@extends($shellLayout)
{{-- Rows come only from Announcements, already scoped to this viewer: their own received list, or what they manage. --}}
@php
    $catalogTitle = __('announcements.title');
    $pageTitle = __('announcements.title');
    $routes = $area.'.announcements.';
    $name = fn (?string $ar, ?string $en): string => (string) (($locale === 'ar' ? $ar : $en) ?: $ar);
    $damascus = fn (?string $utc): string => $utc === null ? '' : \App\Reservations\GroundReminders::local($utc);
    $canPublish = \App\Announcements\AnnouncementAccess::publishes($viewer);
    $invalid = fn (string $field): string => $errors->has($field) ? ' is-invalid' : '';
    $audienceDefault = old('audience', 'company');
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('announcements.title') }}</h1><p>{{ __($view === 'published' ? 'announcements.help_published' : 'announcements.help_received') }}</p></div></div>
@if($area === 'staff' && $canPublish)
    <nav class="nav nav-pills gap-2 mb-6" aria-label="{{ __('announcements.views') }}">
        <a class="nav-link {{ $view === 'received' ? 'active' : '' }}" href="{{ route('staff.announcements.index', ['lang' => $locale]) }}" @if($view === 'received') aria-current="page" @endif><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('announcements.view_received') }}</a>
        <a class="nav-link {{ $view === 'published' ? 'active' : '' }}" href="{{ route('staff.announcements.index', ['lang' => $locale, 'view' => 'published']) }}" @if($view === 'published') aria-current="page" @endif><i class="ti tabler-speakerphone" aria-hidden="true"></i> {{ __('announcements.view_published') }}</a>
    </nav>
@endif
@if($view === 'published')
    <section class="card mb-6" aria-labelledby="announcement-form-title">
        <details @if($errors->any()) open @endif>
            <summary class="card-header d-flex align-items-center gap-2"><i class="ti tabler-plus" aria-hidden="true"></i><h2 id="announcement-form-title" class="h5 mb-0">{{ __('announcements.new') }}</h2></summary>
            <div class="card-body">
                <form method="post" action="{{ route($routes.'store') }}" class="d-grid gap-4" data-busy-form>
                    @csrf
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                    <div>
                        <label class="form-label" for="announcement-title">{{ __('announcements.field_title') }}</label>
                        <input class="form-control{{ $invalid('title') }}" id="announcement-title" name="title" maxlength="190" required dir="auto" value="{{ old('title') }}" @if($errors->has('title')) aria-invalid="true" aria-describedby="announcement-title-error" @endif>
                        @if($errors->has('title'))<div class="invalid-feedback" id="announcement-title-error">{{ $errors->first('title') }}</div>@endif
                    </div>
                    <div>
                        <label class="form-label" for="announcement-body">{{ __('announcements.field_body') }}</label>
                        <textarea class="form-control{{ $invalid('body') }}" id="announcement-body" name="body" rows="6" maxlength="5000" required dir="auto" @if($errors->has('body')) aria-invalid="true" aria-describedby="announcement-body-error" @endif>{{ old('body') }}</textarea>
                        @if($errors->has('body'))<div class="invalid-feedback" id="announcement-body-error">{{ $errors->first('body') }}</div>@endif
                    </div>
                    <fieldset>
                        <legend class="form-label">{{ __('announcements.field_audience') }}</legend>
                        @if($viewer->role === 'owner')
                            <div class="form-check"><input class="form-check-input" type="radio" name="audience" id="audience-company" value="company" @checked($audienceDefault === 'company')><label class="form-check-label" for="audience-company">{{ __('announcements.audience_company') }}</label></div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="audience" id="audience-department" value="department" @checked($audienceDefault === 'department')><label class="form-check-label" for="audience-department">{{ __('announcements.audience_one_department') }}</label></div>
                            <label class="form-label mt-2" for="announcement-department">{{ __('announcements.field_department') }}</label>
                            <select class="form-select{{ $invalid('department_id') }}" id="announcement-department" name="department_id" @if($errors->has('department_id')) aria-invalid="true" aria-describedby="announcement-department-error" @endif>
                                <option value="">{{ __('announcements.choose_department') }}</option>
                                @foreach($departments as $department)<option value="{{ $department->id }}" @selected((string) old('department_id') === (string) $department->id)>{{ $name($department->name_ar, $department->name_en) }}</option>@endforeach
                            </select>
                            @if($errors->has('department_id'))<div class="invalid-feedback" id="announcement-department-error">{{ $errors->first('department_id') }}</div>@endif
                        @else
                            <p class="mb-0" data-announcement-fixed-audience><i class="ti tabler-users" aria-hidden="true"></i> {{ __($viewer->role === 'hr' ? 'announcements.audience_company' : 'announcements.audience_own_department') }}</p>
                        @endif
                        @if($errors->has('audience'))<div class="text-danger small mt-1" role="alert">{{ $errors->first('audience') }}</div>@endif
                    </fieldset>
                    <p class="form-text mb-0"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('announcements.snapshot_note') }}</p>
                    <div><x-vuexy-submit :label="__('announcements.publish')" :busy-label="__('announcements.publishing')" icon="speakerphone" /></div>
                </form>
            </div>
        </details>
    </section>
@endif
<section class="card mb-6" aria-labelledby="announcement-list-title">
    <div class="card-header"><h2 id="announcement-list-title" class="h5 mb-0">{{ __($view === 'published' ? 'announcements.list_published' : 'announcements.list_received') }}</h2></div>
    <div class="card-body">
        @if($items->isEmpty())
            <x-motion-scene />
            <p class="mb-0 text-body-secondary" role="status" data-announcements-empty>{{ __($view === 'published' ? 'announcements.empty_published' : 'announcements.empty_received') }}</p>
        @elseif($view === 'published')
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">{{ __('announcements.field_title') }}</th><th scope="col">{{ __('announcements.field_audience') }}</th><th scope="col">{{ __('announcements.publisher') }}</th><th scope="col">{{ __('announcements.published_at') }}</th><th scope="col">{{ __('announcements.status') }}</th><th scope="col">{{ __('announcements.opened') }}</th></tr></thead>
                    <tbody>
                    @foreach($items as $item)
                        <tr data-announcement="{{ $item->id }}">
                            <td><a href="{{ route($routes.'manage', ['id' => $item->id, 'lang' => $locale]) }}" dir="auto">{{ $item->title }}</a></td>
                            <td>{{ $item->audience === 'company' ? __('announcements.audience_company') : $name($item->department_name_ar, $item->department_name_en) }}</td>
                            <td>{{ \App\Identity\AccountName::display($item->creator_name_ar, $item->creator_name_en, $locale) }}</td>
                            <td><span dir="ltr">{{ $damascus($item->published_at) }}</span></td>
                            <td><span class="badge bg-label-{{ $item->status === 'active' ? 'success' : 'secondary' }}" data-announcement-status="{{ $item->status }}">{{ __('announcements.states.'.$item->status) }}</span></td>
                            <td><span dir="ltr">{{ $item->opened_count }} / {{ $item->recipient_count }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <ul class="list-unstyled mb-0 d-grid gap-3">
                @foreach($items as $item)
                    @php($openUrl = route('staff.announcements.show', ['id' => $item->id, 'lang' => $locale]))
                    {{-- Unopened means the announcement itself, not its notice: reading the notice keeps the New label. --}}
                    <li class="border rounded p-3 announcement-received" data-announcement="{{ $item->id }}">
                        <div class="announcement-received-copy">
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                @if($item->opened_at === null)<span class="badge bg-danger announcement-new" data-announcement-new><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('announcements.new_label') }}<span class="visually-hidden"> — {{ __('announcements.not_opened') }}</span></span>@endif
                                <span class="small text-body-secondary">{{ \App\Identity\AccountName::display($item->creator_name_ar, $item->creator_name_en, $locale) }} — <span dir="ltr">{{ $damascus($item->published_at) }}</span></span>
                            </div>
                            <h3 class="h6 mb-0" id="announcement-{{ $item->id }}-title"><a href="{{ $openUrl }}" dir="auto">{{ $item->title }}</a></h3>
                        </div>
                        <a class="btn btn-outline-primary announcement-open" href="{{ $openUrl }}" aria-describedby="announcement-{{ $item->id }}-title" data-announcement-open><i class="ti tabler-eye" aria-hidden="true"></i><span>{{ __('announcements.open') }}</span></a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
@include('visa.requests._pagination', ['paginator' => $items])
@endsection
