{{-- The current approved entry values of a department request, display only (same presentation as the employee detail). --}}
@include('visa.requests._record', [
    'creator' => (($locale === 'ar' ? $item->creator_name_ar : $item->creator_name_en) ?: ($item->creator_name_ar ?: $item->creator_name_en)) ?: __('visa_request_ui.unknown_actor'),
])
