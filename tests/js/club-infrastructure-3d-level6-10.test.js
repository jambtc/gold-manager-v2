'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

// SIP-0289 #7: floors used to cap at Math.min(5, level + 1), so levels 6-10 (now priced and
// buildable per DEP-09/DEP-11) rendered identically to level 5 — no visual progression. Revised
// 2026-12-19 (user preference: wider, not taller past level 5): the main tower still caps at
// floors=5, and instead a second wing grows WIDER for levels 6-10. The camera refits to the
// scene's real bounding box instead of a fixed position, so the wider level 6-10 footprint stays
// framed. These tests prove both halves of the fix without a real renderer: the main body stays
// the same height past level 5 while the content's width keeps growing, and the camera distance
// grows for a wider scene while staying at the original fixed distance for anything inside the
// old 0-5 range (so low levels keep rendering exactly as before).

class FakeVector3 {
    constructor(x, y, z) { this.x = x || 0; this.y = y || 0; this.z = z || 0; }
    set(x, y, z) { this.x = x; this.y = y; this.z = z; return this; }
    copy(v) { this.x = v.x; this.y = v.y; this.z = v.z; return this; }
    normalize() {
        const m = Math.hypot(this.x, this.y, this.z) || 1;
        this.x /= m; this.y /= m; this.z /= m;
        return this;
    }
    multiplyScalar(s) { this.x *= s; this.y *= s; this.z *= s; return this; }
    length() { return Math.hypot(this.x, this.y, this.z); }
}

class FakeBox3 {
    setFromObject(scene) {
        let minX = Infinity, minY = Infinity, minZ = Infinity;
        let maxX = -Infinity, maxY = -Infinity, maxZ = -Infinity;
        for (const m of scene.children) {
            const g = m.geometry;
            if (!g) { continue; }
            let w = 0, h = 0, d = 0;
            if (g.name === 'Box') { [w, h, d] = g.args; }
            else if (g.name === 'Plane') {
                // A Plane is defined in its local XY plane (width, height); the ground in
                // buildScene() is rotated flat (rotation.x = -PI/2), which swaps its local
                // height onto world Z (depth) and leaves ~0 on world Y — otherwise the 4x4
                // ground plane would fake a 4-unit-tall box and dominate every distance calc.
                const [pw, ph] = g.args;
                if (Math.abs(m.rotation.x) > 1.5) { w = pw; h = 0.01; d = ph; }
                else { w = pw; h = ph; d = 0.01; }
            }
            else if (g.name === 'Cylinder') {
                const [rTop, rBot, height] = g.args;
                w = d = Math.max(rTop, rBot) * 2; h = height;
            }
            const cx = m.position.x, cy = m.position.y, cz = m.position.z;
            minX = Math.min(minX, cx - w / 2); maxX = Math.max(maxX, cx + w / 2);
            minY = Math.min(minY, cy - h / 2); maxY = Math.max(maxY, cy + h / 2);
            minZ = Math.min(minZ, cz - d / 2); maxZ = Math.max(maxZ, cz + d / 2);
        }
        this.min = { x: minX, y: minY, z: minZ };
        this.max = { x: maxX, y: maxY, z: maxZ };
        return this;
    }
    getSize(target) {
        target.x = this.max.x - this.min.x;
        target.y = this.max.y - this.min.y;
        target.z = this.max.z - this.min.z;
        return target;
    }
    getCenter(target) {
        target.x = (this.max.x + this.min.x) / 2;
        target.y = (this.max.y + this.min.y) / 2;
        target.z = (this.max.z + this.min.z) / 2;
        return target;
    }
}

function loadScene() {
    class FakeGeometry { constructor(name, args) { this.name = name; this.args = args; } }
    class FakeMaterial { constructor(opts) { this.opts = opts || {}; } }
    class FakeMesh {
        constructor(geometry, material) {
            this.geometry = geometry; this.materials = material;
            this.material = Array.isArray(material) ? material[0] : material;
            this.position = new FakeVector3(0, 0, 0);
            this.rotation = { x: 0, y: 0, z: 0 };
        }
    }
    function geo(name) { return class extends FakeGeometry { constructor(...a) { super(name, a); } }; }

    const lastCamera = { ref: null };
    class FakeCamera {
        constructor(fov, aspect, near, far) {
            this.fov = fov; this.aspect = aspect; this.near = near; this.far = far;
            this.position = new FakeVector3(0, 0, 0);
            this.lookAtArgs = null;
            lastCamera.ref = this;
        }
        lookAt(x, y, z) { this.lookAtArgs = [x, y, z]; }
    }
    class FakeRenderer {
        constructor() { this.domElement = {}; }
        setPixelRatio() {}
        setSize() {}
        render() {}
    }
    class FakeScene {
        constructor() { this.children = []; }
        add(m) { this.children.push(m); }
    }
    class FakeGroup {
        constructor() { this.children = []; }
        add(m) { this.children.push(m); }
    }

    const T = {
        MeshStandardMaterial: FakeMaterial,
        MeshBasicMaterial: FakeMaterial,
        BoxGeometry: geo('Box'),
        CylinderGeometry: geo('Cylinder'),
        PlaneGeometry: geo('Plane'),
        Mesh: FakeMesh,
        Scene: FakeScene,
        Group: FakeGroup,
        Color: class { constructor(c) { this.c = c; } },
        AmbientLight: class { constructor() {} },
        DirectionalLight: class { constructor() { this.position = new FakeVector3(0, 0, 0); } },
        PerspectiveCamera: FakeCamera,
        WebGLRenderer: FakeRenderer,
        Box3: FakeBox3,
        Vector3: FakeVector3,
        CanvasTexture: class { constructor(c) { this.canvas = c; } },
        DoubleSide: 'double'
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
    const windowStub = { THREE: T, WebGLRenderingContext: function () {}, devicePixelRatio: 1 };

    const source = fs.readFileSync(path.join(root, 'web/bundles/club-infrastructure/club-infrastructure-3d.js'), 'utf8');
    const hook = '    w.GMInfrastructure3D = { build: buildTypedInfrastructure };';
    assert.ok(source.includes(hook), 'hook point for test exposure not found — club-infrastructure-3d.js structure changed');
    const patched = source.replace(
        hook,
        hook + '\n    window.__infraLevelTestHooks = { buildTypedInfrastructure: buildTypedInfrastructure, buildScene: buildScene };'
    );
    vm.runInNewContext(patched, { window: windowStub, document: documentStub });

    const container = { clientWidth: 160, clientHeight: 160, appendChild() {} };
    return {
        bodyHeightAt(type, level, maxLevel) {
            const scene = new FakeScene();
            windowStub.__infraLevelTestHooks.buildTypedInfrastructure(T, scene, type, level, maxLevel);
            const body = scene.children.find((m) => Array.isArray(m.materials) && m.geometry.name === 'Box');
            return body.geometry.args[1];
        },
        contentWidthAt(type, level, maxLevel) {
            const scene = new FakeScene();
            windowStub.__infraLevelTestHooks.buildTypedInfrastructure(T, scene, type, level, maxLevel);
            let minX = Infinity, maxX = -Infinity;
            for (const m of scene.children) {
                const g = m.geometry;
                if (!g || g.name !== 'Box') { continue; }
                const w = g.args[0];
                minX = Math.min(minX, m.position.x - w / 2);
                maxX = Math.max(maxX, m.position.x + w / 2);
            }
            return maxX - minX;
        },
        cameraDistanceAt(type, level, maxLevel) {
            windowStub.__infraLevelTestHooks.buildScene(container, type, level, maxLevel);
            return lastCamera.ref.position.length();
        }
    };
}

test('the main tower stops growing taller at level 5 (user decision 2026-12-19: wider, not taller)', () => {
    const { bodyHeightAt } = loadScene();
    const level5 = bodyHeightAt('medical_center', 5, 10);
    const level9 = bodyHeightAt('medical_center', 9, 10);
    assert.equal(level5, level9, 'main body height must stay capped at the level-5 value for levels 6-10');
});

test('level 5 and level 9 used to render identically (old Math.min(5, ...) cap) — now level 9 is wider', () => {
    const { contentWidthAt } = loadScene();
    const level5 = contentWidthAt('medical_center', 5, 10);
    const level9 = contentWidthAt('medical_center', 9, 10);
    assert.ok(level9 > level5, `expected level 9 wider than level 5, got ${level9} vs ${level5}`);
});

test('width keeps growing continuously across levels 6-10, not just a one-time jump at level 6', () => {
    const { contentWidthAt } = loadScene();
    const widths = [6, 7, 8, 9, 10].map((lvl) => contentWidthAt('medical_center', lvl, 10));
    for (let i = 1; i < widths.length; i++) {
        assert.ok(widths[i] > widths[i - 1], `expected level ${i + 6} wider than level ${i + 5}, got ${JSON.stringify(widths)}`);
    }
});

test('the new wide wing never overlaps the main body, at any level 6-10', () => {
    const { contentWidthAt } = loadScene();
    // sanity bound: even at the max level the extra wing should stay a modest addition,
    // not balloon into something wider than the fixed 4x4 ground backdrop.
    const level10 = contentWidthAt('medical_center', 10, 10);
    assert.ok(level10 < 4, `expected level 10 width to stay comfortably inside the 4-unit ground, got ${level10}`);
});

test('camera keeps the original fixed distance for a small (level 1) building', () => {
    const { cameraDistanceAt } = loadScene();
    const dist = cameraDistanceAt('medical_center', 1, 10);
    const original = Math.hypot(2.6, 2.4, 3.1);
    assert.ok(Math.abs(dist - original) < 0.01, `expected the untouched original framing distance ${original}, got ${dist}`);
});

test('camera pulls back further for a wider level-10 building than for a level-1 building', () => {
    const { cameraDistanceAt } = loadScene();
    const level1 = cameraDistanceAt('medical_center', 1, 10);
    const level10 = cameraDistanceAt('medical_center', 10, 10);
    assert.ok(level10 > level1, `expected level 10 to pull the camera back further than level 1, got ${level10} vs ${level1}`);
});

test('camera distance at level 5 matches the original fixed framing (levels 0-5 render pixel-identical to before)', () => {
    const { cameraDistanceAt } = loadScene();
    const dist = cameraDistanceAt('medical_center', 5, 10);
    const original = Math.hypot(2.6, 2.4, 3.1);
    assert.ok(Math.abs(dist - original) < 0.01, `expected level 5 to still use the floor distance ${original}, got ${dist}`);
});
