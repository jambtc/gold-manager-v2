'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '../..');

test('mobile keeps camera controls above pitch and commentary before bench', () => {
    const common = fs.readFileSync(path.join(root, 'web/bundles/fixture/live-replay-common.css'), 'utf8');
    const live = fs.readFileSync(path.join(root, 'web/bundles/fixture/live.css'), 'utf8');
    const replay = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.css'), 'utf8');
    assert.match(common, /@media \(max-width: 991\.98px\)[\s\S]*\.fixture-live #pitch-3d-controls\s*\{\s*order: -1/);
    assert.match(live, /grid-template-areas: "pitch" "commentary" "bench" "events"/);
    assert.match(replay, /grid-template-areas: "pitch" "commentary" "stats" "events"/);
    assert.match(replay, /\.public-replay-main-layout > #tab-formazioni-panel\s*\{\s*display: contents/);
});

test('live mobile bench trigger follows the field and return targets the canvas', () => {
    const view = fs.readFileSync(path.join(root, 'views/fixture/live.php'), 'utf8');
    const css = fs.readFileSync(path.join(root, 'web/bundles/fixture/live.css'), 'utf8');
    assert.ok(view.indexOf("$this->render('_formations_and_scorers'") < view.indexOf('live-mobile-bench-jump'));
    assert.match(view, /href="#pitch-3d-canvas" class="live-bench-jump"/);
    assert.doesNotMatch(view, /href="#tab-formazioni-panel"/);
    assert.match(css, /\.fixture-live #pitch-3d-canvas\s*\{\s*scroll-margin-top: var\(--live-navigation-offset, 5rem\)/);
    const live = fs.readFileSync(path.join(root, 'web/bundles/fixture/live.js'), 'utf8');
    assert.match(live, /header\.getBoundingClientRect\(\)\.height : 0\) \+ 12/);
});

test('live and replay use the wide pitch without changing the shared default', () => {
    const live = fs.readFileSync(path.join(root, 'views/fixture/live.php'), 'utf8');
    const replay = fs.readFileSync(path.join(root, 'views/fixture/replay.php'), 'utf8');
    const replayCss = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.css'), 'utf8');
    const formations = fs.readFileSync(path.join(root, 'views/fixture/_formations_and_scorers.php'), 'utf8');
    const pitch = fs.readFileSync(path.join(root, 'views/fixture/_pitch_grid_combined.php'), 'utf8');
    assert.match(live, /'pitchMaxWidth' => 680/);
    assert.match(replay, /class="replay-main-layout"/);
    assert.match(replayCss, /grid-template-columns: minmax\(300px, 32%\) minmax\(0, 1fr\)/);
    assert.match(formations, /\$pitchMaxWidth \?\? 460/);
    assert.match(live, /'cameraContext' => 'live'/);
    assert.match(replay, /'cameraContext' => 'replay'/);
    assert.doesNotMatch(pitch, /pitchMaxWidth/);
});
