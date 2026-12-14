'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
fs.mkdirSync('/tmp/gm-fixture-matchday-live', { recursive: true, mode: 0o700 });
async function login(page, admin = false) {
    await page.goto(new URL('/site/login', base).href);
    await page.locator('[name="LoginForm[username]"]').fill(process.env[admin ? 'GM_E2E_ADMIN_USERNAME' : 'GM_E2E_USERNAME']);
    await page.locator('[name="LoginForm[password]"]').fill(process.env[admin ? 'GM_E2E_ADMIN_PASSWORD' : 'GM_E2E_PASSWORD']);
    await Promise.all([page.waitForURL(url => url.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined });
    try {
        for (const width of [1440, 390]) {
            const context = await browser.newContext({ viewport: { width, height: 1000 }, serviceWorkers: 'block' });
            try {
                const page = await context.newPage(), errors = [], assetFailures = [];
                page.on('pageerror', error => errors.push(error.message));
                page.on('response', response => {
                    if (/\/bundles\/fixture\/index\.(css|js)/.test(response.url()) && !response.ok()) assetFailures.push(response.status());
                });
                await page.clock.install();
                await login(page);
                const response = await page.goto(new URL('/fixture/index', base).href);
                assert.equal(response.status(), 200);
                const config = await page.locator('[data-matchday-config]').evaluate(el => JSON.parse(el.dataset.matchdayConfig));
                assert.ok(config.snapshot.fixtures.length > 0, 'Account calendar requires visible fixtures');
                const endpoint = new URL(config.url, base);
                const api = await context.request.get(endpoint.href, { headers });
                assert.equal(api.status(), 200);
                assert.ok(api.headers()['content-type'].includes('application/json'));
                assert.equal(api.headers()['cache-control'], 'no-store');
                const snapshot = await api.json();
                assert.deepEqual(snapshot.fixtures.map(row => row.id).sort((a, b) => a - b), config.snapshot.fixtures.map(row => row.id).sort((a, b) => a - b));
                for (const row of config.snapshot.fixtures) {
                    const element = page.locator(`[data-fixture-id="${row.id}"]`);
                    assert.equal(await element.locator('.matchday-score').textContent(), row.status === 0 ? 'vs' : `${row.home_score}\u2013${row.away_score}`);
                    assert.equal(await element.locator('.matchday-clock').textContent(), row.clock);
                    assert.equal(await element.locator('.matchday-actions a').count(), row.status === 2 ? 2 : 1);
                    assert.equal(new URL(await element.locator('.matchday-actions a').first().getAttribute('href'), base).href, new URL(row.url, base).href);
                    assert.equal('pending_home_actions' in row, false);
                }
                const manipulated = new URL(endpoint);
                manipulated.searchParams.set('competition_id', '99999999');
                manipulated.searchParams.set('ids[]', '99999999');
                const scoped = await (await context.request.get(manipulated.href, { headers })).json();
                assert.deepEqual(scoped.fixtures.map(row => row.id), snapshot.fixtures.map(row => row.id), 'Arbitrary IDs/competition cannot broaden scope');
                for (const [key, value] of [['day', '2026-02-30'], ['day', "2026-10-15' OR 1=1"], ['type', 'invalid'], ['season', 'no']]) {
                    const invalid = new URL(endpoint);
                    invalid.searchParams.set(key, value);
                    const error = await context.request.get(invalid.href, { headers });
                    assert.equal(error.status(), 400);
                    assert.ok(error.headers()['content-type'].includes('application/json'));
                }
                const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
                const wrongMethod = await context.request.post(endpoint.href, { headers: { ...headers, 'X-CSRF-Token': csrf } });
                assert.equal(wrongMethod.status(), 405);
                assert.ok(wrongMethod.headers()['content-type'].includes('application/json'));
                if (config.snapshot.fixtures.some(row => row.status !== 2)) {
                    const polled = page.waitForResponse(response => {
                        const url = new URL(response.url());
                        return url.pathname === endpoint.pathname && url.search === endpoint.search;
                    });
                    await page.clock.runFor(31000);
                    const response = await polled;
                    assert.equal(response.status(), 200, 'Browser timer reaches real aggregated endpoint');
                    const polledState = await response.json();
                    for (const row of polledState.fixtures) {
                        await page.waitForFunction(({ id, score }) => document.querySelector(`[data-fixture-id="${id}"] .matchday-score`)?.textContent === score,
                            { id: row.id, score: row.status === 0 ? 'vs' : `${row.home_score}\u2013${row.away_score}` });
                    }
                }
                await page.screenshot({ path: `/tmp/gm-fixture-matchday-live/calendar-${width}.png`, fullPage: true });
                const table = await page.locator('.fixture-index table').boundingBox();
                assert.ok(table.width > 0);
                assert.equal(await page.locator('.goal-changed').count(), 0, 'Initial real snapshot does not animate');
                assert.deepEqual(assetFailures, []);
                assert.deepEqual(errors, []);
                console.log(`PASS ${width}: authenticated calendar/API, ${snapshot.fixtures.length} fixtures, scores/clocks/links, scope, invalid input, JSON and GET-only`);
            } finally { await context.close(); }
        }
        if (process.env.GM_E2E_ADMIN_USERNAME && process.env.GM_E2E_ADMIN_PASSWORD) {
            const context = await browser.newContext({ serviceWorkers: 'block' });
            try {
                const page = await context.newPage();
                await login(page, true);
                assert.equal((await page.goto(new URL('/fixture/index', base).href)).status(), 200);
                const config = await page.locator('[data-matchday-config]').evaluate(el => JSON.parse(el.dataset.matchdayConfig));
                const response = await context.request.get(new URL(config.url, base).href, { headers });
                assert.equal(response.status(), 200);
                assert.deepEqual((await response.json()).fixtures.map(row => row.id), config.snapshot.fixtures.map(row => row.id));
                console.log('PASS admin: authenticated calendar scope and aggregated API');
            } finally { await context.close(); }
        }
        const guest = await browser.newContext();
        try {
            const response = await guest.request.get(new URL('/fixture/matchday-scores?day=2026-10-15', base).href, { headers, maxRedirects: 0 });
            assert.equal(response.status(), 403);
            assert.ok(response.headers()['content-type'].includes('application/json'));
            assert.equal((await response.json()).status, 403);
            console.log('PASS guest: API denies access with JSON 403');
        } finally { await guest.close(); }
    } finally { await browser.close(); }
})().catch(error => { console.error(error.stack); process.exitCode = 1; });
