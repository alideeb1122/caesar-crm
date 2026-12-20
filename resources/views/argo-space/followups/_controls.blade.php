{{-- ARGO-CLOSE-20: the explicit task controls of one follow-up on the client profile: edit, and complete or reopen (results and history stay). --}}
<div class="argo-inline">
    <a class="btn btn-sm btn-label-secondary" href="{{ $space('followups.edit', ['followup' => $row->id]) }}">{{ __('argo_clients.edit_short') }}</a>
    <form method="post" action="{{ $space('followups.done', ['followup' => $row->id]) }}" data-busy-form>
        @csrf<input type="hidden" name="version" value="{{ $row->version }}"><input type="hidden" name="done" value="{{ $row->done_at === null ? '1' : '0' }}">
        <button class="btn btn-sm btn-label-success" type="submit">{{ $row->done_at === null ? __('argo_clients.followups.complete') : __('argo_clients.followups.reopen_short') }}</button>
    </form>
</div>
