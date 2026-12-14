'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');

function load(context, value, replayValue = value) {
    const storage = new Map([['gm_pitch3d_live_pan', value], ['gm_pitch3d_replay_pan', replayValue]]);
    const pitch = { getAttribute: () => context };
    const window = { location: { search: '' }, localStorage: {
        getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, value)
    } };
    const probe = `    w.__pan = { value: cameraPanValue, load: loadCameraPan, context: cameraPanContext, key: CAM_PAN_KEY,
        initial: camPan, limitWithLateralCrop: function () {
            w.THREE = { Vector3: function () {} };
            w.THREE.Vector3.prototype.project = function (cam) {
                return { x: 2, y: cam.offset / 50, z: 0.5 };
            };
            camera = { offset: 0, lookAt: function (x,y,z) { this.offset = z; }, updateMatrixWorld: function () {} };
            return cameraPanLimit(1, 0);
        }, target: function (rotation, pan) {
            var result = {};
            camRot = rotation; camY = 62; camZ = 201; camPan = pan;
            cameraPanLimit = function () { return 20; };
            w.THREE = {};
            camera = { aspect: 2 / 3, updateMatrixWorld: function () {},
                position: { set: function (x,y,z) { result.position = [x,y,z]; } },
                lookAt: function (x,y,z) { result.target = [x,y,z]; } };
            positionCamera(); return result;
        } };\n`;
    vm.runInNewContext(source.replace('    w.GMPitch3D = {', probe + '    w.GMPitch3D = {'), {
        window, document: { readyState: 'loading', addEventListener() {}, getElementById: id => id === 'match-pitch' ? pitch : null }
    });
    return window.__pan;
}

test('live pan has neutral default, strict numeric validation and bounded storage', () => {
    for (const raw of [undefined, null, '', 'garbage', '35px', 'Infinity', '-Infinity', 'NaN']) {
        assert.equal(load('live', raw).initial, 0);
    }
    assert.equal(load('live', '50').initial, 50);
    assert.equal(load('live', '999').initial, 100);
    assert.equal(load('live', '-999').initial, -100);
    assert.equal(load('shared', '100').initial, 0);
});

test('live and replay select independent preferences; other contexts remain disabled', () => {
    const live = load('live', '80', '-30'), replay = load('replay', '80', '-30');
    assert.equal(live.initial, 80);
    assert.equal(live.key, 'gm_pitch3d_live_pan');
    assert.equal(replay.initial, -30);
    assert.equal(replay.key, 'gm_pitch3d_replay_pan');
    assert.equal(load('unknown', '80', '-30').initial, 0);
    for (const raw of ['garbage', 'Infinity', '35px']) assert.equal(load('replay', '80', raw).initial, 0);
});

test('existing lateral crop does not disable pan; vertical bounds still clamp movement', () => {
    const h = load('live', '0');
    const limit = h.limitWithLateralCrop();
    assert.ok(limit > 48.49 && limit <= 48.5);
});

test('pan follows orbit direction without changing camera position or quota', () => {
    const h = load('live', '0');
    for (const rotation of [0, 35, 90, 180, -90]) {
        const baseline = h.target(rotation, 0), up = h.target(rotation, 100), down = h.target(rotation, -100);
        assert.deepEqual(up.position, baseline.position);
        assert.deepEqual(down.position, baseline.position);
        assert.equal(up.position[1], 62);
        const angle = rotation * Math.PI / 180;
        assert.ok(Math.abs(up.target[0] - Math.sin(angle) * 20) < 1e-9);
        assert.ok(Math.abs(up.target[2] - Math.cos(angle) * 20) < 1e-9);
        assert.ok(Math.abs(down.target[0] + up.target[0]) < 1e-9);
        assert.ok(Math.abs(down.target[2] + up.target[2]) < 1e-9);
    }
    const shared = load('shared', '100');
    assert.deepEqual(Array.from(shared.target(35, 100).target), [0, 0, 0]);
});

test('context is opt-in on live and replay; translated labels use text nodes, not dynamic HTML', () => {
    const root = path.resolve(__dirname, '../..');
    const live = fs.readFileSync(path.join(root, 'views/fixture/live.php'), 'utf8');
    const replay = fs.readFileSync(path.join(root, 'views/fixture/replay.php'), 'utf8');
    const partial = fs.readFileSync(path.join(root, 'views/fixture/_pitch_grid_combined.php'), 'utf8');
    assert.match(live, /'cameraContext' => 'live'/);
    assert.match(replay, /'cameraContext' => 'replay'/);
    assert.match(partial, /in_array\(\$cameraContext \?\? null, \['live', 'replay'\], true\)/);
    assert.match(partial, /Html::encode\(Yii::t\('app', 'Vertical framing'\)\)/);
    assert.match(source, /panControl\.appendChild\(d\.createTextNode/);
    assert.match(source, /if \(panInput\) \{ camPan = 0; panInput\.value = 0/);
});
