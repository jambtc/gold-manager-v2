// Real local HTTP checks: no mocked requests, auth bypass or lineup writes.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Local instance only');
const anonymousOnly = process.argv.includes('--anonymous-only');
const liveLayoutOnly = process.argv.includes('--live-layout-only');
const infrastructureOnly = process.argv.includes('--infrastructure-only');
assert.ok(!(liveLayoutOnly && infrastructureOnly), 'Select one focused smoke mode');
const username = process.env.GM_E2E_USERNAME;
const password = process.env.GM_E2E_PASSWORD;
if (!anonymousOnly) assert.ok(username && password, 'Dedicated local account required: GM_E2E_USERNAME / GM_E2E_PASSWORD');
const output = process.env.GM_E2E_OUTPUT || '/tmp/gm-pitch-routes';
fs.mkdirSync(output, { recursive: true, mode: 0o700 });

function fixtureId(name) {
    const value = process.env[name];
    assert.ok(value && /^[1-9][0-9]*$/.test(value), `Required fixture ID: ${name}`);
    return value;
}

async function checkCanvas(page, selector, name) {
    const canvases = page.locator(selector);
    await canvases.first().waitFor({ state: 'visible', timeout: 30000 });
    for (let i = 0; i < await canvases.count(); i++) {
        const png = await canvases.nth(i).screenshot({ path: path.join(output, `${name}-${i}.png`) });
        const colors = await page.evaluate(async encoded => {
            const bytes = Uint8Array.from(atob(encoded), char => char.charCodeAt(0));
            const bitmap = await createImageBitmap(new Blob([bytes], { type: 'image/png' }));
            const sample = document.createElement('canvas');
            sample.width = bitmap.width;
            sample.height = bitmap.height;
            const context = sample.getContext('2d');
            context.drawImage(bitmap, 0, 0);
            bitmap.close();
            const data = context.getImageData(0, 0, sample.width, sample.height).data;
            const unique = new Set();
            for (let j = 0; j < data.length; j += 64) unique.add(`${data[j]},${data[j + 1]},${data[j + 2]}`);
            return unique.size;
        }, png.toString('base64'));
        const emptyPlot = await canvases.nth(i).evaluate(canvas => canvas.closest('.infra-3d-wrap')?.getAttribute('data-infra-level') === '0');
        assert.ok(colors > (emptyPlot ? 10 : 100), `${name}: nonblank rendered pixels (${colors})`);
        if (emptyPlot) console.log(`PASS ${name}-${i}: level-zero plot renders; built geometry not covered`);
    }
}

async function anonymousChecks(browser) {
    const context = await browser.newContext();
    try {
        const page = await context.newPage();
        for (const route of ['/formation/view', '/marking/index?fixtureId=1', '/fixture/replay?id=1', '/fixture/live?id=1']) {
            const response = await page.goto(new URL(route, base).href);
            assert.ok(response && response.ok(), `${route}: login response`);
            assert.equal(new URL(page.url()).pathname, '/site/login', `${route}: anonymous denied`);
            assert.equal(await page.locator('#login-form').count(), 1);
        }
        console.log('PASS anonymous: formation, marking, live, replay require login');
        for (const route of ['/formation/save-slot', '/marking/assign', '/marking/remove']) {
            const response = await context.request.post(new URL(route, base).href, { form: {}, maxRedirects: 0 });
            if (response.status() === 302) {
                assert.equal(new URL(response.headers().location, base).pathname, '/site/login', `${route}: login required`);
            } else {
                assert.equal(response.status(), 400, `${route}: missing CSRF rejected`);
            }
        }
        console.log('PASS anonymous POST: formation and marking reject unauthenticated requests');
    } finally { await context.close(); }
}

async function authenticatedChecks(browser) {
    const routes = infrastructureOnly ? [
        ['stadium', '/stadium/view', '#stadium-3d-canvas canvas'],
        ['stadium-legacy', '/club-infrastructure/index', '#stadium-3d-canvas canvas'],
    ] : liveLayoutOnly ? [
        ['live', `/fixture/live?id=${fixtureId('GM_E2E_LIVE_FIXTURE_ID')}`, '#pitch-3d-canvas canvas'],
        ['replay', `/fixture/replay?id=${fixtureId('GM_E2E_REPLAY_FIXTURE_ID')}`, '#pitch-3d-canvas canvas'],
    ] : [
        ['formation', '/formation/view', '#formation-scene canvas'],
        ['marking', `/marking/index?fixtureId=${fixtureId('GM_E2E_MARKING_FIXTURE_ID')}`, '#marking-pitches canvas'],
        ['replay', `/fixture/replay?id=${fixtureId('GM_E2E_REPLAY_FIXTURE_ID')}`, '#pitch-3d-canvas canvas'],
    ];
    if (!liveLayoutOnly && !infrastructureOnly && process.env.GM_E2E_LIVE_FIXTURE_ID) routes.push(['live', `/fixture/live?id=${fixtureId('GM_E2E_LIVE_FIXTURE_ID')}`, '#pitch-3d-canvas canvas']);
    for (const width of liveLayoutOnly ? [1440, 1280, 768, 390] : [1440, 390]) {
        const context = await browser.newContext({ viewport: { width, height: width === 390 ? 844 : 1000 },
            hasTouch: width === 390, serviceWorkers: 'block' });
        try {
            const page = await context.newPage();
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.goto(new URL('/site/login', base).href);
            await page.locator('[name="LoginForm[username]"]').fill(username);
            await page.locator('[name="LoginForm[password]"]').fill(password);
            await Promise.all([
                page.waitForURL(url => url.pathname !== '/site/login'),
                page.locator('[name="login-button"]').click(),
            ]);
            for (const route of ['/formation/save-slot', '/marking/assign', '/marking/remove']) {
                const response = await context.request.post(new URL(route, base).href, { form: {}, maxRedirects: 0 });
                assert.equal(response.status(), 400, `${route}: authenticated POST missing CSRF rejected`);
            }
            for (const [name, route, selector] of routes) {
                const response = await page.goto(new URL(route, base).href);
                assert.ok(response && response.ok(), `${name}: HTTP success`);
                assert.equal(new URL(page.url()).pathname, name === 'stadium-legacy' ? '/stadium/view' : new URL(route, base).pathname, `${name}: expected authenticated route`);
                await checkCanvas(page, selector, `${name}-${width}`);
                assert.equal(await page.locator('#pitch-3d-toggle,#pitch-grid-combined,.pitch-zone').count(), 0, `${name}: no legacy 2D`);
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false, `${name}: no horizontal overflow`);
                assert.deepEqual(errors, [], `${name}: JavaScript errors`);
                if (name === 'live') {
                    assert.equal(await page.locator('#live-bench').count(), 1, 'One bench only');
                    const pitch = await page.locator('.live-pitch-region').boundingBox();
                    const bench = await page.locator('#live-bench').boundingBox();
                    const commentary = await page.locator('.live-commentary-panel').boundingBox();
                    assert.ok(bench.y >= pitch.y + pitch.height - 1, 'Bench below pitch');
                    if (width >= 992) {
                        assert.ok(pitch.x >= commentary.x + commentary.width - 1, 'Desktop pitch beside commentary');
                    } else {
                        assert.ok(commentary.y >= pitch.y + pitch.height - 1, 'Mobile commentary below pitch');
                        assert.ok(bench.y >= commentary.y + commentary.height - 1, 'Mobile bench below commentary');
                    }
                    const jump = page.locator('a[href="#live-bench"]:visible').first();
                    if (await jump.count()) {
                        if (width < 992) {
                            const trigger = await jump.boundingBox();
                            const field = await page.locator('#pitch-3d-canvas').boundingBox();
                            assert.ok(trigger.y >= field.y + field.height - 1, 'Mobile bench trigger below field');
                            assert.ok(trigger.y + trigger.height <= commentary.y, 'Mobile bench trigger before commentary');
                        }
                        await jump.click();
                        assert.equal(new URL(page.url()).hash, '#live-bench');
                        await page.locator('#live-bench a[href="#pitch-3d-canvas"]').click();
                        assert.equal(new URL(page.url()).hash, '#pitch-3d-canvas');
                        await page.waitForFunction(() => {
                            const field = document.getElementById('pitch-3d-canvas').getBoundingClientRect();
                            const header = document.querySelector('.navbar.fixed-top').getBoundingClientRect();
                            return field.top >= header.bottom - 1 && field.top <= header.bottom + 32;
                        }, null, { timeout: 5000 }).catch(async () => {
                            const geometry = await page.evaluate(() => ({
                                fieldTop: document.getElementById('pitch-3d-canvas').getBoundingClientRect().top,
                                headerBottom: document.querySelector('.navbar.fixed-top').getBoundingClientRect().bottom,
                                margin: getComputedStyle(document.getElementById('pitch-3d-canvas')).scrollMarginTop,
                                width: innerWidth
                            }));
                            assert.fail(`Return field geometry: ${JSON.stringify(geometry)}`);
                        });
                        const field = await page.locator('#pitch-3d-canvas').boundingBox();
                        const header = await page.locator('.navbar.fixed-top').boundingBox();
                        assert.ok(field.y >= header.y + header.height - 1, 'Return field is not covered by header');
                        assert.ok(field.y <= header.y + header.height + 32, 'Return targets field, not sliders');
                        if (width < 992) {
                            const controls = await page.locator('#pitch-3d-controls').boundingBox();
                            assert.ok(controls.y < header.y + header.height, 'Return skips mobile camera controls');
                        }
                        await page.screenshot({ path: path.join(output, `live-return-field-${width}.png`) });
                    } else {
                        assert.equal(await page.locator('#admin-simulate-form').count(), 1, 'Admin bench form present');
                    }
                }
                console.log(`PASS ${name} ${width}: authenticated route, canvas pixels, no 2D/overflow/JS errors`);
            }
        } finally { await context.close(); }
    }
}

async function publicChecks(browser) {
    for (const width of [1440, 390]) {
        const context = await browser.newContext({ viewport: { width, height: 1000 }, hasTouch: width === 390 });
        try {
            const page = await context.newPage();
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            const response = await page.goto(new URL('/public/replay', base).href);
            assert.ok(response && response.ok(), 'Public replay HTTP success');
            await checkCanvas(page, '#pitch-3d-canvas canvas', `public-replay-${width}`);
            await page.waitForFunction(() => window.GMCombiPitch && Object.values(GMCombiPitch.lineups()).every(team => team.players.length > 0));
            assert.equal(await page.locator('#pitch-3d-toggle,#pitch-grid-combined,.pitch-zone').count(), 0);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
            assert.deepEqual(errors, []);
            console.log(`PASS public replay ${width}: actual route, populated lineups, rendered pixels, no 2D/overflow/JS errors`);
        } finally { await context.close(); }
    }
}

(async () => {
    const browser = await chromium.launch({
        executablePath: process.env.GM_CHROMIUM_PATH || undefined,
        args: ['--enable-unsafe-swiftshader'],
    });
    try {
        if (!liveLayoutOnly && !infrastructureOnly) {
            await anonymousChecks(browser);
            await publicChecks(browser);
        }
        if (!anonymousOnly) await authenticatedChecks(browser);
    } finally { await browser.close(); }
})().catch(error => {
    // Never emit passwords, cookies or browser traces.
    console.error(error.message);
    process.exitCode = 1;
});
