'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

test('mobile keeps camera controls above pitch and commentary before bench', () => {
    const common = fs.readFileSync(path.join(root, 'web/bundles/fixture/live-replay-common.css'), 'utf8');
    const live = fs.readFileSync(path.join(root, 'web/bundles/fixture/live.css'), 'utf8');
    const replay = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.css'), 'utf8');
    assert.match(common, /@media \(max-width: 991\.98px\)[\s\S]*\.fixture-live #pitch-3d-controls\s*\{\s*order: -1/);
    assert.match(live, /grid-template-areas: "pitch" "commentary" "bench" "events"/);
    assert.match(replay, /grid-template-areas: "pitch" "commentary" "stats" "events"/);
    assert.match(replay, /\.public-replay-main-layout > #tab-formazioni-panel\s*\{\s*display: contents/);
});

test('live mobile bench trigger follows the field and return targets the canvas', () => {
    const view = fs.readFileSync(path.join(root, 'views/fixture/live.php'), 'utf8');
    const css = fs.readFileSync(path.join(root, 'web/bundles/fixture/live.css'), 'utf8');
    assert.ok(view.indexOf("$this->render('_formations_and_scorers'") < view.indexOf('live-mobile-bench-jump'));
    assert.match(view, /href="#pitch-3d-canvas" class="live-bench-jump"/);
    assert.doesNotMatch(view, /href="#tab-formazioni-panel"/);
    assert.match(css, /\.fixture-live #pitch-3d-canvas\s*\{\s*scroll-margin-top: var\(--live-navigation-offset, 5rem\)/);
    const live = fs.readFileSync(path.join(root, 'web/bundles/fixture/live.js'), 'utf8');
    assert.match(live, /header\.getBoundingClientRect\(\)\.height : 0\) \+ 12/);
});

test('3D canvas resize updates renderer and camera from container dimensions', () => {
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');
    const hook = '    w.GMPitch3D = {';
    const probe = `    w.__testResize = function (width, height) {
        var size, renders = 0, projections = 0;
        active = true;
        scene = {};
        camera = {
            aspect: 0, fov: 0,
            position: { set: function () {} },
            lookAt: function () {},
            updateProjectionMatrix: function () { projections++; }
        };
        renderer = {
            setSize: function (wPx, hPx) { size = [wPx, hPx]; },
            render: function () { renders++; }
        };
        w.__container.clientWidth = width;
        w.__container.clientHeight = height;
        resize();
        return { size: size, aspect: camera.aspect, fov: camera.fov,
            projections: projections, renders: renders };
    };\n`;
    const container = { clientWidth: 0, clientHeight: 0 };
    const windowStub = {
        location: { search: '' },
        localStorage: { getItem: () => null },
        __container: container
    };
    const documentStub = {
        readyState: 'loading',
        addEventListener() {},
        getElementById: id => id === 'pitch-3d-canvas' ? container : null
    };
    vm.runInNewContext(source.replace(hook, probe + hook),
        { window: windowStub, document: documentStub });

    const desktop = windowStub.__testResize(680, 1020);
    assert.deepEqual(Array.from(desktop.size), [680, 1020]);
    assert.equal(desktop.aspect, 2 / 3);
    assert.equal(desktop.projections, 1);
    assert.equal(desktop.renders, 1);

    const mobile = windowStub.__testResize(390, 585);
    assert.deepEqual(Array.from(mobile.size), [390, 585]);
    assert.equal(mobile.aspect, 2 / 3);
    assert.equal(mobile.projections, 1);
    assert.equal(mobile.renders, 1);
});

test('live and replay use the wide pitch without changing the shared default', () => {
    const live = fs.readFileSync(path.join(root, 'views/fixture/live.php'), 'utf8');
    const replay = fs.readFileSync(path.join(root, 'views/fixture/replay.php'), 'utf8');
    const replayCss = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.css'), 'utf8');
    const formations = fs.readFileSync(path.join(root, 'views/fixture/_formations_and_scorers.php'), 'utf8');
    const pitch = fs.readFileSync(path.join(root, 'views/fixture/_pitch_grid_combined.php'), 'utf8');
    assert.match(live, /'pitchMaxWidth' => 680/);
    assert.match(replay, /'pitchMaxWidth' => 680/);
    assert.match(replay, /class="replay-main-layout"/);
    assert.match(replayCss, /grid-template-columns: minmax\(300px, 32%\) minmax\(0, 1fr\)/);
    assert.match(formations, /\$pitchMaxWidth \?\? 460/);
    assert.match(pitch, /\$pitchMaxWidth \?\? 460/);
});

test('distance slider keeps centred preset and spends range near the camera', () => {
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');
    const hook = '    w.GMPitch3D = {';
    const probe = '    w.__distance = { distanceValueAt, distanceSliderAt, camZ, CAM_Z_RANGE };\n';
    const windowStub = {
        location: { search: '' },
        localStorage: { getItem: key => key === 'gm_pitch3d_camZ' ? '240' : null }
    };
    vm.runInNewContext(source.replace(hook, probe + hook),
        { window: windowStub, document: { readyState: 'loading', addEventListener() {} } });
    const d = windowStub.__distance;
    assert.equal(d.camZ, 240); // existing saved distances remain valid
    assert.equal(d.distanceValueAt(0), 5);
    assert.equal(d.distanceValueAt(50), 20);
    assert.equal(d.distanceValueAt(60), 56);
    assert.equal(d.distanceValueAt(75), 140);
    assert.equal(d.distanceValueAt(100), 320);
    assert.equal(d.distanceSliderAt(20), 50);
    assert.ok(Math.abs(d.distanceSliderAt(140) - 75) < .1);
});

test('3D ball shrinks 15%, players shrink 5%, labels stay unchanged; rolling uses actual radius', () => {
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');
    const hook = '    w.GMPitch3D = {';
    const probe = '    w.__ballRadius = BALL_RADIUS; w.__playerScale = PLAYER_VISUAL_SCALE; w.__labelScale = LABEL_VISUAL_SCALE;\n';
    const windowStub = { location: { search: '' }, localStorage: { getItem: () => null } };
    vm.runInNewContext(source.replace(hook, probe + hook),
        { window: windowStub, document: { readyState: 'loading', addEventListener() {} } });
    assert.equal(windowStub.__ballRadius, 1.5 * 0.6885 * 0.9 * 0.85);
    assert.equal(windowStub.__playerScale, 0.6885 * 0.85 * 0.85 * 0.95);
    assert.equal(windowStub.__labelScale, 0.648);
    assert.match(source, /new T\.SphereGeometry\(BALL_RADIUS, 28, 28\)/);
    assert.match(source, /ballMesh\.position\.set\(0, BALL_RADIUS, 0\)/);
    assert.match(source, /rotateOnWorldAxis\(axis, dist \/ BALL_RADIUS\)/);
});

test('3D ball shadow has soft edges and follows the ball each frame', () => {
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');
    const hook = '    w.GMPitch3D = {';
    const probe = `    w.__ballShadowTest = {
        radius: BALL_RADIUS,
        texture: ballShadowTexture,
        tick: function () {
            active = true;
            renderer = { render: function () {} };
            scene = {}; camera = {}; playerMeshes = [];
            ballMesh = { position: { x: 0, y: BALL_RADIUS, z: 0,
                set: function (x, y, z) { this.x = x; this.y = y; this.z = z; } }, userData: { tX: 10, tZ: 5 },
                rotateOnWorldAxis: function () {} };
            ballShadowMesh = { position: { x: 0, z: 0 }, material: { opacity: 1 } };
            startLoop();
        },
        positions: function () { return [ballMesh.position, ballShadowMesh.position]; }
    };\n`;
    const stops = [];
    let step;
    const windowStub = {
        location: { search: '' }, localStorage: { getItem: () => null },
        THREE: {
            CanvasTexture: class {},
            Vector3: class { normalize() { return this; } }
        },
        requestAnimationFrame(callback) { step = callback; return 1; }
    };
    const documentStub = {
        readyState: 'loading', addEventListener() {},
        createElement() {
            return { getContext: () => ({
                createRadialGradient: () => ({ addColorStop: (...args) => stops.push(args) }),
                fillRect() {}
            }) };
        }
    };
    vm.runInNewContext(source.replace(hook, probe + hook),
        { window: windowStub, document: documentStub });
    windowStub.__ballShadowTest.texture();
    assert.equal(stops.length, 2);
    assert.match(stops[0][1], /0\.55/);
    assert.match(stops[1][1], /,0\)$/);
    windowStub.__ballShadowTest.tick();
    step();
    const [ball, shadow] = windowStub.__ballShadowTest.positions();
    assert.equal(shadow.x, ball.x - windowStub.__ballShadowTest.radius * 0.55);
    assert.equal(shadow.z, ball.z - windowStub.__ballShadowTest.radius * 0.75);
    assert.match(source, /ballShadowMesh\.position\.set\(-BALL_RADIUS \* 0\.55, 0\.03, -BALL_RADIUS \* 0\.75\)/);
});

test('3D keeps a substitute visible until its first live frame, then respects removals', () => {
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');
    const hook = '    w.GMPitch3D = {';
    const probe = `    w.__subFrameTest = {
        setMeshes: function (meshes) { playerMeshes = meshes; ballMesh = { userData: {} }; },
        apply: applyRealFrame
    };\n`;
    const windowStub = { location: { search: '' }, localStorage: { getItem: () => null } };
    vm.runInNewContext(source.replace(hook, probe + hook),
        { window: windowStub, document: { readyState: 'loading', addEventListener() {} } });
    const meshes = [
        { pid: 1, side: 'home', gk: false, mesh: { visible: true }, pendingFrame: false },
        { pid: 2, side: 'home', gk: false, mesh: { visible: true }, pendingFrame: true },
        { pid: 4, side: 'home', gk: false, mesh: { visible: true }, pendingFrame: false }
    ];
    const frame = ids => ({
        ball_x: 0.5, ball_y: 0.5,
        players: ids.map(id => ({ id, side: 'home', x: 0.5, y: 0.5 }))
    });
    windowStub.__subFrameTest.setMeshes(meshes);
    assert.equal(windowStub.__subFrameTest.apply(frame([1, 3])), true);
    assert.equal(meshes[0].mesh.visible, true);
    assert.equal(meshes[1].mesh.visible, true); // incoming, not in the old frame
    assert.equal(meshes[2].mesh.visible, false); // previously known player is gone
    windowStub.__subFrameTest.apply(frame([1, 2]));
    assert.equal(meshes[1].pendingFrame, false);
    assert.equal(meshes[1].mesh.visible, true);
    windowStub.__subFrameTest.apply(frame([1]));
    assert.equal(meshes[1].mesh.visible, false); // later removed or sent off
});

test('3D jersey and 10 percent smaller name tag share a stable foot anchor', () => {
    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');
    const hook = '    w.GMPitch3D = {';
    const probe = '    w.__makePlayer = makePlayer;\n';
    class Sprite {
        constructor() {
            this.scale = { set: (x, y, z) => { this.height = y; } };
            this.position = { set: (x, y, z) => { this.anchor = [x, y, z]; } };
            this.center = { set: (x, y) => { this.centerPoint = [x, y]; } };
        }
    }
    class Group {
        constructor() { this.children = []; }
        add(child) { this.children.push(child); }
    }
    const three = {
        Sprite, Group, LinearFilter: 1,
        SpriteMaterial: class {},
        CanvasTexture: class {},
        Texture: class {}
    };
    const windowStub = {
        location: { search: '' },
        localStorage: { getItem: () => null },
        THREE: three
    };
    const documentStub = {
        readyState: 'loading',
        addEventListener() {},
        createElement: () => ({
            width: 0, height: 0,
            getContext: () => ({
                measureText: text => ({ width: text.length * 20 }),
                fillRect() {}, fillText() {}, beginPath() {}, roundRect() {}, fill() {}
            })
        })
    };
    vm.runInNewContext(source.replace(hook, probe + hook),
        { window: windowStub, document: documentStub, Image: class {} });
    const player = windowStub.__makePlayer({ side: 'home', gk: false, number: 7, name: 'Test' });
    assert.equal(player.children.length, 2);
    assert.ok(Math.abs(player.children[0].height - 9.03 * .6885 * .85 * .85 * .95) < 1e-9);
    assert.ok(Math.abs(player.children[1].height - 2.5 * .648) < 1e-9);
    assert.deepEqual(player.children[0].centerPoint, [0.5, 0]);
    assert.deepEqual(player.children[1].centerPoint, [0.5, 1]);
});
