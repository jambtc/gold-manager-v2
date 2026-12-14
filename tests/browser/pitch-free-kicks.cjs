'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');
const instrumented = source.replace('    w.GMPitch3D = {', `    w.__freeKickState = function () {
    return { stage: freeKickStage, penalty: penaltyStage, flight: ballFlight, players: playerMeshes,
        ball: ballMesh, radius: BALL_RADIUS, fieldX: FIELD_X, fieldZ: FIELD_Z,
        renderer: renderer, scene: scene, camera: camera }; };\n    w.GMPitch3D = {`);
fs.mkdirSync('/tmp/gm-free-kicks', { recursive: true, mode: 0o700 });
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined,
        args: ['--enable-unsafe-swiftshader'] });
    try {
        for (const width of [1440, 390]) {
            const context = await browser.newContext({ viewport: { width, height: 1000 }, serviceWorkers: 'block' });
            try {
                const page = await context.newPage(), errors = [];
                page.on('pageerror', error => errors.push(error.message));
                await page.route('**/pitch-3d.js*', route => route.fulfill({ contentType: 'application/javascript', body: instrumented }));
                await page.route('**/stream/**', route => route.abort());
                await page.route('**/fixture/get-events?*', route => route.abort());
                await page.goto(new URL('/site/login', base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(url => url.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                for (const route of ['live', 'replay']) {
                    const id = process.env[`GM_E2E_${route.toUpperCase()}_FIXTURE_ID`];
                    assert.ok(id && /^[1-9][0-9]*$/.test(id), `${route} fixture required`);
                    const response = await page.goto(new URL(`/fixture/${route}?id=${id}`, base).href);
                    assert.ok(response && response.ok());
                    await page.waitForFunction(() => window.__freeKickState && __freeKickState().players.length > 10);
                    await page.evaluate(() => { if (window.pauseReplay) pauseReplay(); GMPitch3D.setPlaybackPaused(false); document.getElementById('p3d-reset').click(); });
                    for (const [side, type] of [['home', 'near_miss'], ['away', 'gk_save'], ['home', 'goal'], ['away', 'near_miss']]) {
                        await page.evaluate(({ side, type }) => {
                            GMPitch3D.reset();
                            GMCombiPitch.moveBall(side === 'home' ? 75 : 25, 'c', side, null, { minute: 78, type: 'attack_attempt', team_side: side });
                            const s = __freeKickState();
                            s.players.forEach(p => p.mesh.position.set(p.tX, p.mesh.position.y, p.tZ));
                            const taker = s.players.find(p => p.side === side && p.line === 'midfield' && p.mesh.visible);
                            window.__freeTargets = s.players.map(p => ({ pid: p.pid, x: p.tX, z: p.tZ }));
                            window.__freeAward = { id: `${side}-${type}-award`, minute: 78, type: 'freekick', team_side: side, player_id: taker.pid };
                            GMPitch3D.onEvent(__freeAward);
                            window.__freeStage = __freeKickState().stage;
                            window.__wallInitial = __freeStage.wall.map(p => ({ pid: p.pid, x: p.mesh.position.x, z: p.mesh.position.z }));
                            GMPitch3D.onEvent(__freeAward);
                            GMPitch3D.onTick(75, 'c', side, null, { minute: 78, phase: 'first_half' });
                        }, { side, type });
                        assert.equal(await page.evaluate(() => __freeKickState().stage === __freeStage), true, 'Duplicate event/state preserves stage');
                        await page.waitForFunction(() => {
                            const s = __freeKickState();
                            return s.stage && Math.hypot(s.ball.position.x - s.stage.spot.x, s.ball.position.z - s.stage.spot.z) < .2 &&
                                s.stage.wall.every(p => Math.hypot(p.mesh.position.x - p.tX, p.mesh.position.z - p.tZ) < .2);
                        });
                        const evidence = await page.evaluate(side => {
                            const s = __freeKickState(), stage = s.stage;
                            s.renderer.render(s.scene, s.camera);
                            const gl = s.renderer.getContext(), pixels = new Uint8Array(gl.drawingBufferWidth * gl.drawingBufferHeight * 4);
                            gl.readPixels(0, 0, gl.drawingBufferWidth, gl.drawingBufferHeight, gl.RGBA, gl.UNSIGNED_BYTE, pixels);
                            const colors = new Set();
                            for (let i = 0; i < pixels.length; i += 128) colors.add(`${pixels[i]},${pixels[i + 1]},${pixels[i + 2]}`);
                            return { colors: colors.size, wall: stage.wall.map(p => ({ pid: p.pid, side: p.side, gk: p.gk,
                                moved: Math.hypot(p.mesh.position.x - __wallInitial.find(w => w.pid === p.pid).x,
                                    p.mesh.position.z - __wallInitial.find(w => w.pid === p.pid).z),
                                framed: Math.abs(p.mesh.position.clone().project(s.camera).x) < 1 && Math.abs(p.mesh.position.clone().project(s.camera).y) < 1 })),
                                feet: Math.hypot(s.ball.position.x - stage.taker.mesh.position.x, s.ball.position.z - stage.taker.mesh.position.z) };
                        }, side);
                        assert.equal(evidence.wall.length, 2);
                        assert.ok(evidence.wall.every(p => p.side !== side && !p.gk && p.moved > 2 && p.framed), 'Two opposing defenders move into a visible wall');
                        assert.ok(evidence.feet < 3 && evidence.colors > 100, 'Ball at taker feet, nonblank canvas');
                        await page.locator('#pitch-3d-canvas canvas').screenshot({ path: `/tmp/gm-free-kicks/${route}-${width}-${side}-${type}.png` });
                        await page.evaluate(({ side, type }) => GMPitch3D.onEvent({ id: `${side}-${type}-result`, minute: 79, type,
                            team_side: side, origin: 'freekick' }), { side, type });
                        await page.waitForFunction(() => __freeKickState().flight && __freeKickState().ball.position.y > __freeKickState().radius + .3);
                        await page.waitForFunction(() => !__freeKickState().flight && !__freeKickState().stage);
                        assert.equal(await page.evaluate(() => __freeKickState().players.every(p => {
                            const before = __freeTargets.find(t => t.pid === p.pid);
                            return Math.abs(before.x - p.tX) < .01 && Math.abs(before.z - p.tZ) < .01;
                        })), true, 'Players return to normal targets after the shot');
                        console.log(`PASS ${route} ${width} ${side} ${type}: taker, moving wall, shot, restored positions, canvas`);
                    }
                    const guards = await page.evaluate(() => {
                        GMPitch3D.reset();
                        const taker = __freeKickState().players.find(p => p.side === 'home' && p.mesh.visible);
                        const award = { id: 'guard-award', minute: 80, type: 'freekick', team_side: 'home', player_id: taker.pid };
                        GMPitch3D.onEvent(award);
                        const stage = __freeKickState().stage;
                        GMPitch3D.onEvent({ ...award, id: 'stale-award', minute: 79 });
                        GMPitch3D.onTick(50, 'c', 'home', null, { ...award, id: 'stale-tick', minute: 79 });
                        GMPitch3D.onEvent({ id: 'stale-shot', minute: 79, type: 'near_miss', team_side: 'home', origin: 'freekick' });
                        const staleIgnored = __freeKickState().stage === stage && !__freeKickState().flight;
                        GMPitch3D.onEvent({ id: 'clearance', minute: 81, type: 'attack_attempt', team_side: 'home', origin: 'freekick' });
                        const cleared = !__freeKickState().stage;
                        GMPitch3D.onEvent({ ...award, id: 'next-award', minute: 82 });
                        GMPitch3D.onEvent({ minute: 82, type: 'half_time' });
                        const interrupted = !__freeKickState().stage;
                        GMPitch3D.reset();
                        GMPitch3D.onEvent({ ...award, id: 'unknown-player', player_id: -1 });
                        const missingIgnored = !__freeKickState().stage;
                        GMPitch3D.onEvent({ ...award, id: 'expiry-award' });
                        GMPitch3D.onTick(50, 'c', 'home', null, { minute: 83, type: 'possession', team_side: 'home' });
                        return { staleIgnored, cleared, interrupted, missingIgnored, expired: !__freeKickState().stage };
                    });
                    assert.ok(Object.values(guards).every(Boolean), JSON.stringify(guards));
                    await page.evaluate(() => { GMPitch3D.onEvent(__freeAward); GMPitch3D.reset(); });
                    assert.equal(await page.evaluate(() => __freeKickState().stage), null);
                    assert.deepEqual(errors, []);
                    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
                }
            } finally { await context.close(); }
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
