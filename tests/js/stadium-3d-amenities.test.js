'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

// SIP-0279 step 2: the 7 stadium amenities render INSIDE the single stadium 3D scene (no more
// per-card previews). These tests pin the structural shape of each builder (piece counts growing
// with level, nothing drawn at level 0) using the same vm.runInNewContext + hook-injection
// technique as stadium-3d-rounded-ring.test.js, without a real WebGL/Three.js runtime.

class Vec3 {
    constructor() { this.x = 0; this.y = 0; this.z = 0; }
    set(x, y, z) { this.x = x; this.y = y; this.z = z; return this; }
    copy(v) { this.x = v.x; this.y = v.y; this.z = v.z; return this; }
}

class Mesh {
    constructor(geometry, material) {
        this.geometry = geometry;
        this.material = material;
        this.position = new Vec3();
        this.rotation = new Vec3();
    }
}

function geo(type, extra) { return Object.assign({ type: type }, extra || {}); }

function makeThree() {
    class FakeShape {
        constructor() { this.calls = []; this.holes = []; }
        moveTo() { return this; } lineTo() { return this; } absarc() { return this; }
    }
    class FakeExtrudeGeometry {
        constructor(shape, options) { this.type = 'Extrude'; this.shape = shape; this.options = options; }
    }
    return {
        Mesh: Mesh,
        BoxGeometry: function (w, h, d) { return geo('Box', { w: w, h: h, d: d }); },
        CylinderGeometry: function (rt, rb, h) { return geo('Cylinder', { rt: rt, rb: rb, h: h }); },
        SphereGeometry: function (r) { return geo('Sphere', { r: r }); },
        CircleGeometry: function (r) { return geo('Circle', { r: r }); },
        PlaneGeometry: function (w, h) { return geo('Plane', { w: w, h: h }); },
        Shape: FakeShape,
        ExtrudeGeometry: FakeExtrudeGeometry,
        MeshStandardMaterial: function (opts) { return Object.assign({ kind: 'standard' }, opts); },
        MeshBasicMaterial: function (opts) { return Object.assign({ kind: 'basic' }, opts); },
        CanvasTexture: function (c) { return { kind: 'texture', canvas: c }; },
        DoubleSide: 'double'
    };
}

function makeScene() {
    return { children: [], add: function (o) { this.children.push(o); } };
}

function makeDocumentStub() {
    return {
        readyState: 'loading', addEventListener() {},
        createElement(tag) {
            assert.equal(tag, 'canvas');
            let width = 0, height = 0;
            const ctx = {
                fillStyle: '', strokeStyle: '', lineWidth: 1,
                fillRect() {}, strokeRect() {}, beginPath() {}, moveTo() {}, lineTo() {}, stroke() {}
            };
            return {
                getContext: () => ctx,
                get width() { return width; }, set width(v) { width = v; },
                get height() { return height; }, set height(v) { height = v; }
            };
        }
    };
}

function loadHooks() {
    const windowStub = { THREE: makeThree() };
    const documentStub = makeDocumentStub();
    const source = fs.readFileSync(path.join(root, 'web/bundles/stadium/stadium-3d.js'), 'utf8');
    const hook = '    function buildScene(container, level, amenities) {';
    assert.ok(source.includes(hook), 'hook point for test exposure not found — stadium-3d.js structure changed');
    const patched = source.replace(
        hook,
        '    window.__stadiumAmenityTestHooks = {'
        + ' buildParkingLot: buildParkingLot,'
        + ' buildMuseum: buildMuseum,'
        + ' buildShoppingMall: buildShoppingMall,'
        + ' buildGates: buildGates,'
        + ' buildRoofUpgrade: buildRoofUpgrade,'
        + ' buildHeatedPitchGlow: buildHeatedPitchGlow,'
        + ' buildScreenUpgrade: buildScreenUpgrade,'
        + ' buildAmenities: buildAmenities'
        + ' };\n' + hook
    );
    vm.runInNewContext(patched, { window: windowStub, document: documentStub });
    return windowStub.__stadiumAmenityTestHooks;
}

function boxesWithWidth(scene, w) {
    return scene.children.filter((m) => m.geometry.type === 'Box' && Math.abs(m.geometry.w - w) < 1e-6);
}

function geomsOfType(scene, type) {
    return scene.children.filter((m) => m.geometry.type === type);
}

// ── Parking ──────────────────────────────────────────────────────────────────────────────────

test('buildParkingLot places 4 cars per row-level (level 1 = 4 cars, level 3 = 12 cars)', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene1 = makeScene();
    hooks.buildParkingLot(T, scene1, 1, 4.4);
    const scene3 = makeScene();
    hooks.buildParkingLot(T, scene3, 3, 4.4);
    assert.equal(boxesWithWidth(scene1, 0.42).length, 4, 'level 1: 4 car bodies');
    assert.equal(boxesWithWidth(scene3, 0.42).length, 12, 'level 3: 12 car bodies');
});

test('buildParkingLot adds a lit sign/pole only from level 2', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene1 = makeScene();
    hooks.buildParkingLot(T, scene1, 1, 4.4);
    const scene2 = makeScene();
    hooks.buildParkingLot(T, scene2, 2, 4.4);
    const poles = (s) => s.children.filter((m) => m.geometry.type === 'Cylinder' && Math.abs(m.geometry.rt - 0.02) < 1e-6);
    assert.equal(boxesWithWidth(scene1, 0.16).length, 0, 'no sign at level 1');
    assert.equal(boxesWithWidth(scene2, 0.16).length, 1, 'sign appears at level 2');
    assert.equal(poles(scene2).length, 1, 'one lamp post pole at level 2');
});

// ── Museum ───────────────────────────────────────────────────────────────────────────────────

test('buildMuseum grows from 2 to 4 columns at level 2', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene1 = makeScene();
    hooks.buildMuseum(T, scene1, 1, 4.4, 5.8);
    const scene2 = makeScene();
    hooks.buildMuseum(T, scene2, 2, 4.4, 5.8);
    const columns = (s) => s.children.filter((m) => m.geometry.type === 'Cylinder' && Math.abs(m.geometry.rt - 0.035) < 1e-6);
    assert.equal(columns(scene1).length, 2, 'level 1: 2 columns');
    assert.equal(columns(scene2).length, 4, 'level 2: 4 columns');
});

test('buildMuseum adds a dome and a flag only at level 3', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene2 = makeScene();
    hooks.buildMuseum(T, scene2, 2, 4.4, 5.8);
    const scene3 = makeScene();
    hooks.buildMuseum(T, scene3, 3, 4.4, 5.8);
    assert.equal(geomsOfType(scene2, 'Sphere').length, 0, 'no dome before level 3');
    assert.equal(geomsOfType(scene3, 'Sphere').length, 1, 'dome at level 3');
    assert.equal(geomsOfType(scene3, 'Plane').length, 1, 'flag at level 3');
});

// ── Shopping mall ────────────────────────────────────────────────────────────────────────────

test('buildShoppingMall adds a side wing with its own building texture only from level 2', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const texturedBoxes = (s) => s.children.filter((m) => m.geometry.type === 'Box' && m.material && m.material.map && m.material.map.kind === 'texture');
    const scene1 = makeScene();
    hooks.buildShoppingMall(T, scene1, 1, 4.4, 5.8);
    const scene2 = makeScene();
    hooks.buildShoppingMall(T, scene2, 2, 4.4, 5.8);
    assert.equal(texturedBoxes(scene1).length, 1, 'level 1: just the main body');
    assert.equal(texturedBoxes(scene2).length, 2, 'level 2: main body + side wing');
});

test('buildShoppingMall adds a parking canopy with 2 posts only at level 3', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene2 = makeScene();
    hooks.buildShoppingMall(T, scene2, 2, 4.4, 5.8);
    const scene3 = makeScene();
    hooks.buildShoppingMall(T, scene3, 3, 4.4, 5.8);
    const posts = (s) => geomsOfType(s, 'Cylinder');
    assert.equal(posts(scene2).length, 0, 'no canopy posts before level 3');
    assert.equal(posts(scene3).length, 2, '2 canopy posts at level 3');
});

// ── Gates ────────────────────────────────────────────────────────────────────────────────────

test('buildGates builds one arch (south) at level 1, two arches (south + north) from level 2', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const pillars = (s) => boxesWithWidth(s, 0.08);
    const scene1 = makeScene();
    hooks.buildGates(T, scene1, 1, 5.8);
    const scene2 = makeScene();
    hooks.buildGates(T, scene2, 2, 5.8);
    assert.equal(pillars(scene1).length, 2, 'level 1: 1 arch = 2 pillars');
    assert.equal(pillars(scene2).length, 4, 'level 2: 2 arches = 4 pillars');
});

test('buildGates lights lanterns from level 2 and adds a crest medallion only at level 3', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene1 = makeScene();
    hooks.buildGates(T, scene1, 1, 5.8);
    const scene2 = makeScene();
    hooks.buildGates(T, scene2, 2, 5.8);
    const scene3 = makeScene();
    hooks.buildGates(T, scene3, 3, 5.8);
    assert.equal(geomsOfType(scene1, 'Sphere').length, 0, 'no lanterns at level 1');
    assert.equal(geomsOfType(scene2, 'Sphere').length, 4, '2 lanterns x 2 arches (south+north) at level 2');
    assert.equal(geomsOfType(scene3, 'Circle').length, 2, 'one crest medallion per arch (2 arches) at level 3');
});

// ── Roof upgrade ─────────────────────────────────────────────────────────────────────────────

test('buildRoofUpgrade braces all 4 corners at level 1, adds infill panels at level 2, trusses at level 3', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene1 = makeScene();
    hooks.buildRoofUpgrade(T, scene1, 1, 4.4, 5.8, 1.5);
    const scene2 = makeScene();
    hooks.buildRoofUpgrade(T, scene2, 2, 4.4, 5.8, 1.5);
    const scene3 = makeScene();
    hooks.buildRoofUpgrade(T, scene3, 3, 4.4, 5.8, 1.5);
    assert.equal(boxesWithWidth(scene1, 0.55).length, 4, 'level 1: 4 corner struts');
    assert.equal(geomsOfType(scene1, 'Plane').length, 0, 'no infill panels before level 2');
    assert.equal(geomsOfType(scene2, 'Plane').length, 4, 'level 2: 4 corner infill panels');
    assert.equal(geomsOfType(scene3, 'Cylinder').length, 8, 'level 3: 8 ring trusses');
});

// ── Heated pitch ─────────────────────────────────────────────────────────────────────────────

test('buildHeatedPitchGlow draws only the glow ring at level 1', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene1 = makeScene();
    hooks.buildHeatedPitchGlow(T, scene1, 1, 2.6, 4.0);
    assert.equal(scene1.children.length, 1, 'level 1: just the glow ring mesh');
    assert.equal(scene1.children[0].geometry.type, 'Extrude', 'glow ring reuses the rounded-ring extrude geometry');
});

test('buildHeatedPitchGlow adds 5 pipe lines at level 2 and 4 steam puffs at level 3', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene2 = makeScene();
    hooks.buildHeatedPitchGlow(T, scene2, 2, 2.6, 4.0);
    const scene3 = makeScene();
    hooks.buildHeatedPitchGlow(T, scene3, 3, 2.6, 4.0);
    assert.equal(geomsOfType(scene2, 'Plane').length, 5, 'level 2: 5 underfloor pipe lines');
    assert.equal(geomsOfType(scene3, 'Sphere').length, 4, 'level 3: 4 steam puffs, one per pitch corner');
});

// ── Screen upgrade ───────────────────────────────────────────────────────────────────────────

test('buildScreenUpgrade builds just the screen+frame at level 1, truss legs from level 2, flanking screens at level 3', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene1 = makeScene();
    hooks.buildScreenUpgrade(T, scene1, 1, 4.4, 1.5);
    const scene2 = makeScene();
    hooks.buildScreenUpgrade(T, scene2, 2, 4.4, 1.5);
    const scene3 = makeScene();
    hooks.buildScreenUpgrade(T, scene3, 3, 4.4, 1.5);
    assert.equal(scene1.children.length, 2, 'level 1: screen box + frame plane');
    assert.equal(geomsOfType(scene2, 'Cylinder').length, 2, 'level 2: 2 truss legs');
    assert.equal(boxesWithWidth(scene3, 0.04).length, 2, 'level 3: 2 small flanking screens');
});

// ── Dispatcher ───────────────────────────────────────────────────────────────────────────────

test('buildAmenities draws nothing when every amenity is at level 0', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene = makeScene();
    hooks.buildAmenities(T, scene, {
        parking: 0, museum: 0, shopping_mall: 0, gates: 0,
        roof_upgrade: 0, heated_pitch: 0, screen_upgrade: 0
    }, 4.4, 5.8, 1.5, 2.6, 4.0);
    assert.equal(scene.children.length, 0);
});

test('buildAmenities draws nothing at all when no amenities map is given', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene = makeScene();
    hooks.buildAmenities(T, scene, null, 4.4, 5.8, 1.5, 2.6, 4.0);
    assert.equal(scene.children.length, 0);
});

test('buildAmenities only builds the types with level > 0', () => {
    const hooks = loadHooks();
    const T = makeThree();
    const scene = makeScene();
    hooks.buildAmenities(T, scene, { parking: 1 }, 4.4, 5.8, 1.5, 2.6, 4.0);
    // Parking at level 1: 1 ground plane + 4 cars * 6 parts (body+cabin+4 wheels) = 25.
    assert.equal(scene.children.length, 1 + 4 * 6);
});
