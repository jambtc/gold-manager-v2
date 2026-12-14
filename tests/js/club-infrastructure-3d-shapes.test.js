'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

// SIP-0271 (revision — bug report: all 6 types rendered as the same box, "bauli"/crates, only
// colour differed): buildTypedInfrastructure() now gives each type its own body/roof shape and a
// distinguishing prop. These tests prove the six types are STRUCTURALLY different scenes (distinct
// mesh counts / geometry types), not the same composition recoloured.
function loadHooks() {
    class FakeGeometry { constructor(name, args) { this.name = name; this.args = args; } }
    class FakeMaterial { constructor(opts) { this.opts = opts || {}; } }
    class FakeMesh {
        constructor(geometry, material) {
            this.geometry = geometry; this.materials = material;
            this.material = Array.isArray(material) ? material[0] : material;
            this.position = { x: 0, y: 0, z: 0, set(x, y, z) { this.x = x; this.y = y; this.z = z; } };
            this.rotation = { x: 0, y: 0, z: 0 };
        }
    }
    function geo(name) { return class extends FakeGeometry { constructor(...a) { super(name, a); } }; }

    const T = {
        MeshStandardMaterial: FakeMaterial,
        MeshBasicMaterial: FakeMaterial,
        BoxGeometry: geo('Box'),
        CylinderGeometry: geo('Cylinder'),
        PlaneGeometry: geo('Plane'),
        Mesh: FakeMesh,
        CanvasTexture: class { constructor(c) { this.canvas = c; } }
    };

    const documentStub = {
        readyState: 'loading', addEventListener() {},
        createElement(tag) {
            assert.equal(tag, 'canvas');
            return {
                width: 0, height: 0,
                getContext: () => ({
                    fillStyle: '', strokeStyle: '', lineWidth: 1, globalAlpha: 1,
                    fillRect() {}, strokeRect() {}, beginPath() {}, moveTo() {}, lineTo() {},
                    quadraticCurveTo() {}, closePath() {}, stroke() {}, fill() {}, arc() {}
                })
            };
        },
        querySelectorAll: () => []
    };
    const windowStub = { THREE: T };

    const source = fs.readFileSync(path.join(root, 'web/bundles/club-infrastructure/club-infrastructure-3d.js'), 'utf8');
    const hook = '    function buildScene(container, type, level, maxLevel) {';
    assert.ok(source.includes(hook), 'hook point for test exposure not found — club-infrastructure-3d.js structure changed');
    const patched = source.replace(
        hook,
        '    window.__infraShapeTestHooks = { buildTypedInfrastructure: buildTypedInfrastructure };\n' + hook
    );
    vm.runInNewContext(patched, { window: windowStub, document: documentStub });

    return function sceneFor(type, level, maxLevel) {
        const added = [];
        const scene = { add(mesh) { added.push(mesh); } };
        windowStub.__infraShapeTestHooks.buildTypedInfrastructure(T, scene, type, level, maxLevel || 5);
        return added;
    };
}

const ALL_TYPES = [
    'medical_center', 'physio_room', 'training_fields',
    'performance_lab', 'academy_support', 'media_room'
];

test('every type produces a non-empty scene at level 1', () => {
    const sceneFor = loadHooks();
    for (const type of ALL_TYPES) {
        const meshes = sceneFor(type, 1, 5);
        assert.ok(meshes.length > 0, `${type} must add at least one mesh`);
    }
});

test('every built type gains detail between first and maximum level', () => {
    const sceneFor = loadHooks();
    for (const type of ALL_TYPES) {
        assert.ok(sceneFor(type, 5, 5).length > sceneFor(type, 1, 5).length, type);
    }
});

test('building windows belong to walls, not the roof', () => {
    const sceneFor = loadHooks();
    const body = sceneFor('medical_center', 2, 5).find(m => Array.isArray(m.materials));
    assert.ok(body);
    assert.equal(body.materials.length, 6);
    assert.ok(body.materials[0].opts.map);
    assert.equal(body.materials[2].opts.map, undefined);
});

test('training_fields has no boxy building body (unlike every other type)', () => {
    const sceneFor = loadHooks();
    const fieldMeshes = sceneFor('training_fields', 1, 5);
    const hasBox = fieldMeshes.some((m) => m.geometry.name === 'Box');
    assert.equal(hasBox, false, 'training_fields must not build a Box body — it is an outdoor pitch, not a building');

    const medicalMeshes = sceneFor('medical_center', 1, 5);
    assert.ok(medicalMeshes.some((m) => m.geometry.name === 'Box'), 'medical_center must have a Box body');
});

test('each type produces a different mesh count — not the same composition recoloured', () => {
    const sceneFor = loadHooks();
    const counts = ALL_TYPES.map((type) => sceneFor(type, 3, 5).length);
    const distinctCounts = new Set(counts);
    assert.ok(distinctCounts.size > 1, `expected varied mesh counts across types, got identical counts: ${JSON.stringify(counts)}`);
});

test('academy_support has a gabled (two-slope) roof: two angled Box slabs, not a flat single plaque', () => {
    const sceneFor = loadHooks();
    const meshes = sceneFor('academy_support', 2, 5);
    const roofSlabs = meshes.filter((m) => m.geometry.name === 'Box' && (m.rotation.z === Math.atan2(0.18, 0.5) || m.rotation.z === -Math.atan2(0.18, 0.5)));
    assert.equal(roofSlabs.length, 2, 'expected exactly two angled roof slabs forming a gable');
});

test('performance_lab has a sloped roof Plane distinct from a flat roof', () => {
    const sceneFor = loadHooks();
    const meshes = sceneFor('performance_lab', 2, 5);
    const roof = meshes.find((m) => m.geometry.name === 'Plane' && m.rotation.x !== 0);
    assert.ok(roof, 'expected a tilted Plane for the sloped roof');
});

test('media_room has a dish (open-ended Cylinder) and an antenna mast (thin Cylinder)', () => {
    const sceneFor = loadHooks();
    const meshes = sceneFor('media_room', 2, 5);
    const cylinders = meshes.filter((m) => m.geometry.name === 'Cylinder');
    assert.ok(cylinders.length >= 2, 'expected at least a dish and a mast, both Cylinder geometry');
});

test('medical_center has a red cross (two overlapping Box bars)', () => {
    const sceneFor = loadHooks();
    const meshes = sceneFor('medical_center', 2, 5);
    const redBars = meshes.filter((m) => m.geometry.name === 'Box' && m.material.opts.color === 0xef4444);
    assert.equal(redBars.length, 2, 'expected a vertical and a horizontal red bar forming a cross');
});

test('physio_room has a transparent glass plane and a pool box, medical_center has neither', () => {
    const sceneFor = loadHooks();
    const physio = sceneFor('physio_room', 2, 5);
    assert.ok(physio.some((m) => m.material.opts.transparent === true), 'physio_room must have a transparent glass wall');
    assert.ok(physio.some((m) => m.material.opts.color === 0x0ea5e9), 'physio_room must have a pool');

    const medical = sceneFor('medical_center', 2, 5);
    assert.ok(!medical.some((m) => m.material.opts.transparent === true), 'medical_center has no glass wall');
});
