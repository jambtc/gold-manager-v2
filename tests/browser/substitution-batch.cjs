'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Local instance only');
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
const output = '/tmp/gm-substitution-batch'; fs.mkdirSync(output, { recursive: true, mode: 0o700 });
function fixture(action, meta) {
    const result = spawnSync('docker', ['compose', 'exec', '-T', '-e', 'GM_E2E_ALLOW_BATCH_FIXTURES=1',
        '-e', `GM_E2E_URL=${base.href}`, '-e', `GM_E2E_USERNAME=${process.env.GM_E2E_USERNAME}`,
        'php', 'php', 'tests/browser/substitution-batch-fixture.php', action, ...(meta ? [JSON.stringify(meta)] : [])],
    { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8', timeout: 30000 });
    assert.equal(result.status, 0, result.stderr); return JSON.parse(result.stdout);
}
const pitch = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');
const instrumented = pitch.replace('    w.GMPitch3D = {', `    w.__batchScene = function () { return { players:playerMeshes,
    waiting:subWaiting,queue:subQueue,current:subActive,renderer:renderer,scene:scene,camera:camera }; };\n    w.GMPitch3D = {`);
async function login(page) {
    await page.goto(new URL('/site/login', base).href);
    await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
    await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
    await Promise.all([page.waitForURL(u => u.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
}
async function addPair(page, out, incoming) {
    await page.locator(`#starters-list [data-id="${out}"]`).click();
    await page.locator(`#bench-list [data-id="${incoming}"]`).click();
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined, args: ['--enable-unsafe-swiftshader'] });
    try {
        for (const width of [1440, 390]) {
            const meta = fixture('create'), context = await browser.newContext({ viewport: { width, height: 1000 }, serviceWorkers: 'block' });
            try {
                const page = await context.newPage(), errors = [];
                page.on('pageerror', e => errors.push(e.message));
                await page.route('**/pitch-3d.js*', r => r.fulfill({ contentType: 'application/javascript', body: instrumented }));
                await page.route('**/stream/**', r => r.abort()); // Real polling transports persisted events; no fabricated SSE.
                await login(page);
                await page.goto(new URL(`/fixture/live?id=${meta.id}`, base).href);
                await page.waitForFunction(() => window.__batchScene && __batchScene().players.length === 22);
                const cfg = await page.evaluate(() => ({ roster: GM_LIVE_CONFIG.rosterUrl, sub: GM_LIVE_CONFIG.subUrl,
                    csrfName: GM_LIVE_CONFIG.csrfParam, csrf: GM_LIVE_CONFIG.csrfToken }));
                const data = await (await page.request.get(new URL(cfg.roster, base).href)).json();
                assert.ok(data.starters.length >= 11 && data.bench.length >= 3);
                assert.ok([...data.starters, ...data.bench].every(player => Number.isInteger(player.condition)));
                const pairCount = Math.min(5, data.bench.length);
                const pairs = Array.from({ length: pairCount }, (_, i) => ({ out_id: data.starters[i].id, in_id: data.bench[i].id }));
                const subUrl = new URL(cfg.sub, base).href;
                const body = (key, substitutions) => ({ [cfg.csrfName]: cfg.csrf, request_id: key, substitutions: JSON.stringify(substitutions) });
                assert.equal((await page.request.get(subUrl)).status(), 405);
                assert.equal((await page.request.post(subUrl, { form: { request_id: 'missing-csrf', substitutions: JSON.stringify([pairs[0]]) } })).status(), 400);
                const foreign = new URL(`/live-action/substitution?fixtureId=${meta.foreign}`, base).href;
                assert.equal((await page.request.post(foreign, { form: body('foreign-manager', [pairs[0]]) })).status(), 403);
                assert.equal((await page.request.get(new URL(`/live-action/roster?fixtureId=${meta.foreign}`, base).href)).status(), 403);
                const malformed = await page.request.post(subUrl, { form: body('invalid-batch', [pairs[0], { out_id: pairs[1].out_id, in_id: -1 }]) });
                assert.equal(malformed.status(), 400); assert.equal(fixture('inspect', meta).commands, 0);
                const guest = await browser.newContext({ serviceWorkers: 'block' });
                try {
                    const response = await guest.request.post(subUrl, { form: body('anonymous-batch', [pairs[0]]), maxRedirects: 0 });
                    assert.ok([302, 401, 403].includes(response.status()));
                } finally { await guest.close(); }

                await page.locator('#sub-btn').click();
                await page.waitForFunction(() => document.querySelectorAll('#starters-list .sub-player-card').length >= 11);
                assert.ok(await page.locator('#bench-list .sub-player-condition').count() >= 3);
                const reserve = data.bench[0];
                assert.equal((await page.locator(`#bench-list [data-id="${reserve.id}"] .sub-player-condition`).textContent()).trim(), `Cond. ${reserve.condition}%`);
                for (const pair of pairs) await addPair(page, pair.out_id, pair.in_id);
                assert.equal(await page.locator('#sub-pairs .sub-pair-row').count(), pairCount);
                await page.locator('#sub-pairs .sub-remove-pair').nth(2).focus(); await page.keyboard.press('Enter');
                assert.equal(await page.locator('#sub-pairs .sub-pair-row').count(), pairCount - 1);
                await page.locator(`#starters-list [data-id="${pairs[2].out_id}"]`).click();
                assert.equal(await page.locator('#sub-confirm-btn').isDisabled(), true);
                await page.locator(`#bench-list [data-id="${pairs[2].in_id}"]`).click();
                assert.equal(await page.locator('#sub-confirm-btn').isDisabled(), false);
                assert.equal(await page.locator('.sub-pair-name').first().evaluate(el => getComputedStyle(el).color), 'rgb(248, 250, 252)');
                await page.locator('#subModal .modal-content').screenshot({ path: path.join(output, `draft-batch-${width}.png`) });
                assert.equal(await page.evaluate(() => document.getElementById('subModal').scrollWidth > innerWidth), false);
                await page.locator('#subModal [data-bs-dismiss="modal"]').last().click();
                await page.locator('#sub-btn').click();
                await page.waitForFunction(() => document.querySelectorAll('#starters-list .sub-player-card').length >= 11);
                assert.equal(await page.locator('#sub-pairs .sub-pair-row').count(), 0);
                await addPair(page, pairs[0].out_id, pairs[0].in_id); await addPair(page, pairs[1].out_id, pairs[1].in_id);

                // Forward the actual POST, then lose its response. Retry must reuse the persisted group.
                const sent = []; let drop = true;
                await page.route('**/live-action/substitution?*', async route => {
                    if (route.request().method() !== 'POST') return route.continue();
                    sent.push(new URLSearchParams(route.request().postData()));
                    if (drop) { drop = false; await route.fetch(); return route.abort('failed'); }
                    return route.continue();
                });
                await page.locator('#sub-confirm-btn').click();
                await page.waitForFunction(() => document.getElementById('sub-modal-message').textContent.length > 0);
                assert.equal(fixture('inspect', meta).commands, 2);
                await page.locator('#sub-confirm-btn').click(); await page.locator('#subModal').waitFor({ state: 'hidden' });
                assert.equal(sent.length, 2); assert.equal(sent[0].get('request_id'), sent[1].get('request_id'));
                assert.equal(fixture('inspect', meta).commands, 2);
                const conflict = await page.request.post(subUrl, { form: body(sent[0].get('request_id'), [pairs[0]]) });
                assert.equal(conflict.status(), 409);
                const competing = await Promise.all(['concurrent-one', 'concurrent-two'].map(key => page.request.post(subUrl, { form: body(key, [pairs[2]]) })));
                assert.deepEqual(competing.map(r => r.status()).sort(), [200, 409]);
                if (pairCount > 3) assert.equal((await page.request.post(subUrl, { form: body('remaining-pairs', pairs.slice(3)) })).status(), 200);
                assert.equal((await page.request.post(subUrl, { form: body('over-capacity', pairs) })).status(), 409);
                const reserved = fixture('inspect', meta); assert.equal(reserved.subs_used, 0); assert.equal(reserved.subs_pending, pairCount);
                await page.evaluate(() => openSubModal());
                await page.waitForFunction(count => document.querySelectorAll('#sub-pending-pairs .sub-pair-row').length === count, pairCount);
                assert.equal(await page.locator('#sub-confirm-btn').isDisabled(), true);
                await page.locator('#subModal [data-bs-dismiss="modal"]').last().click();
                await page.waitForTimeout(300);
                const committed = [];
                for (let i = 0; i < pairCount; i++) committed.push(...fixture('tick', meta));
                const substitutions = committed.filter(event => event.type === 'substitution');
                assert.equal(substitutions.length, pairCount);
                const batchClocks = new Map();
                for (const event of substitutions) {
                    const clock = `${event.minute}:${event.added_minute}:${event.clock_period_end}`;
                    if (batchClocks.has(event.batch_id)) assert.equal(clock, batchClocks.get(event.batch_id));
                    else batchClocks.set(event.batch_id, clock);
                }
                assert.equal(substitutions[0].batch_id, substitutions[1].batch_id);
                await page.waitForFunction(ids => ids.every(id => GMCombiPitch.lineups().home.players.some(p => Number(p.player_id) === id)) &&
                    !GMPitch3D.isSubstituting(), pairs.map(p => p.in_id), { timeout: 60000 });
                const used = fixture('inspect', meta); assert.equal(used.subs_used, pairCount); assert.equal(used.stoppage_seconds, pairCount * 60);
                const refreshed = await (await page.request.get(new URL(cfg.roster, base).href)).json();
                const visible = [...refreshed.starters, ...refreshed.bench].map(p => p.id);
                pairs.forEach(pair => assert.ok(!visible.includes(pair.out_id), 'Outgoing players never reappear in either list'));
                await page.locator('#pitch-3d-canvas canvas').screenshot({ path: path.join(output, `live-after-${width}.png`) });
                fixture('finish', meta);
                await page.goto(new URL(`/fixture/replay?id=${meta.id}`, base).href);
                await page.waitForFunction(() => window.__batchScene && __batchScene().players.length > 0);
                await page.evaluate(() => { setSpeed(30, null); startReplay(); });
                await page.waitForFunction(ids => ids.every(id => __batchScene().players.some(p => p.pid === id)) && !GMPitch3D.isSubstituting(),
                    pairs.map(p => p.in_id), { timeout: 60000 });
                await page.locator('#pitch-3d-canvas canvas').screenshot({ path: path.join(output, `replay-after-${width}.png`) });
                const colors = await page.evaluate(() => {
                    const s = __batchScene(); s.renderer.render(s.scene, s.camera); const gl = s.renderer.getContext();
                    const pixels = new Uint8Array(gl.drawingBufferWidth * gl.drawingBufferHeight * 4);
                    gl.readPixels(0, 0, gl.drawingBufferWidth, gl.drawingBufferHeight, gl.RGBA, gl.UNSIGNED_BYTE, pixels);
                    const set = new Set(); for (let i = 0; i < pixels.length; i += 64) set.add(`${pixels[i]},${pixels[i+1]},${pixels[i+2]}`);
                    return set.size;
                }); assert.ok(colors > 100); assert.deepEqual(errors, []);
                console.log(`PASS ${width}: real batch POST/retry/concurrency/security, reservations, polling, ${pairCount} sequential swaps, removed players, replay, canvas`);
            } finally { await context.close(); fixture('cleanup', meta); }
        }
    } finally { await browser.close(); }
})().catch(e => { console.error(e.stack); process.exitCode = 1; });
