'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const opponent = fs.readFileSync(path.join(root, 'web/bundles/fixture/opponent-pitch-3d.js'), 'utf8');
const live = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');

function opponentFns() {
    const win = {};
    const probe = '    w.__test = { goalLineZ, slotWorld, kitForSlot, playerSvg, makePlayer };\n';
    vm.runInNewContext(opponent.replace("    if (d.readyState === 'loading') {", probe + "    if (d.readyState === 'loading') {"), {
        window: win, document: { readyState: 'loading', addEventListener() {} }
    });
    return win.__test;
}

test('goals stand on the painted end lines', () => {
    const { goalLineZ } = opponentFns();
    const aspect = 512 / Math.round(512 * 1.42);
    assert.ok(Math.abs(goalLineZ(6, aspect) - (3 - 6 * aspect * 2 / 70)) < 1e-12);
    assert.match(opponent, /addGoal\(scene, -endLineZ, planeW\)/);
    assert.match(opponent, /addGoal\(scene, endLineZ, planeW\)/);
});

test('probable lineup preserves 2D zone order on the 3D pitch', () => {
    const { slotWorld } = opponentFns();
    const gk = slotWorld(64, 64, 4.2, 6);
    const defense = slotWorld(60, 64, 4.2, 6);
    const attack = slotWorld(4, 64, 4.2, 6);
    assert.equal(gk[0], 0);
    assert.ok(gk[1] < defense[1] && defense[1] < attack[1]);
    assert.ok(slotWorld(57, 64, 4.2, 6)[0] < 0);
    assert.ok(slotWorld(63, 64, 4.2, 6)[0] > 0);
});

test('opponent shirts preserve live/replay figure geometry, not flat dots', () => {
    const win = { location: { search: '' }, localStorage: { getItem: () => null } };
    vm.runInNewContext(live.replace('    w.GMPitch3D = {', '    w.__playerSvg = playerSvg;\n    w.GMPitch3D = {'), {
        window: win, document: { readyState: 'loading', addEventListener() {} }
    });
    const kit = { body: '#1d4ed8', shine: '#60a5fa' };
    // SIP 280 changes only match colors/panel artwork, not the shared figure silhouette.
    const oldSvg = decodeURIComponent(opponentFns().playerSvg(kit, 7));
    const matchSvg = decodeURIComponent(win.__playerSvg({left:kit.body,right:kit.shine,number:'#FFFFFF'}, 7));
    for (const geometry of ['viewBox="0 0 44 48"','M7,20 Q4,23 6,29 L15,26 L13,14 Z','cx="22" cy="8" r="5.4"']) {
        assert.ok(oldSvg.includes(geometry)); assert.ok(matchSvg.includes(geometry));
    }
    assert.match(opponent, /new T\.Sprite\(new T\.SpriteMaterial\(\{ map: tex, transparent: true \}\)\)/);
    assert.doesNotMatch(opponent, /function drawJersey\(/);
});

test('marking orientation mirrors rows without changing lateral lanes or zone codes', () => {
    const { slotWorld } = opponentFns();
    for (let zone = 1; zone <= 64; zone++) {
        const opponent = slotWorld(zone, 64, 4.2, 6);
        const own = slotWorld(zone, 64, 4.2, 6, true);
        assert.equal(own[0], opponent[0]);
        assert.equal(own[1], -opponent[1]);
    }
});

test('outfield shirts share the live side kit and goalkeeper uses grey', () => {
    const win = { GM_OPPONENT_SIDE: 'home' };
    const probe = '    w.__kitForSlot = kitForSlot;\n';
    vm.runInNewContext(opponent.replace("    if (d.readyState === 'loading') {", probe + "    if (d.readyState === 'loading') {"), {
        window: win, document: { readyState: 'loading', addEventListener() {} }
    });
    assert.equal(win.__kitForSlot(64, 64).body, '#4b5563');
    assert.equal(win.__kitForSlot(58, 64).body, '#b45309');
    win.GM_OPPONENT_SIDE = 'away';
    assert.equal(win.__kitForSlot(2, 64).body, '#1d4ed8');
});

test('jersey number cannot inject markup into SVG', () => {
    const svg = decodeURIComponent(opponentFns().playerSvg({ body: '#fff', shine: '#000' }, '<script>'));
    assert.doesNotMatch(svg, /script/);
});

test('without WebGL there is no 2D fallback', () => {
    const elements = {
        'oa-pitch-3d-wrap': { hidden: true },
        'oa-pitch-3d-canvas': {},
        'oa-pitch-unavailable': { hidden: true }
    };
    vm.runInNewContext(opponent, {
        window: { GM_OPPONENT_SLOTS: [{ zone: 64 }], GM_OPPONENT_GK_ZONE: 64 },
        document: { readyState: 'complete', getElementById: id => elements[id], createElement: () => ({ getContext: () => null }) }
    });
    assert.equal(elements['oa-pitch-unavailable'].hidden, false);
    assert.equal(elements['oa-pitch-3d-wrap'].hidden, true);
    assert.doesNotMatch(opponent, /oa-pitch-2d|oa-pitch-3d-toggle/);
});

test('renderer failure keeps textual alternative and no uncaught exception', () => {
    const elements = {
        'oa-pitch-3d-wrap': { hidden: true },
        'oa-pitch-3d-canvas': {},
        'oa-pitch-unavailable': { hidden: true }
    };
    const probe = "    buildScene = function () { throw new Error('renderer failed'); };\n";
    vm.runInNewContext(opponent.replace("    if (d.readyState === 'loading') {", probe + "    if (d.readyState === 'loading') {"), {
        window: { THREE: {}, WebGLRenderingContext() {}, GM_OPPONENT_SLOTS: [{ zone: 64 }], GM_OPPONENT_GK_ZONE: 64 },
        document: { readyState: 'complete', getElementById: id => elements[id], createElement: () => ({ getContext: () => ({}) }) }
    });
    assert.equal(elements['oa-pitch-unavailable'].hidden, false);
    assert.equal(elements['oa-pitch-3d-wrap'].hidden, true);
});
