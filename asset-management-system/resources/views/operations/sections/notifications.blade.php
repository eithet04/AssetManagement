@php
    $isEmployee = $role === 'employee';
    $canDelete = $isEmployee || in_array($role, ['admin', 'manager', 'asset_controller'], true);
@endphp

<div class="notif-page">
<x-page-header title="Your notifications">
    @if ($unreadNotificationCount > 0)
        <x-slot:actions>
            <span class="notif-unread-pill">{{ number_format($unreadNotificationCount) }} unread</span>
            <form method="POST" action="{{ $isEmployee ? route('employee.notifications.read-all') : route('operations.notifications.read-all') }}">
                @csrf
                <button class="ui-btn ui-btn-secondary" type="submit"><x-icon name="check-circle" /> Mark all read</button>
            </form>
        </x-slot:actions>
    @endif
</x-page-header>

<x-flash-messages />

<section class="ui-card notif-card" aria-label="Notifications">
    @forelse ($notifications as $notification)
        @php($isUnread = ! $notification->read_at)
        <article @class(['notif-row', 'is-unread' => $isUnread])>
            <div class="notif-icon" aria-hidden="true">
                <x-icon name="notifications" />
                @if ($isUnread)
                    <span class="notif-dot"></span>
                @endif
            </div>

            <div class="notif-body">
                <div class="notif-title-line">
                    <strong class="notif-title">{{ $notification->data['title'] ?? 'Asset update' }}</strong>
                    @if ($isUnread)
                        <x-badge tone="primary">Unread</x-badge>
                    @else
                        <x-badge tone="neutral">Read</x-badge>
                    @endif
                </div>
                @if (! empty($notification->data['message']))
                    <p class="notif-message">{{ $notification->data['message'] }}</p>
                @endif
                <time class="notif-time" datetime="{{ $notification->created_at?->toDateString() }}">
                    {{ $notification->created_at?->format('M j, Y') ?? '—' }}
                </time>
            </div>

            <div class="notif-actions">
                @if (! empty($notification->data['url']))
                    <a
                        class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                        href="{{ $notification->data['url'] }}"
                        aria-label="Open"
                    >
                        <x-icon name="eye" />
                    </a>
                @endif
                @if ($isUnread)
                    <form method="POST" action="{{ $isEmployee ? route('employee.notifications.read', $notification->id) : route('operations.notifications.read', $notification->id) }}">
                        @csrf
                        <button
                            class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn is-success"
                            type="submit"
                            aria-label="Mark as read"
                        >
                            <x-icon name="check-circle" />
                        </button>
                    </form>
                @endif
                @if ($canDelete)
                    <x-delete-button
                        :action="$isEmployee ? route('employee.notifications.destroy', $notification->id) : route('operations.records.destroy', ['type' => 'notification', 'record' => $notification->id])"
                        confirm="Permanently delete this notification?"
                        icon="trash"
                        class="ui-icon-btn is-danger"
                        aria-label="Delete"
                    />
                @endif
            </div>
        </article>
    @empty
        <x-empty-state title="You have no notifications." icon="notifications" />
    @endforelse

    @if ($notifications->hasPages())
        <div class="notif-footer">
            {{ $notifications->links() }}
        </div>
    @endif
</section>
</div>

<style>
    .notif-page {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    .notif-page .ui-page-header {
        margin-bottom: 0 !important;
        padding-bottom: 0;
    }
    .notif-page .ui-page-title {
        line-height: 1.2;
    }
    .notif-card {
        margin-top: 0;
    }
    .notif-unread-pill {
        display: inline-flex;
        align-items: center;
        padding: 5px 11px;
        border-radius: 999px;
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: 0.78rem;
        font-weight: 650;
        font-variant-numeric: tabular-nums;
    }

    .notif-card {
        padding: 0;
        border-radius: 14px;
        overflow: hidden;
    }

    .notif-row {
        display: grid;
        grid-template-columns: 38px minmax(0, 1fr) auto;
        align-items: center;
        gap: 14px;
        padding: 15px 20px;
        border-bottom: 1px solid var(--color-border);
        transition: background-color 0.14s ease;
    }

    .notif-row:last-of-type {
        border-bottom: 0;
    }

    .notif-row:hover {
        background: color-mix(in srgb, var(--color-primary-soft) 40%, var(--color-surface));
    }

    .notif-row.is-unread {
        background: color-mix(in srgb, var(--color-primary-soft) 55%, var(--color-surface));
    }

    .notif-icon {
        position: relative;
        display: grid;
        place-items: center;
        width: 38px;
        height: 38px;
        border-radius: 10px;
        border: 1px solid var(--color-border);
        background: var(--color-surface-muted);
        color: var(--color-muted);
        flex: none;
    }

    .notif-row.is-unread .notif-icon {
        border-color: color-mix(in srgb, var(--color-primary) 26%, var(--color-border));
        background: var(--color-primary-soft);
        color: var(--color-primary);
    }

    .notif-icon .icon {
        width: 17px;
        height: 17px;
    }

    .notif-dot {
        position: absolute;
        top: -2px;
        right: -2px;
        width: 9px;
        height: 9px;
        border: 2px solid var(--color-surface);
        border-radius: 999px;
        background: var(--color-primary);
    }

    .notif-body {
        display: grid;
        gap: 3px;
        min-width: 0;
    }

    .notif-title-line {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }

    .notif-title {
        color: var(--color-ink);
        font-size: 0.92rem;
        font-weight: 650;
        line-height: 1.3;
    }

    .notif-message {
        margin: 0;
        color: var(--color-muted);
        font-size: 0.84rem;
        line-height: 1.45;
    }

    .notif-time {
        color: var(--color-subtle);
        font-size: 0.76rem;
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }

    .notif-actions {
        display: flex;
        align-items: center;
        gap: 4px;
        flex: none;
    }

    .notif-actions form {
        display: inline-flex;
        margin: 0;
    }

    .notif-footer {
        padding: 12px 20px;
        border-top: 1px solid var(--color-border);
        background: var(--color-surface-muted);
    }

    @media (max-width: 640px) {
        .notif-row {
            grid-template-columns: 34px minmax(0, 1fr);
            padding: 13px 16px;
        }
        .notif-actions {
            grid-column: 2;
            justify-content: flex-start;
            margin-top: 6px;
        }
    }
</style>
