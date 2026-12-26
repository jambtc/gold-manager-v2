const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const core = fs.readFileSync(path.join(root, 'web/bundles/formation/formation.js'), 'utf8');
function harness() {
    const calls = [], alerts = [];
    const window = { GM_FORMATION: { slots: [{ zone: 60, player_id: 1 }, { zone: 4, player_id: 2 }], csrfName: '_csrf',
        csrfToken: 'token', formationId: 7, saveUrl: '/formation/save-slot', setRoleUrl: '/formation/set-role', roleCurrentIds: {},
        bestZone: {}, roleBestZone: {}, bestZoneInfo: {}, bestZoneLabels: {}, i18n: { saveError: 'save error', networkError: 'network error' } },
        location: { reload() { calls.push('reload'); } } };
    vm.runInNewContext(core, { window, document: { getElementById() { return null; }, querySelectorAll() { return []; }, addEventListener() {} },
        alert(text) { alerts.push(text); }, fetch(url, request) { calls.push({ url, request }); return Promise.resolve({ json: async () => ({ success: true }) }); } });
    return { window, calls, alerts };
}
test('formation has no visible or hidden 2D pitch and exports structured slots', () => {
    const view = fs.readFileSync(path.join(root, 'views/formation/view.php'), 'utf8');
    assert.doesNotMatch(view, /pitch-grid|pitch-zone|quadrant-overlay/);
    assert.doesNotMatch(core, /\.pitch-zone|\.pitch-eng-score/);
    assert.match(view, /'slots' =>/);
    assert.match(view, /Json::htmlEncode\(\$gmData\)/);
});
test('occupied and empty zones resolve from state, not DOM', () => {
    const h = harness();
    assert.equal(h.window.formationZoneRef(60).playerId, 1);
    assert.equal(h.window.formationZoneRef(4).playerId, 2);
    assert.equal(h.window.formationZoneRef(64).playerId, 0);
});
test('swap preserves existing sequential save contract and CSRF', async () => {
    const h = harness();
    h.window.placePlayer(h.window.formationZoneRef(60), h.window.formationZoneRef(4));
    await new Promise(resolve => setImmediate(resolve));
    const posts = h.calls.filter(call => typeof call === 'object');
    assert.equal(posts.length, 2);
    assert.match(posts[0].request.body, /zone=60&player_id=2/);
    assert.match(posts[1].request.body, /zone=4&player_id=1/);
    assert.match(posts[0].request.body, /_csrf=token/);
});
test('bench insert, move, removal and pending guard', async () => {
    const h = harness();
    h.window.placePlayer({ type: 'list', playerId: 3 }, h.window.formationZoneRef(5));
    h.window.saveSlot(6, 4);
    assert.equal(h.calls.length, 1);
    await new Promise(resolve => setImmediate(resolve));
    h.window.placePlayer(h.window.formationZoneRef(60), { type: 'list' });
    assert.match(h.calls[2].request.body, /zone=60&player_id=$/);
});
test('role assignment reads the player in structured slot', async () => {
    const h = harness(); h.window._gm.activeRole = 'captain'; h.window.selectZone(60);
    await new Promise(resolve => setImmediate(resolve));
    assert.match(h.calls[0].request.body, /role=captain&player_id=1/);
});

test('style strength updates the scene data and the fit card together', () => {
    const h = harness();
    h.window._gm.bestZoneInfo[1] = { engScore: 60 };
    h.window.applyStrength({ players: { 1: 70 } });
    assert.equal(h.window._gm.slotByZone[60].score, 70);
    assert.equal(h.window._gm.bestZoneInfo[1].engScore, 70);
});

test('applyStrength shows the incomplete-lineup notice below 11 starters and hides it at 11 (issue #74)', () => {
    const nodes = { 'lineup-warn': { hidden: false }, 'lineup-warn-text': { textContent: '' } };
    const window = {
        GM_FORMATION: { i18n: { incompleteLineup: 'Incomplete lineup: {n}/11 selected' } }
    };
    vm.runInNewContext(core, { window, document: { getElementById: id => nodes[id] || null, querySelectorAll: () => [], addEventListener() {} } });

    window.applyStrength({ starters: 7 });
    assert.equal(nodes['lineup-warn'].hidden, false);
    assert.equal(nodes['lineup-warn-text'].textContent, 'Incomplete lineup: 7/11 selected');

    window.applyStrength({ starters: 11 });
    assert.equal(nodes['lineup-warn'].hidden, true);
});

test('formation fallback stays hidden during delayed load and rebuild, appears only on failure', () => {
    const elements = {};
    function element(id) {
        if (!elements[id]) {
            const classes = new Set();
            elements[id] = { hidden: true, addEventListener() {}, classList: {
                add: name => classes.add(name), remove: name => classes.delete(name), contains: name => classes.has(name)
            } };
        }
        return elements[id];
    }
    let loaded, failed;
    const window = { _gm: { slots: [], slotByZone: {} }, addEventListener() {}, GMStaticPitch3D: {
        available: () => true,
        load: (success, failure) => { loaded = success; failed = failure; },
        create: () => ({ canvas: { addEventListener() {}, classList: { add() {}, remove() {}, contains: () => false } }, dispose() {}, highlightZones() {} })
    } };
    const document = { getElementById: element, querySelectorAll: () => [], addEventListener() {}, removeEventListener() {} };
    vm.runInNewContext(fs.readFileSync(path.join(root, 'web/bundles/formation/formation-pitch-3d.js'), 'utf8'), { window, document });
    assert.equal(element('formation-text-controls').hidden, true);
    assert.equal(element('formation-scene-unavailable').hidden, true);
    loaded();
    assert.equal(element('formation-text-controls').classList.contains('visually-hidden-focusable'), true);
    assert.equal(element('formation-scene-unavailable').hidden, true);
    window.GMFormationPitch.rebuild();
    assert.equal(element('formation-text-controls').hidden, true);
    assert.equal(element('formation-scene-unavailable').hidden, true);
    failed();
    assert.equal(element('formation-text-controls').hidden, false);
    assert.equal(element('formation-text-controls').classList.contains('visually-hidden-focusable'), false);
    assert.equal(element('formation-scene-unavailable').hidden, false);
});
