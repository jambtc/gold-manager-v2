'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
assert.equal(process.env.GM_E2E_ALLOW_ACTIVE_FORMATION, '1', 'Explicit approval required for active lineup tests');
const output = '/tmp/gm-formation-presets'; fs.mkdirSync(output, { recursive: true, mode: 0o700 });
function fixture(action, meta, variant) {
    const r = spawnSync('docker', ['compose', 'exec', '-T', '-e', 'GM_E2E_ALLOW_PRESET_FIXTURES=1', '-e', `GM_E2E_URL=${base.href}`,
        '-e', `GM_E2E_USERNAME=${process.env.GM_E2E_USERNAME}`, 'php', 'php', 'tests/browser/formation-preset-fixture.php', action,
        ...(meta ? [JSON.stringify(meta)] : []), ...(variant ? [String(variant)] : [])], { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8', timeout: 30000 });
    assert.equal(r.status, 0, r.stderr); return JSON.parse(r.stdout);
}
const lineup = s => s.slots.map(p => [Number(p.player_id), Number(p.zone)]).sort((a, b) => a[1] - b[1]);
const fields = ['tactic', 'marking', 'offside_trap', 'trained_tactic', 'effort_level', 'captain_player_id', 'penalty_player_id', 'freekick_player_id', 'corner_player_id'];
async function cfg(page) { return page.evaluate(() => ({ csrfName: _gm.csrfName, csrfToken: _gm.csrfToken, formationId: _gm.formationId })); }
async function post(page, action, body) {
    const c = await cfg(page);
    return page.request.post(new URL('/formation-preset/' + action, base).href, { form: { [c.csrfName]: c.csrfToken, ...body } });
}
async function modal(page, slot, action, name, cancel = false) {
    await page.locator(`[data-preset-slot="${slot}"] [data-preset-action="${action}"]`).click();
    await page.waitForSelector('#formation-preset-modal.show');
    await page.waitForFunction(() => !document.getElementById('formation-preset-submit').disabled);
    if (name !== undefined) await page.locator('#formation-preset-name').fill(name);
    if (cancel) { await page.locator('#formation-preset-modal [data-bs-dismiss="modal"]').first().click(); }
    else if (action === 'load') {
        await page.waitForFunction(() => !document.getElementById('formation-preset-submit').disabled);
        assert.equal(await page.locator('#formation-preset-preview td svg').count(), 11, 'Every role uses the shared icon badge');
        await page.locator('#formation-preset-preview').screenshot({ path: path.join(output, `preview-${slot}-${page.viewportSize().width}.png`) });
        await Promise.all([page.waitForEvent('load'), page.locator('#formation-preset-submit').click()]);
    } else { await page.locator('#formation-preset-submit').click(); }
    await page.waitForFunction(() => !document.querySelector('#formation-preset-modal.show') || document.getElementById('formation-preset-error').textContent);
    assert.equal(await page.locator('#formation-preset-error').textContent(), '', 'Preset modal error');
    await page.waitForSelector('#formation-preset-modal.show', { state: 'hidden' });
}
async function canvasCheck(page, name) {
    const canvas = page.locator('#formation-scene canvas'); await canvas.waitFor({ state: 'visible', timeout: 30000 });
    const png = await canvas.screenshot({ path: path.join(output, name + '.png') });
    const colors = await page.evaluate(async encoded => {
        const bytes = Uint8Array.from(atob(encoded), c => c.charCodeAt(0));
        const bitmap = await createImageBitmap(new Blob([bytes], { type: 'image/png' }));
        const sample = document.createElement('canvas'); sample.width = bitmap.width; sample.height = bitmap.height;
        const ctx = sample.getContext('2d'); ctx.drawImage(bitmap, 0, 0); bitmap.close();
        const pixels = ctx.getImageData(0, 0, sample.width, sample.height).data, unique = new Set();
        for (let i = 0; i < pixels.length; i += 64) unique.add(`${pixels[i]},${pixels[i + 1]},${pixels[i + 2]}`);
        return unique.size;
    }, png.toString('base64'));
    assert.ok(colors > 100, '3D must be nonblank');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'No horizontal overflow');
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined, args: ['--enable-unsafe-swiftshader'] });
    try {
        const guest = await browser.newContext();
        try { assert.equal((await guest.request.get(new URL('/formation-preset/index', base).href, { maxRedirects: 0 })).status(), 302); }
        finally { await guest.close(); }
        for (const width of [1440, 390]) {
            const meta = fixture('backup'), context = await browser.newContext({ viewport: { width, height: 1000 }, serviceWorkers: 'block' });
            console.log(`Backup created for ${width}; recovery token ${meta.token}`);
            try {
                const page = await context.newPage(), errors = []; page.on('pageerror', e => errors.push(e.message));
                await page.goto(new URL('/site/login', base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(u => u.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                const saved = [];
                for (let slot = 1; slot <= 3; slot++) {
                    fixture('prepare', meta, slot); await page.goto(new URL('/formation/view', base).href);
                    if (slot === 1) {
                        const unchanged = fixture('inspect', meta);
                        await page.locator('[data-preset-slot="1"] [data-preset-action="save"]').click();
                        await page.waitForFunction(() => !document.getElementById('formation-preset-submit').disabled);
                        await page.locator('#formation-preset-name').fill('<invalid>');
                        await page.locator('#formation-preset-submit').click();
                        await page.waitForFunction(() => !!document.getElementById('formation-preset-error').textContent);
                        const message = await page.locator('#formation-preset-error').textContent();
                        assert.ok(message && !/Unexpected token|DOCTYPE|not valid JSON/.test(message), 'Validation error must be readable, not a JSON parser exception');
                        assert.deepEqual(fixture('inspect', meta), unchanged, 'Rejected UI save changes nothing');
                        await page.locator('#formation-preset-modal [data-bs-dismiss="modal"]').first().click();
                        await page.waitForSelector('#formation-preset-modal.show', { state: 'hidden' });
                        const decoder = await page.evaluate(async () => {
                            const cases = [new Response('<!DOCTYPE html>', { status: 502, headers: { 'Content-Type': 'text/html' } }),
                                new Response('<!DOCTYPE html>', { status: 400, headers: { 'Content-Type': 'text/html' } }),
                                new Response('{broken', { status: 200, headers: { 'Content-Type': 'application/json' } })];
                            const messages = [];
                            for (const response of cases) { try { await _gm.readResponse(response); } catch (e) { messages.push(e.message); } }
                            return messages;
                        });
                        assert.equal(decoder.length, 3); assert.ok(decoder.every(m => m && !/Unexpected token|DOCTYPE/.test(m)));
                    }
                    // Exercise actual range handlers and save while the serialized autosave queue is pending.
                    await page.evaluate(slot => {
                        const style = document.getElementById('tactic-style-slider'); style.value = String(slot + 1);
                        style.dispatchEvent(new Event('input', { bubbles: true })); style.dispatchEvent(new Event('change', { bubbles: true }));
                        const effort = document.getElementById('effort-level-input'); effort.value = String(slot * 25);
                        effort.dispatchEvent(new Event('input', { bubbles: true })); effort.dispatchEvent(new Event('change', { bubbles: true }));
                        document.getElementById('marking-type').value = slot === 2 ? 'man' : 'zone';
                        document.getElementById('offside-trap').value = String(slot % 2);
                    }, slot);
                    await modal(page, slot, 'save', `_sip285_e2e_${slot}_${width}`);
                    saved.push(fixture('inspect', meta));
                    assert.equal(saved[slot - 1].formation.tactic, ['defensive', 'balanced', 'offensive'][slot - 1]);
                    assert.equal(Number(saved[slot - 1].formation.effort_level), slot * 25);
                }
                let before = fixture('inspect', meta);
                await modal(page, 1, 'save', '_sip285_e2e_cancelled', true);
                assert.deepEqual(fixture('inspect', meta).presets, before.presets, 'Cancelled overwrite writes nothing');
                await modal(page, 2, 'rename', '_sip285_e2e_renamed');
                await modal(page, 3, 'save', `_sip285_e2e_3_${width}`);
                const version = fixture('inspect', meta).presets.find(p => Number(p.slot_index) === 1).version;
                const races = await Promise.all(['a', 'b'].map(suffix => post(page, 'rename', { slot: 1, version, name: `_sip285_e2e_race_${suffix}` })));
                assert.deepEqual(races.map(r => r.status()).sort(), [200, 409], 'Only one concurrent writer wins');
                await page.reload();
                for (let slot = 1; slot <= 3; slot++) {
                    await modal(page, slot, 'load');
                    const after = fixture('inspect', meta);
                    assert.deepEqual(lineup(after), lineup(saved[slot - 1]));
                    for (const key of fields) assert.deepEqual(after.formation[key], saved[slot - 1].formation[key], key);
                    assert.equal(after.snapshots_unchanged, true);
                    const ui = await page.evaluate(() => ({ tactic: document.getElementById('auto-tactic').value,
                        effort: document.getElementById('effort-level-input').value, ids: _gm.slots.filter(s => s.player_id).map(s => Number(s.player_id)).sort((a, b) => a - b) }));
                    assert.equal(ui.tactic, saved[slot - 1].formation.tactic); assert.equal(Number(ui.effort), Number(saved[slot - 1].formation.effort_level));
                    assert.deepEqual(ui.ids, lineup(saved[slot - 1]).map(s => s[0]).sort((a, b) => a - b));
                    assert.equal(Number(await page.locator('#team-strength-badge').textContent()), after.strength.overall);
                    for (const dept of ['GK', 'DF', 'MF', 'FW']) assert.equal(Number(await page.locator('#dept-val-' + dept).textContent()), after.strength.dept[dept]);
                    await canvasCheck(page, `pitch-${width}-slot${slot}`);
                }
                await page.locator('#formation-preset-list').screenshot({ path: path.join(output, `slots-${width}.png`) });
                before = fixture('inspect', meta); const preset = before.presets.find(p => Number(p.slot_index) === 1);
                const invalid = await post(page, 'save', { slot: 4, version: 0, name: 'Fourth', settings: '{}' });
                assert.equal(invalid.status(), 400); assert.match(invalid.headers()['content-type'], /application\/json/);
                assert.equal((await invalid.json()).status, 400);
                assert.equal((await post(page, 'load', { slot: 0, version: 1 })).status(), 400);
                assert.equal((await post(page, 'rename', { slot: 1, version: 0, name: 'stale' })).status(), 409);
                assert.equal((await post(page, 'rename', { slot: 1, version: preset.version, name: '<script>alert(1)</script>' })).status(), 400);
                assert.equal((await page.request.get(new URL('/formation-preset/load?slot=1', base).href)).status(), 405);
                const csrf = await page.request.post(new URL('/formation-preset/clear', base).href, { form: { slot: 1, version: preset.version } });
                assert.equal(csrf.status(), 400); assert.match(csrf.headers()['content-type'], /application\/json/);
                assert.deepEqual(fixture('inspect', meta), before, 'Rejected requests cannot write anything');
                fixture('invalidate', meta); await page.reload(); before = fixture('inspect', meta);
                await page.locator('[data-preset-slot="1"] [data-preset-action="load"]').click();
                await page.waitForSelector('#formation-preset-modal.show');
                await page.waitForFunction(() => document.querySelectorAll('#formation-preset-preview tr').length === 11);
                assert.equal(await page.locator('#formation-preset-submit').isDisabled(), true);
                assert.ok(await page.locator('#formation-preset-preview .text-danger').allTextContents().then(s => s.some(Boolean)));
                assert.equal((await post(page, 'load', { slot: 1, version: preset.version })).status(), 422);
                assert.deepEqual(fixture('inspect', meta), before, 'Invalid reference preserves active lineup/settings/roles');
                await page.locator('#formation-preset-modal [data-bs-dismiss="modal"]').first().click();
                await page.waitForSelector('#formation-preset-modal.show', { state: 'hidden' });
                await modal(page, 3, 'clear'); await page.reload();
                assert.equal(await page.locator('[data-preset-slot="3"] [data-preset-action="load"]').isDisabled(), true);
                assert.deepEqual(lineup(fixture('inspect', meta)), lineup(before));
                assert.deepEqual(errors, []);
                console.log(`PASS ${width}: three real active lineups, pending autosave, reload, preview, roles/settings/3D, cancellation, invalid player, clear, CSRF and versions`);
            } finally {
                await context.close(); const restored = fixture('restore', meta); assert.equal(restored.restored, true); assert.equal(restored.snapshots_unchanged, true);
                console.log(`RESTORED ${width}: original positions/settings/roles/presets, no roster or snapshot writes`);
            }
        }
    } finally { await browser.close(); }
})().catch(e => { console.error(e.stack); process.exitCode = 1; });
