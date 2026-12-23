<x-layouts.app title="My profile">
    <div class="ui-page account-page">
        <x-flash-messages />

        <section class="ui-card account-hero" id="my-profile" aria-label="Account overview">
            <div class="account-identity">
                <span class="account-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
                <div class="account-identity-copy">
                    <h1>{{ $user->name }}</h1>
                    <p>
                        @if ($user->employee?->job_title_label)
                            {{ $user->employee->job_title_label }}
                        @else
                            {{ $user->role?->name ?? 'User' }}
                        @endif
                        @if ($user->employee?->employee_code)
                            · <span class="ui-code">{{ $user->employee->employee_code }}</span>
                        @endif
                    </p>
                </div>
            </div>
            <x-badge :status="$user->is_active ? 'active' : 'inactive'">{{ $user->is_active ? 'Active account' : 'Inactive account' }}</x-badge>
        </section>

        @if ($profileAction)
            <x-profile-form :user="$user" :profile-action="$profileAction" :password-action="$passwordAction" />
        @else
            <section class="ui-card account-panel" aria-labelledby="account-details-title">
                <header class="account-panel-head">
                    <span class="account-panel-icon" aria-hidden="true"><x-icon name="profile" /></span>
                    <h2 id="account-details-title">Personal information</h2>
                </header>
                <dl class="account-details">
                    <div>
                        <dt>Email address</dt>
                        <dd>{{ $user->email }}</dd>
                    </div>
                    <div>
                        <dt>Phone number</dt>
                        <dd>{{ $user->phone ?: 'Not added' }}</dd>
                    </div>
                    <div>
                        <dt>Role permission</dt>
                        <dd>{{ $user->role?->name ?? 'Not assigned' }}</dd>
                    </div>
                    <div>
                        <dt>Job title</dt>
                        <dd>{{ $user->employee?->job_title_label ?? 'Not assigned' }}</dd>
                    </div>
                    <div>
                        <dt>Department</dt>
                        <dd>{{ $user->employee?->department?->name ?? 'Not assigned' }}</dd>
                    </div>
                </dl>
            </section>
        @endif
    </div>

    <style>
        .account-page {
            max-width: 860px;
            margin-inline: auto;
            gap: 16px;
        }
        .account-hero {
            position: relative;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            overflow: hidden;
            padding: 22px 26px;
            border-radius: 16px;
            border-color: color-mix(in srgb, var(--color-primary) 18%, var(--color-border));
            background: linear-gradient(115deg, var(--color-surface) 35%, var(--color-primary-soft));
        }
        .account-identity {
            display: flex;
            align-items: center;
            gap: 16px;
            min-width: 0;
        }
        .account-avatar {
            display: grid;
            flex: none;
            place-items: center;
            width: 58px;
            height: 58px;
            border: 2px solid var(--color-surface);
            border-radius: 16px;
            color: var(--color-primary-ink);
            background: var(--color-primary-soft);
            box-shadow: var(--shadow-sm);
            font-size: 1.45rem;
            font-weight: 750;
        }
        .account-identity-copy h1 {
            margin: 0 0 3px;
            color: var(--color-ink);
            font-size: 1.35rem;
            font-weight: 700;
            line-height: 1.2;
            letter-spacing: -0.02em;
            overflow-wrap: anywhere;
        }
        .account-identity-copy p {
            margin: 0;
            color: var(--color-muted);
            font-size: 0.88rem;
        }
        .account-hero .ui-badge {
            flex: none;
            padding: 6px 11px;
            font-size: 0.78rem;
        }

        .account-panel {
            border-radius: 16px;
            overflow: hidden;
        }
        .account-panel-head {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 18px 24px;
            border-bottom: 1px solid var(--color-border);
        }
        .account-panel-icon {
            display: grid;
            flex: none;
            place-items: center;
            width: 34px;
            height: 34px;
            border-radius: 10px;
            color: var(--color-primary-ink);
            background: var(--color-primary-soft);
        }
        .account-panel-icon .icon { width: 17px; height: 17px; }
        .account-panel-head h2,
        .account-panel-head h3 {
            margin: 0;
            color: var(--color-ink);
            font-size: 0.98rem;
            font-weight: 650;
            letter-spacing: -0.01em;
        }

        .account-details {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
            margin: 0;
            padding: 20px 24px 24px;
        }
        .account-details > div {
            min-width: 0;
            padding: 13px 16px;
            border: 1px solid var(--color-border);
            border-radius: 12px;
            background: var(--color-surface-muted);
        }
        .account-details dt {
            margin-bottom: 4px;
            color: var(--color-subtle);
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .account-details dd {
            margin: 0;
            color: var(--color-ink);
            font-size: 0.92rem;
            font-weight: 650;
            overflow-wrap: anywhere;
        }

        .account-layout {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            align-items: start;
            gap: 16px;
        }
        .account-form-body { padding: 20px 24px 24px; }
        .account-form-body .ui-form-grid { grid-template-columns: minmax(0, 1fr); }
        .account-form-body .ui-form-actions { margin-top: 18px; }

        @media (max-width: 760px) {
            .account-layout { grid-template-columns: 1fr; }
        }
        @media (max-width: 600px) {
            .account-hero {
                align-items: flex-start;
                flex-direction: column;
                padding: 18px 20px;
            }
            .account-details {
                grid-template-columns: 1fr;
                padding: 16px 20px 20px;
            }
        }
    </style>
</x-layouts.app>
