'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
fs.mkdirSync('/tmp/gm-team-statistics', { recursive: true, mode: 0o700 });
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined });
    try {
        for (const width of [1440, 390]) {
            const context = await browser.newContext({ viewport: { width, height: 900 }, serviceWorkers: 'block' });
            try {
                const page = await context.newPage(), errors = [];
                page.on('pageerror', error => errors.push(error.message));
                await page.goto(new URL('/site/login', base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(u => u.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                for (const season of [2, 1]) {
                    const response = await page.goto(new URL(`/stats/teams?season=${season}&tier=2&country=IT`, base).href);
                    assert.equal(response.status(), 200);
                    assert.equal(await page.locator('.stats-team thead tr.stats-field-row th').count(), 12);
                    const headings = await page.locator('.stats-team thead').innerText();
                    assert.ok(!/Miglior [CT]|Best home|Best away/.test(headings));
                    const values = await page.locator('.stats-team tbody tr').evaluateAll(rows => rows.map(row =>
                        Array.from(row.querySelectorAll('td')).map(cell => cell.textContent.trim())));
                    assert.ok(values.length >= 2);
                    const total = index => values.reduce((sum, row) => sum + (Number(row[index]) || 0), 0);
                    assert.equal(total(8), total(9), 'Scored penalty goals equal goals conceded across league');
                    assert.ok(total(10) > 0, 'Actual clean sheets visible');
                    if (season === 2) assert.ok(total(8) > 0, 'Actual penalty goals visible');
                    console.log(`PASS ${width}, season ${season}: penalty goals ${total(8)}, clean sheets ${total(10)}, 12 columns`);
                    await page.screenshot({ path: `/tmp/gm-team-statistics/season-${season}-${width}.png`, fullPage: true });
                }
                assert.deepEqual(errors, []);
            } finally { await context.close(); }
        }
        const guest = await browser.newContext();
        try { assert.equal((await guest.request.get(new URL('/stats/teams?season=2&tier=2&country=IT', base).href, { maxRedirects: 0 })).status(), 302); }
        finally { await guest.close(); }
    } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
