'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
const query = String.raw`
require 'vendor/autoload.php'; require 'vendor/yiisoft/yii2/Yii.php';
new yii\console\Application(require 'config/console.php');
$user = app\models\User::findOne(['username' => getenv('GM_E2E_USERNAME')]);
$team = $user ? app\models\Team::findOne(['user_id' => $user->id]) : null;
if (!$team) { throw new RuntimeException('Local account with team required'); }
$result = [];
foreach (['youth', 'friendly'] as $type) {
    $query = app\models\Fixture::find()->joinWith('competition', false)
        ->where(['competition.type' => $type, 'fixture.status' => 2])
        ->orderBy(['fixture.match_date' => SORT_DESC, 'fixture.id' => SORT_DESC])->select('fixture.id');
    $ours = (clone $query)->andWhere(['or', ['fixture.home_team_id' => $team->id], ['fixture.away_team_id' => $team->id]])->scalar();
    $result[$type] = $ours ?: $query->scalar();
    if ($type === 'youth') { $result['own_youth'] = (bool) $ours; }
}
echo json_encode($result, JSON_THROW_ON_ERROR);
`;
const result = spawnSync('docker', ['compose', 'exec', '-T', '-e', `GM_E2E_USERNAME=${process.env.GM_E2E_USERNAME}`,
    'php', 'php', '-r', query], { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8', timeout: 30000 });
assert.equal(result.status, 0, result.stderr);
const fixtures = JSON.parse(result.stdout);
assert.ok(fixtures.youth && fixtures.friendly, 'Existing finished youth and friendly fixtures required; runner never creates matches');
fs.mkdirSync('/tmp/gm-youth-report', { recursive: true, mode: 0o700 });
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined });
    try {
        for (const width of [1440, 390]) {
            const context = await browser.newContext({ viewport: { width, height: 1000 }, serviceWorkers: 'block' });
            try {
                const page = await context.newPage(), errors = [];
                page.on('pageerror', error => errors.push(error.message));
                await page.goto(new URL('/site/login', base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(url => url.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                const replay = new URL(`/fixture/replay?id=${fixtures.youth}`, base);
                const redirected = await context.request.get(replay.href, { maxRedirects: 0 });
                assert.equal(redirected.status(), 302);
                const target = new URL(redirected.headers().location, base);
                assert.equal(target.pathname, '/fixture/view');
                assert.equal(target.searchParams.get('id'), String(fixtures.youth));
                assert.equal((await page.goto(replay.href)).status(), 200);
                assert.equal(new URL(page.url()).pathname, '/fixture/view');
                assert.equal(await page.locator('.fixture-replay').count(), 0);
                assert.equal(await page.locator('a[href*="/fixture/replay"]').count(), 0);
                assert.ok(await page.locator('.event-item').count() > 0, 'Real match commentary retained');
                await page.screenshot({ path: `/tmp/gm-youth-report/report-${width}.png`, fullPage: true });
                if (fixtures.own_youth) {
                    assert.equal((await page.goto(new URL('/academy/matches?round=1', base).href)).status(), 200);
                    assert.equal(await page.locator('a[href*="/fixture/replay"]').count(), 0);
                    assert.ok(await page.locator('a[href*="/fixture/view"]').count() > 0, 'Academy calendar retains report links');
                    await page.screenshot({ path: `/tmp/gm-youth-report/calendar-${width}.png`, fullPage: true });
                }
                const senior = new URL(`/fixture/replay?id=${fixtures.friendly}`, base);
                assert.equal((await context.request.get(senior.href, { maxRedirects: 0 })).status(), 200, 'Senior friendly replay remains available');
                assert.deepEqual(errors, []);
                console.log(`PASS ${width}: youth replay redirects, report/commentary retained without replay links, senior friendly replay HTTP 200; calendar ${fixtures.own_youth ? 'verified' : 'covered by unit test (no account youth history)'}`);
            } finally { await context.close(); }
        }
        const guest = await browser.newContext();
        try {
            assert.equal((await guest.request.get(new URL(`/fixture/replay?id=${fixtures.youth}`, base).href, { maxRedirects: 0 })).status(), 302);
        } finally { await guest.close(); }
    } finally { await browser.close(); }
})().catch(error => { console.error(error.stack); process.exitCode = 1; });
