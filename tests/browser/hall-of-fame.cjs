'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
const output = '/tmp/gm-hall-of-fame'; fs.mkdirSync(output, { recursive: true, mode: 0o700 });
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/hall-of-fame/trophy-3d.js'), 'utf8');
const instrumented = source.replace("        host.classList.add('is-ready');",
    "        window.__hof = function () { return { scene, camera, renderer, trophy }; }; host.classList.add('is-ready');");
assert.notEqual(instrumented, source, 'Renderer inspection hook must match');
async function login(page) {
    await page.goto(new URL('/site/login', base).href);
    await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
    await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
    await Promise.all([page.waitForURL(u => u.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
}
async function pixels(page) {
    return page.evaluate(() => {
        const s = __hof(); s.renderer.render(s.scene, s.camera);
        const gl = s.renderer.getContext(), data = new Uint8Array(gl.drawingBufferWidth * gl.drawingBufferHeight * 4);
        gl.readPixels(0, 0, gl.drawingBufferWidth, gl.drawingBufferHeight, gl.RGBA, gl.UNSIGNED_BYTE, data);
        const colors = new Set(); for (let i = 0; i < data.length; i += 48) colors.add(`${data[i]},${data[i+1]},${data[i+2]}`);
        const box = new THREE.Box3().setFromObject(s.trophy), bounds = [];
        for (const x of [box.min.x, box.max.x]) for (const y of [box.min.y, box.max.y]) for (const z of [box.min.z, box.max.z]) {
            const p = new THREE.Vector3(x, y, z).project(s.camera); bounds.push([p.x, p.y, p.z]);
        }
        return { colors: colors.size, bounds, angle: s.trophy.rotation.y };
    });
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined, args: ['--enable-unsafe-swiftshader'] });
    try {
        const guest = await browser.newContext();
        const denied = await guest.request.get(new URL('/hall-of-fame/index', base).href, { maxRedirects: 0 });
        assert.equal(denied.status(), 302); await guest.close();
        for (const width of [1440, 1280, 390]) {
            const context = await browser.newContext({ viewport: { width, height: 1000 }, serviceWorkers: 'block' });
            try {
                const page = await context.newPage(), errors = [];
                page.on('pageerror', error => errors.push(error.message));
                await page.route('**/trophy-3d.js*', route => route.fulfill({ contentType: 'application/javascript', body: instrumented }));
                await login(page);
                for (const kind of ['league', 'national', 'champions']) {
                    const response = await page.goto(new URL(`/hall-of-fame/index?kind=${kind}`, base).href);
                    assert.equal(response.status(), 200);
                    await page.waitForFunction(() => window.__hof && document.querySelector('.honour-stage.is-ready'));
                    const s = await pixels(page); assert.ok(s.colors > 100, `Nonblank trophy: ${s.colors}`);
                    assert.ok(s.bounds.every(p => Math.abs(p[0]) < .98 && Math.abs(p[1]) < .98 && Math.abs(p[2]) < 1), 'Trophy fully framed');
                    await page.waitForTimeout(300); assert.notEqual((await pixels(page)).angle, s.angle);
                    await page.locator('#trophy-motion').click();
                    const stopped = (await pixels(page)).angle; await page.waitForTimeout(100);
                    assert.equal((await pixels(page)).angle, stopped);
                    await page.locator('#honour-stage canvas').focus(); await page.keyboard.press('ArrowRight');
                    assert.notEqual((await pixels(page)).angle, stopped);
                    await page.locator('#trophy-reset').click(); assert.equal((await pixels(page)).angle, 0);
                    assert.ok(await page.locator('tr[data-honour-id]').count() > 0);
                    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
                    await page.screenshot({ path: path.join(output, `${kind}-${width}.png`), fullPage: true });
                    if (width === 1440 && kind === 'league' && process.env.GM_E2E_CAPTURE_TROPHY === '1') {
                        await page.locator('#honour-stage canvas').screenshot({ path: path.resolve(__dirname, '../../web/bundles/hall-of-fame/trophy.png') });
                    }
                    const season = await page.locator('[name="season"] option').last().getAttribute('value');
                    await page.locator('[name="season"]').selectOption(season);
                    await Promise.all([page.waitForNavigation(), page.locator('.honour-history button[type="submit"]').click()]);
                    for (const cell of await page.locator('tr[data-honour-id] td:first-child').allTextContents()) assert.equal(cell.trim(), season);
                }
                for (const query of ['kind=unknown', 'country[]=IT', 'season=-1', 'tier=4', 'page[]=1', 'q[]=x', 'series=league:999999999']) {
                    const r = await page.request.get(new URL(`/hall-of-fame/index?${query}`, base).href);
                    assert.ok([400, 404].includes(r.status()), `${query}: ${r.status()}`);
                }
                assert.equal((await page.request.post(new URL('/hall-of-fame/index', base).href, { form: {} })).status(), 405);
                assert.deepEqual(errors, []);
                console.log(`PASS ${width}: real archived leagues/cups/Champions, authenticated filters, pixels, framing, movement and invalid inputs`);
            } finally { await context.close(); }
        }
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, reducedMotion: 'reduce', serviceWorkers: 'block' });
        try {
            const page = await context.newPage(); await login(page);
            await page.goto(new URL('/hall-of-fame/index', base).href); await page.waitForSelector('.honour-stage.is-ready');
            assert.equal(await page.locator('#trophy-motion').getAttribute('aria-pressed'), 'true');
            await context.addInitScript(() => { const original = HTMLCanvasElement.prototype.getContext;
                HTMLCanvasElement.prototype.getContext = function (type, ...args) { return /webgl/i.test(type) ? null : original.call(this, type, ...args); }; });
            await page.reload(); await page.waitForTimeout(1500);
            assert.equal(await page.locator('.honour-stage.is-ready').count(), 0);
            assert.equal(await page.locator('.honour-fallback').evaluate(img => img.complete && img.naturalWidth > 0), true);
            assert.ok(await page.locator('tr[data-honour-id]').count() > 0);
            console.log('PASS reduced-motion and real local bitmap fallback without WebGL');
        } finally { await context.close(); }
    } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
