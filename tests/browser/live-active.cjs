// Observes a real local live match. No fixture creation, commands or session bypass.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
const id = process.env.GM_E2E_LIVE_FIXTURE_ID;
assert.ok(id && /^[1-9][0-9]*$/.test(id), 'Live fixture ID required');
assert.ok(process.env.GM_E2E_ADMIN_USERNAME && process.env.GM_E2E_ADMIN_PASSWORD, 'Local admin account required');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');
const instrumented = source.replace('    w.GMPitch3D = {',
    '    w.__livePitch = function () { return { players: playerMeshes, ball: ballMesh, carrier: carrier, marker: carrierMarkerMesh, tick: lastTick }; };\n    w.GMPitch3D = {');

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined,
        args: ['--enable-unsafe-swiftshader'] });
    try {
        const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' });
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.addInitScript(() => {
            const Original = window.EventSource;
            window.__sseStates = [];
            window.__carrierFrames = [];
            window.EventSource = class extends Original {
                constructor(...args) {
                    super(...args);
                    this.addEventListener('message', message => {
                        try {
                            const data = JSON.parse(message.data);
                            if (data.type === 'state') {
                                window.__sseStates.push(data);
                                setTimeout(() => {
                                    if (!window.__livePitch) return;
                                    const state = __livePitch();
                                    if (!state.carrier || !state.marker || !state.tick ||
                                        state.tick.positions?.minute !== data.minute) return;
                                    window.__carrierFrames.push({ minute: data.minute,
                                        side: state.carrier.side, visible: state.marker.visible,
                                        dx: state.marker.position.x - state.carrier.mesh.position.x,
                                        dz: state.marker.position.z - state.carrier.mesh.position.z,
                                        ballGap: Math.hypot(state.ball.position.x - state.carrier.mesh.position.x,
                                            state.ball.position.z - state.carrier.mesh.position.z) });
                                }, 1200);
                            }
                        } catch (_) {}
                    });
                }
            };
        });
        await page.route('**/pitch-3d.js*', route => route.fulfill({ contentType: 'application/javascript', body: instrumented }));
        await page.goto(new URL('/site/login', base).href);
        await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_ADMIN_USERNAME);
        await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_ADMIN_PASSWORD);
        await Promise.all([page.waitForURL(url => url.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
        const response = await page.goto(new URL(`/fixture/live?id=${id}`, base).href);
        assert.ok(response && response.ok(), 'Live route success');
        assert.equal(new URL(page.url()).pathname, '/fixture/live');
        await page.waitForFunction(() => window.__sseStates.length >= 3 && window.__livePitch &&
            __livePitch().tick && __livePitch().tick.positions && __carrierFrames.length > 0,
            null, { timeout: 90000 }).catch(error => {
                return page.evaluate(() => {
                    const state = window.__livePitch && __livePitch();
                    return { states: __sseStates.length, carrierFrames: __carrierFrames.length,
                        tick: state && state.tick, visiblePlayers: state && state.players.filter(p => p.mesh.visible).length };
                }).then(evidence => {
                    console.log('Incomplete live evidence', JSON.stringify(evidence));
                    throw error;
                });
            });
        const evidence = await page.evaluate(() => {
            const states = __sseStates;
            const state = __livePitch();
            return { count: states.length, minutes: [...new Set(states.map(s => Number(s.minute)))],
                frames: states.filter(s => s.positions && s.positions.players.length > 0).length,
                carrier: state.carrier && state.carrier.pid,
                marker: state.marker && state.marker.visible,
                players: state.players.filter(p => p.mesh.visible).length,
                carrierFrames: __carrierFrames };
        });
        assert.ok(evidence.minutes.length >= 2, 'Real clock advances');
        assert.ok(evidence.frames >= 2, 'Real position frames received');
        assert.ok(evidence.players > 0, 'Players rendered');
        if (evidence.carrier) assert.equal(evidence.marker, true);
        assert.ok(evidence.carrierFrames.length > 0, 'Real live carrier observed');
        for (const sample of evidence.carrierFrames) {
            assert.equal(sample.visible, true);
            assert.ok(Math.abs(sample.dx) < .01 && Math.abs(sample.dz) < .01, 'Marker follows carrier');
            assert.ok(Math.abs(sample.ballGap - 2.6) < .5, 'Settled ball follows live carrier');
        }
        await page.locator('#pitch-3d-canvas canvas').screenshot({ path: `/tmp/gm-live-active-${id}.png` });
        assert.deepEqual(errors, []);
        console.log('PASS real authenticated SSE and moving frame', JSON.stringify(evidence));
    } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
