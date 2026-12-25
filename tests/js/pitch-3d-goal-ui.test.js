'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

test('centre reset reaches 3D renderer without a hidden 2D ball', () => {
    const forwarded = [];
    const windowStub = { GMPitch3D: { onTick: (...args) => forwarded.push(args) } };
    const documentStub = { getElementById: () => null };
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/live-replay-common.js'), 'utf8');
    vm.runInNewContext(source, { window: windowStub, document: documentStub });
    windowStub.GMCombiPitch.moveBall(50, '', '');
    assert.deepEqual(forwarded[0].slice(0, 3), [50, '', '']);
});

test('camera controls follow the canvas in the shared pitch markup', () => {
    const partial = fs.readFileSync(path.join(root, 'views/fixture/_pitch_grid_combined.php'), 'utf8');
    const pitch = partial.indexOf('id="pitch-3d-canvas"');
    const sliders = partial.indexOf('id="pitch-3d-controls"');
    const lineups = partial.indexOf('id="pitch-lineups"');
    assert.ok(pitch >= 0 && pitch < sliders && sliders < lineups);
    assert.doesNotMatch(partial, /pitch-2d-wrap|pitch-grid-combined|pitch-3d-toggle/);
    for (const view of ['views/fixture/live.php', 'views/fixture/replay.php', 'views/public/replay.php']) {
        const source = fs.readFileSync(path.join(root, view), 'utf8');
        assert.ok(source.includes('_pitch_grid_combined') || source.includes('_formations_and_scorers') || source.includes('_replay_shell'));
        assert.ok(!source.includes('id="pitch-3d-controls"'), view);
    }
});
