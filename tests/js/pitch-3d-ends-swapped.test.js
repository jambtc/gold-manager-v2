'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');

// SIP-0306 change of ends: frames stay canonical, the worker flags `ends_swapped`, the camera turns.
function load(rotation) {
    const storage = new Map([['gm_pitch3d_camRot', String(rotation)]]);
    const pitch = { getAttribute: () => 'live' };
    const window = { location: { search: '' }, localStorage: {
        getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, value)
    } };
    const probe = `    w.__ends = { sync: syncEndsSwapped, azimuth: cameraAzimuth, swapped: function () { return endsSwapped; },
        camera: function () {
            var result = {};
            camY = 62; camZ = 201; camPan = 0;
            w.THREE = {};
            camera = { aspect: 2, updateMatrixWorld: function () {},
                position: { set: function (x,y,z) { result.position = [x,y,z]; } },
                lookAt: function () {} };
            positionCamera(); return result.position;
        } };\n`;
    vm.runInNewContext(source.replace('    w.GMPitch3D = {', probe + '    w.GMPitch3D = {'), {
        window, document: { readyState: 'loading', addEventListener() {}, getElementById: id => id === 'match-pitch' ? pitch : null }
    });
    return window.__ends;
}

test('default view keeps the saved camera azimuth', () => {
    const h = load(30);
    assert.equal(h.swapped(), false);
    assert.ok(Math.abs(h.azimuth() - 30 * Math.PI / 180) < 1e-12);
});

test('a worker frame flagged ends_swapped turns the view 180 degrees, and back', () => {
    const h = load(0);
    const before = h.camera();
    h.sync({ players: [], ends_swapped: true });
    assert.equal(h.swapped(), true);
    assert.ok(Math.abs(h.azimuth() - Math.PI) < 1e-12);
    const after = h.camera();
    assert.ok(Math.abs(after[2] + before[2]) < 1e-9, 'camera moves to the opposite end');
    assert.ok(Math.abs(after[0] + before[0]) < 1e-9);
    h.sync({ players: [] });
    assert.equal(h.swapped(), false, 'a frame without the flag is the default orientation');
});

test('payloads that are not worker frames never change the orientation', () => {
    const h = load(0);
    h.sync({ players: [], ends_swapped: true });
    for (const value of [null, undefined, {}, { ends_swapped: false }, { players: null, ends_swapped: false }]) {
        h.sync(value);
        assert.equal(h.swapped(), true);
    }
    h.sync({ players: [], ends_swapped: 'true' });
    assert.equal(h.swapped(), false, 'only a real boolean true swaps');
});
