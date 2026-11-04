{{-- One export's state badge; the label is text, never colour alone. --}}
<span class="badge bg-label-{{ match ($export['state']) { 'ready' => 'success', 'failed' => 'danger', 'processing' => 'info', default => 'secondary' } }}" data-export-badge="{{ $export['state'] }}">{{ __('attendance_exports.states.'.$export['state']) }}</span>
