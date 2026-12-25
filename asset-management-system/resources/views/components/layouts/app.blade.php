@props([
    'title',
    'section' => null,
    'contentClass' => '',
])

@php
    $user = auth()->user();
    $role = $user->role?->slug;
    $searchUrl = match ($role) {
        \App\Models\User::ROLE_ADMIN, \App\Models\User::ROLE_ASSET_CONTROLLER => route('operations.assets'),
        \App\Models\User::ROLE_MANAGEMENT_VIEWER => route('viewer.assets'),
        \App\Models\User::ROLE_MANAGER => route('operations.status'),
        default => null,
    };

    // The breadcrumb follows the sidebar: a page inside a menu group shows that group's name,
    // a top-level page (Dashboard, Notifications) shows just its title.
    $menu = \App\Support\Navigation::for($user);
    $section = \App\Support\Navigation::activeGroupLabel($menu)
        ?? (\App\Support\Navigation::activeIsTopLevel($menu) ? null : $section);
    if ($section !== null && strcasecmp($section, $title) === 0) {
        $section = null; // "Reports › Reports" says nothing extra
    }

    // The bell in the top bar reuses the menu's unread count, so no extra query.
    $notificationsUrl = route($role === \App\Models\User::ROLE_EMPLOYEE ? 'employee.notifications' : 'operations.notifications');
    $unreadCount = (int) (collect($menu)->firstWhere('label', 'Notifications')['badge'] ?? 0);
@endphp

<!DOCTYPE html>
<html lang="en" data-look="enterprise" data-motion="smooth">{{-- Theme: resources/css/foundation/enterprise.css and motion.css --}}
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#efedea">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="alternate icon" href="{{ asset('favicon.ico') }}">
    <title>{{ $title }} · Axora</title>
    <script>try { if (localStorage.getItem('axora-theme') === 'dark') { document.documentElement.dataset.theme = 'dark'; } } catch (error) {}</script>
    {{-- Page fades (motion.css): one that hasn't finished within a second is skipped, so a page can never stall. --}}
    <script>
        try {
            // Safety net: a page fade that hasn't finished within a second is skipped, so a page can never stall.
            ['pageswap', 'pagereveal'].forEach((type) => window.addEventListener(type, (event) => {
                const transition = event.viewTransition;
                if (!transition) return;
                const timer = window.setTimeout(() => transition.skipTransition(), 1000);
                transition.finished.finally(() => window.clearTimeout(timer));
            }));
        } catch (error) {}
    </script>
    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{ $head ?? '' }}
</head>
<body class="app-body">
    <a class="app-skip-link" href="#main-content">Skip to content</a>

    <div class="app-shell">
        <x-sidebar :menu="$menu" />
        <div class="app-backdrop" data-sidebar-close hidden></div>

        <div class="app-main">
            <header class="app-topbar">
                <button class="app-icon-button app-menu-button" type="button" data-sidebar-open aria-controls="app-sidebar" aria-expanded="false" aria-label="Open menu">
                    <x-icon name="menu" />
                </button>

                <nav class="app-breadcrumb" aria-label="Breadcrumb">
                    @if ($section)
                        <span>{{ $section }}</span>
                        <x-icon name="chevron-right" class="icon app-breadcrumb-sep" />
                    @endif
                    <strong>{{ $title }}</strong>
                </nav>

                @if ($searchUrl)
                    <form class="app-search" method="GET" action="{{ $searchUrl }}" role="search">
                        <x-icon name="search" />
                        <input type="search" name="q" value="{{ request('q') }}" placeholder="Search assets by code, name or serial" aria-label="Search assets" data-global-search>
                    </form>
                @endif

                <div class="app-topbar-actions">
                    <button class="app-icon-button" type="button" data-theme-toggle aria-label="Switch to dark mode" aria-pressed="false" title="Switch to dark mode">
                        <x-icon name="moon" data-theme-icon="moon" />
                        <x-icon name="sun" data-theme-icon="sun" />
                    </button>

                    <a @class(['app-icon-button', 'app-bell', 'is-active' => request()->routeIs('operations.notifications', 'employee.notifications')]) href="{{ $notificationsUrl }}" aria-label="Notifications{{ $unreadCount ? ', '.$unreadCount.' unread' : '' }}" title="Notifications">
                        <x-icon name="notifications" />
                        @if ($unreadCount)
                            <span class="app-bell-dot" aria-hidden="true">{{ $unreadCount > 9 ? '9+' : $unreadCount }}</span>
                        @endif
                    </a>

                    <details class="app-user-menu" data-user-menu>
                        <summary class="app-user-button" aria-label="Account menu for {{ $user->name }}">
                            <span class="app-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
                            <span class="app-user-button-text">
                                <strong>{{ $user->name }}</strong>
                                <small>{{ $user->role?->name }}</small>
                            </span>
                            <x-icon name="chevron-right" class="icon app-user-chevron" />
                        </summary>
                        <div class="app-user-panel">
                            <div class="app-user-panel-head">
                                <strong>{{ $user->name }}</strong>
                                <small>{{ $user->email }}</small>
                            </div>
                            <a @class(['app-user-item', 'is-active' => request()->routeIs('account')]) href="{{ route('account') }}"><x-icon name="profile" /> My profile</a>
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button class="app-user-item" type="submit"><x-icon name="logout" /> Sign out</button>
                            </form>
                        </div>
                    </details>
                </div>
            </header>

            <main id="main-content" class="app-content {{ $contentClass }}" tabindex="-1">
                {{ $slot }}
            </main>
        </div>
    </div>

    <x-confirm-dialog />
</body>
</html>
