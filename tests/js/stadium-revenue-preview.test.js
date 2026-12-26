'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'web/bundles/stadium/stadium.js'), 'utf8');

// Issue #77: the ticket-price preview must quote the same revenue as the server-side
// "Average (70%)" row (Stadium::calculateMatchRevenue), including the failure penalty.
function node(overrides) {
    return Object.assign({
        dataset: {},
        textContent: '',
        innerHTML: '',
        listeners: {},
        addEventListener(type, fn) { this.listeners[type] = fn; }
    }, overrides || {});
}

function loadStadium({ capacity, revenueMultiplier, compPrice }) {
    const compDisplay = node();
    const compPreview = node();
    const friendlyDisplay = node();
    const friendlyPreview = node();
    const elements = {
        'comp-display': compDisplay,
        'comp-preview': compPreview,
        'friendly-display': friendlyDisplay,
        'friendly-preview': friendlyPreview
    };
    const stadiumRoot = node({
        dataset: {
            capacity: String(capacity),
            revenueMultiplier: String(revenueMultiplier),
            compPrice: String(compPrice),
            friendlyPrice: '10',
            locale: 'it-IT',
            compPreviewTemplate: '{spectators} spettatori -> {revenue}',
            friendlyPreviewTemplate: '{spectators} spettatori ({percent}) {revenue}',
            formBonus: '',
            emptyStadium: ''
        }
    });
    const documentStub = {
        documentElement: { lang: 'it-IT' },
        getElementById: id => (id === 'stadium-root' ? stadiumRoot : (elements[id] || null)),
        querySelectorAll: () => []
    };
    const sandbox = {
        document: documentStub,
        Intl,
        Math,
        parseInt,
        parseFloat
    };
    sandbox.window = sandbox;
    vm.runInNewContext(source, sandbox);
    return { window: sandbox, compPreview, compDisplay };
}

test('without an active failure, the preview matches capacity x 0.7 x price exactly', () => {
    const r = loadStadium({ capacity: 10000, revenueMultiplier: 1, compPrice: 15 });
    r.window.updateComp(15);
    assert.equal(r.compPreview.innerHTML, '<strong style="color:#fff">7000</strong> spettatori -> <strong style="color:var(--gold)">€105.000</strong>');
});

test('with an active failure, the preview applies the same penalty as calculateMatchRevenue', () => {
    const r = loadStadium({ capacity: 10000, revenueMultiplier: 0.75, compPrice: 15 });
    r.window.updateComp(15);
    // 10000 * 0.7 = 7000 spectators, 7000 * 15 * 0.75 = 78,750.
    assert.equal(r.compPreview.innerHTML, '<strong style="color:#fff">7000</strong> spettatori -> <strong style="color:var(--gold)">€78.750</strong>');
});
