'use strict';

// Issue #146: full-screen match view (web/bundles/match-3d/fullscreen.js).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');

const root = path.resolve(__dirname, '..', '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

function loadModule() {
    const window = {};
    vm.runInNewContext(read('web/bundles/match-3d/fullscreen.js'), { window, document: {} });
    return window.GMMatchFullscreen;
}

test('the compact bug uses three-letter team tags', () => {
    const { abbr } = loadModule();
    assert.equal(abbr('Borghetto United'), 'BOR');
    assert.equal(abbr('AC Milano'), 'MIL');
    assert.equal(abbr('Città di Castello'), 'CIT');
    assert.equal(abbr('FC 04'), 'FC');
    assert.equal(abbr(''), '');
    assert.equal(abbr(null), '');
});

test('both match pages load the full-screen view before the 3D scene that mounts it', () => {
    for (const asset of ['assets/FixtureLiveAsset.php', 'assets/FixtureReplayAsset.php']) {
        const src = read(asset);
        const fsAt = src.indexOf("'bundles/match-3d/fullscreen.js'");
        const sceneAt = src.indexOf("'bundles/match-3d/match-3d.js'");
        assert.ok(fsAt > 0, asset + ' loads fullscreen.js');
        assert.ok(fsAt < sceneAt, asset + ' loads fullscreen.js first');
    }
    assert.match(read('web/bundles/match-3d/match-3d.js'), /GMMatchFullscreen\.mount\(host\)/);
});

test('the button labels come from the view, translated', () => {
    const view = read('views/fixture/_pitch_grid_combined.php');
    for (const [attr, source] of [['data-fs-enter', 'Full screen'], ['data-fs-exit', 'Exit full screen'], ['data-fs-feed', 'Latest commentary']]) {
        assert.ok(view.includes(attr + '="<?= Html::encode(Yii::t(\'app\', \'' + source + '\')) ?>"'), attr);
        assert.ok(read('messages/it-IT/app.php').includes("'" + source + "' => '"), 'it-IT ' + source);
        assert.ok(read('messages/en-US/app.php').includes("'" + source + "' => '"), 'en-US ' + source);
    }
});

test('the overlays use solid panels, never a backdrop blur (#137)', () => {
    const css = read('web/bundles/match-3d/match-3d.css');
    const block = css.slice(css.indexOf('Issue #146'));
    assert.ok(block.length > 0);
    assert.doesNotMatch(block, /backdrop-filter:\s*blur/);
    assert.match(block, /\.is-fs-fallback\s*\{[^}]*position:\s*fixed/);
});

test('a long commentary line scrolls like a ticker, short ones stay still', () => {
    const src = read('web/bundles/match-3d/fullscreen.js');
    // waits before moving, slow, rests at the end, then starts again
    assert.match(src, /TICKER = \{ wait: 2500, speed: 32, rest: 2000 \}/);
    assert.match(src, /if \(over <= 4\) \{ box\.classList\.remove\('is-long'\); return; \}/);
    assert.match(src, /iterations: Infinity/);
    // a minute tick does not redraw the lines (and restart the tickers); new lines do
    assert.match(src, /if \(sig === feed\.getAttribute\('data-sig'\)\) \{ return; \}/);
    // reduced motion: no ticker, the line ends in an ellipsis
    assert.match(src, /reduceMotion\(\) \|\| typeof run\.animate !== 'function'/);
    const css = read('web/bundles/match-3d/match-3d.css');
    assert.match(css, /\.event-description\.is-long \.gm-fs-run \{[^}]*inline-block/);
});

test('the module writes only text, never markup from the page labels', () => {
    const src = read('web/bundles/match-3d/fullscreen.js');
    assert.doesNotMatch(src, /innerHTML/);
    assert.doesNotMatch(src, /window\.confirm|\bconfirm\(/);
});
