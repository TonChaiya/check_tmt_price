const fileInput = document.querySelector('#drugCatalog');
const fileName = document.querySelector('#fileName');
const searchInput = document.querySelector('#searchInput');
const filterChecks = [...document.querySelectorAll('.filter-check')];
const columnFilters = [...document.querySelectorAll('.column-filter')];
const rows = [...document.querySelectorAll('#resultTable tbody tr[data-search]')];
const filterEmptyRow = document.querySelector('.filter-empty-row');
const visibleCount = document.querySelector('#visibleCount');
const clearFiltersButton = document.querySelector('#clearFilters');
const clearColumnFiltersButton = document.querySelector('#clearColumnFilters');
const viewChecks = [...document.querySelectorAll('.view-check')];
const checkColumns = [...document.querySelectorAll('[data-check-column]')];
const noDisplayChecks = document.querySelector('#noDisplayChecks');
const resultEmptyRow = document.querySelector('#resultTable .empty-row:not([hidden])');
const resultEmptyCells = document.querySelectorAll('#resultTable .empty-row td');
const rowCheckStatuses = new Map(rows.map((row) => [row, JSON.parse(row.dataset.checkStatuses)]));
const settingsModal = document.querySelector('#settingsModal');
const openSettingsButton = document.querySelector('[data-open-settings]');
const closeSettingsButtons = [...document.querySelectorAll('[data-close-settings]')];
const coverageFilters = [...document.querySelectorAll('.coverage-filter')];
const coverageRows = [...document.querySelectorAll('.coverage-row')];
const coverageClearButtons = [...document.querySelectorAll('.coverage-clear')];
const sortButtons = [...document.querySelectorAll('[data-sortable-table] .sort-button')];
const sortValueCache = new WeakMap();
const updateFilters = [...document.querySelectorAll('.update-filter')];
const updateRows = [...document.querySelectorAll('.update-row')];
const updateChecks = [...document.querySelectorAll('.update-row-check')];
const selectVisibleUpdateRowsButton = document.querySelector('#selectVisibleUpdateRows');
const clearUpdateSelectionButton = document.querySelector('#clearUpdateSelection');
const updateVisibleCount = document.querySelector('#updateVisibleCount');
const updateSelectedCount = document.querySelector('#updateSelectedCount');

if (fileInput && fileName) {
    fileInput.addEventListener('change', () => {
        fileName.textContent = fileInput.files[0]?.name || 'ยังไม่ได้เลือกไฟล์';
    });
}

function selectedDisplayChecks() {
    return viewChecks.filter((checkbox) => checkbox.checked).map((checkbox) => checkbox.value);
}

function applyVisibleChecks() {
    if (viewChecks.length === 0) return;

    const visibleChecks = selectedDisplayChecks();

    viewChecks.forEach((checkbox) => {
        const toggle = checkbox.closest('.view-toggle');
        if (!toggle) return;
        toggle.classList.toggle('is-active', checkbox.checked);
        toggle.setAttribute('aria-pressed', checkbox.checked ? 'true' : 'false');
    });

    checkColumns.forEach((element) => {
        const visible = visibleChecks.includes(element.dataset.checkColumn);
        element.hidden = !visible;
        element.style.display = visible ? '' : 'none';
    });
    resultEmptyCells.forEach((cell) => { cell.colSpan = 6 + visibleChecks.length * 2; });
    applyFilters();
}

function selectedValues(filterName) {
    return filterChecks
        .filter((checkbox) => checkbox.dataset.filter === filterName && checkbox.checked)
        .map((checkbox) => normalizeValue(checkbox.value));
}

function normalizeValue(value) {
    return String(value || '').trim().replace(/^0+(\d)/, '$1');
}

function applyFilters() {
    const visibleChecks = selectedDisplayChecks();
    const hasChecks = visibleChecks.length > 0;
    const query = (searchInput?.value || '').trim().toLocaleLowerCase('th-TH');
    const statuses = selectedValues('status');
    const flags = selectedValues('flag');
    const types = selectedValues('type');
    let shown = 0;

    rows.forEach((row) => {
        const matchesSearch = query === '' || row.dataset.search.includes(query);
        const status = displayedStatus(rowCheckStatuses.get(row), visibleChecks);
        const matchesStatus = statuses.length === 0 || statuses.includes(status);
        const matchesFlag = flags.length === 0 || flags.includes(normalizeValue(row.dataset.flag));
        const matchesType = types.length === 0 || types.includes(normalizeValue(row.dataset.type));
        const matchesColumnFilters = columnFilters.every((filter) =>
            matchesColumnFilter(row, filter, status, visibleChecks)
        );
        const visible = hasChecks && matchesSearch && matchesStatus && matchesFlag && matchesType && matchesColumnFilters;

        row.hidden = !visible;
        row.style.display = visible ? '' : 'none';
        if (visible) shown += 1;
    });

    if (noDisplayChecks) noDisplayChecks.hidden = hasChecks;
    if (resultEmptyRow) resultEmptyRow.hidden = !hasChecks;
    if (filterEmptyRow) filterEmptyRow.hidden = !hasChecks || rows.length === 0 || shown > 0;

    if (visibleCount) {
        visibleCount.textContent = shown.toLocaleString('th-TH');
    }
}

function displayedStatus(statuses, checks) {
    const selected = checks.map((check) => statuses[check]);
    return ['different', 'missing_db', 'missing_excel', 'same'].find((status) => selected.includes(status));
}

function matchesColumnFilter(row, filter, status, visibleChecks) {
    const value = normalizeText(filter.value);
    if (value === '') return true;

    const filterType = filter.dataset.columnFilter;
    if (filterType === 'status') return status === value;
    if (filterType === 'flag') return normalizeValue(row.dataset.flag) === normalizeValue(value);
    if (filterType === 'type') return normalizeValue(row.dataset.type) === normalizeValue(value);
    if (filterType === 'code') return normalizeText(row.dataset.code).includes(value);
    if (filterType === 'file-name') return normalizeText(row.dataset.fileName).includes(value);
    if (filterType === 'db-name') return normalizeText(row.dataset.dbName).includes(value);

    if (filterType === 'check') {
        if (!visibleChecks.includes(filter.dataset.checkKey)) return true;
        const cell = row.querySelector(
            `[data-check-key="${cssEscape(filter.dataset.checkKey)}"][data-check-side="${cssEscape(filter.dataset.checkSide)}"]`
        );
        return normalizeText(cell?.dataset.columnValue).includes(value);
    }

    return true;
}

function normalizeText(value) {
    return String(value || '').trim().toLocaleLowerCase('th-TH');
}

function cssEscape(value) {
    if (window.CSS && typeof window.CSS.escape === 'function') {
        return window.CSS.escape(String(value || ''));
    }
    return String(value || '').replace(/["\\]/g, '\\$&');
}

function clearFilters() {
    filterChecks.forEach((checkbox) => {
        checkbox.checked = false;
    });
    if (searchInput) {
        searchInput.value = '';
    }
    clearColumnFiltersOnly();
    applyFilters();
}

function clearColumnFiltersOnly() {
    columnFilters.forEach((filter) => {
        filter.value = '';
    });
}

function openSettings() {
    if (!settingsModal) return;
    settingsModal.hidden = false;
    document.body.classList.add('settings-open');
    settingsModal.querySelector('input')?.focus();
}

function closeSettings() {
    if (!settingsModal) return;
    settingsModal.hidden = true;
    document.body.classList.remove('settings-open');
    openSettingsButton?.focus();
}

function applyCoverageFilters() {
    if (coverageRows.length === 0) return;

    coverageRows.forEach((row) => {
        const group = row.dataset.coverageGroup;
        const groupFilters = coverageFilters.filter((filter) => filter.dataset.coverageTarget === group);
        const visible = groupFilters.every((filter) => matchesCoverageFilter(row, filter));

        row.hidden = !visible;
        row.style.display = visible ? '' : 'none';
    });
}

function matchesCoverageFilter(row, filter) {
    const value = normalizeText(filter.value);
    if (value === '') return true;

    const filterType = filter.dataset.coverageFilter;
    if (filterType === 'search') return normalizeText(row.dataset.coverageSearch).includes(value);
    if (filterType === 'flag') return normalizeValue(row.dataset.coverageFlag) === normalizeValue(value);
    if (filterType === 'type') return normalizeValue(row.dataset.coverageType) === normalizeValue(value);

    return true;
}

function sortTableByButton(button) {
    const table = button.closest('[data-sortable-table]');
    if (!table) return;

    const headerCell = button.closest('th');
    const headerRow = headerCell?.parentElement;
    const columnIndex = [...headerRow.children].indexOf(headerCell);
    const tbody = table.tBodies[0];
    if (!tbody || columnIndex < 0) return;

    const currentDirection = button.dataset.sortDirection === 'asc' ? 'asc' : 'desc';
    const nextDirection = currentDirection === 'asc' ? 'desc' : 'asc';
    const sortType = button.dataset.sortType || 'text';
    const rowsToSort = [...tbody.querySelectorAll('tr.coverage-row')];

    rowsToSort.sort((a, b) => {
        const aValue = cachedSortableValue(a, columnIndex, sortType);
        const bValue = cachedSortableValue(b, columnIndex, sortType);
        const result = sortType === 'number'
            ? aValue - bValue
            : String(aValue).localeCompare(String(bValue), 'th-TH', { numeric: true, sensitivity: 'base' });

        return nextDirection === 'asc' ? result : -result;
    });

    table.querySelectorAll('.sort-button').forEach((item) => {
        item.classList.remove('is-sorted-asc', 'is-sorted-desc');
        item.removeAttribute('data-sort-direction');
    });

    button.dataset.sortDirection = nextDirection;
    button.classList.add(nextDirection === 'asc' ? 'is-sorted-asc' : 'is-sorted-desc');

    const fragment = document.createDocumentFragment();
    rowsToSort.forEach((row) => fragment.appendChild(row));
    tbody.appendChild(fragment);
    if (hasActiveCoverageFilters(table.dataset.sortableTable)) {
        window.requestAnimationFrame(applyCoverageFilters);
    }
}

function hasActiveCoverageFilters(group) {
    return coverageFilters.some((filter) => filter.dataset.coverageTarget === group && normalizeText(filter.value) !== '');
}

function cachedSortableValue(row, columnIndex, sortType) {
    let rowCache = sortValueCache.get(row);
    if (!rowCache) {
        rowCache = {};
        sortValueCache.set(row, rowCache);
    }

    const cacheKey = `${columnIndex}:${sortType}`;
    if (!(cacheKey in rowCache)) {
        rowCache[cacheKey] = sortableValue(row.children[columnIndex], sortType);
    }

    return rowCache[cacheKey];
}

function sortableValue(cell, sortType) {
    const value = normalizeText(cell?.dataset.sortValue || cell?.textContent || '');
    if (sortType !== 'number') return value;

    const numberValue = Number(value.replace(/,/g, ''));
    return Number.isFinite(numberValue) ? numberValue : Number.NEGATIVE_INFINITY;
}

function applyUpdateFilters() {
    if (updateRows.length === 0) return;

    let shown = 0;
    updateRows.forEach((row) => {
        const visible = updateFilters.every((filter) => matchesUpdateFilter(row, filter));
        row.hidden = !visible;
        row.style.display = visible ? '' : 'none';
        if (visible) shown++;
    });

    if (updateVisibleCount) {
        updateVisibleCount.textContent = shown.toLocaleString('th-TH');
    }
    updateSelectedCounter();
}

function matchesUpdateFilter(row, filter) {
    const value = normalizeText(filter.value);
    if (value === '') return true;

    const filterType = filter.dataset.updateFilter;
    if (filterType === 'search') return normalizeText(row.dataset.updateSearch).includes(value);
    if (filterType === 'status') return normalizeValue(row.dataset.updateStatus) === normalizeValue(value);
    if (filterType === 'duplicate') return normalizeValue(row.dataset.updateDuplicate) === normalizeValue(value);
    if (filterType === 'price') return normalizeValue(row.dataset.updatePrice) === normalizeValue(value);
    if (filterType === 'flag') return normalizeValue(row.dataset.updateFlag) === normalizeValue(value);
    if (filterType === 'type') return normalizeValue(row.dataset.updateType) === normalizeValue(value);

    return true;
}

function selectVisibleUpdateRows() {
    updateRows.forEach((row) => {
        if (row.hidden || row.style.display === 'none') return;
        const checkbox = row.querySelector('.update-row-check');
        if (checkbox && !checkbox.disabled) checkbox.checked = true;
    });
    updateSelectedCounter();
}

function clearUpdateSelection() {
    updateChecks.forEach((checkbox) => {
        checkbox.checked = false;
    });
    updateSelectedCounter();
}

function updateSelectedCounter() {
    if (!updateSelectedCount) return;
    const selected = updateChecks.filter((checkbox) => checkbox.checked && !checkbox.disabled).length;
    updateSelectedCount.textContent = selected.toLocaleString('th-TH');
}

searchInput?.addEventListener('input', applyFilters);
filterChecks.forEach((checkbox) => checkbox.addEventListener('change', applyFilters));
columnFilters.forEach((filter) => filter.addEventListener('input', applyFilters));
columnFilters.forEach((filter) => filter.addEventListener('change', applyFilters));
clearColumnFiltersButton?.addEventListener('click', () => {
    clearColumnFiltersOnly();
    applyFilters();
});
viewChecks.forEach((checkbox) => {
    checkbox.addEventListener('change', applyVisibleChecks);
});
clearFiltersButton?.addEventListener('click', clearFilters);
coverageFilters.forEach((filter) => filter.addEventListener('input', applyCoverageFilters));
coverageFilters.forEach((filter) => filter.addEventListener('change', applyCoverageFilters));
coverageClearButtons.forEach((button) => {
    button.addEventListener('click', () => {
        coverageFilters
            .filter((filter) => filter.dataset.coverageTarget === button.dataset.coverageClear)
            .forEach((filter) => {
                filter.value = '';
            });
        applyCoverageFilters();
    });
});
sortButtons.forEach((button) => button.addEventListener('click', () => sortTableByButton(button)));
updateFilters.forEach((filter) => filter.addEventListener('input', applyUpdateFilters));
updateFilters.forEach((filter) => filter.addEventListener('change', applyUpdateFilters));
updateChecks.forEach((checkbox) => checkbox.addEventListener('change', updateSelectedCounter));
selectVisibleUpdateRowsButton?.addEventListener('click', selectVisibleUpdateRows);
clearUpdateSelectionButton?.addEventListener('click', clearUpdateSelection);
openSettingsButton?.addEventListener('click', openSettings);
closeSettingsButtons.forEach((button) => button.addEventListener('click', closeSettings));

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && settingsModal && !settingsModal.hidden) {
        closeSettings();
    }
    if (event.key === 'Tab' && settingsModal && !settingsModal.hidden) {
        const controls = [...settingsModal.querySelectorAll('input:not([type="hidden"]), button')];
        const first = controls[0];
        const last = controls.at(-1);
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last?.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first?.focus();
        }
    }
});

document.querySelector('#importForm')?.addEventListener('submit', (event) => {
    if (!event.submitter) return;
    event.submitter.disabled = true;
    event.submitter.textContent = 'กำลังตรวจสอบ…';
});
document.querySelector('#updateForm')?.addEventListener('submit', (event) => {
    if (!event.submitter?.classList.contains('danger-button')) return;
    event.submitter.disabled = true;
    event.submitter.textContent = 'กำลังอัปเดต…';
});

applyVisibleChecks();
applyCoverageFilters();
applyUpdateFilters();

function setupCellDetails() {
    const popup = document.querySelector('#cellDetailPopup');
    if (!popup) return;

    const value = document.querySelector('#cellDetailValue');
    const copy = document.querySelector('#cellDetailCopy');
    const close = document.querySelector('#cellDetailClose');
    const status = document.querySelector('#cellDetailStatus');
    let active = null;
    let hoverTimer;
    let closeTimer;
    let pinned = false;
    let restoring = false;

    const trigger = (target) => target instanceof Element ? target.closest('.cell-detail') : null;
    const fullText = (button) => button.dataset.cellDetail ?? [...button.children]
        .map((child) => child.textContent).filter(Boolean).join('\n');
    const position = () => {
        if (!active) return;
        const anchor = active.getBoundingClientRect();
        let bounds = { top: 0, left: 0, right: innerWidth, bottom: innerHeight };
        const viewport = active.closest('.table-wrap,.coverage-table-wrap');
        if (viewport) {
            const clip = viewport.getBoundingClientRect();
            bounds = { top: Math.max(0, clip.top), left: Math.max(0, clip.left),
                right: Math.min(innerWidth, clip.right), bottom: Math.min(innerHeight, clip.bottom) };
        }
        if (!active.isConnected || !anchor.width || !anchor.height || anchor.bottom <= bounds.top
            || anchor.top >= bounds.bottom || anchor.right <= bounds.left || anchor.left >= bounds.right) {
            hide();
            return;
        }
        const gap = 8;
        const below = anchor.bottom + gap;
        const top = below + popup.offsetHeight <= innerHeight - gap ? below : anchor.top - gap - popup.offsetHeight;
        popup.style.left = Math.max(gap, Math.min(anchor.left, innerWidth - popup.offsetWidth - gap)) + 'px';
        popup.style.top = Math.max(gap, Math.min(top, innerHeight - popup.offsetHeight - gap)) + 'px';
    };

    function hide(restore = false) {
        clearTimeout(hoverTimer);
        clearTimeout(closeTimer);
        if (!active) return;
        const previous = active;
        active = null;
        pinned = false;
        previous.removeAttribute('aria-expanded');
        previous.removeAttribute('aria-controls');
        if (typeof popup.hidePopover === 'function') popup.hidePopover();
        popup.hidden = true;
        if (restore && previous.isConnected) {
            restoring = true;
            previous.focus({ preventScroll: true });
            restoring = false;
        }
    }

    function show(button, lock = false) {
        clearTimeout(hoverTimer);
        clearTimeout(closeTimer);
        if (button !== active) {
            hide();
            active = button;
            value.textContent = fullText(button);
            status.textContent = '';
            button.setAttribute('aria-expanded', 'true');
            button.setAttribute('aria-controls', popup.id);
            popup.hidden = false;
            if (typeof popup.showPopover === 'function') popup.showPopover();
        }
        pinned = pinned || lock;
        position();
    }

    function scheduleClose() {
        clearTimeout(closeTimer);
        if (!pinned) closeTimer = setTimeout(() => {
            if (!popup.matches(':hover') && !popup.contains(document.activeElement)
                && document.activeElement !== active) hide();
        }, 240);
    }

    document.addEventListener('pointerover', (event) => {
        if (event.pointerType === 'touch') return;
        const button = trigger(event.target);
        if (!button || button.contains(event.relatedTarget)) return;
        clearTimeout(closeTimer);
        if (button === active || pinned) return;
        clearTimeout(hoverTimer);
        hoverTimer = setTimeout(() => show(button), 175);
    });
    document.addEventListener('pointerout', (event) => {
        const button = trigger(event.target);
        if (!button || button.contains(event.relatedTarget)) return;
        clearTimeout(hoverTimer);
        if (button === active) scheduleClose();
    });
    popup.addEventListener('pointerenter', () => clearTimeout(closeTimer));
    popup.addEventListener('pointerleave', scheduleClose);
    document.addEventListener('focusin', (event) => {
        if (restoring || popup.contains(event.target)) return;
        const button = trigger(event.target);
        if (button && button.matches(':focus-visible')) show(button);
        else if (active && button !== active) hide();
    });
    document.addEventListener('click', (event) => {
        if (popup.contains(event.target)) return;
        const button = trigger(event.target);
        if (!button || (active === button && pinned)) hide();
        else {
            show(button, true);
            if (event.detail === 0 && active) copy.focus({ preventScroll: true });
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && active) {
            event.preventDefault();
            hide(popup.contains(document.activeElement));
        }
    });
    window.addEventListener('scroll', position, { capture: true, passive: true });
    window.addEventListener('resize', position, { passive: true });
    copy.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(value.textContent);
            status.textContent = 'คัดลอกแล้ว';
        } catch {
            const selection = window.getSelection();
            const range = document.createRange();
            range.selectNodeContents(value);
            selection.removeAllRanges();
            selection.addRange(range);
            status.textContent = 'เลือกข้อความแล้ว กด Ctrl+C หรือใช้เมนูคัดลอก';
        }
    });
    close.addEventListener('click', () => hide(true));
}
setupCellDetails();
