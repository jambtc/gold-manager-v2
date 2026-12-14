'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

// SIP-0271: the stadium 3D pitch is now a rectangle (not a circle) and the stand carries a
// seat-row texture (not a flat colour) — these tests pin the two canvas-drawing functions behind
// that change, same vm.runInNewContext + hook-injection technique as pitch-3d-goal-ui.test.js.
function loadHooks() {
    const canvases = [];
    function makeCanvas() {
        const rects = [];
        const strokes = [];
        const arcs = [];
        let width = 0, height = 0;
        const ctx = {
            fillStyle: '', strokeStyle: '', lineWidth: 1,
            fillRect(x, y, w, h) { rects.push({ x, y, w, h, color: ctx.fillStyle }); },
            strokeRect(x, y, w, h) { strokes.push({ x, y, w, h }); },
            beginPath() {}, moveTo() {}, lineTo() {}, stroke() { strokes.push({ type: 'line' }); },
            arc(x, y, r) { arcs.push({ x, y, r }); }
        };
        const canvas = {
            getContext: () => ctx,
            get width() { return width; }, set width(v) { width = v; },
            get height() { return height; }, set height(v) { height = v; },
            _rects: rects, _strokes: strokes, _arcs: arcs
        };
        canvases.push(canvas);
        return canvas;
    }

    const windowStub = {
        THREE: {
            CanvasTexture: class { constructor(c) { this.canvas = c; } },
            RepeatWrapping: 'repeat'
        }
    };
    const documentStub = {
        readyState: 'loading', addEventListener() {},
        createElement(tag) {
            assert.equal(tag, 'canvas');
            return makeCanvas();
        }
    };
    const source = fs.readFileSync(path.join(root, 'web/bundles/stadium/stadium-3d.js'), 'utf8');
    const hook = '    function wire() {';
    assert.ok(source.includes(hook), 'hook point for test exposure not found — stadium-3d.js structure changed');
    const patched = source.replace(
        hook,
        '    window.__stadium3dTestHooks = { pitchTexture: pitchTexture, seatTexture: seatTexture };\n' + hook
    );
    vm.runInNewContext(patched, { window: windowStub, document: documentStub });
    return { hooks: windowStub.__stadium3dTestHooks, lastCanvas: () => canvases[canvases.length - 1] };
}

test('pitchTexture draws a rectangle sized to halfX/halfZ, not a square/circle canvas', () => {
    const { hooks, lastCanvas } = loadHooks();
    hooks.pitchTexture(windowThree(), 2.6, 4.0);
    const canvas = lastCanvas();
    assert.equal(canvas.width, Math.round(2.6 * 2 * 160));
    assert.equal(canvas.height, Math.round(4.0 * 2 * 160));
    assert.ok(canvas.height > canvas.width, 'pitch is taller (length) than wide — a real pitch, not a square');
});

test('pitchTexture draws a border, a halfway line and a centre circle', () => {
    const { hooks, lastCanvas } = loadHooks();
    hooks.pitchTexture(windowThree(), 2.6, 4.0);
    const canvas = lastCanvas();
    assert.equal(canvas._strokes.filter((s) => s.w !== undefined).length, 5, 'border and both penalty/goal areas');
    assert.ok(canvas._arcs.length >= 1, 'centre circle drawn via arc()');
});

test('pitchTexture has twelve alternating mowing bands at high resolution', () => {
    const { hooks, lastCanvas } = loadHooks();
    hooks.pitchTexture(windowThree(), 2.6, 4.0);
    const canvas = lastCanvas();
    assert.equal(canvas._rects.length, 12);
    assert.equal(new Set(canvas._rects.map(r => r.color)).size, 2);
    assert.ok(canvas.width >= 800 && canvas.height >= 1200);
});

test('seatTexture draws many individual seat rectangles, not a single flat fill', () => {
    const { hooks, lastCanvas } = loadHooks();
    hooks.seatTexture(windowThree());
    const canvas = lastCanvas();
    // 1 base fill + 24 cols * 6 rows of seats.
    assert.equal(canvas._rects.length, 1 + 24 * 6);
    const colors = new Set(canvas._rects.slice(1).map((r) => r.color));
    assert.ok(colors.size > 1, 'seat blocks use more than one colour (a visible pattern, not a flat wall)');
});

test('seatTexture canvas tiles cleanly (RepeatWrapping) rather than being stretched over one wall', () => {
    const { hooks } = loadHooks();
    const tex = hooks.seatTexture(windowThree());
    assert.equal(tex.wrapS, 'repeat');
    assert.equal(tex.wrapT, 'repeat');
});

function windowThree() {
    return { CanvasTexture: class { constructor(c) { this.canvas = c; } }, RepeatWrapping: 'repeat' };
}
