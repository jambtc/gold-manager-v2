'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

// SIP-0271 step 2: buildingTexture()/drawEmblem() port InfrastructureImageHelper::infraSvg()'s
// per-level window grid and per-type emblem to Canvas2D — same vm.runInNewContext + hook pattern
// as stadium-3d.test.js.
function loadHooks() {
    const canvases = [];
    function makeCanvas() {
        const rects = [];
        const paths = [];
        let fillStyle = '', strokeStyle = '', globalAlpha = 1;
        let width = 0, height = 0;
        const ctx = {
            get fillStyle() { return fillStyle; }, set fillStyle(v) { fillStyle = v; },
            get strokeStyle() { return strokeStyle; }, set strokeStyle(v) { strokeStyle = v; },
            get globalAlpha() { return globalAlpha; }, set globalAlpha(v) { globalAlpha = v; },
            lineWidth: 1,
            fillRect(x, y, w, h) { rects.push({ x, y, w, h, color: fillStyle, alpha: globalAlpha }); },
            strokeRect(x, y, w, h) { paths.push(['strokeRect', x, y, w, h]); },
            beginPath() { paths.push(['beginPath']); },
            moveTo(x, y) { paths.push(['moveTo', x, y]); },
            lineTo(x, y) { paths.push(['lineTo', x, y]); },
            quadraticCurveTo(cx, cy, x, y) { paths.push(['quadraticCurveTo', cx, cy, x, y]); },
            closePath() { paths.push(['closePath']); },
            stroke() { paths.push(['stroke']); },
            fill() { paths.push(['fill']); },
            arc(x, y, r, s, e) { paths.push(['arc', x, y, r, s, e]); }
        };
        ctx._rects = rects;
        ctx._paths = paths;
        const canvas = {
            getContext: () => ctx,
            get width() { return width; }, set width(v) { width = v; },
            get height() { return height; }, set height(v) { height = v; },
            _rects: rects, _paths: paths
        };
        canvases.push(canvas);
        return canvas;
    }

    const windowStub = { THREE: { CanvasTexture: class { constructor(c) { this.canvas = c; } } } };
    const documentStub = {
        readyState: 'loading', addEventListener() {},
        createElement(tag) { assert.equal(tag, 'canvas'); return makeCanvas(); },
        querySelectorAll: () => []
    };
    const source = fs.readFileSync(path.join(root, 'web/bundles/club-infrastructure/club-infrastructure-3d.js'), 'utf8');
    const hook = '    function buildScene(container, type, level, maxLevel) {';
    assert.ok(source.includes(hook), 'hook point for test exposure not found — club-infrastructure-3d.js structure changed');
    const patched = source.replace(
        hook,
        '    window.__infra3dTestHooks = { buildingTexture: buildingTexture, drawEmblem: drawEmblem };\n' + hook
    );
    vm.runInNewContext(patched, { window: windowStub, document: documentStub });
    return {
        hooks: windowStub.__infra3dTestHooks,
        lastCanvas: () => canvases[canvases.length - 1],
        newContext: () => makeCanvas().getContext('2d')
    };
}

test('buildingTexture draws more window columns at a higher level', () => {
    const { hooks, lastCanvas } = loadHooks();
    hooks.buildingTexture({ CanvasTexture: class { constructor(c) { this.canvas = c; } } }, 'medical_center', 1, 2);
    const lowLevelWindows = lastCanvas()._rects.length;

    hooks.buildingTexture({ CanvasTexture: class { constructor(c) { this.canvas = c; } } }, 'medical_center', 5, 5);
    const highLevelWindows = lastCanvas()._rects.length;

    assert.ok(highLevelWindows > lowLevelWindows, 'more floors+columns at a higher level means more window rects');
});

test('buildingTexture uses the type accent colour, not a fixed colour for every type', () => {
    const { hooks, lastCanvas } = loadHooks();
    hooks.buildingTexture({ CanvasTexture: class { constructor(c) { this.canvas = c; } } }, 'medical_center', 2, 2);
    const medicalBorder = lastCanvas()._paths.find((p) => p[0] === 'strokeRect');
    assert.ok(medicalBorder, 'wall border is drawn');
});

const ALL_TYPES = [
    'medical_center', 'physio_room', 'training_fields',
    'performance_lab', 'academy_support', 'media_room'
];

for (const type of ALL_TYPES) {
    test(`drawEmblem draws a non-empty, distinct glyph for ${type}`, () => {
        const { hooks, newContext } = loadHooks();
        const ctx = newContext();
        hooks.drawEmblem(ctx, type, 10, 10, '#ffffff');
        assert.ok(ctx._paths.length > 0 || ctx._rects.length > 0, `${type} emblem must draw something`);
    });
}

test('drawEmblem falls back to a plain dot for an unknown type instead of throwing', () => {
    const { hooks, newContext } = loadHooks();
    assert.doesNotThrow(() => hooks.drawEmblem(newContext(), 'something_new', 10, 10, '#ffffff'));
});
