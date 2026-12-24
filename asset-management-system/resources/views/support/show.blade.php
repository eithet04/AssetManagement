@if ($admin)
    <x-layouts.app :title="$conversation->subject.' · Support inbox'">
        <div class="ui-page support-thread-page">
            <x-page-header :title="$conversation->subject">
                <x-slot:actions>
                    <form method="POST" action="{{ route('support.status', $conversation) }}" data-confirm="{{ $conversation->status === 'resolved' ? 'Reopen this conversation?' : 'Mark this conversation as resolved?' }}">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="status" value="{{ $conversation->status === 'resolved' ? 'open' : 'resolved' }}">
                        <button class="ui-btn ui-btn-secondary" type="submit">
                            {{ $conversation->status === 'resolved' ? 'Reopen conversation' : 'Mark resolved' }}
                        </button>
                    </form>
                    <a class="ui-btn ui-btn-secondary" href="{{ route('support.index') }}">
                        <x-icon name="chevron-left" /> Back to inbox
                    </a>
                </x-slot:actions>
            </x-page-header>

            <x-flash-messages />

            <div class="support-sender-bar ui-card">
                <div class="support-sender-info">
                    <strong>{{ $conversation->name }}</strong>
                    @if ($conversation->email)
                        <span>{{ $conversation->email }}</span>
                    @endif
                </div>
                <x-badge :status="$conversation->status" />
            </div>

            <section class="ui-card support-messages-card" aria-label="Messages">
                @foreach ($conversation->messages as $message)
                    <article @class(['support-msg', 'is-admin' => $message->from_admin])>
                        <div class="support-msg-head">
                            <strong>{{ $message->from_admin ? ($message->user?->name ?? 'Administrator') : $conversation->name }}</strong>
                            <span class="support-msg-role">{{ $message->from_admin ? 'Administrator' : 'Sender' }}</span>
                            <time datetime="{{ $message->created_at->toDateString() }}">{{ $message->created_at->format('M j, Y') }}</time>
                        </div>
                        <p class="support-msg-body">{{ $message->body }}</p>
                    </article>
                @endforeach
            </section>

            <section class="ui-card support-reply-card">
                <form class="support-reply-form" method="POST" action="{{ route('support.reply', $conversation) }}">
                    @csrf
                    <x-form.field name="body" label="Reply" type="textarea" placeholder="Write a reply..." required maxlength="5000" rows="3" :wide="true" />
                    <div class="support-reply-actions">
                        <button class="ui-btn ui-btn-primary" type="submit">Send reply</button>
                    </div>
                </form>
            </section>
        </div>

        <style>
            .support-thread-page .ui-page-header { margin-bottom: 16px; }
            .support-sender-bar {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 14px;
                padding: 14px 20px;
                margin-bottom: 16px;
                border-radius: 14px;
            }
            .support-sender-info {
                display: flex;
                align-items: center;
                gap: 10px;
                flex-wrap: wrap;
            }
            .support-sender-info strong { color: var(--color-ink); font-size: 0.92rem; }
            .support-sender-info span { color: var(--color-muted); font-size: 0.84rem; }
            .support-messages-card {
                display: grid;
                gap: 14px;
                padding: 20px;
                margin-bottom: 16px;
                border-radius: 14px;
            }
            .support-msg {
                padding: 14px 16px;
                border: 1px solid var(--color-border);
                border-radius: 12px;
                background: var(--color-surface-muted);
            }
            .support-msg.is-admin {
                border-color: color-mix(in srgb, var(--color-primary) 24%, var(--color-border));
                background: color-mix(in srgb, var(--color-primary-soft) 55%, var(--color-surface));
            }
            .support-msg-head {
                display: flex;
                align-items: center;
                gap: 8px;
                flex-wrap: wrap;
                margin-bottom: 8px;
            }
            .support-msg-head strong { color: var(--color-ink); font-size: 0.88rem; }
            .support-msg-role {
                padding: 2px 7px;
                border-radius: 999px;
                background: var(--color-surface);
                border: 1px solid var(--color-border);
                color: var(--color-muted);
                font-size: 0.72rem;
                font-weight: 600;
            }
            .support-msg-head time {
                margin-left: auto;
                color: var(--color-subtle);
                font-size: 0.76rem;
                font-variant-numeric: tabular-nums;
            }
            .support-msg-body {
                margin: 0;
                color: var(--color-ink);
                font-size: 0.88rem;
                line-height: 1.5;
                white-space: pre-wrap;
                overflow-wrap: anywhere;
            }
            .support-reply-card {
                padding: 18px 20px;
                border-radius: 14px;
            }
            .support-reply-form {
                display: grid;
                gap: 12px;
            }
            .support-reply-actions {
                display: flex;
                justify-content: flex-end;
            }
        </style>
    </x-layouts.app>
@else
    <x-layouts.auth title="Support conversation" class="about-page">
        <nav class="auth-actions" aria-label="Conversation navigation" style="margin-bottom: 1.5rem">
            <a class="ui-btn ui-btn-secondary" href="{{ route('support.index') }}"><x-icon name="chevron-left" /> Back to your messages</a>
        </nav>
        <h1 class="auth-title">{{ $conversation->subject }}</h1>
        <p class="auth-subtitle">{{ $conversation->name }} · {{ $conversation->email }}</p>
        <x-flash-messages />
        <p class="ui-help">Status <x-badge :status="$conversation->status" style="width: fit-content; flex: none" /></p>
        <section class="about-lifecycle" aria-label="Messages">
            @foreach ($conversation->messages as $message)
                <article class="about-feature" style="margin-bottom: 1rem">
                    <strong>{{ $message->from_admin ? ($message->user?->name ?? 'Administrator') : $conversation->name }}</strong>
                    <span class="ui-cell-sub">{{ $message->from_admin ? 'Administrator' : 'Sender' }} · {{ $message->created_at->format('M j, Y') }}</span>
                    <p style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $message->body }}</p>
                </article>
            @endforeach
        </section>
        @if ($conversation->messages->last()?->from_admin)
            <form class="auth-form" method="POST" action="{{ route('support.reply', $conversation) }}">
                @csrf
                <x-form.field name="body" label="Reply" type="textarea" required maxlength="5000" rows="4" />
                <div><button class="ui-btn ui-btn-primary" type="submit">Send reply</button></div>
            </form>
        @else
            <p class="ui-note" role="status">Waiting for an administrator to reply. You can respond here once they answer.</p>
        @endif
        <p class="ui-help">Replies appear here. Each user reply follows an administrator’s response.</p>
    </x-layouts.auth>
@endif
