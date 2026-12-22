'use strict';
// SIP-0306 Phase 3: buffered interpolation of the 4 Hz "positions" SSE stream (Phase 2).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');

function load(reducedMotion) {
    const window = {
        location: { search: '' }, localStorage: { getItem: () => null },
        matchMedia: reducedMotion ? () => ({ matches: true }) : undefined,
        GMCombiPitch: { lineups: () => ({ home: {}, away: {} }), setTactic: () => {} },
        requestAnimationFrame: () => 1, cancelAnimationFrame: () => {}
    };
    const hook = `    w.__bufferTest = {
        init: function () {
            active = true;
            ballMesh = { userData: {}, position: { x: 0, y: BALL_RADIUS, z: 0 } };
            playerMeshes = [
                { pid: 1, side: 'home', gk: true, mesh: { visible: true } },
                { pid: 2, side: 'home', gk: false, mesh: { visible: true } }
            ];
        },
        feed: feedPositions, resetBuffer: resetPositionBuffer, bufferedAt: bufferedPositionFrameAt,
        suspended: positionsSuspended, setSubQueued: function (v) { subQueue = v ? [{}] : []; },
        bufferLength: function () { return positionBuffer.length; },
        setBufferRaw: function (samples) { positionBuffer = samples; },
        meshTargets: function () { return playerMeshes.map(function (p) { return { pid: p.pid, tX: p.tX, tZ: p.tZ }; }); }
    };\n`;
    vm.runInNewContext(source.replace('    w.GMPitch3D = {', hook + '    w.GMPitch3D = {'), {
        window, document: { readyState: 'loading', addEventListener() {}, getElementById: () => null }
    });
    window.__bufferTest.init();
    return window.__bufferTest;
}

function frame(ballX, p1x, p2x) {
    return { ball_x: ballX, ball_y: 0.5, players: [
        { id: 1, side: 'home', gk: true, x: p1x, y: 0.5 },
        { id: 2, side: 'home', gk: false, x: p2x, y: 0.5 }
    ] };
}

test('feed buffers samples and caps length', () => {
    const h = load(false);
    for (let i = 0; i < 20; i++) { h.feed(frame(0.1 * i, 0.1 * i, 0.1 * i)); }
    assert.ok(h.bufferLength() <= 12, 'buffer must be capped (POSITION_BUFFER_MAX_SAMPLES)');
});

test('bufferedAt holds the earliest sample before the buffer starts', () => {
    const h = load(false);
    const t0 = Date.now();
    h.feed(frame(0.2, 0.2, 0.2));
    const got = h.bufferedAt(t0 - 1000);
    assert.equal(got.ball_x, 0.2);
});

test('bufferedAt interpolates linearly between two bracketing samples', () => {
    const h = load(false);
    h.setBufferRaw([
        { t: 1000, frame: frame(0.0, 0.0, 0.0) },
        { t: 1200, frame: frame(1.0, 1.0, 1.0) }
    ]);
    const quarter = h.bufferedAt(1050); // 1000 + 0.25 * 200
    assert.ok(Math.abs(quarter.ball_x - 0.25) < 1e-9, `want ~0.25, got ${quarter.ball_x}`);
    const half = h.bufferedAt(1100);
    assert.ok(Math.abs(half.ball_x - 0.5) < 1e-9, `want ~0.5, got ${half.ball_x}`);
    assert.ok(Math.abs(half.players[0].x - 0.5) < 1e-9, 'per-player fields interpolate the same way as the ball');
});

test('bufferedAt holds a player present in only one bracketing sample (substitute/red card)', () => {
    const h = load(false);
    const withExtra = frame(1.0, 1.0, 1.0);
    withExtra.players.push({ id: 3, side: 'home', gk: false, x: 0.9, y: 0.5 }); // only in the later sample
    h.setBufferRaw([
        { t: 1000, frame: frame(0.0, 0.0, 0.0) },
        { t: 1200, frame: withExtra }
    ]);
    const mid = h.bufferedAt(1100);
    const extra = mid.players.find(p => p.id === 3);
    assert.ok(extra, 'a player missing from the earlier sample must still appear, not vanish');
    assert.equal(extra.x, 0.9, 'taken as-is from the sample that has it, not interpolated from nothing');
});

test('feed is suspended (and clears the buffer) while a substitution is staged', () => {
    const h = load(false);
    h.feed(frame(0.3, 0.3, 0.3));
    assert.equal(h.bufferLength(), 1);
    h.setSubQueued(true);
    assert.equal(h.suspended(), true);
    h.feed(frame(0.4, 0.4, 0.4));
    assert.equal(h.bufferLength(), 0, 'suspending must drop whatever was buffered, not just skip the new sample');
    h.setSubQueued(false);
    h.feed(frame(0.5, 0.5, 0.5));
    assert.equal(h.bufferLength(), 1, 'resumes buffering once no longer suspended');
});

test('feed never buffers anything under prefers-reduced-motion', () => {
    const h = load(true);
    h.feed(frame(0.6, 0.6, 0.6));
    assert.equal(h.bufferLength(), 0);
});

test('resetBuffer drops every sample (reconnect safety)', () => {
    const h = load(false);
    h.feed(frame(0.1, 0.1, 0.1));
    h.feed(frame(0.2, 0.2, 0.2));
    assert.equal(h.bufferLength(), 2);
    h.resetBuffer();
    assert.equal(h.bufferLength(), 0);
});

test('bufferedAt extrapolates briefly past the last sample, then holds', () => {
    const h = load(false);
    h.setBufferRaw([
        { t: 1000, frame: frame(0.10, 0.10, 0.10) },
        { t: 1250, frame: frame(0.20, 0.20, 0.20) } // velocity: +0.10 ball_x per 250ms
    ]);
    const justBeyond = h.bufferedAt(1300); // 50ms past the last sample, within the 250ms cap
    assert.ok(Math.abs(justBeyond.ball_x - 0.22) < 1e-9, `want ~0.22, got ${justBeyond.ball_x}`);
    const atCap = h.bufferedAt(1500); // exactly POSITION_MAX_EXTRAPOLATION_MS past the last sample
    assert.ok(Math.abs(atCap.ball_x - 0.30) < 1e-9, `want ~0.30, got ${atCap.ball_x}`);
    const farBeyond = h.bufferedAt(11000); // far past the cap: must hold, never keep extrapolating
    assert.equal(farBeyond.ball_x, 0.20, 'past the extrapolation cap it must hold the last known sample');
});
