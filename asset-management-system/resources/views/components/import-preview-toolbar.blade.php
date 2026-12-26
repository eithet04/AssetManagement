@props([
    'total' => 0,
    'valid' => 0,
    'errors' => 0,
    'duplicates' => 0,
    'titleId' => 'import-preview-title',
])

<div class="purchase-entry-heading import-preview-head">
    <div class="purchase-entry-heading-main">
        <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="verification" /></span>
        <div class="import-preview-title-group">
            <h2 id="{{ $titleId }}">Review rows</h2>
            <p class="import-summary-strip" aria-live="polite">
                <span>Total <strong>{{ number_format($total) }}</strong></span>
                <span class="import-summary-dot" aria-hidden="true">·</span>
                <span class="is-valid">Valid <strong>{{ number_format($valid) }}</strong></span>
                <span class="import-summary-dot" aria-hidden="true">·</span>
                <span class="is-error">Error <strong>{{ number_format($errors) }}</strong></span>
                @if ($duplicates > 0)
                    <span class="import-summary-dot" aria-hidden="true">·</span>
                    <span class="is-dup">Duplicate <strong>{{ number_format($duplicates) }}</strong></span>
                @endif
            </p>
        </div>
    </div>

    <div class="import-filter-pills" role="tablist" aria-label="Filter preview rows" data-import-filters>
        <button class="import-filter-pill is-active" type="button" role="tab" aria-selected="true" data-import-filter="all">
            All <span>{{ number_format($total) }}</span>
        </button>
        <button class="import-filter-pill" type="button" role="tab" aria-selected="false" data-import-filter="valid">
            Valid <span>{{ number_format($valid) }}</span>
        </button>
        <button class="import-filter-pill" type="button" role="tab" aria-selected="false" data-import-filter="error">
            Error <span>{{ number_format($errors) }}</span>
        </button>
    </div>
</div>

<script>
(() => {
    const init = () => {
        const filterBar = document.querySelector('[data-import-filters]');
        if (!filterBar || filterBar.dataset.bound === '1') return;
        filterBar.dataset.bound = '1';

        const scope = filterBar.closest('section') || document;
        const buttons = [...filterBar.querySelectorAll('[data-import-filter]')];

        buttons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const filter = btn.dataset.importFilter;
                const rows = [...scope.querySelectorAll('[data-import-row]')];
                const emptyNote = scope.querySelector('[data-import-filter-empty]');

                buttons.forEach((b) => {
                    const active = b === btn;
                    b.classList.toggle('is-active', active);
                    b.setAttribute('aria-selected', active ? 'true' : 'false');
                });

                let visible = 0;
                rows.forEach((row) => {
                    const state = row.dataset.importRow;
                    const show = filter === 'all' || state === filter;
                    row.hidden = !show;
                    row.style.display = show ? '' : 'none';
                    if (show) visible++;
                });

                if (emptyNote) {
                    emptyNote.hidden = visible > 0 || rows.length === 0;
                }
            });
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();
</script>
