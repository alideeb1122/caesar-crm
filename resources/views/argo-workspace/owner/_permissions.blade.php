{{--
    ARGO-SPACE-1: catalog checkboxes grouped as in the role preview. $name is the field (permissions, allow or deny),
    $checked the selected keys, $only (optional) limits the choices, $hint (optional) marks keys with a "suggested" badge.
    ARGO-CLOSE-20: each group folds with a "selected of total" count, a group with a selection starts open, sensitive keys
    (finance, profits, import and export) are marked, and a search (argo-space.js) filters the labels. There is no select-all.
--}}
@php
    $only ??= null;
    $hint ??= [];
@endphp
<label class="argo-permission-search mb-3" data-argo-permission-search="{{ $name }}" hidden>
    <span class="visually-hidden">{{ __('argo_workspace.roles.search') }}</span>
    <input class="form-control" type="search" autocomplete="off" placeholder="{{ __('argo_workspace.roles.search') }}">
</label>
<div class="argo-permission-groups" data-argo-permissions="{{ $name }}">
    @foreach(\App\ArgoWorkspace\ArgoPermissions::GROUPS as $group => $keys)
        @php
            $keys = $only === null ? $keys : array_values(array_intersect($keys, $only));
            $selected = count(array_intersect($keys, $checked));
        @endphp
        @if($keys !== [])
            <details class="argo-permission-group" data-argo-group @if($selected > 0) open @endif>
                <summary><span>{{ __('argo_workspace.groups.'.$group) }}</span>
                    <span class="badge bg-label-primary">{!! __('argo_workspace.roles.selected', ['selected' => '<span data-argo-count>'.$selected.'</span>', 'total' => count($keys)]) !!}</span></summary>
                <fieldset>
                    <legend class="visually-hidden">{{ __('argo_workspace.groups.'.$group) }}</legend>
                    @foreach($keys as $key)
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="{{ $name }}[]" value="{{ $key }}" id="{{ $name }}-{{ $key }}" @checked(in_array($key, $checked, true))>
                            <label class="form-check-label" for="{{ $name }}-{{ $key }}">{{ __('argo_workspace.permissions.'.$key) }}
                                @if(in_array($key, \App\ArgoWorkspace\ArgoPermissions::SENSITIVE, true))<span class="badge bg-label-danger ms-1">{{ __('argo_workspace.roles.sensitive') }}</span>@endif
                                @if(in_array($key, $hint, true))<span class="badge bg-label-warning ms-1">{{ __('argo_workspace.roles.optional') }}</span>@endif
                            </label>
                        </div>
                    @endforeach
                </fieldset>
            </details>
        @endif
    @endforeach
</div>
