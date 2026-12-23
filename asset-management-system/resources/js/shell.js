/**
 * Behaviour for the shared page shell and components:
 * the mobile sidebar, dialogs, the confirmation dialog and sidebar scroll memory.
 */

const sidebar = document.querySelector('#app-sidebar');
const backdrop = document.querySelector('.app-backdrop');
const menuButton = document.querySelector('[data-sidebar-open]');
const nav = document.querySelector('[data-app-nav]');
const navScrollKey = 'axora-nav-scroll';

/* Mobile sidebar */

function openSidebar() {
    sidebar.classList.add('is-open');
    backdrop.hidden = false;
    menuButton?.setAttribute('aria-expanded', 'true');
    sidebar.querySelector('.app-nav-link, button')?.focus();
}

function closeSidebar({ returnFocus = true } = {}) {
    if (!sidebar?.classList.contains('is-open')) return;
    sidebar.classList.remove('is-open');
    backdrop.hidden = true;
    menuButton?.setAttribute('aria-expanded', 'false');
    if (returnFocus) menuButton?.focus();
}

if (sidebar) {
    menuButton?.addEventListener('click', openSidebar);
    document.querySelectorAll('[data-sidebar-close]').forEach((element) => {
        element.addEventListener('click', () => closeSidebar());
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closeSidebar();
    });
    sidebar.querySelectorAll('a.app-nav-link').forEach((link) => {
        link.addEventListener('click', () => closeSidebar({ returnFocus: false }));
    });
    window.matchMedia('(min-width: 961px)').addEventListener('change', (event) => {
        if (event.matches) closeSidebar({ returnFocus: false });
    });
}

/* Keep the sidebar scrolled to the same place when moving between pages */

if (nav) {
    try {
        const saved = sessionStorage.getItem(navScrollKey);
        if (saved !== null) nav.scrollTop = Number(saved);
        window.addEventListener('pagehide', () => sessionStorage.setItem(navScrollKey, String(nav.scrollTop)));
    } catch {
        // Storage can be unavailable (private mode); the sidebar just starts at the top.
    }
}

/* Dialogs: <x-dialog id="..."> opened by data-dialog-open="..." */

function openDialog(dialog) {
    if (dialog && !dialog.open) dialog.showModal();
}

/*
 * One dialog shared by many rows (Phase 10 asset actions). The button that opens it
 * says what to put in it: data-fill-asset_id="5" sets the field named asset_id,
 * data-fill-text-label="AST-1001 · Laptop" sets the text of [data-fill-text="label"],
 * and data-fill-show-reason / data-fill-hide-reason show or hide [data-fill-part="reason"].
 */
function fillDialog(dialog, opener) {
    if (!dialog) return;
    const fillAttrs = Array.from(opener.attributes).filter(({ name }) => name.startsWith('data-fill-'));
    if (fillAttrs.length > 0) {
        dialog.querySelectorAll('[data-dialog-alert]').forEach((alert) => alert.remove());
    }
    fillAttrs.forEach(({ name, value }) => {
        const key = name.slice('data-fill-'.length);
        if (key.startsWith('text-')) {
            dialog.querySelectorAll(`[data-fill-text="${key.slice(5)}"]`).forEach((el) => { el.textContent = value; });
        } else if (key.startsWith('show-') || key.startsWith('hide-')) {
            dialog.querySelectorAll(`[data-fill-part="${key.slice(5)}"]`).forEach((el) => { el.hidden = key.startsWith('hide-'); });
        } else {
            dialog.querySelectorAll(`[name="${key}"]`).forEach((field) => {
                field.value = value;
                field.dispatchEvent(new Event('change', { bubbles: true }));
            });
        }
    });
}

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) return;

    const opener = event.target.closest('[data-dialog-open]');
    if (opener) {
        event.preventDefault();
        const dialog = document.getElementById(opener.dataset.dialogOpen);
        fillDialog(dialog, opener);
        openDialog(dialog);
        return;
    }

    const closer = event.target.closest('[data-dialog-close]');
    if (closer) {
        closer.closest('dialog')?.close();
    }
});

document.querySelectorAll('dialog.ui-dialog').forEach((dialog) => {
    // A click on the dark area outside the panel closes the dialog.
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close('cancel');
    });
});

document.querySelectorAll('dialog[data-open-on-load]').forEach((dialog) => {
    openDialog(dialog);
    const body = dialog.querySelector('.ui-dialog-body');
    if (body && dialog.querySelector('[data-dialog-alert]')) {
        body.scrollTop = 0;
    }
});

// A link to #some-dialog-id (e.g. "Register asset" from another page) opens that dialog.
function openDialogFromHash() {
    const id = decodeURIComponent(window.location.hash.slice(1));
    const target = id ? document.getElementById(id) : null;
    if (target instanceof HTMLDialogElement && target.classList.contains('ui-dialog')) openDialog(target);
}

openDialogFromHash();
window.addEventListener('hashchange', openDialogFromHash);

/* Confirmation: <form data-confirm="..."> or <button data-confirm="..."> */

const confirmDialog = document.querySelector('[data-confirm-dialog]');

if (confirmDialog) {
    const title = confirmDialog.querySelector('[data-confirm-title]');
    const message = confirmDialog.querySelector('[data-confirm-message]');
    const confirmButton = confirmDialog.querySelector('[data-confirm-button]');
    let pending = null;

    function askToConfirm(source, form, submitter) {
        title.textContent = source.dataset.confirmTitle || 'Are you sure?';
        message.textContent = source.dataset.confirm;
        confirmButton.textContent = source.dataset.confirmButton || 'Confirm';
        confirmDialog.dataset.tone = source.dataset.confirmTone || 'danger';
        pending = { form, submitter };
        confirmDialog.returnValue = '';
        confirmDialog.showModal();
    }

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method === 'dialog') return;

        const submitter = event.submitter;
        const source = submitter?.dataset.confirm ? submitter : form.dataset.confirm ? form : null;
        if (!source || form.dataset.confirmed === 'true') return;

        // Stop other submit handlers (e.g. "Loading…" buttons) until the user confirms.
        event.preventDefault();
        event.stopImmediatePropagation();
        askToConfirm(source, form, submitter);
    }, true);

    confirmDialog.addEventListener('close', () => {
        if (confirmDialog.returnValue === 'confirm' && pending) {
            const { form, submitter } = pending;
            form.dataset.confirmed = 'true';
            form.requestSubmit(submitter && form.contains(submitter) ? submitter : undefined);
            delete form.dataset.confirmed;
        }
        pending = null;
    });
}

// Tables on phones: copy each column heading onto its cells as data-label, so the
// CSS can show every row as a stacked card (see "Stacked tables" in components.css).
// Without JavaScript the table simply scrolls sideways.
document.querySelectorAll('.ui-table').forEach((table) => {
    const headerRow = table.tHead?.rows[0];
    if (!headerRow) return;

    const labels = [];
    [...headerRow.cells].forEach((cell) => {
        for (let span = 0; span < cell.colSpan; span++) labels.push(cell.textContent.trim());
    });

    [...table.tBodies].forEach((body) => {
        [...body.rows].forEach((row) => {
            let column = 0;
            [...row.cells].forEach((cell) => {
                if (cell.colSpan === 1) cell.dataset.label = labels[column] ?? '';
                column += cell.colSpan;
            });
        });
    });

    table.dataset.stack = '';
});

/* Filter bars (<x-filter-bar>): choices apply at once, extra filters fold away */

document.querySelectorAll('[data-filters]').forEach((form) => {
    form.classList.add('is-live');

    form.addEventListener('change', (event) => {
        if (event.target instanceof HTMLSelectElement) form.requestSubmit();
    });

    // The small "x" inside a search box clears it; show the full list again straight away.
    form.querySelectorAll('input[type="search"]').forEach((input) => {
        input.addEventListener('search', () => {
            if (input.value === '') form.requestSubmit();
        });
    });

    // Leave unused filters out of the address, so links stay short and readable.
    form.addEventListener('submit', () => {
        form.querySelectorAll('input[name], select[name]').forEach((field) => {
            if (field.value === '') field.disabled = true;
        });
    });
    window.addEventListener('pageshow', () => {
        form.querySelectorAll(':disabled').forEach((field) => { field.disabled = false; });
    });

    const toggle = form.querySelector('[data-filters-toggle]');
    const more = form.querySelector('[data-filters-more]');
    toggle?.addEventListener('click', () => {
        const open = more.hidden;
        more.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        if (open) more.querySelector('select, input')?.focus();
    });
});

/* Tabs (<x-tabs>): show one panel at a time; the address remembers the open tab */

document.querySelectorAll('[data-tabs]').forEach((tablist) => {
    const tabs = [...tablist.querySelectorAll('[data-tab]')];
    const panels = tabs.map((tab) => document.getElementById(tab.dataset.tab)).filter(Boolean);
    if (panels.length === 0) return;

    function select(id, { focus = false } = {}) {
        const current = tabs.find((tab) => tab.dataset.tab === id) ?? tabs[0];
        tabs.forEach((tab) => {
            const selected = tab === current;
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
        });
        panels.forEach((panel) => { panel.hidden = panel.id !== current.dataset.tab; });
        if (focus) current.focus();
    }

    tablist.addEventListener('click', (event) => {
        const tab = event.target instanceof Element ? event.target.closest('[data-tab]') : null;
        if (!tab) return;
        event.preventDefault();
        select(tab.dataset.tab);
        history.replaceState(null, '', `#${tab.dataset.tab}`);
    });

    // Arrow keys move between tabs, as screen-reader users expect.
    tablist.addEventListener('keydown', (event) => {
        const index = tabs.indexOf(document.activeElement);
        if (index === -1 || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
        event.preventDefault();
        const next = tabs[(index + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
        select(next.dataset.tab, { focus: true });
        history.replaceState(null, '', `#${next.dataset.tab}`);
    });

    // A link to a panel (#returns), or to a dialog inside one, opens that tab.
    function selectFromHash() {
        const target = document.getElementById(decodeURIComponent(window.location.hash.slice(1)));
        const panel = target?.closest('[data-tab-panel]');
        select(panel ? panel.id : tabs[0].dataset.tab);
    }

    selectFromHash();
    window.addEventListener('hashchange', selectFromHash);
});

/* User menu in the top bar: closes on a click elsewhere or on Escape */

const userMenu = document.querySelector('[data-user-menu]');

if (userMenu) {
    document.addEventListener('click', (event) => {
        if (userMenu.open && !userMenu.contains(event.target)) userMenu.open = false;
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && userMenu.open) {
            userMenu.open = false;
            userMenu.querySelector('summary')?.focus();
        }
    });
}

/* Success messages fade away after a few seconds (not while hovered or focused, never with reduced motion) */

const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

document.querySelectorAll('.ui-alert.ui-tone-success').forEach((alert) => {
    let timer;
    const leave = () => {
        if (document.documentElement.dataset.motion !== 'smooth' || reducedMotion.matches) return;
        alert.classList.add('is-leaving');
        alert.addEventListener('transitionend', () => alert.remove(), { once: true });
    };
    const start = () => { timer = window.setTimeout(leave, 6000); };
    const stop = () => window.clearTimeout(timer);

    alert.addEventListener('mouseenter', stop);
    alert.addEventListener('mouseleave', start);
    alert.addEventListener('focusin', stop);
    alert.addEventListener('focusout', start);
    start();
});

/*
 * Searchable selects: unified custom combo box (search + dropdown in one).
 */
function makeSelectSearchable(select) {
    if (select.dataset.searchReady) return;
    select.dataset.searchReady = '1';

    const placeholderOption = Array.from(select.options).find((option) => option.value === '');
    const search = document.createElement('input');
    search.type = 'search';
    search.className = 'ui-control ui-select-search';
    search.placeholder = placeholderOption?.text?.trim() || 'Type to search…';
    search.setAttribute('aria-label', select.dataset.searchLabel || 'Search options');
    search.autocomplete = 'off';
    if (select.value) {
        search.value = select.selectedOptions[0]?.text || '';
    }

    const controls = document.createElement('div');
    controls.className = 'ui-searchable-select';

    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'ui-btn ui-btn-secondary ui-btn-sm ui-searchable-select-toggle';
    toggle.textContent = '▾';
    toggle.setAttribute('aria-label', 'Show options');
    toggle.setAttribute('aria-expanded', 'false');

    const listboxId = `${select.id || `searchable-${Math.random().toString(36).slice(2, 8)}`}-listbox`;
    const optionsMenu = document.createElement('div');
    optionsMenu.className = 'purchase-entry-options';
    optionsMenu.id = listboxId;
    optionsMenu.setAttribute('role', 'listbox');
    optionsMenu.hidden = true;

    search.setAttribute('role', 'combobox');
    search.setAttribute('aria-autocomplete', 'list');
    search.setAttribute('aria-controls', listboxId);
    search.setAttribute('aria-expanded', 'false');
    search.required = select.required;
    select.required = false;

    controls.append(search, toggle, optionsMenu);
    select.before(controls);
    select.classList.add('ui-searchable-options');
    select.hidden = true;

    const renderOptions = (query = search.value) => {
        const normalizedQuery = query.trim().toLowerCase();
        const matches = Array.from(select.options).filter((option) => (
            (option.value || !search.required) && option.text.toLowerCase().includes(normalizedQuery)
        ));
        optionsMenu.replaceChildren();

        if (!matches.length) {
            const emptyMessage = document.createElement('div');
            emptyMessage.className = 'purchase-entry-empty';
            emptyMessage.textContent = normalizedQuery ? 'No matching options.' : 'No options available.';
            optionsMenu.append(emptyMessage);
            return;
        }

        matches.forEach((option) => {
            const optionButton = document.createElement('button');
            optionButton.type = 'button';
            optionButton.className = 'purchase-entry-option';
            optionButton.setAttribute('role', 'option');
            optionButton.setAttribute('aria-selected', String(option.value === select.value));
            optionButton.textContent = option.text;
            optionButton.addEventListener('click', () => {
                select.value = option.value;
                search.value = option.value ? option.text : '';
                search.setCustomValidity('');
                setOptionsOpen(false);
                select.dispatchEvent(new Event('change', { bubbles: true }));
                search.focus();
            });
            optionsMenu.append(optionButton);
        });
    };

    const setOptionsOpen = (open) => {
        select.hidden = true;
        optionsMenu.hidden = !open;
        search.setAttribute('aria-expanded', String(open));
        controls.parentElement?.classList.toggle('is-open', open);
        toggle.setAttribute('aria-expanded', String(open));
        toggle.setAttribute('aria-label', open ? 'Hide options' : 'Show options');
    };

    toggle.addEventListener('click', () => {
        const open = optionsMenu.hidden;
        if (open) {
            const selectedOption = select.selectedOptions[0];
            renderOptions(selectedOption?.value && search.value === selectedOption.text ? '' : search.value);
        }
        setOptionsOpen(open);
        if (open) search.focus();
    });

    select.addEventListener('change', () => {
        search.value = select.value ? (select.selectedOptions[0]?.text || '') : '';
        search.setCustomValidity('');
        if (document.activeElement === select) {
            setOptionsOpen(false);
        }
    });

    search.addEventListener('input', () => {
        const query = search.value.trim().toLowerCase();
        const selectedOption = select.selectedOptions[0];
        if (!selectedOption || search.value !== selectedOption.text) {
            const hadValue = select.value !== '';
            select.value = '';
            if (hadValue) {
                select.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
        search.setCustomValidity(select.value ? '' : (query ? 'Choose an option from the list.' : ''));
        renderOptions(search.value);
        setOptionsOpen(true);
    });

    // Enter picks the first match instead of submitting the form.
    search.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            if (!optionsMenu.hidden) {
                event.preventDefault();
                event.stopPropagation();
                setOptionsOpen(false);
            }
            return;
        }
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (optionsMenu.hidden) {
                renderOptions();
                setOptionsOpen(true);
            }
            optionsMenu.querySelector('.purchase-entry-option')?.focus();
            return;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            if (optionsMenu.hidden) {
                renderOptions();
                setOptionsOpen(true);
            } else {
                optionsMenu.querySelector('.purchase-entry-option')?.click();
            }
        }
    });

    search.addEventListener('click', () => {
        if (optionsMenu.hidden) {
            const selectedOption = select.selectedOptions[0];
            renderOptions(selectedOption?.value && search.value === selectedOption.text ? '' : search.value);
            setOptionsOpen(true);
        }
    });

    optionsMenu.addEventListener('keydown', (event) => {
        const options = Array.from(optionsMenu.querySelectorAll('.purchase-entry-option'));
        const index = options.indexOf(document.activeElement);
        if (event.key === 'ArrowDown' && index < options.length - 1) {
            event.preventDefault();
            options[index + 1]?.focus();
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            if (index > 0) options[index - 1]?.focus();
            else search.focus();
        } else if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            setOptionsOpen(false);
            search.focus();
        }
    });

    search.addEventListener('invalid', () => {
        renderOptions();
        setOptionsOpen(true);
    });

    controls.addEventListener('focusout', (event) => {
        if (!controls.contains(event.relatedTarget)) setOptionsOpen(false);
    });

    document.addEventListener('pointerdown', (event) => {
        if (!controls.contains(event.target)) setOptionsOpen(false);
    });

    select.addEventListener('invalid', () => {
        renderOptions();
        setOptionsOpen(true);
    });
}

window.makeSelectSearchable = makeSelectSearchable;
document.querySelectorAll('select[data-searchable]').forEach(makeSelectSearchable);
