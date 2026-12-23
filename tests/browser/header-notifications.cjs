'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Local tests only');
const script = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/layout/header-notifications.js'), 'utf8');

async function clientContract(browser, width) {
    const context = await browser.newContext({ viewport: { width, height: 900 } });
    try {
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.addInitScript(() => {
            window.__sources = [];
            window.EventSource = class {
                constructor(url) { this.url = url; this.listeners = {}; window.__sources.push(this); }
                addEventListener(name, handler) { this.listeners[name] = handler; }
                close() { this.closed = true; }
            };
        });
        await page.route(new URL('/notification-test', base).href, route => route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><html><body><a id="gm-news-bell"><i id="gm-news-bell-icon"></i><span id="gm-news-bell-badge"></span></a>
            <script type="application/json" id="gm-header-notifications-config">{"enabled":true,"streamUrl":"/notification/stream","pollUrl":"/notification/poll","initialUnread":2,"lastEventId":10,"pollMs":5000}</script>
            <script>${script}</script></body></html>`,
        }));
        let polls = 0, fail = false, payload = { unread_count: 2, latest_id: 10 };
        await page.route(new URL('/notification/poll', base).href, route => {
            polls++;
            return route.fulfill({ status: fail ? 500 : 200, contentType: 'application/json', body: JSON.stringify(payload) });
        });
        await page.clock.install();
        await page.goto(new URL('/notification-test', base).href);
        const badge = page.locator('#gm-news-bell-badge');
        await page.waitForFunction(() => document.getElementById('gm-news-bell-badge').textContent === '2');
        await page.waitForFunction(() => window.__sources.length === 1);
        assert.equal(await page.evaluate(() => __sources[0].url), '/notification/stream?since=10');
        await page.evaluate(() => __sources[0].onopen());
        const openedPolls = polls;
        await page.clock.runFor(6000);
        assert.equal(polls, openedPolls, 'Open SSE stops fallback polling');
        await page.evaluate(() => __sources[0].listeners.news({ data: JSON.stringify({ unread_count: 4, latest_id: 11 }) }));
        assert.equal(await badge.textContent(), '4');
        await page.evaluate(() => __sources[0].listeners.news({ data: 'invalid JSON' }));
        assert.equal(await badge.textContent(), '4', 'Malformed event preserves badge');
        await page.evaluate(() => __sources[0].listeners.news({ data: JSON.stringify({ unread_count: 0, latest_id: 11 }) }));
        assert.equal(await badge.evaluate(el => el.style.display), 'none', 'Mark-read clears badge');
        payload = { unread_count: 3, latest_id: 12 };
        await page.evaluate(() => __sources[0].onerror());
        await page.waitForFunction(() => document.getElementById('gm-news-bell-badge').textContent === '3');
        await page.clock.runFor(1100);
        assert.equal(await page.evaluate(() => __sources[0].closed), true);
        assert.equal(await page.evaluate(() => __sources[1].url), '/notification/stream?since=12');
        fail = true;
        await page.clock.runFor(5000);
        assert.equal(await badge.textContent(), '3', 'Polling error preserves badge');
        fail = false; payload = { unread_count: 120, latest_id: 13 };
        await page.clock.runFor(5000);
        await page.waitForFunction(() => document.getElementById('gm-news-bell-badge').textContent === '99');
        await page.evaluate(() => __sources[1].onopen());
        await page.evaluate(() => __sources[1].listeners.news({ data: JSON.stringify({ unread_count: 1, latest_id: 14 }) }));
        assert.equal(await badge.textContent(), '1', 'Recovered SSE updates badge');
        assert.deepEqual(errors, []);
        console.log(`PASS ${width}: badge, mark-read, malformed event, fallback, polling recovery, reconnect cursor, SSE recovery`);
    } finally { await context.close(); }
}

async function localHttpContract(browser) {
    assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD, 'Local manager credentials required');
    const context = await browser.newContext();
    try {
        const guest = await context.request.get(new URL('/notification/poll', base).href, { maxRedirects: 0 });
        assert.equal(guest.status(), 302);
        const guestStream = await context.request.get(new URL('/notification/stream', base).href, { maxRedirects: 0 });
        assert.equal(guestStream.status(), 302);
        const page = await context.newPage();
        await page.goto(new URL('/site/login', base).href);
        await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
        await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
        await Promise.all([page.waitForURL(url => url.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
        const poll = await context.request.get(new URL('/notification/poll', base).href);
        assert.equal(poll.status(), 200);
        const snapshot = await poll.json();
        assert.equal(snapshot.ok, true);
        assert.ok(Number.isInteger(snapshot.unread_count) && Number.isInteger(snapshot.latest_id));
        // A cursor ahead of the current id still requires an initial snapshot.
        const cursor = snapshot.latest_id + 100000;
        const packet = await page.evaluate(async ({ cursor }) => {
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), 10000);
            try {
                const response = await fetch('/notification/stream?since=1', {
                    signal: controller.signal, headers: { 'Last-Event-ID': String(cursor) },
                });
                const reader = response.body.getReader();
                let body = '';
                const decoder = new TextDecoder();
                while (!body.includes('\n\n')) {
                    const chunk = await reader.read();
                    if (chunk.done) break;
                    body += decoder.decode(chunk.value, { stream: true });
                }
                await reader.cancel();
                return { status: response.status, type: response.headers.get('content-type'), body };
            } finally { clearTimeout(timer); controller.abort(); }
        }, { cursor });
        assert.equal(packet.status, 200);
        assert.ok(packet.type.startsWith('text/event-stream'));
        assert.ok(packet.body.includes(`id: ${cursor}\n`), 'Last-Event-ID takes precedence over since');
        assert.ok(packet.body.includes('event: news\n'), 'First tick always sends snapshot');
        const data = JSON.parse(packet.body.split('\n').find(line => line.startsWith('data: ')).slice(6));
        assert.ok(Number.isInteger(data.unread_count) && Number.isInteger(data.latest_id));
        console.log('PASS local HTTP: guest denied, manager poll, initial SSE snapshot, Last-Event-ID cursor');
    } finally { await context.close(); }
}

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined });
    try {
        for (const width of [1440, 390]) await clientContract(browser, width);
        await localHttpContract(browser);
    } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
