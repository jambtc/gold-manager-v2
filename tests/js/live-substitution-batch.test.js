'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/live.js'), 'utf8');
const marker = source.indexOf('// Local escapeHtml');
const moduleSource = source.slice(source.lastIndexOf('(function () {', marker), source.indexOf('/* SIP-0209 #9', marker));

function load() {
    const roster = { starters: [], bench: [], phase: 'first_half', subs_used: 1, max_subs: 5,
        subs_pending: 1, subs_remaining: 3, pending_substitutions: [{ out_id: 99, in_id: 100, out_name: 'Queued out', in_name: 'Queued in' }] };
    const nodes = new Map(), cards = [], calls = [];
    function node(id) {
        if (!nodes.has(id)) nodes.set(id, { id, innerHTML: '', textContent: '', style: {}, disabled: false,
            handlers: {}, attrs: {}, classList: { toggle() {} }, addEventListener(type, handler) { this.handlers[type] = handler; },
            setAttribute(key, value) { this.attrs[key] = value; }, getAttribute(key) { return this.attrs[key]; }, querySelector() { return this.badge; } });
        return nodes.get(id);
    }
    for (const side of ['out', 'in']) for (let i = 0; i < 4; i++) {
        const id = side === 'out' ? i + 1 : i + 11;
        const p = { id, name: i === 0 ? '<img src=x onerror=alert(1)>' : `Player ${id}`, position: 'MF', freshness: 80, form: 50 };
        roster[side === 'out' ? 'starters' : 'bench'].push(p);
        const card = node(`card-${id}`); card.attrs = { 'data-id': String(id), 'data-side': side, 'data-name': p.name, 'data-disabled': '0' };
        card.badge = { textContent: '' }; cards.push(card);
    }
    let post = () => Promise.resolve({ json: () => Promise.resolve({ success: false, message: 'Invalid batch' }) });
    const window = { GM_LIVE_CONFIG: { rosterUrl: '/roster', subUrl: '/sub', csrfToken: 'csrf', csrfParam: '_csrf', labels: {
        confirmSubstitutions: 'Confirm ({count})', substitutionsStatus: '{used}/{max} queued {pending} prepared {prepared}',
        removeSubPair: 'Remove {out} / {in}', substitutionRetry: 'Retry same selection' } },
        crypto: { getRandomValues: bytes => bytes.fill(42) } };
    const document = { getElementById: node, querySelectorAll: selector => selector.includes('sub-player-card') ? cards : [] };
    const modal = { show() {}, hide() { node('subModal').handlers['hidden.bs.modal'](); } };
    const hook = '    function bindSubstitutionUiActions() {';
    const instrumented = moduleSource.replace(hook, `    window.__draft = { card: playerCard, state: function () {
        return { pairs: subPairs, out: selectedOut, request: subRequestId, sending: subSending }; } };\n` + hook);
    vm.runInNewContext(instrumented, { window, document, Uint8Array, bootstrap: { Modal: { getOrCreateInstance: () => modal, getInstance: () => modal } },
        fetch: (url, options) => { if (!options?.method) return Promise.resolve({ ok: true, json: () => Promise.resolve(roster) });
            calls.push(options); return post(options); } });
    return { window, calls, roster, nodes, card: id => node(`card-${id}`), state: window.__draft.state, post: handler => { post = handler; } };
}
async function open(h) { h.window.openSubModal(); await new Promise(setImmediate); }
function pair(h, out, incoming) { h.window.selectSubPlayer(h.card(out)); h.window.selectSubPlayer(h.card(incoming)); }

test('multiple pairs, provisional toggle, central X, maximum and duplicate guards', async () => {
    const h = load(); await open(h);
    h.window.selectSubPlayer(h.card(11)); assert.equal(h.state().pairs.length, 0);
    h.window.selectSubPlayer(h.card(1)); assert.equal(h.nodes.get('sub-confirm-btn').disabled, true);
    h.window.selectSubPlayer(h.card(1)); assert.equal(h.state().out, null);
    pair(h, 1, 11); pair(h, 2, 12); pair(h, 3, 13);
    assert.equal(h.state().pairs.length, 3);
    pair(h, 4, 14); assert.equal(h.state().pairs.length, 3);
    h.window.removeSubPair(1);
    assert.deepEqual(Array.from(h.state().pairs, p => p.out.id), [1, 3]);
    assert.equal(h.card(2).disabled, false);
    h.window.selectSubPlayer(h.card(2)); assert.equal(h.nodes.get('sub-confirm-btn').disabled, true);
    h.window.selectSubPlayer(h.card(12)); assert.equal(h.nodes.get('sub-confirm-btn').disabled, false);
    assert.deepEqual(Array.from(h.state().pairs, p => p.out.id), [1, 3, 2]);
});

test('one POST carries ordered batch, CSRF and stable retry key; pending send locks changes', async () => {
    const h = load(); await open(h); pair(h, 1, 11); pair(h, 2, 12);
    let reject;
    h.post(() => new Promise((resolve, fail) => { reject = fail; }));
    h.window.confirmSub(); h.window.confirmSub(); h.window.removeSubPair(0);
    assert.equal(h.calls.length, 1); assert.equal(h.state().pairs.length, 2);
    const first = new URLSearchParams(h.calls[0].body);
    assert.equal(first.get('_csrf'), 'csrf');
    assert.deepEqual(JSON.parse(first.get('substitutions')), [{ out_id: 1, in_id: 11 }, { out_id: 2, in_id: 12 }]);
    reject(new Error('Network timeout')); await new Promise(setImmediate);
    assert.equal(h.state().sending, false); assert.equal(h.state().pairs.length, 2);
    h.window.confirmSub();
    assert.equal(new URLSearchParams(h.calls[1].body).get('request_id'), first.get('request_id'));
});

test('server rejection preserves draft; dismissal clears it; labels and summaries escape names', async () => {
    const h = load(); await open(h); pair(h, 1, 11);
    const html = h.nodes.get('sub-pairs').innerHTML;
    assert.ok(html.includes('&lt;img')); assert.ok(!html.includes('<img'));
    assert.ok(h.window.__draft.card(h.roster.starters[0], 'out').startsWith('<button type="button"'));
    h.window.confirmSub(); await new Promise(setImmediate);
    assert.equal(h.state().pairs.length, 1); assert.equal(h.nodes.get('sub-modal-message').textContent, 'Invalid batch');
    h.nodes.get('subModal').handlers['hidden.bs.modal']();
    assert.equal(h.state().pairs.length, 0); assert.equal(h.state().request, null);
});

test('condition is shown separately from freshness and never disables a healthy reserve', async () => {
    const h = load();
    h.roster.bench[0].condition = 0;
    await open(h);
    const html = h.window.__draft.card(h.roster.bench[0], 'in');
    assert.ok(html.includes('sub-player-condition'));
    assert.ok(html.includes('Cond. 0%'));
    assert.ok(html.includes('data-disabled="0"'));
    assert.ok(html.includes('var(--accent-red)'));
    pair(h, 1, 11);
    assert.equal(h.state().pairs.length, 1);
    assert.equal(h.nodes.get('sub-confirm-btn').disabled, false);
});
