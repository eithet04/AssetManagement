import './shell';

const headlineSpotlight = document.querySelector('[data-headline-spotlight]');
headlineSpotlight?.addEventListener('pointermove', (event) => {
    const bounds = headlineSpotlight.getBoundingClientRect();
    headlineSpotlight.style.setProperty('--headline-x', `${event.clientX - bounds.left}px`);
    headlineSpotlight.style.setProperty('--headline-y', `${event.clientY - bounds.top}px`);
    headlineSpotlight.setAttribute('data-spotlight-active', '');
});
headlineSpotlight?.addEventListener('pointerleave', () => {
    headlineSpotlight.removeAttribute('data-spotlight-active');
    headlineSpotlight.style.removeProperty('--headline-x');
    headlineSpotlight.style.removeProperty('--headline-y');
});

const authIconLights = document.querySelector('[data-auth-icon-lights]');
const authEffectPreview = document.querySelector('[data-auth-effect-preview]');

if (authIconLights && authEffectPreview) {
    const choices = authEffectPreview.querySelectorAll('[data-effect-choice]');
    choices.forEach((choice) => {
        choice.addEventListener('click', () => {
            authIconLights.dataset.effect = choice.dataset.effectChoice;
            choices.forEach((option) => option.setAttribute('aria-pressed', String(option === choice)));
        });
    });
}

authIconLights?.querySelectorAll('button').forEach((button) => {
    const resetPress = () => button.classList.remove('is-pressing');

    function setEffectPosition(event) {
        const bounds = button.getBoundingClientRect();
        const x = event.clientX - bounds.left;
        const y = event.clientY - bounds.top;
        button.style.setProperty('--effect-x', `${x}px`);
        button.style.setProperty('--effect-y', `${y}px`);
        if (authIconLights.dataset.effect === 'magnet') {
            button.style.setProperty('--magnet-x', `${(x - bounds.width / 2) * 0.22}px`);
            button.style.setProperty('--magnet-y', `${(y - bounds.height / 2) * 0.22}px`);
        }
    }

    button.addEventListener('pointermove', (event) => {
        if (['spotlight', 'magnet'].includes(authIconLights.dataset.effect)) setEffectPosition(event);
    });
    button.addEventListener('click', (event) => {
        if (authIconLights.dataset.effect === 'ripple' && event.detail > 0) setEffectPosition(event);
        resetPress();
        void button.offsetWidth;
        button.classList.add('is-pressing');
    });
    function resetEffect() {
        resetPress();
        button.style.removeProperty('--effect-x');
        button.style.removeProperty('--effect-y');
        button.style.removeProperty('--magnet-x');
        button.style.removeProperty('--magnet-y');
    }

    button.addEventListener('pointerleave', resetEffect);
    button.addEventListener('blur', resetEffect);
    button.addEventListener('animationend', (event) => {
        if (event.animationName !== 'auth-icon-draw') resetPress();
    });
});

(() => {
    const pickers = document.querySelectorAll('[data-brand-picker]');
    if (!pickers.length) return;

    const closeMenu = (picker) => {
        const menu = picker.querySelector('[data-brand-menu]');
        const search = picker.querySelector('[data-brand-search]');
        const toggle = picker.querySelector('[data-brand-toggle]');
        if (!menu || menu.hidden) return;
        menu.hidden = true;
        picker.classList.remove('is-open');
        search?.setAttribute('aria-expanded', 'false');
        toggle?.setAttribute('aria-expanded', 'false');
        const select = picker.querySelector('[data-brand-select]');
        if (search && select) {
            const selected = select.selectedOptions[0];
            search.value = selected?.value ? selected.text : '';
            search.setCustomValidity('');
        }
    };

    const renderOptions = (picker, query = '') => {
        const select = picker.querySelector('[data-brand-select]');
        const list = picker.querySelector('[data-brand-list]');
        if (!select || !list) return;

        const term = query.trim().toLowerCase();
        list.replaceChildren();

        const options = [...select.options].filter((option) => !option.disabled);
        const matches = options.filter((option) => !term || !option.value || option.text.toLowerCase().includes(term));

        if (!matches.length) {
            const empty = document.createElement('div');
            empty.className = 'brand-combo-empty';
            empty.textContent = 'No matching brands.';
            list.append(empty);
        } else {
            matches.forEach((option) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'brand-combo-option';
                btn.setAttribute('role', 'option');
                btn.setAttribute('aria-selected', String(option.value === select.value));
                btn.textContent = option.text;
                btn.addEventListener('click', () => {
                    select.value = option.value;
                    const search = picker.querySelector('[data-brand-search]');
                    if (search) {
                        search.value = option.value ? option.text : '';
                        search.setCustomValidity('');
                    }
                    closeMenu(picker);
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                });
                list.append(btn);
            });
        }
    };

    const openMenu = (picker, query = '') => {
        document.querySelectorAll('[data-brand-picker].is-open').forEach((other) => {
            if (other !== picker) closeMenu(other);
        });
        const menu = picker.querySelector('[data-brand-menu]');
        const search = picker.querySelector('[data-brand-search]');
        const toggle = picker.querySelector('[data-brand-toggle]');
        if (!menu) return;
        renderOptions(picker, query);
        menu.hidden = false;
        picker.classList.add('is-open');
        search?.setAttribute('aria-expanded', 'true');
        toggle?.setAttribute('aria-expanded', 'true');
    };

    const refreshBrands = async (picker) => {
        const select = picker.querySelector('[data-brand-select]');
        if (!select || !picker.dataset.brandOptionsUrl || picker.dataset.brandLoaded === '1') return;
        picker.dataset.brandLoaded = '1';
        try {
            const response = await fetch(picker.dataset.brandOptionsUrl, { headers: { Accept: 'application/json' } });
            if (!response.ok) return;
            const current = select.value;
            const previous = select.selectedOptions[0];
            const brands = await response.json();
            select.replaceChildren(new Option('No brand', ''));
            brands.forEach((brand) => select.add(new Option(brand.name, brand.id)));
            if (current && !brands.some((brand) => String(brand.id) === current) && previous) {
                select.add(new Option(previous.text, current));
            }
            select.value = current;
            if (picker.classList.contains('is-open')) {
                const search = picker.querySelector('[data-brand-search]');
                const selected = select.selectedOptions[0];
                const q = selected?.value && search?.value === selected.text ? '' : (search?.value || '');
                renderOptions(picker, q);
            }
        } catch {
            picker.dataset.brandLoaded = '0';
        }
    };

    document.addEventListener('click', (event) => {
        const target = event.target;
        if (!(target instanceof Element)) return;

        const toggle = target.closest('[data-brand-toggle]');
        if (toggle) {
            const picker = toggle.closest('[data-brand-picker]');
            const menu = picker?.querySelector('[data-brand-menu]');
            if (!picker || !menu) return;
            if (menu.hidden) {
                refreshBrands(picker);
                openMenu(picker, '');
                picker.querySelector('[data-brand-search]')?.focus();
            } else {
                closeMenu(picker);
            }
            return;
        }

        const search = target.closest('[data-brand-search]');
        if (search) {
            const picker = search.closest('[data-brand-picker]');
            if (!picker) return;
            refreshBrands(picker);
            const select = picker.querySelector('[data-brand-select]');
            const selected = select?.selectedOptions[0];
            const query = selected?.value && search.value === selected.text ? '' : search.value;
            openMenu(picker, query);
            return;
        }

        const addTrigger = target.closest('[data-brand-add-trigger]');
        if (addTrigger) {
            const picker = addTrigger.closest('[data-brand-picker]');
            const inlineBox = picker?.querySelector('[data-brand-inline-create]');
            const newInput = picker?.querySelector('[data-brand-new-input]');
            const searchInput = picker?.querySelector('[data-brand-search]');
            const errorEl = picker?.querySelector('[data-brand-error]');
            if (!picker || !inlineBox || !newInput) return;
            const select = picker.querySelector('[data-brand-select]');
            const selected = select?.selectedOptions[0];
            const typed = searchInput && (!selected?.value || searchInput.value !== selected.text) ? searchInput.value.trim() : '';
            closeMenu(picker);
            if (errorEl) { errorEl.hidden = true; errorEl.textContent = ''; }
            inlineBox.hidden = false;
            newInput.value = typed;
            newInput.focus();
            return;
        }

        const cancelBtn = target.closest('[data-brand-cancel]');
        if (cancelBtn) {
            const picker = cancelBtn.closest('[data-brand-picker]');
            const inlineBox = picker?.querySelector('[data-brand-inline-create]');
            const errorEl = picker?.querySelector('[data-brand-error]');
            if (inlineBox) inlineBox.hidden = true;
            if (errorEl) { errorEl.hidden = true; errorEl.textContent = ''; }
            picker?.querySelector('[data-brand-search]')?.focus();
            return;
        }

        const saveBtn = target.closest('[data-brand-save]');
        if (saveBtn) {
            const picker = saveBtn.closest('[data-brand-picker]');
            if (picker) submitInlineBrand(picker);
            return;
        }

        document.querySelectorAll('[data-brand-picker].is-open').forEach((picker) => {
            if (!picker.contains(target)) closeMenu(picker);
        });
    });

    const submitInlineBrand = async (picker) => {
        const storeUrl = picker.dataset.brandStoreUrl;
        const newInput = picker.querySelector('[data-brand-new-input]');
        const saveBtn = picker.querySelector('[data-brand-save]');
        const errorEl = picker.querySelector('[data-brand-error]');
        const inlineBox = picker.querySelector('[data-brand-inline-create]');
        const select = picker.querySelector('[data-brand-select]');
        const search = picker.querySelector('[data-brand-search]');
        if (!storeUrl || !newInput || !select) return;

        const name = newInput.value.trim();
        if (!name) {
            if (errorEl) { errorEl.textContent = 'Enter a brand name.'; errorEl.hidden = false; }
            newInput.focus();
            return;
        }

        const csrf = picker.closest('form')?.querySelector('input[name="_token"]')?.value
            || document.querySelector('input[name="_token"]')?.value || '';

        if (saveBtn) saveBtn.disabled = true;
        if (errorEl) { errorEl.hidden = true; errorEl.textContent = ''; }

        try {
            const response = await fetch(storeUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({ name, is_active: true }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                const msg = payload?.errors?.name?.[0] || payload?.message || 'Could not add brand.';
                if (errorEl) { errorEl.textContent = msg; errorEl.hidden = false; }
                newInput.focus();
                return;
            }

            // Insert the newly created brand alphabetically into every brand picker & brand filter on the page.
            const insertAlphabetically = (targetSelect) => {
                if ([...targetSelect.options].some((opt) => String(opt.value) === String(payload.id))) return;
                const option = new Option(payload.name, payload.id);
                const nextOption = [...targetSelect.options].find(
                    (opt) => opt.value && opt.text.localeCompare(payload.name, undefined, { sensitivity: 'base' }) > 0,
                );
                targetSelect.add(option, nextOption ?? null);
            };
            document.querySelectorAll('[data-brand-picker] [data-brand-select], select[name="brand_id"]').forEach(insertAlphabetically);
            select.value = String(payload.id);
            if (search) {
                search.value = payload.name;
                search.setCustomValidity('');
            }
            if (inlineBox) inlineBox.hidden = true;
            newInput.value = '';
            select.dispatchEvent(new Event('change', { bubbles: true }));
            search?.focus();
        } catch {
            if (errorEl) { errorEl.textContent = 'Network error. Please try again.'; errorEl.hidden = false; }
        } finally {
            if (saveBtn) saveBtn.disabled = false;
        }
    };

    document.addEventListener('input', (event) => {
        if (!(event.target instanceof Element) || !event.target.matches('[data-brand-search]')) return;
        const picker = event.target.closest('[data-brand-picker]');
        const select = picker?.querySelector('[data-brand-select]');
        if (!picker || !select) return;
        const term = event.target.value.trim().toLowerCase();
        if (!term) select.value = '';
        openMenu(picker, event.target.value);
    });

    document.addEventListener('keydown', (event) => {
        if (!(event.target instanceof Element)) return;
        if (event.target.matches('[data-brand-new-input]')) {
            if (event.key === 'Enter') {
                event.preventDefault();
                const picker = event.target.closest('[data-brand-picker]');
                if (picker) submitInlineBrand(picker);
            } else if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                const picker = event.target.closest('[data-brand-picker]');
                picker?.querySelector('[data-brand-cancel]')?.click();
            }
            return;
        }
        if (event.target.matches('[data-brand-search]')) {
            const picker = event.target.closest('[data-brand-picker]');
            if (!picker) return;
            if (event.key === 'Escape' && picker.classList.contains('is-open')) {
                event.preventDefault();
                event.stopPropagation();
                closeMenu(picker);
            } else if (event.key === 'Enter') {
                event.preventDefault();
                const firstOption = picker.querySelector('[data-brand-list] .brand-combo-option');
                if (picker.classList.contains('is-open') && firstOption) {
                    firstOption.click();
                } else {
                    openMenu(picker, event.target.value);
                }
            }
        }
    });
})();

// Old admin "Add / edit asset" modal. Its page was merged into /operations/assets in Phase 3
// (commit f5d215c). Kept until the merge is approved, so a revert still works; then delete it.
const searchInput = document.querySelector('#asset-search');
const statusFilter = document.querySelector('#status-filter');
const tableBody = document.querySelector('#asset-table-body');
const emptyState = document.querySelector('#empty-state');
const visibleCount = document.querySelector('#visible-count');
const totalCount = document.querySelector('#total-count');
const modal = document.querySelector('#asset-modal');
const assetForm = document.querySelector('#asset-form');
const themeToggle = document.querySelector('[data-theme-toggle]');

if (themeToggle) {
    const themeStorageKey = 'axora-theme';
    const savedTheme = localStorage.getItem(themeStorageKey);
    const activeTheme = savedTheme === 'dark' ? 'dark' : 'light';

    function setTheme(theme) {
        const isDark = theme === 'dark';

        document.documentElement.dataset.theme = theme;
        themeToggle.setAttribute('aria-label', `Switch to ${isDark ? 'light' : 'dark'} mode`);
        themeToggle.setAttribute('aria-pressed', String(isDark));
        themeToggle.title = `Switch to ${isDark ? 'light' : 'dark'} mode`;
    }

    setTheme(activeTheme);
    themeToggle.addEventListener('click', () => {
        const nextTheme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';

        localStorage.setItem(themeStorageKey, nextTheme);
        setTheme(nextTheme);
    });
}

document.querySelectorAll('[data-password-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
        const passwordInput = document.getElementById(button.getAttribute('aria-controls'));
        const isVisible = passwordInput.type === 'text';

        passwordInput.type = isVisible ? 'password' : 'text';
        button.setAttribute('aria-label', isVisible ? 'Show password' : 'Hide password');
        button.setAttribute('aria-pressed', String(!isVisible));
        button.querySelector('[data-eye-open]').hidden = !isVisible;
        button.querySelector('[data-eye-closed]').hidden = isVisible;
    });
});

function filterAssets() {
    if (!tableBody) return;

    const query = searchInput.value.trim().toLowerCase();
    const status = statusFilter.value;
    let visible = 0;

    tableBody.querySelectorAll('tr').forEach((row) => {
        const matchesQuery = row.textContent.toLowerCase().includes(query);
        const matchesStatus = !status || row.dataset.status === status;
        const isVisible = matchesQuery && matchesStatus;
        row.hidden = !isVisible;
        visible += Number(isVisible);
    });

    visibleCount.textContent = String(visible);
    emptyState.hidden = visible !== 0;
}

function closeModal() {
    modal.hidden = true;
}

function openAssetEditor(button) {
    const editing = Boolean(button);
    const method = assetForm.elements.namedItem('_method');
    const assetId = assetForm.elements.namedItem('asset_id');

    document.querySelector('[data-asset-form-success]')?.setAttribute('hidden', '');
    assetForm.querySelectorAll('option[data-edit-option]').forEach((option) => option.remove());
    assetForm.reset();
    assetForm.action = editing
        ? modal.dataset.updateUrl.replace('__ASSET__', button.dataset.id)
        : assetForm.dataset.createUrl;
    method.disabled = !editing;
    assetId.value = editing ? button.dataset.id : '';
    document.querySelector('#modal-title').textContent = editing ? 'Update asset details' : 'Add a new asset';
    document.querySelector('[data-modal-description]').textContent = editing
        ? 'Update the asset information below. To change its status, use the Status & condition section.'
        : 'Enter the details below to add an item to your registry.';
    document.querySelector('[data-submit-label]').textContent = editing ? 'Save changes' : 'Add asset';
    document.querySelector('[data-status-note]').hidden = !editing;
    document.querySelector('[data-status-field]').hidden = editing;

    if (editing) {
        ['category', 'location'].forEach((fieldName) => {
            const id = button.dataset[`${fieldName}Id`];
            const select = assetForm.elements.namedItem(`${fieldName}_id`);
            if (id && !select.querySelector(`option[value="${CSS.escape(id)}"]`)) {
                const option = new Option(
                    `${button.dataset[`${fieldName}Name`]}${button.dataset[`${fieldName}Active`] === 'true' ? '' : ' (inactive)'}`,
                    id,
                    true,
                    true,
                );
                option.dataset.editOption = 'true';
                select.add(option);
            }
        });
        Object.entries(button.dataset).forEach(([key, value]) => {
            const fieldName = key.replace(/[A-Z]/g, (letter) => `_${letter.toLowerCase()}`);
            const field = assetForm.elements.namedItem(fieldName);
            if (field && key !== 'id') field.value = value;
        });
        assetForm.elements.namedItem('_method').disabled = false;
    } else {
        document.querySelector('[data-status-field]').hidden = false;
    }

    modal.hidden = false;
    assetForm.querySelector('input[name="name"]')?.focus();
}

if (assetForm && !assetForm.elements.namedItem('_method').disabled) {
    const assetId = assetForm.elements.namedItem('asset_id').value;
    assetForm.action = modal.dataset.updateUrl.replace('__ASSET__', assetId);
    document.querySelector('[data-status-field]').hidden = true;
    document.querySelector('#modal-title').textContent = 'Update asset details';
    document.querySelector('[data-modal-description]').textContent =
        'Update the asset information below. To change its status, use the Status & condition section.';
    document.querySelector('[data-submit-label]').textContent = 'Save changes';
    document.querySelector('[data-status-note]').hidden = false;
}

searchInput?.addEventListener('input', filterAssets);
statusFilter?.addEventListener('change', filterAssets);

document.querySelectorAll('[data-open-modal]').forEach((button) => {
    button.addEventListener('click', () => {
        openAssetEditor();
    });
});

document.querySelectorAll('[data-edit-asset]').forEach((button) => {
    button.addEventListener('click', () => openAssetEditor(button));
});

document.querySelectorAll('[data-close-modal]').forEach((button) => button.addEventListener('click', closeModal));

modal?.addEventListener('click', (event) => {
    if (event.target === modal) closeModal();
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && modal && !modal.hidden) closeModal();
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        (document.querySelector('[data-global-search]') ?? searchInput)?.focus();
    }
});

/*
 * Positive numeric inputs:
 * - [data-positive-int]     Whole numbers >= 1 (Qty fields)
 * - [data-positive-decimal] Positive amounts > 0 with up to 2 decimals (Unit Price / Cost fields)
 *
 * Neither allows typing '0' as the leading digit, negatives, letters, or spinner arrows.
 * Supports optional data-min and data-max attributes.
 */
(() => {
    const allowedKeys = new Set([
        'Backspace', 'Delete', 'Tab', 'Escape', 'Enter',
        'ArrowLeft', 'ArrowRight', 'Home', 'End',
    ]);

    const getNumericBound = (input, key) => {
        const raw = input.dataset[key] ?? input.getAttribute(key);
        const value = Number(raw);
        return raw !== null && raw !== '' && Number.isFinite(value) ? value : null;
    };

    const blocksLeadingZero = (input, key) => {
        if (key !== '0') return false;
        const start = input.selectionStart ?? 0;
        const end = input.selectionEnd ?? 0;
        const replacesAll = start === 0 && end === input.value.length;
        return start === 0 || replacesAll || input.value === '';
    };

    const sanitizePositiveInt = (input) => {
        let next = input.value.replace(/\D+/g, '').replace(/^0+/, '');
        if (next) {
            const max = getNumericBound(input, 'max');
            if (max !== null && max > 0 && Number(next) > max) {
                next = String(Math.floor(max));
            }
        }
        if (next !== input.value) {
            input.value = next;
        }
    };

    const sanitizePositiveDecimal = (input) => {
        let raw = input.value.replace(/[^\d.]/g, '');
        const dotIndex = raw.indexOf('.');
        if (dotIndex !== -1) {
            const intPart = raw.slice(0, dotIndex).replace(/^0+/, '');
            const decPart = raw.slice(dotIndex + 1).replace(/\./g, '').slice(0, 2);
            raw = intPart ? `${intPart}.${decPart}` : '';
        } else {
            raw = raw.replace(/^0+/, '');
        }
        if (raw && raw !== '.') {
            const max = getNumericBound(input, 'max');
            if (max !== null && max > 0 && Number(raw) > max) {
                raw = String(max);
            }
        }
        if (raw !== input.value) {
            input.value = raw;
        }
    };

    document.addEventListener('keydown', (event) => {
        const input = event.target.closest?.('[data-positive-int], [data-positive-decimal]');
        if (!input || event.ctrlKey || event.metaKey || event.altKey || allowedKeys.has(event.key)) {
            return;
        }

        const isDecimal = input.hasAttribute('data-positive-decimal');
        if (isDecimal && event.key === '.') {
            if (input.value === '' || input.value.includes('.') || (input.selectionStart ?? 0) === 0) {
                event.preventDefault();
            }
            return;
        }

        if (!/^\d$/.test(event.key) || blocksLeadingZero(input, event.key)) {
            event.preventDefault();
            return;
        }

        if (isDecimal && input.value.includes('.')) {
            const dotIndex = input.value.indexOf('.');
            const start = input.selectionStart ?? input.value.length;
            const end = input.selectionEnd ?? start;
            const decimals = input.value.slice(dotIndex + 1);
            if (start > dotIndex && start === end && decimals.length >= 2) {
                event.preventDefault();
            }
        }
    });

    document.addEventListener('input', (event) => {
        const intInput = event.target.closest?.('[data-positive-int]');
        if (intInput) {
            sanitizePositiveInt(intInput);
            return;
        }
        const decInput = event.target.closest?.('[data-positive-decimal]');
        if (decInput) {
            sanitizePositiveDecimal(decInput);
        }
    });

    document.addEventListener('blur', (event) => {
        const intInput = event.target.closest?.('[data-positive-int]');
        if (intInput && !intInput.disabled) {
            sanitizePositiveInt(intInput);
            const min = Math.max(1, getNumericBound(intInput, 'min') ?? 1);
            const changed = !intInput.value
                ? (intInput.required ? ((intInput.value = String(min)), true) : false)
                : (Number(intInput.value) < min ? ((intInput.value = String(min)), true) : false);
            if (changed) intInput.dispatchEvent(new Event('input', { bubbles: true }));
            return;
        }

        const decInput = event.target.closest?.('[data-positive-decimal]');
        if (decInput && !decInput.disabled) {
            sanitizePositiveDecimal(decInput);
            let next = decInput.value.replace(/\.$/, '');
            if (next && Number(next) <= 0) next = '';
            if (next !== decInput.value) {
                decInput.value = next;
                decInput.dispatchEvent(new Event('input', { bubbles: true }));
            }
        }
    }, true);
})();

/*
 * Live character counters ([data-char-count-for]) for 300-char Remarks / Notes / Description fields.
 */
(() => {
    const syncCounter = (input) => {
        if (!input?.id) return;
        const counter = document.querySelector(`[data-char-count-for="${CSS.escape(input.id)}"]`);
        if (!counter) return;
        const max = Number(counter.dataset.charMax || input.maxLength || 300);
        const length = input.value.length;
        counter.textContent = `${length}/${max}`;
        counter.classList.toggle('is-near-limit', length >= Math.floor(max * 0.9) && length < max);
        counter.classList.toggle('is-at-limit', length >= max);
    };

    document.addEventListener('input', (event) => {
        if (event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement) {
            syncCounter(event.target);
        }
    });

    document.querySelectorAll('[data-char-count-for]').forEach((counter) => {
        const target = document.getElementById(counter.dataset.charCountFor);
        if (target) syncCounter(target);
    });
})();
