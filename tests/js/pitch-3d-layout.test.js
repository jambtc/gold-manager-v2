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
    // SIP-0304 §3: on phones live and replay stack band, pitch, commentary, lineup, then the panel;
    // spectators of the live have no lineup strip.
    assert.match(replay, /grid-template-areas: "band" "stage" "ticker" "lineup" "panel"/);
    assert.match(live, /@media \(max-width: 1023\.98px\)[\s\S]*grid-template-areas: "band" "stage" "ticker" "panel"/);
});

test('live page sits on the shared shell: band, stage, ticker, inline lineup strip, panel with tabs', () => {
    const view = fs.readFileSync(path.join(root, 'views/fixture/live.php'), 'utf8');
    const asset = fs.readFileSync(path.join(root, 'assets/FixtureLiveAsset.php'), 'utf8');
    assert.match(view, /class="fixture-live gm-replay-shell gm-live-shell/);
    const order = ['gm-replay-band', 'gm-replay-stage', 'gm-replay-ticker', 'id="starters-list"', 'id="bench-list"', 'id="live-panel"'];
    order.reduce((last, needle) => { const at = view.indexOf(needle); assert.ok(at > last, needle); return at; }, -1);
    // Substitutions are confirmed in the strip: the modal is gone.
    assert.doesNotMatch(view, /id="subModal"|data-bs-dismiss="modal"/);
    assert.match(view, /id="sub-confirm-btn"/);
    assert.match(view, /id="sub-cancel-btn"/);
    // Today's live commands stay, as steppers driving the same ranges and two-way switches.
    for (const id of ['live-style-slider', 'live-effort-slider', 'btn-mark-zone', 'btn-mark-man', 'btn-offside-yes', 'btn-offside-no']) {
        assert.match(view, new RegExp('id="' + id + '"'), id);
    }
    assert.match(view, /data-step-target="live-style-slider"/);
    assert.match(view, /data-step-target="live-effort-slider"/);
    assert.ok(asset.indexOf('bundles/fixture/replay.css') < asset.indexOf('bundles/fixture/live.css'));
    assert.ok(asset.indexOf('bundles/fixture/live.js') < asset.indexOf('bundles/fixture/live-shell.js'));
});

test('live and replay use the wide pitch without changing the shared default', () => {
    const live = fs.readFileSync(path.join(root, 'views/fixture/live.php'), 'utf8');
    const replay = fs.readFileSync(path.join(root, 'views/fixture/replay.php'), 'utf8');
    const shell = fs.readFileSync(path.join(root, 'views/fixture/_replay_shell.php'), 'utf8');
    const publicReplay = fs.readFileSync(path.join(root, 'views/public/replay.php'), 'utf8');
    const replayCss = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.css'), 'utf8');
    const formations = fs.readFileSync(path.join(root, 'views/fixture/_formations_and_scorers.php'), 'utf8');
    const pitch = fs.readFileSync(path.join(root, 'views/fixture/_pitch_grid_combined.php'), 'utf8');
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
