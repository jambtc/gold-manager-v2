// Real routes/rendering with browser-only shot fixtures; no match/DB mutations or fabricated SSE.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Local instance only');
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD, 'Local manager credentials required');
const routes = ['live', 'replay'].map(name => {
    const id = process.env[`GM_E2E_${name.toUpperCase()}_FIXTURE_ID`];
    assert.ok(id && /^[1-9][0-9]*$/.test(id), `${name} fixture ID required`);
    return [name, `/fixture/${name}?id=${id}`];
});
const output = '/tmp/gm-pitch-ball-flight';
fs.mkdirSync(output, { recursive: true, mode: 0o700 });
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');
const instrumented = source.replace('    w.GMPitch3D = {',
    `    w.__ballFlightState = function () { return { ball: ballMesh, shadow: ballShadowMesh,
        flight: ballFlight, players: playerMeshes, carrier: carrier, marker: carrierMarkerMesh,
        penalty: penaltyStage, transition: fieldTransition,
        boxDepth: GROUND_PLANE_L * .12, arc: GROUND_PLANE_W * .10,
        fieldX: FIELD_X, fieldZ: FIELD_Z, netBack: FIELD_Z + GOAL_NET_DEPTH - NET_BACK_MARGIN, radius: BALL_RADIUS,
        renderer: renderer, scene: scene, camera: camera }; };\n    w.GMPitch3D = {`);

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
                // Freeze live transport during controlled visual cases. Login, routes and lineups stay real.
                await page.route('**/stream/**', route => route.abort());
                await page.route('**/fixture/get-events?*', route => route.abort());
                await page.goto(new URL('/site/login', base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(url => url.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                for (const [name, route] of routes) {
                    const response = await page.goto(new URL(route, base).href);
                    assert.ok(response && response.ok());
                    assert.equal(new URL(page.url()).pathname, `/fixture/${name}`);
                    await page.waitForFunction(() => window.__ballFlightState && __ballFlightState().players.length > 0);
                    await page.evaluate(() => {
                        if (window.pauseReplay) pauseReplay();
                        GMPitch3D.setPlaybackPaused(false);
                        document.getElementById('p3d-reset').click();
                    });
                    for (const side of ['home', 'away']) {
                        for (const type of ['near_miss', 'gk_save']) {
                            await page.evaluate(({ side, type, live }) => {
                                GMPitch3D.reset();
                                const s = __ballFlightState();
                                const bp = side === 'home' ? 74 : 26;
                                GMCombiPitch.moveBall(bp, 'l', side, null, { type: 'attack_attempt' });
                                // Reach the actual shooter area before taking the controlled shot.
                                s.ball.position.set(s.ball.userData.tX, s.radius, s.ball.userData.tZ);
                                const event = { id: `${side}-${type}`, minute: 30, type, team_side: side };
                                window.__flightSamples = [];
                                const sample = () => {
                                    const state = __ballFlightState();
                                    __flightSamples.push({ x: state.ball.position.x, y: state.ball.position.y,
                                        z: state.ball.position.z, shadowY: state.shadow.position.y,
                                        opacity: state.shadow.material.opacity, carrier: !!state.carrier });
                                    if (state.flight) requestAnimationFrame(sample);
                                };
                                GMPitch3D.onEvent(event);
                                GMCombiPitch.moveBall(side === 'home' ? 88 : 12, 'l', side, null,
                                    live ? { minute: 30, phase: 'first_half' } : event);
                                requestAnimationFrame(sample);
                            }, { side, type, live: name === 'live' });
                            await page.waitForFunction(() => __flightSamples.length > 2 && !__ballFlightState().flight);
                            const evidence = await page.evaluate(() => {
                                const s = __ballFlightState(), p = s.ball.position;
                                const projected = p.clone().project(s.camera);
                                s.renderer.render(s.scene, s.camera);
                                const gl = s.renderer.getContext();
                                const pixels = new Uint8Array(gl.drawingBufferWidth * gl.drawingBufferHeight * 4);
                                gl.readPixels(0, 0, gl.drawingBufferWidth, gl.drawingBufferHeight, gl.RGBA, gl.UNSIGNED_BYTE, pixels);
                                const colors = new Set();
                                for (let i = 0; i < pixels.length; i += 64) colors.add(`${pixels[i]},${pixels[i + 1]},${pixels[i + 2]}`);
                                return { x: p.x, y: p.y, z: p.z, fieldZ: s.fieldZ, radius: s.radius,
                                    projected: { x: projected.x, y: projected.y, z: projected.z },
                                    samples: __flightSamples, colors: colors.size };
                            });
                            assert.ok(evidence.samples.some(p => p.y > evidence.radius + .5), 'Visible vertical motion');
                            assert.ok(evidence.samples.every(p => !p.carrier && p.shadowY === .03), 'No false carrier; shadow stays on ground');
                            assert.ok(evidence.samples.some(p => p.opacity < .95), 'Airborne shadow fades');
                            assert.equal(evidence.y, evidence.radius);
                            if (type === 'near_miss') assert.ok(Math.abs(evidence.z) > evidence.fieldZ + evidence.radius);
                            else {
                                assert.ok(Math.abs(evidence.z) < evidence.fieldZ);
                                const depths = evidence.samples.map(p => Math.abs(p.z));
                                assert.ok(Math.max(...depths) > depths[depths.length - 1] + 4, 'Save visibly reverses direction');
                            }
                            for (const value of Object.values(evidence.projected)) assert.ok(Math.abs(value) <= 1, 'Ball stays in default camera frame');
                            assert.ok(evidence.colors > 100, 'Nonblank canvas pixels');
                            await page.locator('#pitch-3d-canvas canvas').screenshot({ path: path.join(output, `${name}-${type}-${side}-${width}.png`) });
                        }
                        await page.evaluate(side => GMCombiPitch.moveBall(side === 'home' ? 100 : 0, 'c', side, null, { type: 'goal' }), side);
                        await page.waitForTimeout(1200);
                        assert.equal(await page.evaluate(() => {
                            const s = __ballFlightState();
                            return Math.abs(s.ball.position.z) <= s.netBack + .01 && !s.flight;
                        }), true, 'Goal stays inside net');
                    }
                    // The reported set-piece path has an event but no spatial state for its result.
                    await page.evaluate(() => {
                        GMPitch3D.reset();
                        GMCombiPitch.moveBall(74, 'r', 'home', null, { minute: 8 });
                        GMPitch3D.onEvent({ id: 471394, minute: 8, type: 'freekick', team_side: 'home', player_id: 2583 });
                        const s = __ballFlightState();
                        s.ball.position.set(s.ball.userData.tX, s.radius, s.ball.userData.tZ);
                        window.__freeKickStart = s.ball.position.clone();
                        GMPitch3D.onEvent({ id: 471395, minute: 9, type: 'near_miss', team_side: 'home', player_id: 2583, origin: 'freekick' });
                    });
                    await page.waitForFunction(() => {
                        const s = __ballFlightState();
                        return s.flight && s.ball.position.distanceTo(__freeKickStart) > 2;
                    });
                    await page.waitForFunction(() => !__ballFlightState().flight);
                    assert.equal(await page.evaluate(() => Math.abs(__ballFlightState().ball.position.z) > __ballFlightState().fieldZ), true);

                    for (const side of ['home', 'away']) {
                        for (const type of ['penalty_miss', 'gk_save', 'goal']) {
                            await page.evaluate(({ side, type }) => {
                                GMPitch3D.reset();
                                GMCombiPitch.moveBall(side === 'home' ? 75 : 25, 'c', side, null, { minute: 8 });
                                const s = __ballFlightState();
                                window.__penaltyTargets = s.players.map(p => ({ pid: p.pid, x: p.tX, z: p.tZ }));
                                const taker = s.players.find(p => p.side === side && !p.gk && p.mesh.visible);
                                GMPitch3D.onEvent({ id: `${side}-${type}-award`, minute: 8, type: 'penalty_awarded', team_side: side, player_id: taker.pid });
                                window.__penaltyTaker = taker.pid;
                            }, { side, type });
                            await page.waitForFunction(() => {
                                const s = __ballFlightState();
                                return s.penalty && Math.abs(s.ball.position.z - s.penalty.spot) < .2 &&
                                    s.players.every(p => !p.mesh.visible || Math.hypot(p.mesh.position.x - p.tX, p.mesh.position.z - p.tZ) < .2);
                            });
                            assert.equal(await page.evaluate(side => {
                                const s = __ballFlightState(), direction = side === 'home' ? -1 : 1;
                                return s.players.filter(p => p.mesh.visible && !p.gk && p.pid !== __penaltyTaker).every(p =>
                                    direction * p.mesh.position.z < s.fieldZ - s.boxDepth &&
                                    direction * p.mesh.position.z < Math.abs(s.penalty.spot) - s.arc);
                            }, side), true, 'All other players outside penalty area and arc');
                            await page.locator('#pitch-3d-canvas canvas').screenshot({ path: path.join(output, `${name}-penalty-setup-${side}-${type}-${width}.png`) });
                            await page.evaluate(({ side, type }) => {
                                GMPitch3D.onEvent({ id: `${side}-${type}-result`, minute: 9, type, team_side: side, origin: 'penalty', is_penalty: true });
                            }, { side, type });
                            await page.waitForFunction(() => __ballFlightState().flight && __ballFlightState().ball.position.y > __ballFlightState().radius + .5);
                            await page.waitForFunction(() => !__ballFlightState().flight && !__ballFlightState().penalty);
                            assert.equal(await page.evaluate(() => {
                                const s = __ballFlightState();
                                return s.players.every(p => {
                                    const before = __penaltyTargets.find(t => t.pid === p.pid);
                                    return before && Math.abs(before.x - p.tX) < .01 && Math.abs(before.z - p.tZ) < .01;
                                });
                            }), true, 'Players return to their previous formation targets');
                        }
                    }

                    await page.evaluate(() => { GMPitch3D.reset(); GMPitch3D.onEvent({ type: 'pre_match', minute: 0 }); });
                    assert.equal(await page.evaluate(() => __ballFlightState().transition.kind), 'enter');
                    assert.equal(await page.evaluate(() => {
                        const s = __ballFlightState();
                        return s.transition.entries.every(e => e.from.x === s.fieldX + 3 && e.from.z === 0);
                    }), true, 'Both teams enter from the same right-side midfield point');
                    await page.waitForFunction(() => !__ballFlightState().transition && __ballFlightState().players.every(p => p.mesh.visible));
                    assert.equal(await page.evaluate(() => __ballFlightState().players.every(p => p.side === 'home' ? p.mesh.position.z > 0 : p.mesh.position.z < 0)), true);
                    await page.locator('#pitch-3d-canvas canvas').screenshot({ path: path.join(output, `${name}-entrance-${width}.png`) });
                    await page.evaluate(() => GMPitch3D.onEvent({ type: 'half_time', minute: 45 }));
                    assert.equal(await page.evaluate(() => {
                        const s = __ballFlightState();
                        return s.transition.entries.every(e => e.to.x === s.fieldX + 3 && e.to.z === 0);
                    }), true, 'Both teams exit through the same right-side midfield point');
                    await page.waitForFunction(() => !__ballFlightState().transition && __ballFlightState().players.every(p => !p.mesh.visible));
                    await page.evaluate(() => GMPitch3D.onEvent({ type: 'second_half_start', minute: 45, team_side: 'away' }));
                    await page.waitForFunction(() => !__ballFlightState().transition && __ballFlightState().players.every(p => p.mesh.visible));
                    await page.evaluate(() => GMPitch3D.onEvent({ type: 'full_time', minute: 90 }));
                    await page.waitForFunction(() => !__ballFlightState().transition && __ballFlightState().players.every(p => !p.mesh.visible));
                    await page.evaluate(() => GMPitch3D.reset());
                    await page.waitForFunction(() => {
                        const s = __ballFlightState();
                        return Math.hypot(s.ball.position.x, s.ball.position.z) < .2 && s.ball.position.y === s.radius;
                    }, null, { timeout: 10000 });
                    assert.deepEqual(errors, []);
                    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
                    console.log(`PASS ${name} ${width}: event-only free kick, home/away penalties, entrances/exits, shadows, reset, pixels/frame`);
                }
            } finally { await context.close(); }
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
