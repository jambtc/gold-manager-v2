const assert = require('node:assert/strict');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Local instance only');

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined,
        args: ['--enable-unsafe-swiftshader'] });
    try {
        for (const width of [1440, 390]) {
            for (const mode of ['delayed', 'failed', 'no-js']) {
                const context = await browser.newContext({ viewport: { width, height: 1000 }, javaScriptEnabled: mode !== 'no-js' });
                let release;
                const gate = new Promise(resolve => { release = resolve; });
                try {
                    const page = await context.newPage();
                    const errors = [];
                    page.on('pageerror', error => errors.push(error.message));
                    if (mode !== 'no-js') {
                        await page.route('**/three-0.128.0.min.js', async route => {
                            if (mode === 'failed') await route.abort();
                            else { await gate; await route.continue(); }
                        });
                    }
                    await page.goto(new URL('/public/replay', base).href, { waitUntil: 'domcontentloaded' });
                    const list = page.locator('#pitch-lineups');
                    if (mode === 'delayed') {
                        await page.waitForFunction(() => document.querySelector('script[src*="three-0.128.0.min.js"]'));
                        assert.equal(await list.isVisible(), false, 'No textual lineup flash while library waits');
                        assert.equal(await page.locator('#pitch-3d-unavailable').isVisible(), false);
                        await page.waitForTimeout(600);
                        assert.equal(await list.isVisible(), false, 'Fallback stays hidden throughout delay');
                        release();
                        await page.locator('#pitch-3d-canvas canvas').waitFor({ state: 'visible', timeout: 30000 });
                        assert.equal(await list.isVisible(), false, 'Fallback stays hidden after render');
                        const canvas = page.locator('#pitch-3d-canvas canvas');
                        const png = await canvas.screenshot({ path: `/tmp/gm-pitch-loading-${width}.png` });
                        const colors = await page.evaluate(async encoded => {
                            const bitmap = await createImageBitmap(new Blob([Uint8Array.from(atob(encoded), c => c.charCodeAt(0))], { type: 'image/png' }));
                            const image = document.createElement('canvas'); image.width = bitmap.width; image.height = bitmap.height;
                            const ctx = image.getContext('2d'); ctx.drawImage(bitmap, 0, 0); bitmap.close();
                            const pixels = ctx.getImageData(0, 0, image.width, image.height).data;
                            const unique = new Set();
                            for (let i = 0; i < pixels.length; i += 16) unique.add(`${pixels[i]},${pixels[i + 1]},${pixels[i + 2]}`);
                            return unique.size;
                        }, png.toString('base64'));
                        assert.ok(colors > 100, `Nonblank pitch pixels: ${colors}`);
                        assert.equal(await page.evaluate(() => new URL(document.querySelector('script[src*="three-0.128.0.min.js"]').src).origin === location.origin), true);
                        await page.evaluate(() => document.querySelector('#pitch-3d-canvas canvas').dispatchEvent(new Event('webglcontextlost', { cancelable: true })));
                    }
                    await list.waitFor({ state: 'visible' });
                    assert.equal(await page.locator('#pitch-3d-unavailable').isVisible(), true);
                    assert.ok(await page.locator('#pitch-home-players li').count() > 0);
                    assert.ok(await page.locator('#pitch-away-players li').count() > 0);
                    assert.deepEqual(errors, []);
                    console.log(`PASS ${width} ${mode}: no initial flash, readable fallback when required`);
                } finally {
                    release();
                    await context.close();
                }
            }
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
