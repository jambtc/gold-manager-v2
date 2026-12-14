'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const source = path.resolve(__dirname, '../../web/bundles/fixture');
const js = fs.readFileSync(path.join(source, 'index.js'), 'utf8');
const css = fs.readFileSync(path.join(source, 'index.css'), 'utf8');
const base = 'http://localhost:30203';
const match = (id, status = 1) => ({ id, status, match_date: Math.floor(Date.now() / 1000), home_score: 0, away_score: 0,
    clock: "1'", penalties: '', open_live: true, url: `/fixture/live?id=${id}`, replay_url: `/fixture/replay?id=${id}` });
const initial = [match(1), match(2)];
const labels = { live: 'LIVE', finished: 'FINITA', scheduled: 'prog.', report: 'Rapporto', details: 'Dettagli', replay: 'Replay' };
function html() {
    const config = JSON.stringify({ url: '/fixture/matchday-scores?day=2026-10-14', snapshot: { version: 1, fixtures: initial }, labels }).replaceAll('&', '&amp;').replaceAll('"', '&quot;');
    return `<!doctype html><html><head><style>${css}body{background:#182538;color:white}td{padding:12px}</style></head><body>
    <div class="fixture-index" data-matchday-config="${config}"><span class="matchday-announcement" aria-live="polite"></span>
    <table><tbody>${initial.map(row => `<tr data-fixture-id="${row.id}" data-home-name="Casa ${row.id}" data-away-name="Ospite ${row.id}" style="background:rgba(245,158,11,.05)">
    <td>Casa ${row.id}</td><td class="matchday-result">vs</td><td>Ospite ${row.id}</td><td class="matchday-status"></td><td class="matchday-actions"></td></tr>`).join('')}</tbody></table></div>
    <script>${js}</script></body></html>`;
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined });
    fs.mkdirSync('/tmp/gm-fixture-matchday', { recursive: true, mode: 0o700 });
    try {
        for (const width of [1440, 390]) {
            const context = await browser.newContext({ viewport: { width, height: 900 }, reducedMotion: width === 390 ? 'reduce' : 'no-preference' });
            try {
                const page = await context.newPage();
                const errors = [];
                page.on('pageerror', e => errors.push(e.message));
                let rows = initial.map(row => ({ ...row })), version = 1, calls = 0, active = 0, maxActive = 0, fail = false;
                await page.route(base + '/fixture/index', route => route.fulfill({ contentType: 'text/html', body: html() }));
                await page.route('**/fixture/matchday-scores?*', async route => {
                    calls++; active++; maxActive = Math.max(maxActive, active);
                    try {
                        await route.fulfill({ status: fail ? 500 : 200, contentType: 'application/json', body: JSON.stringify({ version, fixtures: rows }) });
                    } finally { active--; }
                });
                await page.clock.install();
                await page.goto(base + '/fixture/index');
                const first = page.locator('[data-fixture-id="1"]');
                assert.equal(await first.locator('.matchday-score').textContent(), '0\u20130');
                assert.equal(await page.locator('.goal-changed').count(), 0, 'Initial snapshot never animates');
                async function poll(milliseconds = 6000) {
                    const before = calls;
                    await page.clock.runFor(milliseconds);
                    await page.waitForTimeout(30);
                    assert.ok(calls > before, 'Aggregated poll runs');
                }
                rows[0].home_score = 1; version++;
                await poll();
                assert.equal(await first.locator('.matchday-score').textContent(), '1\u20130');
                if (width === 1440) assert.ok((await first.getAttribute('class')).includes('goal-changed'));
                else assert.equal(await page.locator('.goal-changed').count(), 0);
                assert.ok((await first.getAttribute('style')).includes('rgba(245,158,11,.05)'), 'Own-team highlight retained');
                assert.ok((await page.locator('.matchday-announcement').textContent()).includes('Casa 1 1\u20130'));
                assert.equal(await page.locator('[data-fixture-id="2"].goal-changed').count(), 0);
                if (width === 390) assert.equal(await first.locator('.matchday-score').evaluate(el => getComputedStyle(el).animationName), 'none');
                await page.screenshot({ path: `/tmp/gm-fixture-matchday/goal-${width}.png` });
                rows[0].clock = 'INTERVALLO'; version++;
                await poll();
                assert.equal(await first.locator('.matchday-clock').textContent(), 'INTERVALLO');
                rows[0].home_score = 9; // An old observation must not roll back/replace state.
                await poll();
                assert.equal(await first.locator('.matchday-score').textContent(), '1\u20130');
                fail = true; version++;
                await poll(11000);
                assert.equal(await first.locator('.matchday-score').textContent(), '1\u20130', 'Failure preserves last valid score');
                fail = false; rows[0].home_score = 2;
                await poll(22000);
                assert.equal(await first.locator('.matchday-score').textContent(), '2\u20130');
                // Visibility resume accepts fresh state without a spurious goal announcement.
                await page.evaluate(() => {
                    window.__hidden = true;
                    Object.defineProperty(document, 'hidden', { configurable: true, get: () => window.__hidden });
                    document.dispatchEvent(new Event('visibilitychange'));
                });
                const pausedCalls = calls;
                await page.clock.runFor(90000);
                assert.equal(calls, pausedCalls);
                rows[0].home_score = 3; version++;
                await page.evaluate(() => { window.__hidden = false; document.dispatchEvent(new Event('visibilitychange')); });
                await page.waitForFunction(() => document.querySelector('[data-fixture-id="1"] .matchday-score').textContent === '3\u20130');
                rows = rows.map(row => ({ ...row, status: 2, clock: '', open_live: false, url: `/fixture/view?id=${row.id}` }));
                rows[0].penalties = 'Rigori 5-4'; version++;
                await poll();
                assert.equal(await first.locator('.matchday-status').textContent(), 'FINITA');
                assert.equal(await first.locator('.matchday-actions a').count(), 2);
                assert.ok((await first.locator('.matchday-actions a').first().getAttribute('href')).includes('/fixture/view?id=1'));
                assert.equal(await first.locator('.matchday-penalties').textContent(), 'Rigori 5-4');
                const finishedCalls = calls;
                await page.clock.runFor(90000);
                assert.equal(calls, finishedCalls, 'All finished stops polling');
                assert.equal(maxActive, 1, 'No overlapping requests');
                assert.deepEqual(errors, []);
                console.log(`PASS ${width}: score/row animation, clocks, stale/error snapshots, hidden resume, finished links, reduced motion, serial polling`);
            } finally { await context.close(); }
        }
    } finally { await browser.close(); }
})().catch(e => { console.error(e.stack); process.exitCode = 1; });
