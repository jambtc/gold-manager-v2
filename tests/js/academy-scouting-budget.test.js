'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'web/bundles/academy/scouting.js'), 'utf8');

// Issue #77: the "Send scout" mission cost depends on the budget dropdown the manager
// picks, so the button must disable (with a visible reason) as soon as the selected
// cost exceeds the club's academy budget, both at load and on every change.
function node(overrides) {
    return Object.assign({
        dataset: {},
        hidden: false,
        disabled: false,
        textContent: '',
        value: '',
        listeners: {},
        addEventListener(type, fn) { this.listeners[type] = fn; },
        closest() { return this._closest || null; },
        querySelector(selector) { return (this._children || {})[selector] || null; }
    }, overrides || {});
}

function loadScouting({ academyBudget, selectValue }) {
    const reason = node({ dataset: { template: 'Academy budget too low: €{amount} needed' } });
    const button = node();
    const form = node({ dataset: { academyBudget: String(academyBudget) }, _children: { '.js-scout-submit': button } });
    const select = node({ value: String(selectValue), _closest: form });

    const documentStub = {
        documentElement: { lang: 'it-IT' },
        querySelector: selector => (selector === '.js-scout-budget' ? select : null),
        querySelectorAll: () => [],
        getElementById: id => (id === 'academy-scout-budget-reason' ? reason : null),
        addEventListener() {}
    };
    const sandbox = {
        window: { setInterval() {} },
        document: documentStub,
        Date,
        Math,
        parseInt
    };
    vm.runInNewContext(source, sandbox);
    return { select, form, button, reason };
}

test('mission cost above the academy budget disables Send scout and shows the amount needed', () => {
    const r = loadScouting({ academyBudget: 5000, selectValue: 10000 });
    assert.equal(r.button.disabled, true);
    assert.equal(r.reason.hidden, false);
    assert.equal(r.reason.textContent, 'Academy budget too low: €10.000 needed');
});

test('mission cost within the academy budget keeps Send scout enabled and hides the reason', () => {
    const r = loadScouting({ academyBudget: 50000, selectValue: 10000 });
    assert.equal(r.button.disabled, false);
    assert.equal(r.reason.hidden, true);
});

test('changing the dropdown to a too-expensive mission re-evaluates the state', () => {
    const r = loadScouting({ academyBudget: 20000, selectValue: 10000 });
    assert.equal(r.button.disabled, false);
    r.select.value = '50000';
    r.select.listeners.change();
    assert.equal(r.button.disabled, true);
    assert.equal(r.reason.hidden, false);
});
