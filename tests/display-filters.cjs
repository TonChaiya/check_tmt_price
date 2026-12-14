const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const keys = ['tmt', 'ndc24', 'price'];
const checks = keys.map((value) => ({
    value, checked: true, addEventListener() {}, closest() { return null; },
}));
const mismatch = { value: 'different', checked: true, dataset: { filter: 'status' }, addEventListener() {} };
const flag = { value: '1', checked: false, dataset: { filter: 'flag' }, addEventListener() {} };
const category = { value: '06', checked: false, dataset: { filter: 'type' }, addEventListener() {} };
const search = { value: '', addEventListener() {} };
const statusColumn = { value: '', dataset: { columnFilter: 'status' }, addEventListener() {} };
const visibleCount = {};
const zeroFields = {};
const zeroMatches = {};
const rows = keys.map((key, index) => ({
    style: {},
    dataset: {
        search: `drug ${index}`, flag: index === 0 ? '1' : '2', type: index === 0 ? '6' : '2',
        checkStatuses: JSON.stringify(Object.fromEntries(keys.map((field) => [
            field, field === key ? 'different' : 'same',
        ]))),
    },
}));
const columns = keys.map((key) => ({ dataset: { checkColumn: key }, style: {} }));
const lists = {
    '.view-check': checks, '.filter-check': [mismatch, flag, category],
    '.column-filter': [statusColumn], '#resultTable tbody tr[data-search]': rows, '[data-check-column]': columns,
};
const singles = {
    '#searchInput': search, '#visibleCount': visibleCount,
    '#noDisplayChecks': zeroFields, '.filter-empty-row': zeroMatches,
};
const context = vm.createContext({
    document: {
        querySelector: (selector) => singles[selector] ?? null,
        querySelectorAll: (selector) => lists[selector] ?? [],
        addEventListener() {},
    },
});
vm.runInContext(fs.readFileSync(require('node:path').join(__dirname, '../assets/app.js'), 'utf8'), context);
for (let mask = 1; mask <= 7; mask++) {
    const selected = keys.map((_, index) => (mask & (1 << index)) !== 0);
    checks.forEach((check, index) => { check.checked = selected[index]; });
    context.applyVisibleChecks();
    assert.deepEqual(columns.map((col) => !col.hidden), selected);
    assert.deepEqual(rows.map((row) => !row.hidden), selected);
    assert.equal(Number(visibleCount.textContent), selected.filter(Boolean).length);
}
checks.forEach((check) => { check.checked = false; });
context.applyVisibleChecks();
assert.equal(zeroFields.hidden, false);
assert.equal(zeroMatches.hidden, true);
checks[0].checked = true;
search.value = 'nothing';
context.applyVisibleChecks();
assert.equal(zeroFields.hidden, true);
assert.equal(zeroMatches.hidden, false);
search.value = 'drug 0';
flag.checked = category.checked = true;
statusColumn.value = 'different';
context.applyFilters();
assert.equal(Number(visibleCount.textContent), 1);
statusColumn.value = 'same';
context.applyFilters();
assert.equal(Number(visibleCount.textContent), 0);
console.log('PASS seven display combinations, mismatch OR, counts, empty states, search and existing filters');
