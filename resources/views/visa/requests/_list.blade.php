{{--
    Rows of a VisaRequestSearch list for $reader employee, head or owner. Each row shows the stored business status beside its
    current review stage, the return reason when it waits for the employee, and only links: the matching screen re-checks
    every permission and readiness. The Owner list has no action at all.
--}}
@php
    $item = function (object $row): array {
        foreach (['visa_type', 'service', 'country'] as $prefix) {
            if ($row->{$prefix.'_name_ar_snapshot'} !== null) {
                return [$row->{$prefix.'_name_ar_snapshot'}, $row->{$prefix.'_name_en_snapshot'}];
            }
        }

        return [null, null];
    };
    $columns = ['public_id', 'item', 'customer', ...($reader !== 'employee' ? ['creator'] : []), 'submission_date', 'state', ...($reader !== 'owner' ? ['actions'] : [])];
@endphp
@if($items->isEmpty())
    <div class="visa-request-list-empty" role="status"><i class="ti tabler-search" aria-hidden="true"></i><p class="mb-0">{{ $emptyText }}</p></div>
@else
    {{-- S14-C1: a table from 992px; below it each row is a labelled record card (visa-request-list), so nothing scrolls sideways. --}}
    <div class="table-responsive">
        <table class="table table-hover visa-request-table visa-request-list">
            <caption class="visually-hidden">{{ $caption }}</caption>
            <thead><tr>@foreach($columns as $column)<th scope="col">{{ __('visa_workspace.columns.'.$column) }}</th>@endforeach</tr></thead>
            <tbody class="table-border-bottom-0">
            @foreach($items as $row)
                @php
                    [$nameAr, $nameEn] = $item($row);
                @endphp
                <tr>
                    <td class="visa-request-id" data-label="{{ __('visa_workspace.columns.public_id') }}"><bdi class="fw-medium visa-request-pid" dir="ltr">{{ $row->public_id }}</bdi><span class="d-block small text-body-secondary">{{ __('visa_request_ui.modes.'.$row->request_mode) }}</span></td>
                    <td class="visa-request-item" data-label="{{ __('visa_workspace.columns.item') }}">@if($nameAr !== null)@include('visa.requests._names', ['ar' => $nameAr, 'en' => $nameEn])@else{{ __('visa_request_ui.no_value') }}@endif</td>
                    <td class="visa-request-customer" data-label="{{ __('visa_workspace.columns.customer') }}"><span class="fw-medium" dir="auto">{{ $row->customer_name }}</span></td>
                    @if($reader !== 'employee')
                        <td class="visa-request-creator" data-label="{{ __('visa_workspace.columns.creator') }}"><span dir="auto">{{ (($locale === 'ar' ? $row->creator_name_ar : $row->creator_name_en) ?: ($row->creator_name_ar ?: $row->creator_name_en)) ?: __('visa_request_ui.unknown_actor') }}</span></td>
                    @endif
                    <td class="visa-request-date" data-label="{{ __('visa_workspace.columns.submission_date') }}"><span dir="ltr">{{ $row->submission_date }}</span></td>
                    <td class="visa-request-state" data-label="{{ __('visa_workspace.columns.state') }}">
                        <div class="visa-request-badges">@include('visa.requests._status', ['status' => $row->status])
                        @include('visa.requests._stage', ['row' => $row, 'claims' => $reader === 'head'])</div>
                        @if($row->stage === 'awaiting_employee')
                            <p class="small mb-0 mt-1"><span class="fw-medium">{{ __('visa_workspace.reason') }}:</span> <span dir="auto" class="visa-request-reason">{{ $row->return_reason }}</span></p>
                            <p class="small text-body-secondary mb-0" dir="auto">{{ __('visa_workspace.returned_at', ['date' => substr((string) $row->returned_at, 0, 16)]) }}</p>
                        @elseif($row->stage === 'awaiting_head')
                            <p class="small text-body-secondary mb-0 mt-1" dir="auto">{{ __('visa_workspace.resubmitted_at', ['date' => substr((string) $row->resubmitted_at, 0, 16)]) }}</p>
                        @endif
                    </td>
                    @if($reader === 'employee')
                        <td class="visa-request-row-actions" data-label="{{ __('visa_workspace.columns.actions') }}"><div class="visa-request-actions">
                            @if($row->stage === 'awaiting_employee')<a class="btn btn-sm btn-primary" href="{{ route('staff.visa-requests.correction', ['publicId' => $row->public_id, 'lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i>{{ __('visa_workspace.correct') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a>@endif
                            {{-- S19: the employee's next step on a new request (update status/supplier) or an open change request; the page states what is still allowed. --}}
                            @if(in_array($row->stage, ['new', 'change_request'], true))<a class="btn btn-sm {{ $row->stage === 'change_request' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('staff.visa-requests.change', ['publicId' => $row->public_id, 'lang' => $locale]) }}" data-next-action="{{ $row->stage }}"><i class="ti tabler-{{ $row->stage === 'change_request' ? 'history' : 'settings' }}" aria-hidden="true"></i>{{ __('visa_workspace.next.'.$row->stage) }}<span class="visually-hidden">: {{ $row->public_id }}</span></a>@endif
                            <a class="btn btn-sm btn-outline-primary" href="{{ route('staff.visa-requests.show', ['publicId' => $row->public_id, 'lang' => $locale]) }}"><i class="ti tabler-eye" aria-hidden="true"></i>{{ __('visa_request_ui.view') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a>
                        </div></td>
                    @elseif($reader === 'head')
                        @php
                            $action = match (true) {
                                $row->stage === 'change_request' => 'open_change',
                                $row->stage === 'awaiting_head' && $row->files_ready !== null && ! ($row->claimed_at !== null && (int) $row->claimed_by_me !== 1) => 'decide',
                                $row->stage === 'new' && $row->files_ready !== null => 'review',
                                default => 'open',
                            };
                        @endphp
                        <td class="visa-request-row-actions" data-label="{{ __('visa_workspace.columns.actions') }}"><div class="visa-request-actions"><a class="btn btn-sm {{ in_array($action, ['decide', 'review'], true) ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ $action === 'open_change' ? route('staff.visa-changes.show', ['publicId' => $row->public_id, 'lang' => $locale]) : route('staff.visa-reviews.show', ['publicId' => $row->public_id, 'lang' => $locale]) }}"><i class="ti tabler-eye" aria-hidden="true"></i>{{ __('visa_workspace.'.$action) }}<span class="visually-hidden">: {{ $row->public_id }}</span></a></div></td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
@include('visa.requests._pagination', ['paginator' => $items])
