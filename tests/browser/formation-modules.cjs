'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
fs.mkdirSync('/tmp/gm-formation-modules', { recursive: true, mode: 0o700 });
function fixture(action, meta) {
    const r = spawnSync('docker', ['compose', 'exec', '-T', '-e', 'GM_E2E_ALLOW_MODULE_FIXTURES=1', '-e', `GM_E2E_URL=${base.href}`,
        '-e', `GM_E2E_USERNAME=${process.env.GM_E2E_USERNAME}`, 'php', 'php', 'tests/browser/formation-module-fixture.php', action,
        ...(meta ? [JSON.stringify(meta)] : [])], { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8', timeout: 30000 });
    assert.equal(r.status, 0, r.stderr); return JSON.parse(r.stdout);
}
async function setup(page, meta) {
    await page.goto(new URL('/formation/view', base).href);
    // Only target the isolated owned form for mutations. Active lineup and live snapshots remain untouched.
    await page.evaluate(id => { window._gm.formationId = id; }, meta.id);
}
async function modal(page, action, name) {
    await page.locator(`[data-module-action="${action}"]`).click();
    await page.waitForSelector('#personal-module-modal.show');
    if (name !== undefined) await page.locator('#personal-module-name').fill(name);
    await page.locator('#personal-module-submit').click();
    await page.waitForSelector('#personal-module-modal.show', { state: 'hidden' });
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined, args: ['--enable-unsafe-swiftshader'] });
    try {
        const guest = await browser.newContext();
        try { assert.equal((await guest.request.get(new URL('/formation-module/index', base).href, { maxRedirects: 0 })).status(), 302); }
        finally { await guest.close(); }
        for (const width of [1440, 390]) {
            const meta = fixture('create'), context = await browser.newContext({ viewport: { width, height: 1000 }, serviceWorkers: 'block' });
            try {
                const page = await context.newPage(), errors = []; page.on('pageerror', e => errors.push(e.message));
                await page.goto(new URL('/site/login', base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(u => u.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                await setup(page, meta);
                await modal(page, 'save', meta.marker);
                let saved = fixture('inspect', meta).modules[0]; assert.ok(saved);
                assert.deepEqual(Object.keys(JSON.parse(saved.layout)).sort(), ['format', 'version', 'zones']);
                assert.equal(JSON.parse(saved.layout).zones.length, 11);
                const selected = 'custom:' + saved.id;
                assert.equal(await page.locator('#auto-module').inputValue(), selected);
                await modal(page, 'rename', meta.marker + '_renamed');
                saved = fixture('inspect', meta).modules[0]; assert.equal(Number(saved.version), 2);
                await modal(page, 'replace', saved.name); saved = fixture('inspect', meta).modules[0]; assert.equal(Number(saved.version), 3);
                const cfg = await page.evaluate(() => ({ csrf: _gm.csrfToken, csrfName: _gm.csrfName, save: _gm.moduleSaveUrl,
                    del: _gm.moduleDeleteUrl, auto: _gm.autoUrl, best: _gm.autoBestUrl, settings: _gm.saveSettingsUrl }));
                const form = extra => ({ [cfg.csrfName]: cfg.csrf, formation_id: meta.id, ...extra });
                const post = (url, extra) => page.request.post(new URL(url, base).href, { form: form(extra) });
                assert.equal((await page.request.get(new URL(cfg.save, base).href)).status(), 405);
                assert.equal((await page.request.post(new URL(cfg.save, base).href, { form: { name: meta.marker, formation_id: meta.id } })).status(), 400);
                assert.equal((await post(cfg.save, { name: saved.name, mode: 'rename', id: saved.id, version: 1 })).status(), 409);
                assert.equal((await post(cfg.save, { name: saved.name, mode: 'rename', id: meta.foreign_module, version: 1 })).status(), 404);
                assert.equal((await post(cfg.save, { name: saved.name, mode: 'create' })).status(), 422);
                assert.equal((await post(cfg.save, { name: '<script>alert(1)</script>', mode: 'create' })).status(), 422);
                assert.equal((await post(cfg.save, { name: saved.name, mode: 'create', formation_id: '1junk' })).status(), 400);
                const foreign = await post(cfg.auto, { module: 'custom:' + meta.foreign_module, tactic: 'balanced' });
                assert.equal((await foreign.json()).success, false);
                const before = fixture('inspect', meta);
                const best = await post(cfg.best, {}); assert.equal((await best.json()).success, true);
                assert.deepEqual(fixture('inspect', meta).formation, before.formation, 'Ranking is read-only');
                const applied = await post(cfg.auto, { module: selected, tactic: 'offensive', marking: 'man', offside_trap: 0 });
                assert.equal((await applied.json()).success, true);
                const after = fixture('inspect', meta);
                assert.equal(Number(after.formation.custom_module_id), Number(saved.id));
                assert.equal(after.formation.marking, 'man'); assert.equal(Number(after.formation.effort_level), 75);
                assert.ok(after.zones.every(z => JSON.parse(saved.layout).zones.includes(z)));
                const settings = await post(cfg.settings, { module: selected, tactic: 'defensive', marking: 'man', offside_trap: 0, effort_level: 75 });
                assert.equal((await settings.json()).success, true);
                await page.locator('#personal-module-tools').screenshot({ path: `/tmp/gm-formation-modules/tools-${width}.png` });
                await modal(page, 'delete');
                assert.equal(fixture('inspect', meta).modules.length, 0);
                assert.deepEqual(fixture('inspect', meta).zones, after.zones, 'Deleting module preserves assigned positions');
                assert.equal(await page.locator('#auto-module').inputValue(), 'current');
                assert.deepEqual(errors, []);
                console.log(`PASS ${width}: real CRUD/CSRF/ownership/versioning, isolated auto-assign, read-only ranking, geometry survives deletion`);
            } finally { await context.close(); fixture('cleanup', meta); }
        }
    } finally { await browser.close(); }
})().catch(e => { console.error(e.message); process.exitCode = 1; });
