const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Local instance only');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');
const instrumented = source.replace('    w.GMPitch3D = {',
    '    w.__possessionState = function () { return { players: playerMeshes, ball: ballMesh, marker: carrierMarkerMesh, carrier: carrier, renderer: renderer, scene: scene, camera: camera }; };\n    w.GMPitch3D = {');

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined,
        args: ['--enable-unsafe-swiftshader'] });
    try {
        for (const width of [1440, 390]) {
            const page = await browser.newPage({ viewport: { width, height: 1000 } });
            try {
                const errors = [];
                page.on('pageerror', error => errors.push(error.message));
                // Only introspection is added; rendering/ball logic and lineup HTTP are real.
                await page.route('**/bundles/fixture/pitch-3d.js*', route => route.fulfill({ contentType: 'application/javascript', body: instrumented }));
                await page.goto(new URL('/public/replay', base).href);
                await page.waitForFunction(() => window.__possessionState && __possessionState().players.length > 0);
                await page.evaluate(() => { window.pauseReplay(); document.getElementById('p3d-reset').click(); });
                const actors = await page.evaluate(() => __possessionState().players.filter(p => p.side === 'away' && !p.gk).slice(0, 2).map(p => p.pid));
                assert.equal(actors.length, 2);
                for (const [index, type] of ['midfield_duel', 'possession_control'].entries()) {
                    await page.evaluate(({ id, type }) => {
                        const event = { type, team_side: 'away', player_id: id };
                        GMPitch3D.onEvent(event);
                        GMCombiPitch.moveBall(38, 'l', 'away', null, event);
                    }, { id: actors[index], type });
                    await page.waitForFunction(() => {
                        const s = __possessionState();
                        return s.players.every(p => Math.hypot(p.mesh.position.x - p.tX, p.mesh.position.z - p.tZ) < .15) &&
                            Math.hypot(s.ball.position.x - s.ball.userData.tX, s.ball.position.z - s.ball.userData.tZ) < .15;
                    });
                    const result = await page.evaluate(id => {
                        const state = __possessionState();
                        const actor = state.players.find(p => p.pid === id);
                        return { highlighted: actor.mesh.userData.emphasized,
                            carrier: state.carrier && state.carrier.pid,
                            markerVisible: state.marker.visible,
                            markerDx: state.marker.position.x - actor.mesh.position.x,
                            markerDz: state.marker.position.z - actor.mesh.position.z,
                            dx: state.ball.position.x - actor.mesh.position.x,
                            dz: state.ball.position.z - actor.mesh.position.z,
                            highlights: state.players.filter(p => p.mesh.userData.emphasized).length };
                    }, actors[index]);
                    assert.equal(result.highlighted, true);
                    assert.equal(result.highlights, 1);
                    assert.equal(result.carrier, actors[index]);
                    assert.equal(result.markerVisible, false);
                    assert.ok(Math.abs(result.markerDx) < .01 && Math.abs(result.markerDz) < .01);
                    assert.ok(Math.abs(result.dx) < 0.2 && Math.abs(result.dz - 2.6) < 0.2, JSON.stringify(result));
                }
                await page.locator('#pitch-3d-canvas canvas').screenshot({ path: `/tmp/gm-pitch-possession-${width}.png` });
                const colors = await page.evaluate(() => {
                    const s = __possessionState(), gl = s.renderer.getContext();
                    s.renderer.render(s.scene, s.camera);
                    const pixels = new Uint8Array(gl.drawingBufferWidth * gl.drawingBufferHeight * 4);
                    gl.readPixels(0, 0, gl.drawingBufferWidth, gl.drawingBufferHeight, gl.RGBA, gl.UNSIGNED_BYTE, pixels);
                    const unique = new Set();
                    for (let i = 0; i < pixels.length; i += 64) unique.add(`${pixels[i]},${pixels[i + 1]},${pixels[i + 2]}`);
                    return unique.size;
                });
                assert.ok(colors > 100);
                assert.deepEqual(errors, []);
                console.log(`PASS ${width}: actor changes, emphasis and animated ball agree; canvas pixels nonblank`);
            } finally { await page.close(); }
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
