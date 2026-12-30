'use strict';

// SIP-0320 phase 1: animated 3D replay. The director runs headless on the pinned Three.js
// runtime with stand-in players (it moves them itself); rendering is checked with Playwright.
const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const read = name => fs.readFileSync(path.join(root, name), 'utf8');

function loadScene() {
    const ctx = { console, Math, Date, setTimeout: () => 0, clearTimeout: () => {} };
    ctx.window = ctx;
    ctx.self = ctx;
    vm.createContext(ctx);
    for (const file of ['web/bundles/three/three-0.128.0.min.js', 'web/bundles/match-3d/director.js',
        'web/bundles/match-3d/replay-adapter.js', 'web/bundles/match-3d/replay-director.js']) {
        vm.runInContext(read(file), ctx, { filename: file });
    }
    return ctx;
}

function lineups() {
    const side = (name, offset) => ({
        team_name: name,
        kit: { kit_left: '#c81e1e', kit_right: '#ffffff', number_color: '#ffffff' },
        goalkeeper_kit: { body: '#1f8f3a', shine: '#111111', number_color: '#ffffff' },
        players: [
            [64, 'GK'], [50, 'DF'], [52, 'DF'], [54, 'DF'], [56, 'DF'],
            [29, 'MF'], [31, 'MF'], [33, 'MF'], [35, 'MF'], [10, 'FW'], [12, 'FW']
        ].map(([zone, position], i) => ({
            zone, position, player_id: offset + i, number: i + 1, name: name + ' ' + (i + 1),
            subbed_off: i === 9
        }))
    });
    return { home: side('Home', 100), away: side('Away', 200) };
}

function stand(ctx, sp, team) {
    const T = ctx.THREE;
    return {
        id: sp.id, team, role: sp.role, number: sp.number, name: sp.name,
        base: { x: sp.x, z: sp.z }, seed: 0, pos: new T.Vector3(), vel: new T.Vector3(),
        yaw: 0, targetYaw: 0, yawLock: null, oneShot: null,
        busy() { return false; }, play() {}, setNumber(n) { this.number = n; },
        setPosition(x, z) { this.pos.set(x, 0, z); }
    };
}

function match() {
    const ev = (minute, type, extra) => Object.assign({ minute, type, team_side: 'home', ball_position: 60, detail: type }, extra || {});
    return [
        ev(0, 'kickoff'),
        ev(4, 'possession_control'),
        ev(9, 'goal', { player_id: 109, attack_side: 'home', ball_position: 100 }),
        ev(14, 'midfield_duel', { team_side: 'away' }),
        ev(21, 'gk_save', { team_side: 'away', attack_side: 'away', ball_position: 12 }),
        ev(27, 'yellow_card', { team_side: 'away' }),
        ev(33, 'goal', { player_id: 210, team_side: 'away', attack_side: 'away', ball_position: 0 }),
        ev(40, 'near_miss', { attack_side: 'home', ball_position: 85 }),
        ev(45, 'half_time'),
        ev(46, 'second_half_start', { team_side: 'away' }),
        ev(55, 'substitution', { team_side: 'home', sub_out_id: 109, sub_in: { player_id: 150, name: 'Home sub', number: 19 }, detail: 'Home 10 off' }),
        ev(61, 'attack_attempt', { attack_side: 'home', ball_position: 74 }),
        ev(70, 'goal', { player_id: 110, attack_side: 'home', ball_position: 100 }),
        ev(78, 'freekick', { team_side: 'away', attack_side: 'away', ball_position: 20 }),
        ev(88, 'goal', { player_id: 210, team_side: 'away', attack_side: 'away', ball_position: 0 }),
        ev(90, 'full_time')
    ];
}

// Same handshake as replay.js: the page hands over the next event only when the scene is not
// in the middle of an attack (isPresentationBusy).
function play(ctx, events, formations) {
    const script = ctx.GMReplayAdapter.build({ formations: formations || lineups(), events: [] });
    const players = ['home', 'away'].flatMap(t => script[t].players.map(sp => stand(ctx, sp, t)));
    const shots = [];
    const ball = new ctx.THREE.Object3D();
    const d = new ctx.GMReplayDirector(players, ball, {
        event(type, p, info) { if (type === 'shot') { shots.push(info.dist); } }
    }, { beats: [] });
    d.pushed = true;
    let i = 0, t = 0;
    while (t < 1800 && !d.finished) {
        if (i < events.length && !d.isBusy()) {
            d.push(ctx.GMReplayAdapter.beat(events[i++], script));
        }
        for (let k = 0; k < 30; k++) { d.update(1 / 60); }
        t += 0.5;
    }
    return { d, players, shots, script, t };
}

test('adapter keeps the starting XI and maps roles, substitutions and kits', () => {
    const ctx = loadScene();
    const script = ctx.GMReplayAdapter.build({ formations: lineups(), events: [] });
    assert.equal(script.home.players.length, 11, 'players who leave later still kick off');
    assert.equal(script.home.players.filter(p => p.role === 'GK').length, 1);
    assert.equal(script.home.name, 'Home');
    assert.ok(script.home.players.every(p => Math.abs(p.x) <= 52.5 && Math.abs(p.z) <= 34));
    assert.ok(script.home.players.find(p => p.role === 'GK').x < 0, 'home keeper in its own half');
    assert.ok(script.away.players.find(p => p.role === 'GK').x > 0, 'away keeper in its own half');
    const b = ctx.GMReplayAdapter.beat({ minute: 55, type: 'substitution', team_side: 'home', sub_out_id: 109, sub_in: { player_id: 150, name: 'X', number: 19 } }, script);
    assert.equal(b.subOutId, 109);
    assert.equal(b.team, 'home');
});

test('pushed replay ends on the real score, with believable shots', () => {
    const ctx = loadScene();
    for (let run = 0; run < 3; run++) {
        const { d, shots, t } = play(ctx, match());
        assert.ok(d.finished, 'full time closes the scene (ran ' + t + ' s)');
        assert.deepEqual({ home: d.score.home, away: d.score.away }, { home: 2, away: 2 });
        assert.ok(shots.length >= 4, 'goals and chances are played out as shots');
        assert.ok(shots.every(dist => dist <= 45), 'no shot from beyond 45 m: ' + shots.map(Math.round));
    }
});

test('substitute takes over the body of the player going off', () => {
    const ctx = loadScene();
    const { players } = play(ctx, match());
    assert.ok(players.some(p => p.id === 150 && p.number === 19 && p.team === 'home'));
    assert.ok(!players.some(p => p.id === 109));
});

// #138: old fixtures whose saved lineup lost players (4 left, no forward) froze the replay: the
// kick-off and the celebration took the eleventh player, who was not there.
test('a short lineup with no forward still plays the whole replay', () => {
    const ctx = loadScene();
    const short = lineups();
    short.home.players = short.home.players.filter(p => ['GK', 'DF'].includes(p.position)).slice(0, 3)
        .concat(short.home.players.filter(p => p.position === 'MF').slice(0, 1));
    const { d, t } = play(ctx, match(), short);
    assert.ok(d.finished, 'full time closes the scene (ran ' + t + ' s)');
    assert.deepEqual({ home: d.score.home, away: d.score.away }, { home: 2, away: 2 });
});

// #147: a side that played without a keeper (it happens in real matches) broke the scene at
// the first shot on its goal: the keeper's reaction read the position of nobody.
test('a side without a keeper still plays the whole replay, saves and misses included', () => {
    const ctx = loadScene();
    for (const side of ['home', 'away']) {
        const noKeeper = lineups();
        noKeeper[side].players = noKeeper[side].players.filter(p => p.position !== 'GK');
        for (let run = 0; run < 3; run++) {
            const { d, t, script } = play(ctx, match(), noKeeper);
            assert.equal(script[side].players.filter(p => p.role === 'GK').length, 0);
            assert.ok(d.finished, side + ': full time closes the scene (ran ' + t + ' s)');
            assert.deepEqual({ home: d.score.home, away: d.score.away }, { home: 2, away: 2 });
        }
    }
});

test('a page running ahead never stalls the scene', () => {
    const ctx = loadScene();
    const script = ctx.GMReplayAdapter.build({ formations: lineups(), events: [] });
    const players = ['home', 'away'].flatMap(tm => script[tm].players.map(sp => stand(ctx, sp, tm)));
    const d = new ctx.GMReplayDirector(players, new ctx.THREE.Object3D(), {}, { beats: [] });
    d.pushed = true;
    // non-attacking beats pushed all at once: the queue drains instead of growing
    for (let m = 1; m <= 20; m++) { d.push(ctx.GMReplayAdapter.beat({ minute: m, type: m % 2 ? 'possession_control' : 'yellow_card', team_side: 'home' }, script)); }
    for (let k = 0; k < 60 * 30; k++) { d.update(1 / 60); }
    assert.equal(d.queue.length, 0);
});

test('replay and live pages load the animated scene (SIP-0320 phases 1 and 2)', () => {
    for (const name of ['assets/FixtureReplayAsset.php', 'assets/FixtureLiveAsset.php']) {
        const asset = read(name);
        assert.match(asset, /bundles\/match-3d\/match-3d\.js/, name);
        assert.match(asset, /bundles\/match-3d\/match-3d\.css/, name);
        assert.doesNotMatch(asset, /bundles\/fixture\/pitch-3d\.js/, name);
    }
    const partial = read('views/fixture/_pitch_grid_combined.php');
    // Phase 3: the old scene and its camera sliders are gone, every page gets the animated scene.
    assert.doesNotMatch(partial, /data-height-label|data-pan-label|<\?php else: \?>/);
    assert.match(partial, /data-weather=/);
    assert.match(partial, /data-heated-pitch=/);
    assert.match(partial, /id="pitch-3d-canvas" class="match3d-canvas"><\/div>/);
    for (const key of ['Camera', 'TV', 'Tactical', 'Behind the goal']) {
        assert.match(partial, new RegExp("Yii::t\\('app', '" + key + "'\\)"));
        assert.match(read('messages/it-IT/app.php'), new RegExp("^    '" + key + "' => '[^']+',$", 'm'));
    }
});

test('scene loads only pinned local files, versioned like the facade', () => {
    const facade = read('web/bundles/match-3d/match-3d.js');
    assert.match(facade, /var THREE_URL = '\/bundles\/three\/three-0\.128\.0\.min\.js';/);
    assert.doesNotMatch(facade, /https?:\/\//);
    for (const file of ['three/GLTFLoader-r128.js', 'three/SkeletonUtils-r128.js', 'match-3d/players.glb']) {
        assert.ok(fs.existsSync(path.join(root, 'web/bundles', file)), file);
    }
    const sha = f => createHash('sha256').update(fs.readFileSync(path.join(root, 'web/bundles', f))).digest('hex');
    const doc = read('web/bundles/three/ASSETS.md');
    assert.ok(doc.includes(sha('three/GLTFLoader-r128.js')));
    assert.ok(doc.includes(sha('three/SkeletonUtils-r128.js')));
    assert.ok(doc.includes(sha('match-3d/players.glb')));
    assert.match(read('web/bundles/match-3d/QUATERNIUS-LICENSE.txt'), /CC0 1\.0/);
});
