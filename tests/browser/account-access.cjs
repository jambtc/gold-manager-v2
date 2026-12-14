'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const { spawnSync } = require('node:child_process');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Local tests only');
assert.equal(process.env.GM_E2E_ALLOW_TEMP_ACCOUNT, '1', 'Temporary local account opt-in required');
const username = 'e2e-account-' + crypto.randomBytes(12).toString('hex');
const password = crypto.randomBytes(24).toString('hex');

function fixture(action, extra = {}) {
    const result = spawnSync('docker', ['compose', 'exec', '-T', '-e', 'GM_E2E_ALLOW_TEMP_ACCOUNT=1',
        '-e', `GM_E2E_URL=${base.href}`, 'php', 'php', 'tests/browser/account-access-fixture.php', action], {
        cwd: require('node:path').resolve(__dirname, '../..'), encoding: 'utf8',
        input: JSON.stringify({ username, ...extra }),
    });
    // Never include stdin or password in failure output.
    assert.equal(result.status, 0, `Temporary account ${action} failed`);
    assert.equal(JSON.parse(result.stdout).ok, true);
}

async function login(context) {
    const page = await context.newPage();
    await page.goto(new URL('/site/login', base).href);
    await page.locator('[name="LoginForm[username]"]').fill(username);
    await page.locator('[name="LoginForm[password]"]').fill(password);
    await page.locator('[name="LoginForm[rememberMe]"][type="checkbox"]').check();
    await Promise.all([page.waitForURL(url => url.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
    return page;
}

(async () => {
    let browser;
    fixture('create', { password });
    try {
        browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined });
        const context = await browser.newContext();
        await login(context);
        const statusUrl = new URL('/api/v1/user/status', base).href;
        const active = await context.request.get(statusUrl);
        assert.equal(active.status(), 200);
        assert.equal((await active.json()).ready, true);

        for (const status of ['pending', 'error']) {
            fixture('status', { status });
            const setup = await context.request.get(statusUrl);
            assert.equal(setup.status(), 200);
            assert.equal((await setup.json()).ready, false);
            for (const route of ['/contract/index', '/training/index', '/scouting/index', '/notification/poll']) {
                assert.equal((await context.request.get(new URL(route, base).href, { maxRedirects: 0 })).status(), 403);
            }
            const pending = await context.request.get(new URL('/site/pending', base).href, { maxRedirects: 0 });
            assert.equal(pending.status(), 200, 'Setup/error page must not redirect in a loop');
            if (status === 'error') {
                const recovery = await context.newPage();
                await recovery.goto(new URL('/site/pending', base).href);
                await recovery.locator('#error-box').waitFor({ state: 'visible' });
                assert.equal(new URL(recovery.url()).pathname, '/site/pending');
                await recovery.close();
            }
            assert.equal((await context.request.get(new URL('/site/privacy', base).href)).status(), 200);
        }

        for (const status of ['banned', 'deleted']) {
            fixture('status', { status: 'active' });
            const valid = await browser.newContext();
            await login(valid);
            assert.equal((await valid.request.get(statusUrl)).status(), 200);
            const originalCookies = await valid.cookies();
            assert.ok(originalCookies.some(cookie => cookie.name === '_identity'), 'Remember-me cookie must exist');
            await valid.close();
            fixture('status', { status });
            // Replay original valid session + remember-me cookies after server revocation.
            const revoked = await browser.newContext();
            try {
                await revoked.addCookies(originalCookies);
                const denied = await revoked.request.get(statusUrl, { maxRedirects: 0 });
                assert.equal(denied.status(), 302, `${status}: existing session must lose identity`);
                assert.ok(denied.headers().location.includes('/site/login'));
                assert.equal((await revoked.request.get(new URL('/site/privacy', base).href)).status(), 200);
                const cookieOnly = await browser.newContext();
                try {
                    await cookieOnly.addCookies(originalCookies.filter(cookie => cookie.name === '_identity'));
                    assert.equal((await cookieOnly.request.get(statusUrl, { maxRedirects: 0 })).status(), 302);
                } finally { await cookieOnly.close(); }
            } finally { await revoked.close(); }
        }
        await context.close();
        fixture('status', { status: 'active' });
        const logoutContext = await browser.newContext();
        try {
            const page = await login(logoutContext);
            fixture('status', { status: 'pending' });
            await page.goto(new URL('/site/pending', base).href);
            const csrfParam = await page.locator('meta[name="csrf-param"]').getAttribute('content');
            const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content');
            const logoutUrl = new URL('/site/logout', base).href;
            assert.equal((await logoutContext.request.post(logoutUrl, { maxRedirects: 0 })).status(), 400);
            assert.equal((await logoutContext.request.post(logoutUrl, { form: { [csrfParam]: csrfToken }, maxRedirects: 0 })).status(), 302);
            assert.equal((await logoutContext.request.get(statusUrl, { maxRedirects: 0 })).status(), 302);
        } finally { await logoutContext.close(); }
        console.log('PASS local HTTP: active access; pending/error private denial and setup; banned/deleted session and remember-me revocation; public privacy');
        console.log('PASS pending logout: CSRF required, valid logout succeeds');
    } finally {
        try { if (browser) await browser.close(); }
        finally {
            fixture('cleanup');
            console.log('PASS temporary account cleanup');
        }
    }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
