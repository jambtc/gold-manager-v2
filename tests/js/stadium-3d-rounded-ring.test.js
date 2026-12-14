'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

// SIP-0271 (2nd revision): the stand is a rounded-rectangle ring (close to an oval), not a
// squared-off box — built via THREE.Shape + ExtrudeGeometry. These tests stub Shape/
// ExtrudeGeometry to pin the construction (closed path, 4 rounded corners, one inner hole,
// correct extrude depth) without a real WebGL/Three.js runtime.
function loadHooks() {
    class FakeShape {
        constructor() {
            this.calls = [];
            this.holes = [];
        }
        moveTo(x, y) { this.calls.push(['moveTo', x, y]); return this; }
        lineTo(x, y) { this.calls.push(['lineTo', x, y]); return this; }
        absarc(x, y, r, start, end, ccw) { this.calls.push(['absarc', x, y, r, start, end, ccw]); return this; }
    }
    class FakeExtrudeGeometry {
        constructor(shape, options) { this.shape = shape; this.options = options; }
    }

    const windowStub = {
        THREE: { Shape: FakeShape, ExtrudeGeometry: FakeExtrudeGeometry }
    };
    const documentStub = { readyState: 'loading', addEventListener() {} };
    const source = fs.readFileSync(path.join(root, 'web/bundles/stadium/stadium-3d.js'), 'utf8');
    const hook = '    function buildScene(container, level, amenities) {';
    assert.ok(source.includes(hook), 'hook point for test exposure not found — stadium-3d.js structure changed');
    const patched = source.replace(
        hook,
        '    window.__stadiumRingTestHooks = { roundedRectShape: roundedRectShape, roundedRingGeometry: roundedRingGeometry };\n' + hook
    );
    vm.runInNewContext(patched, { window: windowStub, document: documentStub });
    return windowStub.__stadiumRingTestHooks;
}

test('roundedRectShape draws a closed path with exactly 4 rounded corners', () => {
    const hooks = loadHooks();
    const shape = hooks.roundedRectShape({ Shape: class { constructor() { this.calls = []; this.holes = []; } moveTo(...a) { this.calls.push(['moveTo', ...a]); return this; } lineTo(...a) { this.calls.push(['lineTo', ...a]); return this; } absarc(...a) { this.calls.push(['absarc', ...a]); return this; } } }, 4, 5, 1.2);
    const arcs = shape.calls.filter((c) => c[0] === 'absarc');
    const lines = shape.calls.filter((c) => c[0] === 'lineTo');
    assert.equal(arcs.length, 4, 'one quarter-circle per corner');
    assert.equal(lines.length, 4, 'one straight side between each pair of corners');
    assert.equal(shape.calls[0][0], 'moveTo', 'path starts with a moveTo (closed shape)');
});

test('roundedRectShape clamps the radius so it never exceeds the half-extents', () => {
    const hooks = loadHooks();
    const T = { Shape: class { constructor() { this.calls = []; this.holes = []; } moveTo(...a) { this.calls.push(['moveTo', ...a]); return this; } lineTo(...a) { this.calls.push(['lineTo', ...a]); return this; } absarc(...a) { this.calls.push(['absarc', ...a]); return this; } } };
    const shape = hooks.roundedRectShape(T, 1.0, 1.0, 50);
    const arc = shape.calls.find((c) => c[0] === 'absarc');
    assert.ok(arc[3] <= 1.0, 'clamped radius must not exceed the smaller half-extent');
});

test('roundedRingGeometry extrudes to the given height and adds exactly one inner hole', () => {
    const hooks = loadHooks();
    class T2Shape {
        constructor() { this.calls = []; this.holes = []; }
        moveTo() { return this; } lineTo() { return this; } absarc() { return this; }
    }
    class T2Extrude {
        constructor(shape, options) { this.shape = shape; this.options = options; }
    }
    const geo = hooks.roundedRingGeometry({ Shape: T2Shape, ExtrudeGeometry: T2Extrude }, 4, 5, 1.2, 1.0, 2.5);
    assert.equal(geo.options.depth, 2.5);
    assert.equal(geo.options.bevelEnabled, false);
    assert.equal(geo.shape.holes.length, 1, 'exactly one hole = the inner boundary');
});
