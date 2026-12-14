'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.equal(process.env.GM_E2E_ALLOW_ACTIVE_FORMATION, '1');
fs.mkdirSync('/tmp/gm-formation-drag', { recursive: true, mode: 0o700 });
function fixture(action, meta, variant) {
    const result = spawnSync('docker', ['compose', 'exec', '-T', '-e', 'GM_E2E_ALLOW_PRESET_FIXTURES=1', '-e', `GM_E2E_URL=${base.href}`,
        '-e', `GM_E2E_USERNAME=${process.env.GM_E2E_USERNAME}`, 'php', 'php', 'tests/browser/formation-preset-fixture.php', action,
        ...(meta ? [JSON.stringify(meta)] : []), ...(variant ? [String(variant)] : [])], { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8', timeout: 30000 });
    assert.equal(result.status, 0, result.stderr); return JSON.parse(result.stdout);
}
async function scene(page) {
    await page.locator('#formation-scene canvas').waitFor({ state: 'visible' });
    await page.evaluate(() => {
        const create = GMStaticPitch3D.create;
        GMStaticPitch3D.create = function(...args) { window.__dragScene = create(...args); return window.__dragScene; };
        GMFormationPitch.rebuild();
    });
    await page.waitForFunction(() => !!window.__dragScene);
    await page.locator('#formation-scene canvas').scrollIntoViewIfNeeded();
}
async function points(page) {
    return page.evaluate(() => {
        const canvas = __dragScene.canvas, rect = canvas.getBoundingClientRect();
        const player = _gm.slots.find(s => s.player_id && s.position === 'MF');
        const occupied = new Set(_gm.slots.filter(s => s.player_id).map(s => Number(s.zone)));
        let source = null, target = null;
        for (let y = Math.max(0, rect.top) + 8; y < Math.min(innerHeight, rect.bottom) - 8; y += 6) {
            for (let x = Math.max(0, rect.left) + 8; x < Math.min(innerWidth, rect.right) - 8; x += 6) {
                if (!source && __dragScene.pick(x, y) === Number(player.player_id)) source = { x, y, id: Number(player.player_id), name: player.name, zone: Number(player.zone) };
                if (!target) {
                    const zone = __dragScene.pickZone(x, y);
                    if (zone >= 22 && zone <= 42 && !occupied.has(zone)) target = { x, y, zone };
                }
                if (source && target) return { source, target };
            }
        }
        return { source, target };
    });
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH, args: ['--enable-unsafe-swiftshader'] });
    try {
        for (const width of [1440, 390]) {
            const meta = fixture('backup'), context = await browser.newContext({ viewport: { width, height: 1200 }, hasTouch: width === 390, serviceWorkers: 'block' });
            try {
                fixture('prepare', meta, 1);
                const page = await context.newPage(), errors = []; page.on('pageerror', e => errors.push(e.message));
                await page.goto(new URL('/site/login', base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(u => u.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                await page.goto(new URL('/formation/view', base).href); await scene(page);
                let { source, target } = await points(page); assert.ok(source && target, 'Visible player and empty midfield cell required');
                if (width === 1440) {
                    const before = fixture('inspect', meta);
                    await page.mouse.move(source.x, source.y); await page.mouse.down();
                    await page.mouse.move(source.x + 16, source.y + 16, { steps: 4 });
                    await page.locator('.formation-drag-preview').waitFor({ state: 'visible' });
                    assert.equal(await page.locator('.formation-drag-preview span').textContent(), source.name);
                    await page.waitForFunction(() => document.querySelector('.formation-drag-preview img').naturalWidth > 0);
                    const first = await page.locator('.formation-drag-preview').boundingBox();
                    await page.mouse.move(target.x, target.y, { steps: 12 });
                    const second = await page.locator('.formation-drag-preview').boundingBox();
                    assert.ok(Math.hypot(second.x - first.x, second.y - first.y) > 8, 'Visible player follows mouse');
                    const shirt = await page.locator('.formation-drag-preview img').boundingBox();
                    assert.ok(Math.abs(shirt.x + shirt.width / 2 - target.x) < 1, 'Jersey centre stays on mouse X, independent of name width');
                    assert.ok(Math.abs(shirt.y + shirt.height / 2 - target.y) < 1, 'Jersey centre stays on mouse Y, not below cursor');
                    await page.screenshot({ path: '/tmp/gm-formation-drag/desktop-in-flight.png' });
                    await page.mouse.move(12, 12, { steps: 8 });
                    const edge = await page.locator('.formation-drag-preview img').boundingBox();
                    assert.ok(Math.abs(edge.x + edge.width / 2 - 12) < 1 && Math.abs(edge.y + edge.height / 2 - 12) < 1, 'Viewport edge cannot detach jersey from cursor');
                    assert.deepEqual(fixture('inspect', meta), before, 'No save before release');
                    await page.keyboard.press('Escape'); await page.mouse.up();
                    assert.equal(await page.locator('.formation-drag-preview').count(), 0);
                    assert.deepEqual(fixture('inspect', meta), before, 'Escape cancels without writes');
                    await page.mouse.move(source.x, source.y); await page.mouse.down(); await page.mouse.move(target.x, target.y, { steps: 12 });
                    await Promise.all([page.waitForEvent('load'), page.mouse.up()]);
                    assert.equal(Number(fixture('inspect', meta).slots.find(s => Number(s.player_id) === source.id).zone), 1000 + target.zone);
                    assert.equal(await page.locator('.formation-drag-preview').count(), 0);
                    await scene(page); ({ source, target } = await points(page));
                }
                if (width === 390) await page.touchscreen.tap(source.x, source.y);
                else await page.mouse.click(source.x, source.y);
                assert.ok(!/\\u[0-9a-f]{4}/i.test(await page.locator('#selection-status').textContent()), 'No visible encoded Unicode');
                assert.equal(await page.locator('.formation-drag-preview').count(), 0, 'Tap never starts drag preview');
                await Promise.all([page.waitForEvent('load'), width === 390 ? page.touchscreen.tap(target.x, target.y) : page.mouse.click(target.x, target.y)]);
                assert.equal(Number(fixture('inspect', meta).slots.find(s => Number(s.player_id) === source.id).zone), 1000 + target.zone);
                await page.locator('#formation-scene canvas').waitFor({ state: 'visible' });
                await page.locator('#formation-scene canvas').screenshot({ path: `/tmp/gm-formation-drag/pitch-${width}.png` });
                assert.deepEqual(errors, []);
                console.log(`PASS ${width}: visible drag/cancel/drop on desktop, click/touch placement and readable selection, no JS errors`);
            } finally { await context.close(); const restored = fixture('restore', meta); assert.equal(restored.restored, true); assert.equal(restored.snapshots_unchanged, true); }
        }
    } finally { await browser.close(); }
})().catch(e => { console.error(e.stack); process.exitCode = 1; });
