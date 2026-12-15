{{--
    CRM-UI-DEC15: the one sidebar markup for every role, drawn after the Owner's compact grouped menu. The caller decides every
    entry and its gating; this partial only draws them. A direct entry is a link; a group is a real button over its links (the
    vendor menu animates it, vuexy-workspace-menu.js keeps aria-expanded in step, and without JS every group stays shown). The
    group holding the current page renders open and tinted with that page marked, every other group renders closed, and a
    group left with a single permitted link renders that link directly. $navGroupAttribute names the group (the Owner keeps
    data-owner-nav-group). A group whose links carry live counts gets a hint that shows only while it is closed and a count
    inside it is visible (workspace-interactions.css), so a count is never hidden behind a closed group.
--}}
@foreach($navEntries as $entry)
    @if(! isset($entry['links']))
        @include('layouts.partials.workspace-nav-link', ['link' => $entry])
    @elseif(count($entry['links']) === 1)
        @include('layouts.partials.workspace-nav-link', ['link' => $entry['links'][0] + ['marker' => $entry['marker'] ?? null]])
    @elseif(count($entry['links']) > 1)
        @php
            $groupOpen = in_array(true, array_column($entry['links'], 'active'), true);
            $groupCounts = array_filter($entry['links'], fn (array $link): bool => isset($link['attention']) || array_key_exists('badge', $link)) !== [];
        @endphp
        <li @class(['menu-item', 'active' => $groupOpen, 'open' => $groupOpen]) {{ $navGroupAttribute }}="{{ $entry['group'] }}"@isset($entry['marker']) {{ $entry['marker'] }}@endisset>
            <button type="button" class="menu-link menu-toggle" aria-expanded="{{ $groupOpen ? 'true' : 'false' }}" title="{{ $entry['label'] }}"><i class="menu-icon icon-base ti tabler-{{ $entry['icon'] }}" aria-hidden="true"></i><div>{{ $entry['label'] }}</div>@if($groupCounts)<span class="workspace-nav-group-hint" data-nav-group-hint>{{ __('workspace_navigation.group_attention') }}</span>@endif</button>
            <ul class="menu-sub">
                @foreach($entry['links'] as $link)
                    @include('layouts.partials.workspace-nav-link', ['link' => $link])
                @endforeach
            </ul>
        </li>
    @endif
@endforeach
