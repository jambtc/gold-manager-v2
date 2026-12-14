// Local authenticated routes, controlled presentation events; no match or database mutations.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');
const body = source.replace('    w.GMPitch3D = {',
    '    w.__tactics = function () { return { players: playerMeshes, ball: ballMesh, carrier: carrier, styles: matchStyles, renderer: renderer, scene: scene, camera: camera }; };\n    w.GMPitch3D = {');
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined,
        args: ['--enable-unsafe-swiftshader'] });
    try {
        for (const width of [1440, 390]) {
            const context = await browser.newContext({ viewport: { width, height: 1000 }, serviceWorkers: 'block' });
            try {
                const page = await context.newPage(), errors = [];
                page.on('pageerror', e => errors.push(e.message));
                await page.route('**/pitch-3d.js*', r => r.fulfill({ contentType: 'application/javascript', body }));
                for (const name of ['live', 'replay']) {
                    const script = fs.readFileSync(path.resolve(__dirname, `../../web/bundles/fixture/${name}.js`), 'utf8');
                    const declaration = name === 'live' ? '    function processEvent(ev) {' : '    function appendEvent(ev) {';
                    const hook = name === 'live' ? '    window.__restartLog = processEvent;\n' : '    window.__restartLog = appendEvent;\n';
                    await page.route(`**/bundles/fixture/${name}.js*`, r => r.fulfill({ contentType: 'application/javascript', body: script.replace(declaration, hook + declaration) }));
                }
                await page.route('**/stream/**', r => r.abort());
                await page.route('**/fixture/get-events?*', r => r.abort());
                await page.goto(new URL('/site/login', base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(u => u.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                for (const name of ['live', 'replay']) {
                    const id = process.env[`GM_E2E_${name.toUpperCase()}_FIXTURE_ID`];
                    assert.match(id || '', /^[1-9][0-9]*$/);
                    const response = await page.goto(new URL(`/fixture/${name}?id=${id}`, base).href);
                    assert.ok(response.ok());
                    await page.waitForFunction(() => window.__tactics && __tactics().players.length > 0);
                    await page.evaluate(() => { if (window.pauseReplay) pauseReplay(); document.getElementById('p3d-reset').click(); });
                    if (name === 'replay') {
                        const restarts = await page.evaluate(() => {
                            const events = GM_REPLAY_CONFIG.events;
                            return events.filter(e => e.type === 'goal').map(goal => {
                                const next = events.slice(events.indexOf(goal) + 1).find(e =>
                                    ['goal_restart', 'goal', 'near_miss', 'gk_save', 'attack_attempt', 'possession_control', 'midfield_duel'].includes(e.type));
                                return { type: next && next.type, side: next && next.team_side, scorer: goal.team_side };
                            });
                        });
                        assert.ok(restarts.length > 0, 'Real replay must contain goals');
                        restarts.forEach(r => { assert.equal(r.type, 'goal_restart'); assert.notEqual(r.side, r.scorer); });
                        console.log(`PASS real replay: ${restarts.length} goals followed by conceding-team restart`);
                    }
                    const result = await page.evaluate(live => {
                        GMCombiPitch.moveBall(50, 'c', '', null, { type: 'kickoff', minute: 0 });
                        const side = live && GM_LIVE_CONFIG.userSide || 'home';
                        const spans = [];
                        for (const [index, tactic] of [[0, 'ultra_defensive'], [3, 'balanced'], [6, 'ultra_offensive']]) {
                            const slider = live && document.getElementById('live-style-slider');
                            if (slider) {
                                slider.value = index; slider.dispatchEvent(new Event('input', { bubbles: true }));
                            } else GMPitch3D.onEvent({ type: 'tactic_change', team_side: side, tactic });
                            const zs = __tactics().players.filter(p => p.side === side && !p.gk).map(p => p.tZ);
                            spans.push(Math.max(...zs) - Math.min(...zs));
                        }
                        GMCombiPitch.moveBall(80, 'r', 'home', null, { type: 'attack_attempt', minute: 45 });
                        GMPitch3D.onEvent({ type: 'half_time', minute: 45 });
                        const s = __tactics();
                        return { spans, halves: s.players.every(p => p.side === 'home' ? p.tZ > 0 : p.tZ < 0),
                            centered: s.ball.userData.tX === 0 && s.ball.userData.tZ === 0, carrier: !!s.carrier };
                    }, name === 'live');
                    assert.ok(result.spans[0] < result.spans[1] && result.spans[1] < result.spans[2], JSON.stringify(result));
                    assert.ok(result.halves && result.centered && !result.carrier);
                    const possession = await page.evaluate(() => {
                        const actor = __tactics().players.find(p => p.side === 'home' && !p.gk);
                        GMCombiPitch.moveBall(60, 'c', 'home', null,
                            { type: 'possession_control', team_side: 'home', player_id: actor.pid, minute: 46 });
                        return { emphasized: actor.mesh.userData.emphasized,
                            count: __tactics().players.filter(p => p.mesh.userData.emphasized).length };
                    });
                    assert.equal(possession.emphasized, true);
                    assert.equal(possession.count, 1);
                    const geometry = await page.evaluate(() => {
                        const s = __tactics(), actors = s.players.filter(p => p.side === 'home' && p.line === 'midfield').slice(0, 2);
                        if (actors.length < 2) throw new Error('Two midfielders required for live geometry check');
                        const event = { type: 'midfield_duel', team_side: 'home', player_id: actors[0].pid, minute: 46 };
                        GMPitch3D.onEvent(event);
                        const positions = { players: s.players.map(p => ({ id: p.pid, side: p.side,
                            x: p.pid === actors[1].pid ? .45 : p.baseDepth,
                            y: p.pid === actors[1].pid ? .95 : .05 })), ball_x: .45, ball_y: .95 };
                        GMCombiPitch.moveBall(60, 'c', 'home', positions, { minute: 46, phase: 'first_half' });
                        return { carrier: __tactics().carrier && __tactics().carrier.pid, expected: actors[1].pid,
                            emphasized: actors[1].mesh.userData.emphasized, other: actors[0].mesh.userData.emphasized };
                    });
                    assert.equal(geometry.carrier, geometry.expected);
                    assert.equal(geometry.emphasized, true);
                    assert.equal(geometry.other, false);
                    const restart = await page.evaluate(() => {
                        GMPitch3D.onEvent({ id: 'browser-restart', type: 'goal_restart', team_side: 'away', minute: 47 });
                        // Live state may arrive after the event with stale positions from the previous play.
                        GMCombiPitch.moveBall(10, 'r', 'away', null, { phase: 'first_half', minute: 47 });
                        const s = __tactics();
                        return { halves: s.players.every(p => p.side === 'home' ? p.tZ > 0 : p.tZ < 0),
                            takers: s.players.filter(p => p.side === 'away' && p.line === 'midfield' && p.tX === 0 && p.tZ === -1.2).length,
                            centered: s.ball.userData.tX === 0 && s.ball.userData.tZ === 0 };
                    });
                    assert.ok(restart.halves && restart.centered);
                    assert.equal(restart.takers, 1);
                    const commentary = await page.evaluate(() => {
                        const event = { id: 'browser-second-half', type: 'second_half_start', team_side: 'away', minute: 45, added_minute: 3 };
                        GMPitch3D.onEvent(event);
                        const name = GMFixtureEventUi.restartTakerText(event);
                        __restartLog(event);
                        return { name, text: document.querySelector('.restart-taker').textContent,
                            clock: document.querySelector('#event-log .event-time').textContent };
                    });
                    assert.ok(commentary.name && commentary.text.includes(commentary.name));
                    assert.equal(commentary.clock, "45'");
                    assert.ok(!commentary.text.includes('SECONDO TEMPO:'));
                    await page.waitForFunction(() => __tactics().players.every(p => Math.hypot(p.mesh.position.x - p.tX, p.mesh.position.z - p.tZ) < .2));
                    await page.locator('#pitch-3d-canvas canvas').screenshot({ path: `/tmp/gm-tactics-${name}-${width}.png` });
                    const colors = await page.evaluate(() => {
                        const s = __tactics(); s.renderer.render(s.scene, s.camera);
                        const gl = s.renderer.getContext(), pixels = new Uint8Array(gl.drawingBufferWidth * gl.drawingBufferHeight * 4);
                        gl.readPixels(0, 0, gl.drawingBufferWidth, gl.drawingBufferHeight, gl.RGBA, gl.UNSIGNED_BYTE, pixels);
                        const colors = new Set();
                        for (let i = 0; i < pixels.length; i += 64) colors.add(`${pixels[i]},${pixels[i + 1]},${pixels[i + 2]}`);
                        return colors.size;
                    });
                    assert.ok(colors > 100);
                    console.log(`PASS ${name} ${width}: style compactness, interval halves, centre ball, rendered canvas`);
                }
                assert.deepEqual(errors, []);
            } finally { await context.close(); }
        }
    } finally { await browser.close(); }
})().catch(e => { console.error(e.message); process.exitCode = 1; });
