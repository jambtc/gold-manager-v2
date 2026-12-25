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
    // SIP-0304 §3: on phones the replay stacks band, pitch, commentary, lineup, then the panel.
    assert.match(replay, /grid-template-areas: "band" "stage" "ticker" "lineup" "panel"/);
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
    const shell = fs.readFileSync(path.join(root, 'views/fixture/_replay_shell.php'), 'utf8');
    const publicReplay = fs.readFileSync(path.join(root, 'views/public/replay.php'), 'utf8');
    const replayCss = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.css'), 'utf8');
    const formations = fs.readFileSync(path.join(root, 'views/fixture/_formations_and_scorers.php'), 'utf8');
    const pitch = fs.readFileSync(path.join(root, 'views/fixture/_pitch_grid_combined.php'), 'utf8');
    assert.match(live, /'pitchMaxWidth' => 680/);
    // SIP-0304 §3: the manager replay uses the shared live/replay shell, panel on the right.
    assert.match(shell, /class="fixture-replay fixture-live gm-replay-shell"/);
    assert.match(replay, /\$this->render\('_replay_shell'/);
    assert.match(publicReplay, /\$this->render\('\/\/fixture\/_replay_shell'/);
    assert.match(replayCss, /\.gm-replay-shell \{[\s\S]*grid-template-columns: minmax\(0, 1fr\) 20rem/);
    assert.match(replayCss, /grid-template-areas: "band" "stage" "ticker" "lineup" "panel"/);
    assert.match(formations, /\$pitchMaxWidth \?\? 460/);
    assert.match(live, /'cameraContext' => 'live'/);
    assert.match(replay, /'cameraContext' => 'replay'/);
    assert.doesNotMatch(pitch, /pitchMaxWidth/);
});
