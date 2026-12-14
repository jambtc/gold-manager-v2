'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');

for (const kind of ['player', 'opponent']) {
    const prefix = kind === 'player' ? 'player-heat' : 'oa-pitch';
    const file = kind === 'player' ? 'web/bundles/player/pitch-heatmap-3d.js' : 'web/bundles/fixture/opponent-pitch-3d.js';
    const source = fs.readFileSync(path.join(root, file), 'utf8');
    const view = fs.readFileSync(path.join(root, kind === 'player' ? 'views/player/view.php' : 'views/fixture/opponent-analysis.php'), 'utf8');

    test(`${kind} no longer renders a 2D grid or toggle`, () => {
        assert.doesNotMatch(view, /pitch-container|pitch-grid|pitch-zone|3d-toggle/);
        assert.doesNotMatch(source, new RegExp(`${prefix}-2d|${prefix}-3d-toggle`));
        assert.match(view, new RegExp(`${prefix}-unavailable`));
        if (kind === 'player') {
            assert.match(view, /foreach \(\$heatmapCells as \$cell\)/);
            for (const key of ['base', 'bonusQ', 'bonusC', 'total']) {
                assert.ok(view.includes(`$cell['${key}']`));
            }
        }
    });

    for (const failure of ['cdn', 'renderer']) {
        test(`${kind} ${failure} failure retains non-graphical data`, () => {
            const elements = {
                [`${prefix}-3d-canvas`]: {}, [`${prefix}-3d-wrap`]: { hidden: true },
                [`${prefix}-unavailable`]: { hidden: true }, 'player-heat-values': { open: false }
            };
            const window = {
                WebGLRenderingContext() {}, GM_PLAYER_HEATMAP: [],
                GM_OPPONENT_SLOTS: [{ zone: 64 }], GM_OPPONENT_GK_ZONE: 64
            };
            if (failure === 'renderer') { window.THREE = {}; }
            const probe = "    buildScene = function () { throw new Error('renderer unavailable'); };\n";
            vm.runInNewContext(source.replace("    if (d.readyState === 'loading') {", probe + "    if (d.readyState === 'loading') {"), {
                window,
                document: {
                    readyState: 'complete', getElementById: id => elements[id],
                    createElement: tag => tag === 'canvas' ? { getContext: () => ({}) } : {},
                    head: { appendChild(script) { script.onerror(); } }
                }
            });
            assert.equal(elements[`${prefix}-3d-wrap`].hidden, true);
            assert.equal(elements[`${prefix}-unavailable`].hidden, false);
            if (kind === 'player') { assert.equal(elements['player-heat-values'].open, true); }
        });
    }
}
