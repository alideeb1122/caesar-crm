<span class="badge bg-danger nav-attention" role="img" data-nav-attention="{{ $attention }}"
    data-attention-label="{{ __('staff_notification_menu.'.$attention, ['count' => ':count']) }}"
    data-attention-short="{{ $attention === 'visa_returned' ? __('staff_notification_menu.returned_short', ['count' => ':count']) : ':count' }}" hidden></span>
