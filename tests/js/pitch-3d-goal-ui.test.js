'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

test('penalty arcs meet the penalty-area edge on both halves', () => {
    const arcs = [];
    const rectangles = [];
    const context2d = {
        fillRect() {}, strokeRect(...args) { rectangles.push(args); }, beginPath() {}, moveTo() {}, lineTo() {},
        stroke() {}, fill() {},
        arc(x, y, radius, start, end) { arcs.push({ x, y, radius, start, end }); }
    };
    const windowStub = {
        location: { search: '' }, localStorage: { getItem: () => null },
        THREE: { CanvasTexture: class {} }
    };
    const documentStub = {
        readyState: 'loading', addEventListener() {},
        createElement(tag) {
            assert.equal(tag, 'canvas');
            return { getContext: () => context2d };
        }
    };
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');
    const hook = '    w.GMPitch3D = {';
    assert.ok(source.includes(hook));
    vm.runInNewContext(source.replace(hook, '    w.__pitchTextureTest = pitchTexture;\n' + hook),
        { window: windowStub, document: documentStub });
    windowStub.__pitchTextureTest();

    const width = 512;
    const height = Math.round(width * 100 / 64);
    const pad = width * 0.04;
    const areaDepth = height * 0.12;
    const eps = 1e-8;
    assert.equal(rectangles.length, 5); // boundary, two penalty areas, two six-yard boxes
    for (const [x, y, rectWidth, rectHeight] of rectangles) {
        assert.ok(x >= pad - eps && x + rectWidth <= width - pad + eps);
        assert.ok(y >= pad - eps && y + rectHeight <= height - pad + eps);
    }
    const penaltyArcs = arcs.filter(arc => Math.abs(arc.radius - width * 0.10) < 1e-9);
    assert.equal(penaltyArcs.length, 2);
    const [top, bottom] = penaltyArcs;
    const topEdge = pad + areaDepth;
    const bottomEdge = height - pad - areaDepth;
    assert.ok(Math.abs(top.y + top.radius * Math.sin(top.start) - topEdge) < eps);
    assert.ok(Math.abs(top.y + top.radius * Math.sin(top.end) - topEdge) < eps);
    assert.ok(Math.abs(bottom.y + bottom.radius * Math.sin(bottom.start) - bottomEdge) < eps);
    assert.ok(Math.abs(bottom.y + bottom.radius * Math.sin(bottom.end) - bottomEdge) < eps);
});

test('centre reset reaches 3D renderer without a hidden 2D ball', () => {
    const forwarded = [];
    const windowStub = { GMPitch3D: { onTick: (...args) => forwarded.push(args) } };
    const documentStub = { getElementById: () => null };
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/live-replay-common.js'), 'utf8');
    vm.runInNewContext(source, { window: windowStub, document: documentStub });
    windowStub.GMCombiPitch.moveBall(50, '', '');
    assert.deepEqual(forwarded[0].slice(0, 3), [50, '', '']);
});

test('3D camera sliders follow the canvas in the shared pitch markup', () => {
    const partial = fs.readFileSync(path.join(root, 'views/fixture/_pitch_grid_combined.php'), 'utf8');
    const pitch = partial.indexOf('id="pitch-3d-canvas"');
    const sliders = partial.indexOf('id="pitch-3d-controls"');
    const lineups = partial.indexOf('id="pitch-lineups"');
    assert.ok(pitch >= 0 && pitch < sliders && sliders < lineups);
    assert.doesNotMatch(partial, /pitch-2d-wrap|pitch-grid-combined|pitch-3d-toggle/);
    for (const view of ['views/fixture/live.php', 'views/fixture/replay.php', 'views/public/replay.php']) {
        const source = fs.readFileSync(path.join(root, view), 'utf8');
        assert.ok(source.includes('_pitch_grid_combined') || source.includes('_formations_and_scorers'));
        assert.ok(!source.includes('id="pitch-3d-controls"'), view);
    }
});

test('centre fallback keeps a sent-off player hidden', () => {
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');
    const hook = '    w.GMPitch3D = {';
    const probe = `    w.__hiddenAfterReset = function () {
        playerMeshes = [{ side: 'home', gk: false, line: 'attack', localDepth: 0.74,
            baseDepth: 0.74, baseWidth: 0.5, mesh: { visible: false } }];
        ballMesh = { userData: {} };
        computeTargets(50, '', '');
        return playerMeshes[0].mesh.visible;
    };\n`;
    const windowStub = { location: { search: '' }, localStorage: { getItem: () => null } };
    vm.runInNewContext(source.replace(hook, probe + hook),
        { window: windowStub, document: { readyState: 'loading', addEventListener() {} } });
    assert.equal(windowStub.__hiddenAfterReset(), false);
});

test('camera defaults and slider midpoints are 112/20/0', () => {
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');
    const hook = '    w.GMPitch3D = {';
    const probe = '    w.__cameraTest = { cameraSliderAt, cameraValueAt, CAM_Y_RANGE, CAM_Z_RANGE, camY, camZ, camRot };\n';
    function camera(stored) {
        const windowStub = {
            location: { search: '' },
            localStorage: { getItem: key => stored[key] ?? null }
        };
        vm.runInNewContext(source.replace(hook, probe + hook),
            { window: windowStub, document: { readyState: 'loading', addEventListener() {} } });
        return windowStub.__cameraTest;
    }
    const fresh = camera({});
    assert.equal(fresh.camY, 112);
    assert.equal(fresh.camZ, 20);
    assert.equal(fresh.camRot, 0);
    assert.equal(fresh.cameraSliderAt(fresh.camY, fresh.CAM_Y_RANGE), 50);
    assert.equal(fresh.cameraSliderAt(fresh.camZ, fresh.CAM_Z_RANGE), 50);
    assert.equal(fresh.cameraValueAt(50, fresh.CAM_Y_RANGE), 112);
    assert.equal(fresh.cameraValueAt(50, fresh.CAM_Z_RANGE), 20);
    assert.equal(fresh.cameraValueAt(0, fresh.CAM_Z_RANGE), 5);
    assert.equal(fresh.cameraValueAt(100, fresh.CAM_Z_RANGE), 320);
    assert.equal(fresh.cameraValueAt(0, fresh.CAM_Y_RANGE), 15);
    assert.equal(fresh.cameraValueAt(100, fresh.CAM_Y_RANGE), 180);
    const saved = camera({ gm_pitch3d_camY: '125', gm_pitch3d_camZ: '70', gm_pitch3d_camRot: '15' });
    assert.equal(saved.camY, 125);
    assert.equal(saved.camZ, 70);
    assert.equal(saved.camRot, 15);
    assert.equal(saved.cameraValueAt(saved.cameraSliderAt(70, saved.CAM_Z_RANGE), saved.CAM_Z_RANGE), 70);
});
