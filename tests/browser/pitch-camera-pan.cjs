// Authenticated local camera checks; controlled visual movement, no match or DB mutations.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
const fixture = process.env.GM_E2E_LIVE_FIXTURE_ID;
assert.match(fixture || '', /^[1-9][0-9]*$/);
const output = '/tmp/gm-pitch-camera-pan';
fs.mkdirSync(output, { recursive: true, mode: 0o700 });
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');
const instrumented = source.replace('    w.GMPitch3D = {', `    w.__cameraPan = function () {
    return { camera: camera, renderer: renderer, scene: scene, players: playerMeshes, ball: ballMesh,
        y: camY, z: camZ, rotation: camRot, pan: camPan, fieldX: FIELD_X, fieldZ: FIELD_Z,
        envelope: [FIELD_X + 5, FIELD_Z + 6], ySlider: cameraSliderAt, zSlider: distanceSliderAt,
        yRange: CAM_Y_RANGE }; };\n    w.GMPitch3D = {`);

async function input(page, id, value) {
    await page.locator(id).evaluate((el, value) => { el.value = value; el.dispatchEvent(new Event('input')); }, String(value));
}
async function inspect(page) {
    return page.evaluate(() => {
        const s = __cameraPan(); s.renderer.render(s.scene, s.camera);
        const center = new THREE.Vector3(0, 0, 0).project(s.camera);
        const bounds = [];
        for (const x of [-s.envelope[0], s.envelope[0]]) for (const z of [-s.envelope[1], s.envelope[1]]) for (const y of [-2, 8]) {
            const p = new THREE.Vector3(x, y, z).project(s.camera);
            bounds.push([p.x, p.y, p.z]);
        }
        const sprites = s.players.filter(p => p.mesh.visible).flatMap(p => p.mesh.children.map(sprite => {
            const origin = new THREE.Vector3().setFromMatrixPosition(sprite.matrixWorld);
            return [0, 1].flatMap(x => [0, 1].map(y => {
                const point = new THREE.Vector3((x - sprite.center.x) * sprite.scale.x, (y - sprite.center.y) * sprite.scale.y, 0)
                    .applyQuaternion(s.camera.quaternion).add(origin).project(s.camera);
                return point.y;
            }));
        }));
        const gl = s.renderer.getContext(), pixels = new Uint8Array(gl.drawingBufferWidth * gl.drawingBufferHeight * 4);
        gl.readPixels(0, 0, gl.drawingBufferWidth, gl.drawingBufferHeight, gl.RGBA, gl.UNSIGNED_BYTE, pixels);
        const colors = new Set(); for (let i = 0; i < pixels.length; i += 64) colors.add(`${pixels[i]},${pixels[i+1]},${pixels[i+2]}`);
        return { center: [center.x, center.y], bounds, sprites, colors: colors.size, position: s.camera.position.toArray(),
            y: s.y, z: s.z, rotation: s.rotation, pan: s.pan, fov: s.camera.fov,
            targets: s.players.map(p => [p.pid, p.tX, p.tZ]), ballTarget: [s.ball.userData.tX, s.ball.userData.tZ] };
    });
}
// User-approved lateral crop remains; the new control protects vertical framing only.
function fits(s) { return s.bounds.every(p => p.every(Number.isFinite) && Math.abs(p[1]) <= .97001 && Math.abs(p[2]) <= 1); }

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined, args: ['--enable-unsafe-swiftshader'] });
    try {
        for (const viewport of [{ width: 1440, height: 900 }, { width: 1280, height: 800 }, { width: 390, height: 844 }]) {
            const context = await browser.newContext({ viewport, serviceWorkers: 'block' });
            try {
                const page = await context.newPage(), errors = [];
                page.on('pageerror', e => errors.push(e.message));
                await page.route('**/pitch-3d.js*', r => r.fulfill({ contentType: 'application/javascript', body: instrumented }));
                await page.route('**/stream/**', r => r.abort());
                await page.route('**/fixture/get-events?*', r => r.abort());
                await page.goto(new URL('/site/login', base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(u => u.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                const live = new URL(`/fixture/live?id=${fixture}`, base).href;
                await page.goto(live);
                await page.waitForFunction(() => window.__cameraPan && __cameraPan().players.length);
                assert.equal(await page.locator('#p3d-pan').count(), 1);
                await page.locator('#p3d-reset').click();
                await page.evaluate(() => GMPitch3D.reset());
                assert.deepEqual((await inspect(page)).position[1], 112);
                assert.equal(await page.locator('#p3d-pan').inputValue(), '0');
                const defaultCamera = await inspect(page);
                for (const pan of [-100, 100]) {
                    await input(page, '#p3d-pan', pan);
                    const s = await inspect(page);
                    assert.deepEqual(s.position, defaultCamera.position); assert.equal(s.fov, defaultCamera.fov);
                    if (fits(defaultCamera)) assert.ok(fits(s));
                    else assert.deepEqual(s.center, defaultCamera.center, 'Already vertically cropped preset stays neutral');
                }
                await input(page, '#p3d-pan', 0);
                const sliders = await page.evaluate(() => {
                    const s = __cameraPan(); return [s.ySlider(62, s.yRange), s.zSlider(201)];
                });
                await input(page, '#p3d-y', sliders[0]); await input(page, '#p3d-z', sliders[1]); await input(page, '#p3d-r', 35);
                const baseline = await inspect(page);
                assert.deepEqual([baseline.y, baseline.z, baseline.rotation], [62, 201, 35]);
                await page.locator('#pitch-3d-canvas canvas').screenshot({ path: path.join(output, `${viewport.width}-baseline-62-201-35.png`) });
                assert.ok(fits(baseline), `Baseline vertically cropped: ${JSON.stringify(baseline.bounds)}`);
                assert.ok(baseline.bounds.some(p => Math.abs(p[0]) > 1), 'Existing lateral crop is preserved without auto zoom');
                for (const pan of [-100, -50, 0, 50, 100]) {
                    await input(page, '#p3d-pan', pan);
                    const s = await inspect(page);
                    assert.ok(fits(s), `Pan ${pan} crops field vertically`);
                    assert.deepEqual(s.position, baseline.position); assert.equal(s.fov, baseline.fov);
                    assert.deepEqual(s.targets, baseline.targets); assert.deepEqual(s.ballTarget, baseline.ballTarget);
                    if (pan > 0) assert.ok(s.center[1] > baseline.center[1] + .01, 'Up moves field upward');
                    if (pan < 0) assert.ok(s.center[1] < baseline.center[1] - .01, 'Down moves field downward');
                    assert.ok(s.colors > 100);
                    assert.ok(s.sprites.every(corners => corners.every(y => Number.isFinite(y) && Math.abs(y) <= 1)), 'Jerseys and names stay vertically inside canvas');
                    await page.locator('#pitch-3d-canvas canvas').screenshot({ path: path.join(output, `${viewport.width}-pan-${pan}.png`) });
                }
                await page.evaluate(() => {
                    GMCombiPitch.moveBall(85, 'c', 'home', null, { minute: 12, type: 'attack_attempt' });
                    const s = __cameraPan();
                    s.ball.position.set(s.ball.userData.tX, s.ball.position.y, s.ball.userData.tZ);
                    window.__panBallStart = s.ball.position.clone();
                    GMPitch3D.onEvent({ id: 'camera-pan-shot', minute: 13, type: 'near_miss', team_side: 'home' });
                });
                await page.waitForFunction(() => __cameraPan().ball.position.distanceTo(__panBallStart) > 2);
                await input(page, '#p3d-pan', 50);
                await page.waitForTimeout(150);
                assert.equal(await page.evaluate(() => {
                    const s = __cameraPan(), point = s.ball.position.clone().project(s.camera);
                    return s.ball.position.distanceTo(__panBallStart) > 2 && Math.abs(point.y) < 1;
                }), true, 'Ball keeps moving inside vertical frame while camera pan changes');
                await input(page, '#p3d-pan', 100);
                await page.reload(); await page.waitForFunction(() => window.__cameraPan && __cameraPan().players.length);
                assert.equal(await page.locator('#p3d-pan').inputValue(), '100');
                const refreshed = await inspect(page);
                assert.deepEqual([refreshed.y, refreshed.z, refreshed.rotation], [62, 201, 35]);
                for (const rotation of [0, 90, 180, -90]) {
                    await input(page, '#p3d-pan', 0); await input(page, '#p3d-r', rotation);
                    const zero = await inspect(page); await input(page, '#p3d-pan', 100);
                    const up = await inspect(page);
                    assert.ok(fits(up)); assert.ok(up.center[1] > zero.center[1] + .01);
                }
                await page.setViewportSize({ width: viewport.width === 390 ? 430 : 1100, height: viewport.height });
                await page.waitForTimeout(200); assert.ok(fits(await inspect(page)));
                await page.locator('#p3d-reset').click();
                const reset = await inspect(page); assert.deepEqual([reset.y, reset.z, reset.rotation, reset.pan], [112, 20, 0, 0]);
                for (const raw of ['garbage', 'Infinity', '35px', '999', '-999']) {
                    await page.evaluate(raw => localStorage.setItem('gm_pitch3d_live_pan', raw), raw);
                    await page.reload(); await page.waitForFunction(() => window.__cameraPan && __cameraPan().players.length);
                    assert.equal((await inspect(page)).pan, raw === '999' ? 100 : raw === '-999' ? -100 : 0);
                }
                for (const route of [`/fixture/replay?id=${fixture}`, '/public/replay']) {
                    await page.evaluate(() => {
                        localStorage.setItem('gm_pitch3d_live_pan', '100');
                        localStorage.setItem('gm_pitch3d_replay_pan', '0');
                        localStorage.setItem('gm_pitch3d_camY', '62'); localStorage.setItem('gm_pitch3d_camZ', '201'); localStorage.setItem('gm_pitch3d_camRot', '35');
                    });
                    await page.goto(new URL(route, base).href);
                    await page.waitForFunction(() => window.__cameraPan && __cameraPan().players.length);
                    if (await page.evaluate(() => typeof pauseReplay === 'function')) await page.evaluate(() => pauseReplay());
                    assert.equal(await page.locator('#p3d-pan').count(), 1);
                    const replay = await inspect(page); assert.equal(replay.pan, 0);
                    assert.deepEqual([replay.y, replay.z, replay.rotation], [62, 201, 35]);
                    for (const pan of [-100, 100]) {
                        await input(page, '#p3d-pan', pan);
                        const moved = await inspect(page);
                        assert.ok(fits(moved));
                        assert.deepEqual(moved.position, replay.position); assert.equal(moved.fov, replay.fov);
                        assert.ok(pan > 0 ? moved.center[1] > replay.center[1] + .01 : moved.center[1] < replay.center[1] - .01);
                        await page.locator('#pitch-3d-canvas canvas').screenshot({ path: path.join(output, `${viewport.width}-${route.startsWith('/public') ? 'public' : 'replay'}-pan-${pan}.png`) });
                    }
                    await input(page, '#p3d-pan', 60);
                    await page.reload(); await page.waitForFunction(() => window.__cameraPan && __cameraPan().players.length);
                    if (await page.evaluate(() => typeof pauseReplay === 'function')) await page.evaluate(() => pauseReplay());
                    assert.equal((await inspect(page)).pan, 60, 'Replay preference survives refresh');
                    await page.locator('#p3d-reset').click();
                    assert.equal((await inspect(page)).pan, 0);
                    assert.equal(await page.evaluate(() => localStorage.getItem('gm_pitch3d_replay_pan')), '0');
                    assert.equal(await page.evaluate(() => localStorage.getItem('gm_pitch3d_live_pan')), '100');
                    await page.evaluate(() => localStorage.setItem('gm_pitch3d_replay_pan', 'garbage'));
                    await page.reload(); await page.waitForFunction(() => window.__cameraPan && __cameraPan().players.length);
                    assert.equal((await inspect(page)).pan, 0, 'Corrupt replay preference defaults to centre');
                }
                assert.deepEqual(errors, []);
                console.log(`PASS ${viewport.width}x${viewport.height}: pan, framing, rotation, resize, persistence, reset, corrupt storage, replay isolation`);
            } finally { await context.close(); }
        }
    } finally { await browser.close(); }
})().catch(e => { console.error(e.message); process.exitCode = 1; });
