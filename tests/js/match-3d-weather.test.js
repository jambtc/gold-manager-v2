'use strict';

// SIP-0320 phase 3 / SIP-0316 point 4: the stored weather changes how the scene looks.
// Runs world.js on the pinned Three.js runtime with a hand-built world (no WebGL needed).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const read = name => fs.readFileSync(path.join(root, name), 'utf8');

function load() {
    const ctx = { console, Math, Float32Array, navigator: { userAgent: 'node' }, innerWidth: 1440, innerHeight: 900 };
    ctx.window = ctx;
    vm.createContext(ctx);
    for (const file of ['web/bundles/three/three-0.128.0.min.js', 'web/bundles/match-3d/world.js']) {
        vm.runInContext(read(file), ctx, { filename: file });
    }
    return ctx;
}

function fakeWorld(ctx, small) {
    const T = ctx.THREE;
    const scene = new T.Scene();
    scene.fog = new T.Fog(0xb7d0ea, 260, 800);
    const sky = new T.Mesh(new T.SphereGeometry(1), new T.ShaderMaterial({ uniforms: {
        top: { value: new T.Color(0x2f67c2) }, horizon: { value: new T.Color(0xa9c8e8) }, glow: { value: 1 } } }));
    const ground = new T.Mesh(new T.PlaneGeometry(1, 1), new T.MeshStandardMaterial({ roughness: 0.92 }));
    ground.userData.apron = new T.Mesh(new T.PlaneGeometry(1, 1), new T.MeshStandardMaterial({ color: 0x2c5626, roughness: 1 }));
    const sun = new T.DirectionalLight(0xfff1dc, 2.1);
    sun.shadow.radius = 2.4;
    const lights = { hemi: new T.HemisphereLight(0xcfe3ff, 0x3a5a2a, 0.95), sun };
    return { scene, sky, ground, lights, small, renderer: { toneMappingExposure: 1.05 } };
}

const rainOf = world => world.scene.children.filter(o => o.isLineSegments);

test('sunny, empty and unknown codes keep the default scene', () => {
    const ctx = load();
    for (const code of ['sunny', '', null, 'snow', '__proto__']) {
        const world = fakeWorld(ctx, false);
        const state = ctx.GMWorld.applyWeather(world, code, false, true);
        assert.equal(state.code, 'sunny');
        assert.equal(world.scene.fog.near, 260);
        assert.equal(world.lights.sun.intensity, 2.1);
        assert.equal(world.sky.material.uniforms.glow.value, 1);
        assert.equal(rainOf(world).length, 0);
    }
});

test('rain darkens and wets the grass, dims the sun and falls over the pitch', () => {
    const ctx = load();
    const world = fakeWorld(ctx, false);
    const state = ctx.GMWorld.applyWeather(world, 'rain', false, true);
    assert.equal(state.code, 'rain');
    assert.ok(world.ground.material.color.r < 0.8);
    assert.ok(world.ground.material.roughness < 0.7);
    assert.ok(world.lights.sun.intensity < 1);
    assert.equal(world.sky.material.uniforms.glow.value, 0);
    assert.equal(world.scene.fog.color.getHex(), world.sky.material.uniforms.horizon.value.getHex());
    const rain = rainOf(world);
    assert.equal(rain.length, 1);
    const pos = rain[0].geometry.attributes.position;
    assert.equal(pos.count, 3000 * 2);
    const before = pos.array[1];
    ctx.GMWorld.tickWeather(world, 0.05);
    assert.ok(pos.array[1] < before || pos.array[1] === 45);
    // drops never go below the grass
    for (let k = 0; k < 200; k++) { ctx.GMWorld.tickWeather(world, 0.05); }
    for (let i = 4; i < pos.array.length; i += 6) { assert.ok(pos.array[i] >= -2); }
});

test('rain is lighter on phones and absent with reduced motion', () => {
    const ctx = load();
    const phone = fakeWorld(ctx, true);
    ctx.GMWorld.applyWeather(phone, 'rain', false, true);
    assert.equal(rainOf(phone)[0].geometry.attributes.position.count, 1400 * 2);
    const still = fakeWorld(ctx, false);
    ctx.GMWorld.applyWeather(still, 'rain', false, false);
    assert.equal(rainOf(still).length, 0);
    assert.ok(still.ground.material.roughness < 0.7);
    assert.doesNotThrow(() => ctx.GMWorld.tickWeather(still, 0.05));
});

test('fog closes in but keeps the near pitch clear', () => {
    const ctx = load();
    const world = fakeWorld(ctx, false);
    ctx.GMWorld.applyWeather(world, 'fog', false, true);
    assert.ok(world.scene.fog.far <= 200);
    assert.ok(world.scene.fog.near >= 10);
    assert.equal(rainOf(world).length, 0);
});

test('cold frosts the grass unless the home pitch is heated', () => {
    const ctx = load();
    const open = fakeWorld(ctx, false);
    assert.equal(ctx.GMWorld.applyWeather(open, 'cold', false, true).frost, true);
    assert.ok(open.ground.material.color.b > 1);
    assert.ok(open.ground.material.emissiveIntensity > 0);
    const heated = fakeWorld(ctx, false);
    assert.equal(ctx.GMWorld.applyWeather(heated, 'cold', true, true).frost, false);
    assert.equal(heated.ground.material.color.getHex(), 0xffffff);
    assert.equal(heated.ground.material.emissive.getHex(), 0);
});

test('pages hand the stored weather to the scene', () => {
    const partial = read('views/fixture/_pitch_grid_combined.php');
    assert.match(partial, /MatchWeather::isValid\(\$weather \?\? null\)/);
    assert.match(partial, /data-weather="<\?= Html::encode\(\$weather\) \?>"/);
    for (const view of ['views/fixture/live.php', 'views/fixture/replay.php', 'views/public/replay.php']) {
        const source = read(view);
        assert.match(source, /'weather'\s*=> \$fixture->weather/, view);
        assert.match(source, /MatchWeather::teamHasHeatedPitch\(\(int\) \$fixture->home_team_id\)/, view);
    }
    const facade = read('web/bundles/match-3d/match-3d.js');
    assert.match(facade, /GMWorld\.applyWeather\(world, pitch \? pitch\.getAttribute\('data-weather'\)/);
    assert.match(facade, /GMWorld\.tickWeather\(world, raw\)/);
});
