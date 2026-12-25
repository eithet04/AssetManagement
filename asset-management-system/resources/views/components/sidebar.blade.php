{{--
    The main menu. Single links sit at the top level; related pages are folded into
    groups that open like a drop-down. The group holding the current page starts open.
    The signed-in user, My profile and Sign out live in the user menu in the top bar.
--}}
@props(['menu'])

@php
    $badgeText = fn (int $count): string => $count > 99 ? '99+' : (string) $count;
@endphp

<aside class="app-sidebar" id="app-sidebar" aria-label="Main navigation">
    <div class="app-sidebar-head">
        <a class="app-brand" href="{{ route('home') }}" aria-label="Axora dashboard">
            <x-logo />
            <span class="app-brand-name">Axora</span>
        </a>
        <button class="app-icon-button app-sidebar-close" type="button" data-sidebar-close aria-label="Close menu">
            <x-icon name="close" />
        </button>
    </div>

    <nav class="app-nav" data-app-nav>
        <ul class="app-nav-list">
            @foreach ($menu as $entry)
                @if ($entry['type'] === 'group')
                    <li>
                        <details class="app-nav-group" name="app-nav-group" data-nav-group="{{ $entry['key'] }}"{{ $entry['active'] ? ' open' : '' }}>
                            <summary @class(['app-nav-link', 'app-nav-summary', 'has-active' => $entry['active']])>
                                <x-icon :name="$entry['icon']" />
                                <span class="app-nav-text">{{ $entry['label'] }}</span>
                                @if ($entry['badge'])
                                    <span class="app-nav-badge app-nav-group-badge" aria-label="{{ $entry['badge'] }} new">{{ $badgeText($entry['badge']) }}</span>
                                @endif
                                <x-icon name="chevron-right" class="icon app-nav-chevron" />
                            </summary>
                            <ul class="app-nav-sublist">
                                @foreach ($entry['items'] as $item)
                                    <li>
                                        <a @class(['app-nav-link', 'app-nav-sublink', 'is-active' => $item['active']]) href="{{ $item['url'] }}" @if ($item['active']) aria-current="page" @endif>
                                            <span class="app-nav-text">{{ $item['label'] }}</span>
                                            @if ($item['badge'])
                                                <span class="app-nav-badge" aria-label="{{ $item['badge'] }} new">{{ $badgeText($item['badge']) }}</span>
                                            @endif
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    </li>
                @else
                    <li>
                        <a @class(['app-nav-link', 'is-active' => $entry['active']]) href="{{ $entry['url'] }}" @if ($entry['active']) aria-current="page" @endif>
                            <x-icon :name="$entry['icon']" />
                            <span class="app-nav-text">{{ $entry['label'] }}</span>
                            @if ($entry['badge'])
                                <span class="app-nav-badge" aria-label="{{ $entry['badge'] }} new">{{ $badgeText($entry['badge']) }}</span>
                            @endif
                        </a>
                    </li>
                @endif
            @endforeach
        </ul>
    </nav>

</aside>
