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

test('the module writes only text, never markup from the page labels', () => {
    const src = read('web/bundles/match-3d/fullscreen.js');
    assert.doesNotMatch(src, /innerHTML/);
    assert.doesNotMatch(src, /window\.confirm|\bconfirm\(/);
});
