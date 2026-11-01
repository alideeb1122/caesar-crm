@if($filterErrors->any())
    <div class="alert alert-danger" role="alert" tabindex="-1" data-error-summary>
        <strong>{{ __('attendance_ui.check_fields') }}</strong>
        <ul class="mb-0">
            @foreach($filterErrors->getMessages() as $field => $messages)
                @foreach($messages as $message)<li><a href="#attendance-{{ in_array($field, ['range', 'page'], true) ? 'from' : $field }}">{{ $message }}</a></li>@endforeach
            @endforeach
        </ul>
    </div>
@endif
