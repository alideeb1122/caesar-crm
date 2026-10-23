{{-- The recorded rows of one proposal: approved value, proposed value, whether the head returned the field and the head's note. --}}
@php
    $label = fn (string $field): string => $field === 'status' ? __('visa_change_ui.status_field') : __('visa_request_ui.fields.'.($field === 'passports' ? 'passport_lines' : $field));
@endphp
<div class="table-responsive">
    <table class="table table-sm visa-request-table mb-0">
        <caption class="visually-hidden">{{ $caption }}</caption>
        <thead><tr>@foreach(['field', 'before', 'proposed', 'note'] as $column)<th scope="col">{{ __('visa_change_ui.'.$column) }}</th>@endforeach</tr></thead>
        <tbody class="table-border-bottom-0">
        @foreach($proposal->fields as $field)
            <tr>
                <td class="fw-medium" data-label="{{ __('visa_change_ui.field') }}">{{ $label($field->key) }}@if($field->flagged) <span class="badge bg-label-warning">{{ __('visa_change_ui.flagged') }}</span>@endif</td>
                <td data-label="{{ __('visa_change_ui.before') }}">@include('visa.changes._value', ['field' => $field->key, 'value' => $field->before, 'names' => $field->before_names ?? null, 'files' => $field->before_files ?? null])</td>
                <td data-label="{{ __('visa_change_ui.proposed') }}">@include('visa.changes._value', ['field' => $field->key, 'value' => $field->proposed, 'names' => $field->proposed_names ?? null, 'files' => $field->proposed_files ?? null])</td>
                <td data-label="{{ __('visa_change_ui.note') }}">@if($field->note !== null)<span class="visa-request-notes" dir="auto">{{ $field->note }}</span>@else<span class="text-body-secondary">—</span>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
