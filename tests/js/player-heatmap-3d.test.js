'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/player/pitch-heatmap-3d.js'), 'utf8');

test('3D goalposts sit on painted end lines, not plane edges', () => {
    const win = {};
    const probe = '    w.__goalLineZ = goalLineZ;\n';
    vm.runInNewContext(source.replace("    if (d.readyState === 'loading') {", probe + "    if (d.readyState === 'loading') {"), {
        window: win,
        document: { readyState: 'loading', addEventListener() {} }
    });
    const planeH = 6;
    const textureAspect = 512 / Math.round(512 * 1.42);
    const borderInset = planeH * textureAspect * (2 / 70);
    assert.ok(Math.abs(win.__goalLineZ(planeH, textureAspect) - (planeH / 2 - borderInset)) < 1e-12);
    assert.match(source, /addGoal\(scene, -endLineZ, planeW\)/);
    assert.match(source, /addGoal\(scene, endLineZ, planeW\)/);
});

test('3D starts without a hidden 2D grid or toggle', () => {
    const elements = Object.fromEntries(['player-heat-values', 'player-heat-unavailable', 'player-heat-3d-wrap', 'player-heat-3d-canvas']
        .map(id => [id, { hidden: id === 'player-heat-3d-wrap',
            addEventListener(_name, handler) { this.click = handler; } }]));
    elements['player-heat-3d-canvas'].parentElement = elements['player-heat-3d-wrap'];
    const win = { GM_PLAYER_HEATMAP: [], THREE: {}, WebGLRenderingContext: function () {} };
    const probe = '    var builds = 0; buildScene = function (container) { if (container.parentElement.hidden) { throw new Error("hidden pitch"); } builds++; }; w.__builds = function () { return builds; };\n';
    vm.runInNewContext(source.replace("    if (d.readyState === 'loading') {", probe + "    if (d.readyState === 'loading') {"), {
        window: win,
        document: {
            readyState: 'complete', getElementById: id => elements[id],
            createElement: () => ({ getContext: () => ({}) })
        }
    });
    assert.equal(elements['player-heat-3d-wrap'].hidden, false);
    assert.equal(elements['player-heat-unavailable'].hidden, true);
    assert.equal(elements['player-heat-values'].open, false);
    assert.equal(win.__builds(), 1);
});

test('without WebGL only values table remains available', () => {
    const elements = {
        'player-heat-values': { open: false },
        'player-heat-unavailable': { hidden: true },
        'player-heat-3d-wrap': { hidden: true },
        'player-heat-3d-canvas': {}
    };
    vm.runInNewContext(source, {
        window: { GM_PLAYER_HEATMAP: [] },
        document: {
            readyState: 'complete', getElementById: id => elements[id],
            createElement: () => ({ getContext: () => null })
        }
    });
    assert.equal(elements['player-heat-values'].open, true);
    assert.equal(elements['player-heat-unavailable'].hidden, false);
    assert.equal(elements['player-heat-3d-wrap'].hidden, true);
});

test('3D picking maps texture UV to all 64 server zones', () => {
    const win = {};
    vm.runInNewContext(source.replace("    if (d.readyState === 'loading') {", "    w.__zone = heatmapZone;\n    if (d.readyState === 'loading') {"), {
        window: win, document: { readyState: 'loading', addEventListener() {} }
    });
    for (let row = 0; row < 9; row++) {
        for (let col = 0; col < 7; col++) {
            assert.equal(win.__zone((col + .5) / 7, 1 - (row + .5) * .89 / 9), row * 7 + col + 1);
        }
    }
    assert.equal(win.__zone(.5, .05), 64);
    assert.equal(win.__zone(.1, .05), null);
    assert.equal(win.__zone(-.1, .5), null);
});
