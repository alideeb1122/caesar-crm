{{-- ARGO-SPACE-1: the saved status, or every reason a change was refused. --}}
@if(session('status'))<div class="alert alert-success" role="status" tabindex="-1" data-argo-access-status>{{ session('status') }}</div>@endif
@if($errors->any())
    <div class="alert alert-danger" role="alert" data-argo-access-errors>
        <strong>{{ __('argo_workspace.errors_title') }}</strong>
        <ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    </div>
@endif
