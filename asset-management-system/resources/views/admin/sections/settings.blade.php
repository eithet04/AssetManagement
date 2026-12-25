@php
    $currencies = [
        'MMK' => 'MMK · Myanmar kyat',
        'USD' => 'USD · US dollar',
        'EUR' => 'EUR · Euro',
        'GBP' => 'GBP · British pound',
        'SGD' => 'SGD · Singapore dollar',
        'THB' => 'THB · Thai baht',
        'CNY' => 'CNY · Chinese yuan',
        'JPY' => 'JPY · Japanese yen',
        'INR' => 'INR · Indian rupee',
        'AUD' => 'AUD · Australian dollar',
    ];
    if ($settings->currency && ! isset($currencies[strtoupper($settings->currency)])) {
        $currencies = [strtoupper($settings->currency) => strtoupper($settings->currency)] + $currencies;
    }
@endphp

<x-page-header :title="$pageTitle" />

<x-flash-messages />

<section class="ui-card settings-card">
    <form method="POST" action="{{ route('admin.settings.update') }}">
        @csrf
        @method('PUT')

        <div class="settings-section settings-section-first">
            <div class="settings-section-head">
                <span class="settings-section-icon" aria-hidden="true"><x-icon name="settings" /></span>
                <h2>Company details</h2>
            </div>
            <div class="ui-form-grid ui-form-grid-2">
                <x-form.field name="company_name" label="Company name" :value="$settings->company_name" placeholder="Company name" required maxlength="255" :wide="true" />
                <x-form.field name="contact_email" label="Support email" type="email" :value="$settings->contact_email" placeholder="support@company.com" maxlength="255" />
                <x-form.field name="phone" label="Phone" :value="$settings->phone" placeholder="+95 9..." maxlength="50" />
            </div>
        </div>

        <div class="settings-section">
            <div class="settings-section-head">
                <span class="settings-section-icon" aria-hidden="true"><x-icon name="wallet" /></span>
                <h2>Currency &amp; timezone</h2>
            </div>
            <div class="ui-form-grid ui-form-grid-2">
                <x-form.field name="currency" label="Currency" type="select" :options="$currencies" :value="strtoupper((string) $settings->currency)" required />
                <div class="ui-field">
                    <span class="ui-label">Timezone</span>
                    <div class="settings-tz-box">
                        <x-icon name="clock" />
                        <span>{{ config('app.timezone') }}</span>
                        <small>Server</small>
                    </div>
                </div>
            </div>
        </div>

        <div class="settings-footer">
            <button class="ui-btn ui-btn-primary" type="submit">Save settings</button>
        </div>
    </form>
</section>

<style>
    .settings-card {
        width: 100%;
        max-width: 780px;
        margin-inline: auto;
        padding: 0;
        border-radius: 16px;
        overflow: hidden;
    }
    .settings-section {
        display: grid;
        gap: 16px;
        padding: 22px 24px;
        border-top: 1px solid var(--color-border);
    }
    .settings-section-first {
        border-top: 0;
    }
    .settings-section-head {
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .settings-section-icon {
        display: grid;
        place-items: center;
        width: 32px;
        height: 32px;
        border: 1px solid var(--color-border);
        border-radius: 9px;
        background: var(--color-surface-muted);
        color: var(--color-icon-strong);
        flex: none;
    }
    .settings-section-icon .icon { width: 16px; height: 16px; }
    .settings-section-head h2 {
        margin: 0;
        color: var(--color-ink);
        font-size: 0.98rem;
        font-weight: 650;
    }
    .settings-tz-box {
        display: flex;
        align-items: center;
        gap: 8px;
        min-height: 42px;
        padding: 0 12px;
        border: 1px solid var(--color-border);
        border-radius: var(--radius-md);
        background: var(--color-surface-muted);
        color: var(--color-ink);
        font-size: var(--text-sm);
        font-weight: 500;
    }
    .settings-tz-box .icon {
        width: 15px;
        height: 15px;
        color: var(--color-subtle);
        flex: none;
    }
    .settings-tz-box small {
        margin-left: auto;
        padding: 2px 7px;
        border: 1px solid var(--color-border);
        border-radius: 999px;
        background: var(--color-surface);
        color: var(--color-muted);
        font-size: 0.7rem;
        font-weight: 600;
    }
    .settings-footer {
        display: flex;
        justify-content: flex-end;
        padding: 14px 24px;
        border-top: 1px solid var(--color-border);
        background: var(--color-surface-muted);
    }
    @media (max-width: 640px) {
        .settings-section { padding: 16px; }
        .settings-footer { padding: 12px 16px; }
    }
</style>
