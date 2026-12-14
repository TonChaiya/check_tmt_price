const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const catalog = Array.from({ length: 55 }, (_, index) => ({
    drugcode: String(index).padStart(4, '0'), drugtype: '06', drugflag: index % 2 ? '2' : '1',
    drugname: index === 0 ? 'วัคซีน B' : 'Service ' + index,
}));
catalog.push({ drugcode: 'outside', drugtype: '01', drugflag: '1', drugname: 'Service' });
const category = { dataset: { scopeCategory: '06' } };
const button = { dataset: { editCategory: '06' } };
const nodes = new Map();
function node(id) {
    if (!nodes.has(id)) nodes.set(id, {});
    return nodes.get(id);
}
node('Data').textContent = JSON.stringify({
    scope: { categories: ['06'], status: 'active', rules: {} },
    catalog, categories: { '06': 'บริการ' }, defaults: { categories: ['06'], status: 'active', rules: {} },
});
node('Form').querySelectorAll = (sel) => sel === '[data-scope-category]' ? [category] : sel === '[data-edit-category]' ? [button] : [];
node('Form').elements = { scope_json: {} };
node('PageSize').value = '25';
const body = node('Items');
body.replaceChildren = () => { body.rows = []; };
body.insertRow = () => {
    const row = [];
    row.insertCell = () => { const cell = { append(value) { this.child = value; } }; row.push(cell); return cell; };
    body.rows.push(row);
    return row;
};
let beforeUnload;
vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../assets/scope.js'), 'utf8'), {
    structuredClone,
    document: {
        getElementById: (id) => node(id.slice(5)),
        createElement: () => ({ setAttribute() {}, append(child) { this.child = child; } }),
    },
    window: { addEventListener: (_, listener) => { beforeUnload = listener; } },
});
button.onclick();
node('Mode').value = 'include';
node('Mode').onchange();
assert.equal(body.rows.length, 25);
assert.equal(body.rows[0][1].textContent, '0000');
node('Next').onclick();
assert.equal(body.rows[0][1].textContent, '0025');
node('Search').value = 'วัคซีน';
node('Search').oninput();
node('SelectFiltered').onclick();
assert.equal(body.rows[0][0].child.checked, true);
node('Search').value = '';
node('Search').oninput();
node('ItemStatus').value = '2';
node('ItemStatus').onchange();
node('SelectFiltered').onclick();
node('Sort').value = 'codeDesc';
node('Sort').onchange();
assert.equal(body.rows[0][1].textContent, '0053');
node('Sort').value = 'nameAsc';
node('Sort').onchange();
assert.equal(body.rows[0][1].textContent, '0001');
node('PageSize').value = '50';
node('PageSize').onchange();
assert.equal(body.rows.length, 27);
node('PageSize').value = '100';
node('PageSize').onchange();
node('ItemStatus').value = '';
node('ItemStatus').onchange();
node('View').value = 'selected';
node('View').onchange();
assert.equal(body.rows.length, 28);
const chosen = body.rows[0][0].child;
chosen.checked = false;
chosen.onchange();
assert.equal(body.rows.length, 27);
let warned = false;
beforeUnload({ preventDefault() { warned = true; } });
assert.equal(warned, true);
node('Mode').value = 'exclude';
node('Mode').onchange();
node('Form').onsubmit();
const result = JSON.parse(node('Form').elements.scope_json.value).rules['06'];
assert.equal(result.include.length, 27);
assert.deepEqual(result.exclude, []);
console.log('PASS category 06 search, sorting, pagination, filtered selection, removal and dirty-state warning');
