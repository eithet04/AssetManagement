@if ($admin)
    <x-layouts.app title="Support inbox">
        @php
            $openCount = $conversations->getCollection()->where('status', 'open')->count();
        @endphp

        <div class="ui-page support-inbox-page">
            <x-page-header title="Support inbox">
                <x-slot:actions>
                    <span class="support-count-pill">{{ number_format($conversations->total()) }} {{ \Illuminate\Support\Str::plural('conversation', $conversations->total()) }}</span>
                </x-slot:actions>
            </x-page-header>

            <x-flash-messages />

            <section class="ui-card support-inbox-card" aria-label="All conversations">
                @forelse ($conversations as $conversation)
                    @php
                        $isOpen = $conversation->status === 'open';
                        $initial = mb_strtoupper(mb_substr(trim($conversation->name ?: 'U'), 0, 1));
                    @endphp
                    <a @class(['support-inbox-row', 'is-open' => $isOpen]) href="{{ route('support.show', $conversation) }}">
                        <span class="support-inbox-avatar" aria-hidden="true">{{ $initial }}</span>
                        <div class="support-inbox-body">
                            <div class="support-inbox-top">
                                <strong class="support-inbox-subject">{{ $conversation->subject }}</strong>
                            </div>
                            <span class="support-inbox-meta">
                                {{ $conversation->name }}
                                @if ($conversation->email)
                                    · {{ $conversation->email }}
                                @endif
                            </span>
                        </div>
                        <div class="support-inbox-right">
                            <time class="support-inbox-time" datetime="{{ $conversation->updated_at?->toDateString() }}">
                                {{ $conversation->updated_at?->format('M j, Y') }}
                            </time>
                            <x-badge :status="$conversation->status" />
                            <x-icon name="chevron-right" class="support-inbox-arrow" />
                        </div>
                    </a>
                @empty
                    <x-empty-state title="No support messages yet." icon="inbox" />
                @endforelse

                @if ($conversations->hasPages())
                    <div class="support-inbox-footer">
                        {{ $conversations->links() }}
                    </div>
                @endif
            </section>
        </div>

        <style>
            .support-inbox-page .ui-page-header { margin-bottom: 18px; }
            .support-count-pill {
                display: inline-flex;
                align-items: center;
                padding: 5px 12px;
                border-radius: 999px;
                background: var(--color-primary-soft);
                color: var(--color-primary-ink);
                font-size: 0.78rem;
                font-weight: 650;
                font-variant-numeric: tabular-nums;
            }
            .support-inbox-card {
                padding: 0;
                border-radius: 14px;
                overflow: hidden;
            }
            .support-inbox-row {
                display: grid;
                grid-template-columns: 40px minmax(0, 1fr) auto;
                align-items: center;
                gap: 14px;
                padding: 16px 20px;
                border-bottom: 1px solid var(--color-border);
                color: inherit;
                text-decoration: none;
                transition: background-color 0.14s ease;
            }
            .support-inbox-row:last-of-type { border-bottom: 0; }
            .support-inbox-row:hover {
                background: color-mix(in srgb, var(--color-primary-soft) 45%, var(--color-surface));
            }
            .support-inbox-avatar {
                display: grid;
                place-items: center;
                width: 40px;
                height: 40px;
                border-radius: 10px;
                border: 1px solid var(--color-border);
                background: var(--color-surface-muted);
                color: var(--color-muted);
                font-size: 0.9rem;
                font-weight: 700;
                flex: none;
            }
            .support-inbox-row.is-open .support-inbox-avatar {
                border-color: color-mix(in srgb, var(--color-primary) 26%, var(--color-border));
                background: var(--color-primary-soft);
                color: var(--color-primary-ink);
            }
            .support-inbox-body {
                display: grid;
                gap: 3px;
                min-width: 0;
            }
            .support-inbox-subject {
                color: var(--color-ink);
                font-size: 0.94rem;
                font-weight: 650;
                overflow: hidden;
                text-overflow: ellipsis;
                white-space: nowrap;
            }
            .support-inbox-meta {
                color: var(--color-muted);
                font-size: 0.82rem;
                overflow: hidden;
                text-overflow: ellipsis;
                white-space: nowrap;
            }
            .support-inbox-right {
                display: flex;
                align-items: center;
                gap: 12px;
                flex: none;
            }
            .support-inbox-time {
                color: var(--color-subtle);
                font-size: 0.78rem;
                white-space: nowrap;
            }
            .support-inbox-arrow {
                width: 16px;
                height: 16px;
                color: var(--color-subtle);
            }
            .support-inbox-footer {
                padding: 12px 20px;
                border-top: 1px solid var(--color-border);
                background: var(--color-surface-muted);
            }
            @media (max-width: 640px) {
                .support-inbox-row {
                    grid-template-columns: 36px minmax(0, 1fr);
                    padding: 14px 16px;
                }
                .support-inbox-right {
                    grid-column: 2;
                    justify-content: flex-start;
                    margin-top: 4px;
                }
                .support-inbox-arrow { display: none; }
            }
        </style>
    </x-layouts.app>
@else
    <x-layouts.auth title="Contact support" class="about-page">
        <h1 class="auth-title">Contact support</h1>
        <x-flash-messages />
        <div class="about-features">
            @forelse ($administrators as $administrator)
                <article class="about-feature">
                    <h2>{{ $administrator->name }}</h2>
                    <p>Administrator</p>
                    <a class="ui-link" href="mailto:{{ $administrator->email }}">{{ $administrator->email }}</a>
                </article>
            @empty
            @endforelse
        </div>
        <section class="about-lifecycle">
            <h2>New message</h2>
            <form class="auth-form" method="POST" action="{{ route('support.store') }}">
                @csrf
                <x-form.field name="name" label="Your name" :value="auth()->user()?->name" required maxlength="255" />
                <x-form.field name="email" label="Email address" type="email" :value="auth()->user()?->email" required maxlength="255" />
                <x-form.field name="subject" label="Subject" required maxlength="200" />
                <x-form.field name="body" label="Message" type="textarea" required maxlength="5000" rows="5" />
                <button class="ui-btn ui-btn-primary" type="submit">Send message</button>
            </form>
        </section>
        <section class="about-lifecycle">
            <h2>Your conversations</h2>
            <ul class="ui-feed">
                @forelse ($conversations as $conversation)
                    <li class="support-message-row">
                        <a class="support-message-link" href="{{ route('support.show', $conversation) }}">
                            <span>
                                <strong>{{ $conversation->subject }}</strong>
                                <span class="ui-cell-sub">{{ $conversation->name }} · {{ $conversation->updated_at->format('M j, Y') }}</span>
                            </span>
                            <x-badge :status="$conversation->status" style="width: fit-content; flex: none" />
                        </a>
                    </li>
                @empty
                    <li>No messages yet.</li>
                @endforelse
            </ul>
            {{ $conversations->links() }}
        </section>
        <div class="about-support"><a class="ui-link" href="{{ route('about') }}">About Axora</a><a class="ui-link" href="{{ route('home') }}">Back to workspace</a></div>
    </x-layouts.auth>
@endif
