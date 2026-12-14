'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(
    path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8'
);
const exportHook = '    w.GMPitch3D = {';
assert.ok(script.includes(exportHook));
const windowStub = {
    location: { search: '' },
    localStorage: { getItem: () => null }
};
vm.runInNewContext(
    script.replace(exportHook,
        '    w.__pitchBandsTest = { staticFrameOf, constrainFrames, bandBounds, frameWorldOf, pitchFov };\n' + exportHook),
    { window: windowStub, document: { readyState: 'loading', addEventListener() {} } }
);
const { staticFrameOf, constrainFrames, bandBounds, frameWorldOf, pitchFov } = windowStub.__pitchBandsTest;

test('static home and away cells use mirrored ten-stripe coordinates', () => {
    // Away cells in the shared DOM are already rotated 180 degrees.
    const homeForward = staticFrameOf({ side: 'home', zone: 4, gk: false });
    const awayForward = staticFrameOf({ side: 'away', zone: 60, gk: false });
    const homeDefender = staticFrameOf({ side: 'home', zone: 60, gk: false });
    const awayDefender = staticFrameOf({ side: 'away', zone: 4, gk: false });
    assert.equal(homeForward.x, 0.74);
    assert.equal(awayForward.x, 0.26);
    assert.equal(homeDefender.x, 0.15);
    assert.equal(awayDefender.x, 0.85);
    const homeGK = staticFrameOf({ side: 'home', gk: true });
    const awayGK = staticFrameOf({ side: 'away', gk: true });
    assert.equal(homeGK.x, 0.10435);
    assert.ok(Math.abs(awayGK.x - 0.89565) < 1e-9);
    assert.equal(homeGK.y, 0.5);
    assert.equal(awayGK.y, 0.5);
    // Texture: goal area spans .055 of plane length; field line is at frame .08.
    const goalAreaFront = 0.08 + 0.055 * (0.5 - 0.08) / (0.5 - 0.04 * 64 / 100);
    assert.ok(Math.abs(homeGK.x - (0.08 + goalAreaFront) / 2) < 0.0001);
    assert.ok(Math.abs(awayGK.x - (1 - (0.08 + goalAreaFront) / 2)) < 0.0001);
    assert.equal(frameWorldOf(homeForward).z, -frameWorldOf(awayForward).z);
});

test('all lines stay in their bands at both possession extremes', () => {
    for (const depth of [0, 0.5, 1]) {
        const frames = [];
        for (const side of ['home', 'away']) {
            for (const line of ['gk', 'defense', 'midfield', 'attack']) {
                frames.push({ side, line, x: side === 'home' ? 1 : 0 });
            }
        }
        constrainFrames(frames, depth);
        for (const frame of frames) {
            const [low, high] = bandBounds(frame.line, frame.side);
            assert.ok(frame.x >= low && frame.x <= high, JSON.stringify(frame));
        }
    }
});

test('midfields cannot cross and forwards stop at opposing defenders', () => {
    for (const depth of [0, 0.5, 1]) {
        const frames = [
            { side: 'home', line: 'defense', x: 0.27 },
            { side: 'home', line: 'midfield', x: 0.99 },
            { side: 'home', line: 'attack', x: 0.79 },
            { side: 'away', line: 'defense', x: 0.73 },
            { side: 'away', line: 'midfield', x: 0.01 },
            { side: 'away', line: 'attack', x: 0.21 }
        ];
        constrainFrames(frames, depth);
        assert.ok(frames[1].x + 0.01 <= frames[4].x - 0.01);
        assert.ok(frames[2].x <= frames[3].x - 0.01 + 1e-9);
        assert.ok(frames[5].x >= frames[0].x + 0.01 - 1e-9);
    }
});

test('no opposing defenders leaves the fixed attacker band in force', () => {
    const frames = [
        { side: 'home', line: 'attack', x: 0.95 },
        { side: 'away', line: 'midfield', x: 0.5 }
    ];
    constrainFrames(frames, 1);
    assert.equal(frames[0].x, 0.8);
});

test('narrow viewport keeps more top-down field inside the canvas', () => {
    assert.equal(pitchFov(1.25), 38);
    assert.ok(pitchFov(0.54) > 50 && pitchFov(0.54) < 65);
});
