{{--
    ARGO-SPACE-1: catalog checkboxes grouped as in the role preview. $name is the field (permissions, allow or deny),
    $checked the selected keys, $only (optional) limits the choices, $hint (optional) marks keys with a "suggested" badge.
--}}
@php
    $only ??= null;
    $hint ??= [];
@endphp
<div class="row g-4" data-argo-permissions="{{ $name }}">
    @foreach(\App\ArgoWorkspace\ArgoPermissions::GROUPS as $group => $keys)
        @php
            $keys = $only === null ? $keys : array_values(array_intersect($keys, $only));
        @endphp
        @if($keys !== [])
            <fieldset class="col-md-6 col-xl-4">
                <legend class="h6">{{ __('argo_workspace.groups.'.$group) }}</legend>
                @foreach($keys as $key)
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="{{ $name }}[]" value="{{ $key }}" id="{{ $name }}-{{ $key }}" @checked(in_array($key, $checked, true))>
                        <label class="form-check-label" for="{{ $name }}-{{ $key }}">{{ __('argo_workspace.permissions.'.$key) }}
                            @if(in_array($key, $hint, true))<span class="badge bg-label-warning ms-1">{{ __('argo_workspace.roles.optional') }}</span>@endif
                        </label>
                    </div>
                @endforeach
            </fieldset>
        @endif
    @endforeach
</div>
