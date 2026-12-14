'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
const id = process.env.GM_E2E_CLUB_ID || '50';
assert.match(id, /^[1-9][0-9]*$/);
fs.mkdirSync('/tmp/gm-club-fixtures', { recursive: true, mode: 0o700 });
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined });
    try {
        for (const width of [1440, 390]) {
            const context = await browser.newContext({ viewport: { width, height: 1000 }, serviceWorkers: 'block' });
            try {
                const page = await context.newPage(), errors = [];
                page.on('pageerror', error => errors.push(error.message));
                const clubUrl = new URL(`/club/${id}`, base).href;
                assert.ok((await page.goto(clubUrl)).ok());
                assert.equal(await page.locator('#club-matches').count(), 0, 'Guest club stays public without match history');
                await page.goto(new URL('/site/login', base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(url => url.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                assert.ok((await page.goto(clubUrl)).ok());
                await page.locator('a[href="#club-matches"]').click();
                await page.locator('#club-matches').screenshot({ path: `/tmp/gm-club-fixtures/${width}-current.png` });
                const seasons = await page.locator('#club-match-season option').evaluateAll(options => options.map(o => o.value));
                assert.ok(seasons.length > 0);
                const current = await page.locator('#club-match-season').inputValue();
                for (const season of [...new Set([current, seasons[seasons.length - 1]])]) {
                    await page.selectOption('#club-match-season', season);
                    await page.selectOption('#club-match-status', 'all');
                    await page.selectOption('#club-match-type', 'all');
                    await Promise.all([page.waitForNavigation(), page.locator('#club-matches button[type="submit"]').click()]);
                    assert.equal(await page.locator('#club-match-season').inputValue(), season);
                    assert.ok(await page.locator('[data-club-matches] tbody tr').count() <= 20);
                    const links = await page.locator('[data-club-matches] tbody tr').evaluateAll(rows => rows.map(row => [...row.querySelectorAll('td a[href*="/club/"]')].map(a => new URL(a.href).pathname)));
                    assert.ok(links.every(teams => teams.includes(`/club/${id}`)), 'No unrelated team fixture');
                    const next = page.locator('#club-matches .pagination .next:not(.disabled) a');
                    if (await next.count()) {
                        await Promise.all([page.waitForNavigation(), next.click()]);
                        assert.equal(await page.locator('#club-match-season').inputValue(), season);
                        assert.ok(new URL(page.url()).searchParams.has('page'));
                    }
                }
                await page.selectOption('#club-match-status', 'finished');
                await page.selectOption('#club-match-type', 'league');
                await Promise.all([page.waitForNavigation(), page.locator('#club-matches button[type="submit"]').click()]);
                assert.equal(await page.locator('#club-match-status').inputValue(), 'finished');
                assert.equal(await page.locator('#club-match-type').inputValue(), 'league');
                assert.equal(await page.locator('[data-club-matches] tbody tr .badge').evaluateAll(nodes => nodes.every(n => !n.classList.contains('bg-danger'))), true);
                await page.locator('#club-matches').screenshot({ path: `/tmp/gm-club-fixtures/${width}-historical.png` });
                const overflow = await page.evaluate(() => ({ width: innerWidth, actual: document.documentElement.scrollWidth,
                    elements: [...document.querySelectorAll('body *')].filter(e => e.getBoundingClientRect().right > innerWidth + 1 && getComputedStyle(e).position !== 'fixed').slice(0, 8).map(e => `${e.tagName}.${e.className}`) }));
                assert.ok(overflow.actual <= overflow.width, JSON.stringify(overflow));
                for (const query of ['season[]=2', 'season=999999', 'type=admin_test', 'status[]=all', 'page[]=1']) {
                    assert.equal((await context.request.get(`${clubUrl}?${query}`)).status(), 400, query);
                }
                assert.equal((await context.request.get(new URL('/club/2147483647', base).href)).status(), 404);
                assert.deepEqual(errors, []);
                console.log(`PASS club ${id} ${width}: guest, history, filters, pagination, invalid inputs, layout`);
            } finally { await context.close(); }
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
