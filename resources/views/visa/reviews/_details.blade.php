{{-- The current approved entry values of a department request, display only (same presentation as the employee detail). --}}
@include('visa.requests._record', [
    'creator' => \App\Identity\AccountName::display($item->creator_name_ar, $item->creator_name_en, $locale) ?: __('visa_request_ui.unknown_actor'),
])
