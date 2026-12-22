@once
<script>
(() => {
    const selectedAssets = new Map();
    let activeController = null;
    let searchTimer = null;
    let currentPage = 1;
    let lastPage = 1;

    function getDialogEls() {
        const dialog = document.getElementById('assign-asset');
        if (!dialog) return null;
        const fieldset = dialog.querySelector('[data-available-assets-url]');
        if (!fieldset) return null;
        return {
            dialog,
            fieldset,
            endpoint: fieldset.dataset.availableAssetsUrl,
            itemFilter: dialog.querySelector('[data-asset-item-filter]'),
            search: dialog.querySelector('[data-asset-search]'),
            resultsList: dialog.querySelector('[data-asset-results-list]'),
            pager: dialog.querySelector('[data-asset-pager]'),
            pagerSummary: dialog.querySelector('[data-asset-pager-summary]'),
            pagerPage: dialog.querySelector('[data-asset-pager-page]'),
            prevBtn: dialog.querySelector('[data-asset-prev]'),
            nextBtn: dialog.querySelector('[data-asset-next]'),
            selectedCount: dialog.querySelector('[data-asset-selected-count]'),
            selectedBar: dialog.querySelector('[data-asset-selected-list]'),
            selectedChips: dialog.querySelector('[data-asset-selected-list] ul'),
            hiddenInputs: dialog.querySelector('[data-selected-asset-inputs]'),
        };
    }

    function renderSelectedState() {
        const els = getDialogEls();
        if (!els) return;

        els.selectedChips.replaceChildren();
        els.hiddenInputs.replaceChildren();

        selectedAssets.forEach((asset, id) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'asset_ids[]';
            input.value = id;
            els.hiddenInputs.append(input);

            const li = document.createElement('li');
            const text = document.createElement('span');
            text.textContent = `${asset.asset_code} · ${asset.name}`;
            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'assign-chip-remove';
            removeBtn.dataset.removeSelectedAsset = id;
            removeBtn.setAttribute('aria-label', `Remove ${asset.asset_code}`);
            removeBtn.textContent = '×';
            li.append(text, removeBtn);
            els.selectedChips.append(li);
        });

        const count = selectedAssets.size;
        els.selectedCount.textContent = `${count} asset${count === 1 ? '' : 's'} selected`;
        els.selectedBar.hidden = count === 0;

        els.resultsList.querySelectorAll('input[type="checkbox"][data-asset-id]').forEach((cb) => {
            cb.checked = selectedAssets.has(cb.dataset.assetId);
        });
    }

    function showStatusMessage(els, message) {
        els.resultsList.replaceChildren();
        const span = document.createElement('span');
        span.className = 'assign-picker-empty';
        span.textContent = message;
        els.resultsList.append(span);
        els.pager.hidden = true;
    }

    function createAssetRow(asset) {
        const id = String(asset.id);
        const label = document.createElement('label');
        label.className = 'assign-picker-option';

        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.dataset.assetId = id;
        checkbox.dataset.assetCode = asset.asset_code || '';
        checkbox.dataset.assetName = asset.name || '';
        checkbox.checked = selectedAssets.has(id);

        const codeSpan = document.createElement('span');
        codeSpan.className = 'assign-picker-code ui-code';
        codeSpan.textContent = asset.asset_code || '';

        const nameSpan = document.createElement('span');
        nameSpan.className = 'assign-picker-name';
        nameSpan.textContent = asset.name || '';

        label.append(checkbox, codeSpan, nameSpan);
        return label;
    }

    async function fetchAvailableAssets(page = 1) {
        const els = getDialogEls();
        if (!els) return;

        const categoryId = els.itemFilter ? els.itemFilter.value : '';
        if (!categoryId) {
            if (activeController) activeController.abort();
            els.search.value = '';
            els.search.disabled = true;
            els.search.placeholder = 'Select an item first, then search by code or name...';
            showStatusMessage(els, 'Select an item above to load available assets.');
            return;
        }

        els.search.disabled = false;
        els.search.placeholder = 'Search by asset code or name...';

        if (activeController) activeController.abort();
        activeController = new AbortController();

        els.prevBtn.disabled = true;
        els.nextBtn.disabled = true;
        showStatusMessage(els, 'Loading available assets...');

        const params = new URLSearchParams({
            category_id: categoryId,
            page: String(page),
        });
        const q = els.search.value.trim();
        if (q !== '') params.set('q', q);

        try {
            const response = await fetch(`${els.endpoint}?${params.toString()}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: activeController.signal,
            });
            if (!response.ok) throw new Error('Failed to load');
            const payload = await response.json();

            currentPage = payload.current_page || page;
            lastPage = payload.last_page || 1;
            const total = payload.total || 0;

            if (!payload.data || payload.data.length === 0) {
                showStatusMessage(
                    els,
                    q ? 'No matching available assets found.' : 'No available assets found for this item.',
                );
                return;
            }

            els.resultsList.replaceChildren();
            const fragment = document.createDocumentFragment();
            payload.data.forEach((asset) => fragment.append(createAssetRow(asset)));
            els.resultsList.append(fragment);

            els.pager.hidden = false;
            els.pagerSummary.textContent = `Showing ${payload.from}–${payload.to} of ${total}`;
            els.pagerPage.textContent = `${currentPage} / ${lastPage}`;
            els.prevBtn.disabled = !payload.has_prev;
            els.nextBtn.disabled = !payload.has_more;
        } catch (err) {
            if (err.name === 'AbortError') return;
            showStatusMessage(els, 'Could not load available assets. Please try again.');
        }
    }

    function updateAssignmentTarget(field) {
        const type = field.value.toLowerCase();
        field.form?.querySelectorAll('[data-assignment-target]').forEach((group) => {
            const active = group.dataset.assignmentTarget === type;
            group.hidden = !active;
            group.querySelectorAll('select').forEach((input) => {
                input.disabled = !active;
                input.required = active;
                if (!active) input.value = '';
            });
        });
    }

    document.addEventListener('change', (event) => {
        if (event.target.name === 'assignment_type') updateAssignmentTarget(event.target);
        if (event.target.matches('#assign-asset [data-asset-item-filter]')) {
            const els = getDialogEls();
            if (els) els.search.value = '';
            fetchAvailableAssets(1);
        }
        if (event.target.matches('#assign-asset [data-asset-results-list] input[type="checkbox"][data-asset-id]')) {
            const cb = event.target;
            const id = cb.dataset.assetId;
            if (cb.checked) {
                selectedAssets.set(id, {
                    id,
                    asset_code: cb.dataset.assetCode,
                    name: cb.dataset.assetName,
                });
            } else {
                selectedAssets.delete(id);
            }
            renderSelectedState();
        }
    });

    document.addEventListener('input', (event) => {
        if (event.target.matches('#assign-asset [data-asset-search]')) {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                fetchAvailableAssets(1);
            }, 220);
        }
    });

    document.addEventListener('click', (event) => {
        if (event.target.closest('#assign-asset [data-asset-prev]') && currentPage > 1) {
            fetchAvailableAssets(currentPage - 1);
            return;
        }
        if (event.target.closest('#assign-asset [data-asset-next]') && currentPage < lastPage) {
            fetchAvailableAssets(currentPage + 1);
            return;
        }
        const removeBtn = event.target.closest('#assign-asset [data-remove-selected-asset]');
        if (removeBtn) {
            selectedAssets.delete(removeBtn.dataset.removeSelectedAsset);
            renderSelectedState();
        }
    });

    const initialize = () => {
        document.querySelectorAll('[name="assignment_type"]').forEach(updateAssignmentTarget);
        const els = getDialogEls();
        if (!els) return;
        try {
            const initial = JSON.parse(els.fieldset.dataset.initialSelected || '[]');
            initial.forEach((asset) => {
                selectedAssets.set(String(asset.id), {
                    id: String(asset.id),
                    asset_code: asset.asset_code,
                    name: asset.name,
                });
            });
        } catch {}
        renderSelectedState();
        if (els.itemFilter?.value) {
            fetchAvailableAssets(1);
        }
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize);
    else initialize();
})();
</script>
@endonce
