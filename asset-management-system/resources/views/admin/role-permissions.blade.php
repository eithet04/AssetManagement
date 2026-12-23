@php
    $totalPermissions = $permissionsByModule->flatten()->count();
    $selectedCount = $isProtectedAdmin ? $totalPermissions : count($grantedIds);
    $moduleMeta = [
        'Assets' => ['icon' => 'assets', 'tone' => 'blue'],
        'Daily Operations' => ['icon' => 'assignments', 'tone' => 'indigo'],
        'Maintenance' => ['icon' => 'maintenance', 'tone' => 'amber'],
        'Purchases & Consumables' => ['icon' => 'purchases', 'tone' => 'emerald'],
        'Verification & Disposal' => ['icon' => 'disposals', 'tone' => 'rose'],
        'People & Reports' => ['icon' => 'reports', 'tone' => 'violet'],
        'Administration' => ['icon' => 'settings', 'tone' => 'slate'],
    ];
    $scopeMeta = [
        \App\Models\Role::SCOPE_ALL => ['label' => 'All company', 'short' => 'All'],
        \App\Models\Role::SCOPE_DEPARTMENT => ['label' => 'Department', 'short' => 'Department'],
        \App\Models\Role::SCOPE_OWN => ['label' => 'Own only', 'short' => 'Own'],
    ];
    $currentScope = old('data_scope', $role->data_scope ?: \App\Models\Role::SCOPE_ALL);

    // Greedily distribute module cards into 2 balanced vertical stacks so there are zero empty vertical gaps.
    $columns = [[], []];
    $columnWeights = [0, 0];
    foreach ($permissionsByModule as $moduleName => $modulePermissions) {
        $target = $columnWeights[0] <= $columnWeights[1] ? 0 : 1;
        $columns[$target][$moduleName] = $modulePermissions;
        $columnWeights[$target] += $modulePermissions->count() + 1;
    }
@endphp

<x-layouts.app :title="$role->name.' · Permissions'" section="Administration">
    <div class="ui-page rbac-shell">
        <div class="rbac-topbar">
            <div class="rbac-topbar-left">
                <a class="rbac-back-link" href="{{ route('admin.roles') }}">
                    <x-icon name="chevron-left" /> Roles
                </a>
                <span class="rbac-topbar-sep" aria-hidden="true">/</span>
                <h1>{{ $role->name }}</h1>
                <x-badge :tone="$role->is_system ? 'info' : 'success'">
                    {{ $role->is_system ? 'Built-in' : 'Custom' }}
                </x-badge>
            </div>
            <span class="rbac-user-pill">
                <x-icon name="users" />
                {{ number_format($role->users_count) }} {{ \Illuminate\Support\Str::plural('employee', $role->users_count) }}
            </span>
        </div>

        <x-flash-messages />

        @if ($isProtectedAdmin)
            <x-alert tone="info">
                Administrator always retains full access to all modules.
            </x-alert>
        @endif

        <form method="POST" action="{{ route('admin.roles.update', $role) }}" class="rbac-workspace">
            @csrf
            @method('PUT')

            {{-- Left sticky summary & settings rail --}}
            <aside class="rbac-rail">
                <div class="ui-card rbac-rail-card">
                    <div class="rbac-meter">
                        <div class="rbac-meter-top">
                            <span class="rbac-meter-label">Access level</span>
                            <strong class="rbac-meter-value" data-rbac-selected-count>{{ $selectedCount }} / {{ $totalPermissions }}</strong>
                        </div>
                        <div class="rbac-meter-track" aria-hidden="true">
                            <span
                                class="rbac-meter-fill"
                                data-rbac-meter-fill
                                style="width: {{ $totalPermissions > 0 ? round(($selectedCount / $totalPermissions) * 100) : 0 }}%"
                            ></span>
                        </div>
                    </div>

                    <div class="rbac-rail-fields">
                        @if ($role->is_system)
                            <div class="ui-field">
                                <span class="ui-label">Role name</span>
                                <div class="rbac-readonly-field">
                                    <span>{{ $role->name }}</span>
                                    <span class="rbac-lock-tag">Built-in</span>
                                </div>
                            </div>
                        @else
                            <x-form.field name="name" label="Role name" :value="$role->name" required maxlength="120" />
                        @endif

                        <div class="ui-field">
                            <span class="ui-label">Data scope <span class="ui-required">*</span></span>
                            <div class="rbac-scope-group" role="radiogroup" aria-label="Data scope">
                                @foreach ($scopeMeta as $scopeValue => $meta)
                                    <label class="rbac-scope-chip {{ $currentScope === $scopeValue ? 'is-active' : '' }} {{ $isProtectedAdmin ? 'is-locked' : '' }}">
                                        <input
                                            type="radio"
                                            name="data_scope"
                                            value="{{ $scopeValue }}"
                                            @checked($currentScope === $scopeValue)
                                            @disabled($isProtectedAdmin)
                                            data-rbac-scope
                                        >
                                        <span>{{ $meta['label'] }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @if ($isProtectedAdmin)
                                <input type="hidden" name="data_scope" value="all">
                            @endif
                        </div>

                        <x-form.field
                            name="description"
                            label="Description"
                            type="textarea"
                            rows="2"
                            :value="$role->description"
                            maxlength="500"
                            placeholder="Optional note"
                        />
                    </div>

                    <div class="rbac-rail-actions">
                        <button class="ui-btn ui-btn-primary rbac-save-btn" type="submit">
                            <x-icon name="check-circle" /> Save changes
                        </button>
                        <a class="ui-btn ui-btn-ghost" href="{{ route('admin.roles') }}">Cancel</a>
                    </div>
                </div>
            </aside>

            {{-- Right main permission matrix --}}
            <section class="rbac-main" aria-label="Module permissions">
                <div class="ui-card rbac-toolbar">
                    <div class="rbac-search-wrap">
                        <x-icon name="search" />
                        <input
                            type="search"
                            class="rbac-search-input"
                            placeholder="Filter permissions..."
                            aria-label="Filter permissions"
                            data-rbac-filter
                        >
                    </div>
                    @if (! $isProtectedAdmin)
                        <div class="rbac-toolbar-actions">
                            <button class="ui-btn ui-btn-secondary ui-btn-sm" type="button" data-rbac-select-all="1">Enable all</button>
                            <button class="ui-btn ui-btn-ghost ui-btn-sm" type="button" data-rbac-select-all="0">Clear all</button>
                        </div>
                    @endif
                </div>

                <div class="rbac-masonry" data-rbac-grid>
                    @foreach ($columns as $columnModules)
                        <div class="rbac-masonry-col">
                            @foreach ($columnModules as $moduleName => $modulePermissions)
                                @php
                                    $meta = $moduleMeta[$moduleName] ?? ['icon' => 'settings', 'tone' => 'blue'];
                                    $moduleCheckedCount = $isProtectedAdmin
                                        ? $modulePermissions->count()
                                        : $modulePermissions->filter(fn ($p) => in_array((int) $p->id, $grantedIds, true))->count();
                                @endphp
                                <article class="ui-card rbac-mod-card" data-rbac-module data-tone="{{ $meta['tone'] }}">
                                    <header class="rbac-mod-head">
                                        <div class="rbac-mod-title">
                                            <span class="rbac-mod-icon is-{{ $meta['tone'] }}" aria-hidden="true">
                                                <x-icon :name="$meta['icon']" />
                                            </span>
                                            <h2>{{ $moduleName }}</h2>
                                        </div>
                                        <div class="rbac-mod-right">
                                            <span class="rbac-mod-count" data-rbac-mod-count>
                                                {{ $moduleCheckedCount }}/{{ $modulePermissions->count() }}
                                            </span>
                                            @if (! $isProtectedAdmin)
                                                <button
                                                    class="rbac-mod-toggle"
                                                    type="button"
                                                    data-rbac-module-toggle
                                                    aria-label="Toggle all in {{ $moduleName }}"
                                                >
                                                    All
                                                </button>
                                            @endif
                                        </div>
                                    </header>

                                    <div class="rbac-mod-list">
                                        @foreach ($modulePermissions as $permission)
                                            @php
                                                $checked = $isProtectedAdmin || in_array((int) $permission->id, $grantedIds, true);
                                            @endphp
                                            <label
                                                class="rbac-row {{ $checked ? 'is-on' : '' }}"
                                                data-rbac-row
                                                data-search="{{ mb_strtolower($moduleName.' '.$permission->label) }}"
                                                @if ($permission->description) title="{{ $permission->description }}" @endif
                                            >
                                                <span class="rbac-row-label">{{ $permission->label }}</span>
                                                <span class="rbac-switch">
                                                    <input
                                                        type="checkbox"
                                                        name="permissions[]"
                                                        value="{{ $permission->id }}"
                                                        @checked($checked)
                                                        @disabled($isProtectedAdmin)
                                                        data-rbac-checkbox
                                                    >
                                                    <span class="rbac-switch-track" aria-hidden="true"></span>
                                                </span>
                                            </label>
                                        @endforeach
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    @endforeach
                </div>

                <div class="ui-card rbac-empty-filter" data-rbac-empty hidden>
                    No permissions match your filter.
                </div>
            </section>
        </form>
    </div>
</x-layouts.app>

<style>
    .rbac-shell {
        max-width: 1220px;
    }

    /* Compact top breadcrumb header */
    .rbac-topbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        margin-bottom: 18px;
        flex-wrap: wrap;
    }
    .rbac-topbar-left {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }
    .rbac-back-link {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        color: var(--color-muted);
        font-size: 0.86rem;
        font-weight: 600;
        text-decoration: none;
        padding: 4px 8px 4px 4px;
        border-radius: 8px;
        transition: background-color 0.14s ease, color 0.14s ease;
    }
    .rbac-back-link:hover {
        background: var(--color-surface);
        color: var(--color-ink);
    }
    .rbac-back-link .icon {
        width: 16px;
        height: 16px;
    }
    .rbac-topbar-sep {
        color: var(--color-subtle);
        font-size: 0.9rem;
    }
    .rbac-topbar h1 {
        margin: 0;
        font-size: 1.38rem;
        font-weight: 700;
        letter-spacing: -0.025em;
        color: var(--color-ink);
    }
    .rbac-user-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 12px;
        border-radius: 999px;
        border: 1px solid var(--color-border);
        background: var(--color-surface);
        color: var(--color-muted);
        font-size: 0.8rem;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
    }
    .rbac-user-pill .icon {
        width: 14px;
        height: 14px;
    }

    /* Focused 2-column split workspace */
    .rbac-workspace {
        display: grid;
        grid-template-columns: 310px minmax(0, 1fr);
        gap: 18px;
        align-items: start;
    }

    /* Sticky left rail */
    .rbac-rail {
        position: sticky;
        top: calc(var(--topbar-height, 64px) + 16px);
    }
    .rbac-rail-card {
        padding: 18px;
        border-radius: 16px;
        display: grid;
        gap: 18px;
    }
    .rbac-meter {
        padding: 12px 14px;
        border-radius: 12px;
        background: var(--color-surface-muted);
        border: 1px solid var(--color-border);
        display: grid;
        gap: 8px;
    }
    .rbac-meter-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
    }
    .rbac-meter-label {
        font-size: 0.74rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.055em;
        color: var(--color-muted);
    }
    .rbac-meter-value {
        font-size: 0.86rem;
        font-weight: 700;
        color: var(--color-primary-ink);
        font-variant-numeric: tabular-nums;
    }
    .rbac-meter-track {
        height: 6px;
        border-radius: 999px;
        background: var(--color-border);
        overflow: hidden;
    }
    .rbac-meter-fill {
        display: block;
        height: 100%;
        border-radius: 999px;
        background: linear-gradient(90deg, var(--color-primary), #6366f1);
        transition: width 0.2s ease;
    }
    .rbac-rail-fields {
        display: grid;
        gap: 14px;
    }
    .rbac-rail-fields .ui-field {
        align-content: start;
    }
    .rbac-readonly-field {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        min-height: 38px;
        padding: 8px 12px;
        border: 1px solid var(--color-border);
        border-radius: var(--radius-md);
        background: var(--color-surface-muted);
        color: var(--color-ink);
        font-size: var(--text-base);
        font-weight: 600;
        user-select: none;
        cursor: default;
    }
    .rbac-lock-tag {
        padding: 2px 7px;
        border-radius: 999px;
        background: var(--color-surface);
        border: 1px solid var(--color-border);
        color: var(--color-muted);
        font-size: 0.7rem;
        font-weight: 600;
    }

    /* Segmented scope selector */
    .rbac-scope-group {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 4px;
        padding: 4px;
        border-radius: 10px;
        background: var(--color-surface-muted);
        border: 1px solid var(--color-border);
    }
    .rbac-scope-chip {
        position: relative;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 7px 6px;
        border-radius: 7px;
        font-size: 0.76rem;
        font-weight: 600;
        color: var(--color-muted);
        text-align: center;
        cursor: pointer;
        transition: background-color 0.14s ease, color 0.14s ease, box-shadow 0.14s ease;
        user-select: none;
    }
    .rbac-scope-chip input {
        position: absolute;
        opacity: 0;
        pointer-events: none;
    }
    .rbac-scope-chip:hover:not(.is-locked) {
        color: var(--color-ink);
    }
    .rbac-scope-chip.is-active {
        background: var(--color-surface);
        color: var(--color-primary-ink);
        box-shadow: 0 1px 3px rgb(15 23 42 / 10%);
    }
    .rbac-scope-chip.is-locked {
        cursor: default;
        opacity: 0.85;
    }

    .rbac-rail-actions {
        display: grid;
        gap: 8px;
        padding-top: 4px;
        border-top: 1px solid var(--color-border);
    }
    .rbac-save-btn {
        width: 100%;
        justify-content: center;
    }
    .rbac-rail-actions .ui-btn-ghost {
        justify-content: center;
    }

    /* Right column toolbar + 2-column module grid */
    .rbac-main {
        display: grid;
        gap: 14px;
    }
    .rbac-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 10px 14px;
        border-radius: 14px;
        flex-wrap: wrap;
    }
    .rbac-search-wrap {
        display: flex;
        align-items: center;
        gap: 8px;
        flex: 1 1 220px;
        min-width: 0;
        color: var(--color-subtle);
    }
    .rbac-search-wrap .icon {
        width: 15px;
        height: 15px;
        flex-shrink: 0;
    }
    .rbac-search-input {
        width: 100%;
        border: 0;
        outline: 0;
        background: transparent;
        font: inherit;
        font-size: 0.86rem;
        color: var(--color-ink);
    }
    .rbac-search-input::placeholder {
        color: var(--color-subtle);
    }
    .rbac-toolbar-actions {
        display: flex;
        align-items: center;
        gap: 6px;
    }

    .rbac-masonry {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 14px;
        align-items: start;
    }
    .rbac-masonry-col {
        display: flex;
        flex-direction: column;
        gap: 14px;
        min-width: 0;
    }
    .rbac-mod-card {
        border-radius: 14px;
        padding: 0;
        overflow: hidden;
        transition: border-color 0.16s ease, box-shadow 0.16s ease;
    }
    .rbac-mod-card:hover {
        box-shadow: 0 6px 18px rgb(15 23 42 / 5%);
    }
    .rbac-mod-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 12px 14px;
        background: var(--color-surface-muted);
        border-bottom: 1px solid var(--color-border);
    }
    .rbac-mod-title {
        display: flex;
        align-items: center;
        gap: 10px;
        min-width: 0;
    }
    .rbac-mod-title h2 {
        margin: 0;
        font-size: 0.88rem;
        font-weight: 650;
        color: var(--color-ink);
        letter-spacing: -0.01em;
    }
    .rbac-mod-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 28px;
        height: 28px;
        border-radius: 8px;
        flex-shrink: 0;
    }
    .rbac-mod-icon .icon {
        width: 14px;
        height: 14px;
    }
    .rbac-mod-icon.is-blue { background: #e8f1ff; color: #1d4ed8; }
    .rbac-mod-icon.is-indigo { background: #eef2ff; color: #4338ca; }
    .rbac-mod-icon.is-amber { background: #fef3c7; color: #b45309; }
    .rbac-mod-icon.is-emerald { background: #d1fae5; color: #047857; }
    .rbac-mod-icon.is-rose { background: #ffe4e6; color: #be123c; }
    .rbac-mod-icon.is-violet { background: #f3e8ff; color: #7e22ce; }
    .rbac-mod-icon.is-slate { background: #e2e8f0; color: #334155; }

    .rbac-mod-right {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-shrink: 0;
    }
    .rbac-mod-count {
        font-size: 0.74rem;
        font-weight: 700;
        color: var(--color-muted);
        font-variant-numeric: tabular-nums;
    }
    .rbac-mod-toggle {
        border: 1px solid var(--color-border);
        background: var(--color-surface);
        color: var(--color-ink);
        font: inherit;
        font-size: 0.72rem;
        font-weight: 600;
        padding: 2px 8px;
        border-radius: 999px;
        cursor: pointer;
        transition: border-color 0.14s ease, color 0.14s ease, background-color 0.14s ease;
    }
    .rbac-mod-toggle:hover {
        border-color: var(--color-primary);
        color: var(--color-primary-ink);
        background: var(--color-primary-soft);
    }

    /* Clean permission rows with modern toggle switches */
    .rbac-mod-list {
        display: grid;
    }
    .rbac-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 9px 14px;
        border-bottom: 1px solid var(--color-border);
        cursor: pointer;
        transition: background-color 0.14s ease;
    }
    .rbac-row:last-child {
        border-bottom: 0;
    }
    .rbac-row:hover {
        background: var(--color-surface-muted);
    }
    .rbac-row.is-on {
        background: color-mix(in srgb, var(--color-primary-soft) 55%, transparent);
    }
    .rbac-row-label {
        font-size: 0.84rem;
        font-weight: 500;
        color: var(--color-ink);
        line-height: 1.3;
    }
    .rbac-row.is-on .rbac-row-label {
        font-weight: 600;
    }

    .rbac-switch {
        position: relative;
        display: inline-flex;
        align-items: center;
        flex-shrink: 0;
    }
    .rbac-switch input {
        position: absolute;
        opacity: 0;
        width: 36px;
        height: 20px;
        margin: 0;
        cursor: pointer;
    }
    .rbac-switch-track {
        width: 36px;
        height: 20px;
        border-radius: 999px;
        background: var(--color-border-strong, #cbd5e1);
        position: relative;
        transition: background-color 0.16s ease;
    }
    .rbac-switch-track::after {
        content: '';
        position: absolute;
        top: 2px;
        left: 2px;
        width: 16px;
        height: 16px;
        border-radius: 50%;
        background: #ffffff;
        box-shadow: 0 1px 3px rgb(15 23 42 / 22%);
        transition: transform 0.16s ease;
    }
    .rbac-switch input:checked + .rbac-switch-track {
        background: var(--color-primary);
    }
    .rbac-switch input:checked + .rbac-switch-track::after {
        transform: translateX(16px);
    }
    .rbac-switch input:focus-visible + .rbac-switch-track {
        outline: 2px solid var(--color-primary);
        outline-offset: 2px;
    }
    .rbac-switch input:disabled + .rbac-switch-track {
        opacity: 0.7;
        cursor: default;
    }

    .rbac-empty-filter {
        padding: 28px;
        text-align: center;
        color: var(--color-muted);
        font-size: 0.88rem;
        border-radius: 14px;
    }

    @media (max-width: 1040px) {
        .rbac-workspace {
            grid-template-columns: minmax(0, 1fr);
        }
        .rbac-rail {
            position: static;
        }
    }
    @media (max-width: 680px) {
        .rbac-masonry {
            grid-template-columns: minmax(0, 1fr);
        }
    }
</style>

<script>
(() => {
    const checkboxes = [...document.querySelectorAll('[data-rbac-checkbox]')];
    const countBadge = document.querySelector('[data-rbac-selected-count]');
    const meterFill = document.querySelector('[data-rbac-meter-fill]');
    const filterInput = document.querySelector('[data-rbac-filter]');
    const emptyState = document.querySelector('[data-rbac-empty]');

    const updateCounts = () => {
        const total = checkboxes.length;
        const selected = checkboxes.filter((box) => box.checked).length;
        if (countBadge) countBadge.textContent = `${selected} / ${total}`;
        if (meterFill) meterFill.style.width = `${total > 0 ? Math.round((selected / total) * 100) : 0}%`;

        document.querySelectorAll('[data-rbac-module]').forEach((mod) => {
            const modBoxes = [...mod.querySelectorAll('[data-rbac-checkbox]')];
            const modChecked = modBoxes.filter((box) => box.checked).length;
            const modCount = mod.querySelector('[data-rbac-mod-count]');
            if (modCount) modCount.textContent = `${modChecked}/${modBoxes.length}`;
        });
    };

    const syncRow = (checkbox) => {
        checkbox.closest('[data-rbac-row]')?.classList.toggle('is-on', checkbox.checked);
    };

    checkboxes.forEach((checkbox) => {
        checkbox.addEventListener('change', () => {
            syncRow(checkbox);
            updateCounts();
        });
    });

    document.querySelectorAll('[data-rbac-scope]').forEach((radio) => {
        radio.addEventListener('change', () => {
            document.querySelectorAll('.rbac-scope-chip').forEach((chip) => chip.classList.remove('is-active'));
            radio.closest('.rbac-scope-chip')?.classList.add('is-active');
        });
    });

    document.querySelectorAll('[data-rbac-module-toggle]').forEach((button) => {
        button.addEventListener('click', () => {
            const mod = button.closest('[data-rbac-module]');
            const boxes = [...(mod?.querySelectorAll('[data-rbac-checkbox]:not(:disabled)') || [])];
            if (!boxes.length) return;
            const shouldEnable = boxes.some((box) => !box.checked);
            boxes.forEach((box) => {
                box.checked = shouldEnable;
                syncRow(box);
            });
            updateCounts();
        });
    });

    document.querySelectorAll('[data-rbac-select-all]').forEach((button) => {
        button.addEventListener('click', () => {
            const shouldEnable = button.dataset.rbacSelectAll === '1';
            document.querySelectorAll('[data-rbac-checkbox]:not(:disabled)').forEach((box) => {
                box.checked = shouldEnable;
                syncRow(box);
            });
            updateCounts();
        });
    });

    filterInput?.addEventListener('input', () => {
        const term = filterInput.value.trim().toLowerCase();
        let visibleModules = 0;

        document.querySelectorAll('[data-rbac-module]').forEach((mod) => {
            let visibleRows = 0;
            mod.querySelectorAll('[data-rbac-row]').forEach((row) => {
                const match = !term || (row.dataset.search || '').includes(term);
                row.hidden = !match;
                if (match) visibleRows++;
            });
            mod.hidden = visibleRows === 0;
            if (visibleRows > 0) visibleModules++;
        });

        if (emptyState) emptyState.hidden = visibleModules > 0;
    });
})();
</script>
