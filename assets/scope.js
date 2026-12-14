'use strict';

const byId = (name) => document.getElementById('scope' + name);
const { scope: saved, catalog, categories, defaults } = JSON.parse(byId('Data').textContent);
const form = byId('Form');
let scope = structuredClone(saved);
let category = null;
let page = 1;
let dirty = false;
const names = new Intl.Collator(['th', 'en'], { sensitivity: 'base' });
const compareCode = (a, b) => a === b ? 0 : a < b ? -1 : 1;
const itemsByCode = new Map(catalog.map((item) => [item.drugcode, item]));
const categoryInputs = [...form.querySelectorAll('[data-scope-category]')];
const rule = () => scope.rules[category] ??= { mode: 'all', include: [], exclude: [] };
// PHP encodes empty associative arrays as lists.
scope.rules = { ...scope.rules };

function changed() {
    dirty = true;
    byId('Dirty').hidden = false;
}

function updateCategories() {
    byId('All').checked = scope.categories === null;
    byId('Status').value = scope.status;
    categoryInputs.forEach((input) => {
        input.checked = scope.categories === null || scope.categories.includes(input.dataset.scopeCategory);
        input.disabled = scope.categories === null;
    });
    form.querySelectorAll('[data-rule-summary]').forEach((node) => {
        const entry = scope.rules[node.dataset.ruleSummary];
        node.textContent = entry?.mode === 'include' ? 'เฉพาะ ' + entry.include.length + ' รายการ'
            : entry?.mode === 'exclude' ? 'ยกเว้น ' + entry.exclude.length + ' รายการ' : 'ทุกรายการ';
    });
}

function renderItems() {
    if (category === null) return;
    const current = rule();
    byId('Mode').value = current.mode;
    byId('Selection').hidden = current.mode === 'all';
    if (current.mode === 'all') return;

    const checks = new Set(current[current.mode]);
    const live = catalog.filter((item) => (item.drugtype ?? '') === category);
    const known = new Set(saved.rules[category]?.known ?? live.map((item) => item.drugcode));
    const missing = [...checks].filter((code) => !itemsByCode.has(code));
    const moved = [...checks].filter((code) => itemsByCode.has(code) && (itemsByCode.get(code).drugtype ?? '') !== category);
    const unavailable = [...missing.map((drugcode) => ({ drugcode, review: 'ไม่พบใน JHCIS' })),
        ...moved.map((drugcode) => ({ ...itemsByCode.get(drugcode), review: 'ย้ายหมวดหมู่' }))];
    const query = byId('Search').value.trim().toLocaleLowerCase('th');
    const status = byId('ItemStatus').value;
    const view = byId('View').value;
    const sort = byId('Sort').value;
    const filtered = [...live, ...unavailable].filter((item) => {
        const selected = checks.has(item.drugcode);
        return (!status || item.drugflag === status)
            && (view === 'all' || (view === 'selected' ? selected : !selected))
            && [item.drugcode, item.drugname ?? ''].some((value) => value.toLocaleLowerCase('th').includes(query));
    });
    filtered.sort((a, b) => {
        const code = compareCode(a.drugcode, b.drugcode);
        const name = names.compare(a.drugname ?? '', b.drugname ?? '');
        return sort.startsWith('name') ? ((sort === 'nameDesc' ? -name : name) || code)
            : ((sort === 'codeDesc' ? -code : code) || name);
    });
    const newCount = live.filter((item) => !known.has(item.drugcode)).length;
    const selectedLive = live.filter((item) => checks.has(item.drugcode)).length;
    byId('Review').textContent = (current.mode === 'include' && checks.size === 0 ? 'ยังไม่ได้เลือก จึงไม่มีรายการในขอบเขตหมวดนี้ · ' : '')
        + `รายการใหม่ ${newCount} · ไม่พบ ${missing.length} · ย้ายหมวด ${moved.length}`;
    byId('Counts').textContent = `ทั้งหมด ${live.length} · เลือก ${selectedLive} · ยังไม่เลือก ${live.length - selectedLive} · ผลกรอง ${filtered.length}`;
    const size = Number(byId('PageSize').value);
    const last = Math.max(1, Math.ceil(filtered.length / size));
    page = Math.min(page, last);
    byId('Page').textContent = `${page} / ${last}`;
    byId('Previous').disabled = page === 1;
    byId('Next').disabled = page === last;
    const updateSelection = () => {
        current[current.mode] = [...checks];
        changed();
        updateCategories();
        renderItems();
    };
    byId('SelectFiltered').onclick = () => {
        filtered.filter((item) => !item.review).forEach((item) => checks.add(item.drugcode));
        updateSelection();
    };
    const tbody = byId('Items');
    tbody.replaceChildren();
    filtered.slice((page - 1) * size, page * size).forEach((item) => {
        const row = tbody.insertRow();
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.checked = checks.has(item.drugcode);
        checkbox.setAttribute('aria-label', item.drugcode);
        checkbox.onchange = () => {
            if (checkbox.checked) checks.add(item.drugcode);
            else checks.delete(item.drugcode);
            updateSelection();
        };
        row.insertCell().append(checkbox);
        row.insertCell().textContent = item.drugcode;
        const nameCell = row.insertCell();
        const itemName = (item.drugname ?? '') + (!item.review && !known.has(item.drugcode) ? ' (ใหม่)' : '');
        if (itemName) {
            const detail = document.createElement('button');
            detail.type = 'button';
            detail.className = 'cell-detail drug-detail';
            detail.setAttribute('aria-haspopup', 'dialog');
            const label = document.createElement('span');
            label.textContent = itemName;
            detail.append(label);
            nameCell.append(detail);
        }
        row.insertCell().textContent = item.review ?? ({ '1': 'มีใช้', '2': 'ปิดใช้' }[item.drugflag] ?? 'ไม่ระบุ');
    });
}

byId('All').onchange = () => {
    scope.categories = byId('All').checked ? null : categoryInputs.filter((input) => input.checked).map((input) => input.dataset.scopeCategory);
    changed();
    updateCategories();
};
byId('Status').onchange = () => { scope.status = byId('Status').value; changed(); };
categoryInputs.forEach((input) => {
    input.onchange = () => {
        scope.categories = categoryInputs.filter((entry) => entry.checked).map((entry) => entry.dataset.scopeCategory);
        changed();
    };
});
form.querySelectorAll('[data-edit-category]').forEach((button) => {
    button.onclick = () => {
        category = button.dataset.editCategory;
        byId('EditorTitle').textContent = categories[category];
        byId('Editor').hidden = false;
        byId('Search').value = '';
        byId('View').value = 'all';
        byId('ItemStatus').value = '';
        byId('Sort').value = 'codeAsc';
        page = 1;
        renderItems();
    };
});
byId('Defaults').onclick = () => {
    scope = { ...structuredClone(defaults), rules: {} };
    changed();
    updateCategories();
    renderItems();
};
byId('Close').onclick = () => { byId('Editor').hidden = true; category = null; };
byId('Mode').onchange = () => { rule().mode = byId('Mode').value; page = 1; changed(); updateCategories(); renderItems(); };
byId('Search').oninput = () => { page = 1; renderItems(); };
['ItemStatus', 'View', 'Sort', 'PageSize'].forEach((id) => {
    byId(id).onchange = () => { page = 1; renderItems(); };
});
byId('Previous').onclick = () => { page--; renderItems(); };
byId('Next').onclick = () => { page++; renderItems(); };
window.addEventListener('beforeunload', (event) => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = '';
});
form.onsubmit = () => {
    form.elements.scope_json.value = JSON.stringify(scope);
    dirty = false;
};
updateCategories();
