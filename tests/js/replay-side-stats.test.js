'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

// #139: the replay Statistics table shows saves and shots off target per side, not one total.
function loadReplay() {
    const nodes = {};
    const node = id => (nodes[id] = nodes[id] || { id, textContent: '0' });
    const elStub = { addEventListener() {}, querySelectorAll: () => [], classList: { add() {}, remove() {} } };
    const windowStub = { GM_REPLAY_CONFIG: { events: [], fixtureId: '1' }, location: { search: '' }, GMFixtureEventUi: null };
    const documentStub = {
        getElementById: id => (/^stat-(home|away)-(saves|near)$/.test(id) ? node(id) : null),
        querySelectorAll: () => [],
        addEventListener() {},
        createElement: () => elStub
    };
    const sandbox = { window: windowStub, document: documentStub, URLSearchParams, console, setTimeout, clearTimeout };
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.js'), 'utf8');
    const hook = '    function tick() {';
    assert.ok(source.includes(hook), 'hook point for test exposure not found');
    vm.runInNewContext(source.replace(hook,
        '    window.__t = { statSideFor: statSideFor, count: function (ev) { (ev.type === "gk_save" ? saves : nearMiss)[statSideFor(ev)]++; showSideStats(); } };\n' + hook), sandbox);
    return { hooks: windowStub.__t, nodes };
}

test('a save counts for the keeper of the side that did not shoot', () => {
    const { hooks } = loadReplay();
    assert.equal(hooks.statSideFor({ type: 'gk_save', team_side: 'away' }), 'home');
    assert.equal(hooks.statSideFor({ type: 'gk_save', team_side: 'home' }), 'away');
});

test('a shot off target counts for the side that shot', () => {
    const { hooks } = loadReplay();
    assert.equal(hooks.statSideFor({ type: 'near_miss', team_side: 'home' }), 'home');
    assert.equal(hooks.statSideFor({ type: 'near_miss', team_side: 'away' }), 'away');
});

test('an event without a side counts for nobody', () => {
    const { hooks } = loadReplay();
    assert.equal(hooks.statSideFor({ type: 'gk_save' }), null);
    assert.equal(hooks.statSideFor({ type: 'near_miss', team_side: '' }), null);
});

test('the table cells show the per-side counts', () => {
    const { hooks, nodes } = loadReplay();
    hooks.count({ type: 'gk_save', team_side: 'away' });
    hooks.count({ type: 'gk_save', team_side: 'away' });
    hooks.count({ type: 'near_miss', team_side: 'away' });
    assert.equal(String(nodes['stat-home-saves'].textContent), '2');
    assert.equal(String(nodes['stat-away-saves'].textContent), '0');
    assert.equal(String(nodes['stat-away-near'].textContent), '1');
    assert.equal(String(nodes['stat-home-near'].textContent), '0');
});

test('the single-total cells are gone from the replay', () => {
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.js'), 'utf8');
    assert.ok(!source.includes("el('stat-saves')"));
    assert.ok(!source.includes("el('stat-near')"));
});
