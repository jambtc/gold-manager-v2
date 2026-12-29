'use strict';

// SIP-0320 phase 2: live scene driven by the Go engine's position stream. The director runs
// headless on the pinned Three.js runtime with stand-in players; time is passed explicitly.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const read = name => fs.readFileSync(path.join(root, name), 'utf8');

function loadScene() {
    const ctx = { console, Math, Date, setTimeout: () => 0, clearTimeout: () => {} };
    ctx.window = ctx;
    vm.createContext(ctx);
    for (const file of ['web/bundles/three/three-0.128.0.min.js', 'web/bundles/match-3d/director.js',
        'web/bundles/match-3d/replay-adapter.js', 'web/bundles/match-3d/replay-director.js',
        'web/bundles/match-3d/live-director.js']) {
        vm.runInContext(read(file), ctx, { filename: file });
    }
    return ctx;
}

const ROLES = ['GK', 'DF', 'DF', 'DF', 'DF', 'MF', 'MF', 'MF', 'MF', 'FW', 'FW'];

function squad(ctx) {
    const T = ctx.THREE;
    const make = (team, i) => ({
        id: (team === 'home' ? 100 : 200) + i, team, role: ROLES[i], number: i + 1, name: team + i,
        base: { x: (team === 'home' ? -1 : 1) * (10 + i * 3), z: (i % 5 - 2) * 8 }, seed: 0,
        pos: new T.Vector3(), vel: new T.Vector3(), yaw: 0, targetYaw: 0, yawLock: null,
        oneShot: null, group: { visible: true }, plays: [],
        busy() { return !!this.oneShot; },
        play(name) { this.plays.push(name); if (name === 'Dive') { this.oneShot = { name: 'Dive', loop: false }; } },
        setPosition(x, z) { this.pos.set(x, 0, z); }
    });
    return ['home', 'away'].flatMap(team => ROLES.map((r, i) => make(team, i)));
}

// Canonical engine frame: x=0 home goal line, away y mirrored.
function frame(players, ball, extra) {
    return Object.assign({
        ball_x: ball[0], ball_y: ball[1],
        players: players.map(p => ({ id: p.id, side: p.team, gk: p.role === 'GK', x: p.fx, y: p.fy }))
    }, extra || {});
}

function setup() {
    const ctx = loadScene();
    const players = squad(ctx);
    players.forEach((p, i) => { p.fx = p.team === 'home' ? 0.3 : 0.7; p.fy = 0.1 + (i % 11) * 0.08; });
    const d = new ctx.GMLiveDirector(players, new ctx.THREE.Object3D(), {});
    const run = (from, ms, step) => { for (let t = from; t < from + ms; t += 1000 / 60) { step && step(t); d.update(1 / 60, t); } };
    return { ctx, players, d, run };
}

test('players follow the streamed positions, mapped onto the pitch in metres', () => {
    const { players, d, run } = setup();
    const home9 = players.find(p => p.id === 109), away9 = players.find(p => p.id === 209);
    home9.fx = 0.8; home9.fy = 0.25;
    away9.fx = 0.2; away9.fy = 0.25; // away y is mirrored: lands on the other touchline half
    for (let t = 0; t <= 2000; t += 250) { d.pushFrame(frame(players, [0.5, 0.5]), t); }
    run(0, 4000);
    assert.ok(Math.abs(home9.pos.x - (0.8 - 0.5) * 105) < 0.6, 'home x ' + home9.pos.x);
    assert.ok(Math.abs(home9.pos.z - (0.25 - 0.5) * 68) < 0.6, 'home z ' + home9.pos.z);
    assert.ok(Math.abs(away9.pos.z - (0.75 - 0.5) * 68) < 0.6, 'away z mirrored ' + away9.pos.z);
    assert.ok(Math.hypot(home9.vel.x, home9.vel.z) < 0.5, 'settled at the target');
});

test('runs are capped at a sprint; a big jump (restart) is a cut', () => {
    const { players, d, run } = setup();
    const p = players.find(x => x.id === 106);
    for (let t = 0; t <= 500; t += 250) { d.pushFrame(frame(players, [0.5, 0.5]), t); }
    run(0, 1500);
    p.fx += 0.1; // 10.5 m away: a run
    let top = 0;
    for (let t = 1500; t <= 4000; t += 250) { d.pushFrame(frame(players, [0.5, 0.5]), t); }
    run(1500, 2500, () => { top = Math.max(top, Math.hypot(p.vel.x, p.vel.z)); });
    assert.ok(top > 4 && top <= 9.5 + 1e-9, 'sprint speed ' + top);
    p.fx = 0.95; // 50 m: teleport
    for (let t = 4000; t <= 5000; t += 250) { d.pushFrame(frame(players, [0.5, 0.5]), t); }
    run(4000, 1000);
    assert.ok(Math.abs(p.pos.x - 0.45 * 105) < 1, 'cut to the restart position');
});

// #125: the state tick carries the frame the tick ENDS on; mixed into the 4 Hz stream it threw
// players up to most of the pitch ahead and back (a cut past 15 m).
test('while the positions stream runs, a state tick frame is not a sample', () => {
    const { players, d, run } = setup();
    const p = players.find(x => x.id === 106);
    for (let t = 0; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.5, 0.5]), t); }
    run(0, 1100);
    const startX = p.pos.x;
    const tickTarget = players.map(x => Object.assign({}, x, { fx: x === p ? x.fx + 0.4 : x.fx }));
    d.pushTickFrame(frame(tickTarget, [0.9, 0.5]), 1100);
    assert.equal(d.buf.length, 5, 'the tick frame was not buffered');
    let maxShift = 0;
    for (let t = 1250; t <= 3000; t += 250) { d.pushFrame(frame(players, [0.5, 0.5]), t); }
    run(1100, 1900, () => { maxShift = Math.max(maxShift, Math.abs(p.pos.x - startX)); });
    assert.ok(maxShift < 0.5, 'no lurch toward the tick target: ' + maxShift);
});

test('a state tick frame drives the scene when there is no stream, and a restart always cuts', () => {
    const { players, d } = setup();
    d.pushTickFrame(frame(players, [0.5, 0.5]), 0);
    assert.equal(d.buf.length, 1, 'older worker: the tick frame is the only source');
    for (let t = 250; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.7, 0.5]), t); }
    d.pushTickFrame(frame(players, [0.5, 0.5], { centre_restart: true }), 1100);
    assert.equal(d.buf.length, 1, 'the restart replaces the buffer');
    assert.equal(d.buf[0].frame.centre_restart, true);
    assert.equal(d.snapBall, true);
});

test('a player missing from the stream leaves the pitch; a reconnect drops stale samples', () => {
    const { players, d, run } = setup();
    const sentOff = players.find(p => p.id === 205);
    for (let t = 0; t <= 500; t += 250) { d.pushFrame(frame(players, [0.5, 0.5]), t); }
    run(0, 800);
    const rest = players.filter(p => p !== sentOff);
    for (let t = 750; t <= 4000; t += 250) { d.pushFrame(frame(rest, [0.5, 0.5]), t); }
    run(800, 3500);
    assert.equal(sentOff.group.visible, false);
    assert.ok(rest.every(p => p.group.visible));
    d.resetBuffer();
    assert.equal(d.buf.length, 0);
});

test('the ball leaving a player is played: pass, or a shot near goal', () => {
    const { players, d, run } = setup();
    const fw = players.find(p => p.id === 110);
    fw.fx = 0.78; fw.fy = 0.5;
    let ball = [0.78, 0.5];
    for (let t = 0; t <= 1500; t += 250) { d.pushFrame(frame(players, ball), t); }
    run(0, 2200);
    // shot: the ball covers ~20 m toward the away goal in a quarter of a second
    ball = [0.97, 0.52];
    for (let t = 1750; t <= 3000; t += 250) { d.pushFrame(frame(players, ball), t); }
    run(2200, 1500);
    assert.ok(fw.plays.includes('Kick') || fw.plays.includes('Pass'), 'striker plays the ball: ' + fw.plays);
});

test('goal event: score from the event, scorer celebrates, play resumes after', () => {
    const { players, d, run } = setup();
    const scorer = players.find(p => p.id === 110);
    scorer.fx = 0.9; scorer.fy = 0.5;
    for (let t = 0; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.9, 0.5]), t); }
    run(0, 1200);
    d.liveEvent({ type: 'goal', team_side: 'home', player_id: 110, home_score: 1, away_score: 0 },
        id => players.find(p => p.id === id));
    assert.deepEqual({ home: d.score.home, away: d.score.away }, { home: 1, away: 0 });
    for (let t = 1250; t <= 8000; t += 250) { d.pushFrame(frame(players, [0.9, 0.5]), t); }
    run(1200, 6800);
    assert.ok(d.cele && d.cele.scorer.id === 110, 'scorer celebrates once the shot is in');
    for (let t = 8250; t <= 17000; t += 250) { d.pushFrame(frame(players, [0.5, 0.5], { centre_restart: t === 14000 }), t); }
    run(8000, 9000);
    assert.equal(d.cele, null, 'celebration over');
});

// #125: the goal event arrives as the move starts; celebrating at once froze the scene on the
// build-up and the goal itself was never seen.
test('open-play goal: the move plays out, the scorer shoots, the celebration starts in the net', () => {
    const { players, d, run } = setup();
    const scorer = players.find(p => p.id === 110);
    scorer.fx = 0.6; scorer.fy = 0.5;
    for (let t = 0; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.5, 0.5]), t); }
    run(0, 1200);
    d.liveEvent({ type: 'goal', team_side: 'home', player_id: 110, home_score: 1, away_score: 0 },
        id => players.find(p => p.id === id));
    // the stream walks the scorer and the ball into the box over about 4 s
    let celebratingEarly = false;
    for (let i = 1; i <= 16; i++) {
        scorer.fx = 0.6 + 0.3 * i / 16;
        d.pushFrame(frame(players, [scorer.fx, 0.5]), 1000 + i * 250);
    }
    run(1200, 3600, () => { if (d.cele) { celebratingEarly = true; } });
    assert.ok(!celebratingEarly, 'no celebration during the build-up');
    assert.ok(scorer.pos.x > 30, 'the scorer has run into the box: ' + scorer.pos.x);
    let maxX = -Infinity;
    for (let t = 5250; t <= 10000; t += 250) { d.pushFrame(frame(players, [0.9, 0.5]), t); }
    run(4800, 4000, () => { maxX = Math.max(maxX, d.bp.x); });
    assert.ok(scorer.plays.includes('Kick'), 'the scorer shoots: ' + scorer.plays);
    assert.ok(maxX > 52.5, 'the ball crosses the goal line: ' + maxX);
    assert.ok(d.cele && d.cele.scorer.id === 110, 'the scorer celebrates');
    assert.ok(d.bp.x > 52.5, 'the ball stays in the net during the celebration: ' + d.bp.x);
});

test('open-play goal: a kick-off restart before the shot does not cut the goal', () => {
    const { players, d, run } = setup();
    const scorer = players.find(p => p.id === 110);
    scorer.fx = 0.8; scorer.fy = 0.5;
    for (let t = 0; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.6, 0.5]), t); }
    run(0, 1200);
    d.liveEvent({ type: 'goal', team_side: 'home', player_id: 110, home_score: 1, away_score: 0 },
        id => players.find(p => p.id === id));
    const before = scorer.pos.x;
    // restart right away: the stream jumps to the kick-off positions
    const kickoff = players.map(p => Object.assign({}, p, { fx: p.team === 'home' ? 0.45 : 0.55 }));
    d.pushFrame(frame(kickoff, [0.5, 0.5], { centre_restart: true }), 1250);
    for (let t = 1500; t <= 4000; t += 250) { d.pushFrame(frame(kickoff, [0.5, 0.5]), t); }
    let maxX = -Infinity;
    run(1200, 1000, () => { maxX = Math.max(maxX, d.bp.x); });
    assert.ok(Math.abs(scorer.pos.x - before) < 1, 'players hold instead of cutting to the kick-off: ' + scorer.pos.x);
    assert.ok(!d.cele, 'no celebration before the ball is in');
    run(2200, 3000, () => { maxX = Math.max(maxX, d.bp.x); });
    assert.ok(maxX > 52.5, 'the shot still reaches the net: ' + maxX);
    assert.ok(d.cele, 'then the celebration');
});

test('save event: the shooter shoots once he has the ball, the keeper dives at the shot', () => {
    const { players, d, run } = setup();
    const gk = players.find(p => p.id === 200), fw = players.find(p => p.id === 110);
    gk.fx = 0.99; gk.fy = 0.5;
    fw.fx = 0.85; fw.fy = 0.56;
    for (let t = 0; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.85, 0.56]), t); }
    run(0, 1500);
    d.liveEvent({ type: 'gk_save', team_side: 'home', attack_side: 'home' }, id => players.find(p => p.id === id));
    for (let t = 1250; t <= 8000; t += 250) { d.pushFrame(frame(players, [0.85, 0.56]), t); }
    run(1500, 2000);
    assert.ok(!gk.plays.includes('Dive'), 'no dive before the shot: ' + gk.plays);
    let maxX = -Infinity;
    run(3500, 4000, () => { maxX = Math.max(maxX, d.bp.x); });
    assert.ok(fw.plays.includes('Kick'), 'the shooter shoots: ' + fw.plays);
    assert.ok(gk.plays.includes('Dive'), 'keeper dives: ' + gk.plays);
    assert.equal(gk.yawLock, -Math.PI / 2, 'away keeper faces the field (-x)');
    assert.ok(maxX > 48, 'the ball reaches the keeper: ' + maxX);
    assert.ok(!d.cele, 'a save is not celebrated');
});

test('near miss: the shot goes wide of the goal', () => {
    const { players, d, run } = setup();
    const fw = players.find(p => p.id === 110);
    // close in and straight on, with the narrowest miss: the hardest case to keep outside the posts
    fw.fx = 0.92; fw.fy = 0.5;
    for (let t = 0; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.92, 0.5]), t); }
    run(0, 1500);
    d.liveEvent({ type: 'near_miss', team_side: 'home', attack_side: 'home' }, id => players.find(p => p.id === id));
    for (let t = 1250; t <= 8000; t += 250) { d.pushFrame(frame(players, [0.92, 0.5]), t); }
    let atLine = null;
    const random = Math.random;
    Math.random = () => 0;
    try {
        run(1500, 6500, () => { if (atLine === null && d.bp.x > 52.5) { atLine = Math.abs(d.bp.z); } });
    } finally {
        Math.random = random;
    }
    assert.ok(fw.plays.includes('Kick'), 'the shooter shoots: ' + fw.plays);
    assert.ok(atLine !== null && atLine > 3.66, 'the ball crosses the goal line outside the posts: ' + atLine);
    assert.ok(!d.cele);
});

// The next tick's set piece arrives about 5.1 s after the shot event: it must not cut the shot.
function shotThenFreekick(freekickAt) {
    const { players, d, run } = setup();
    const fw = players.find(p => p.id === 110);
    fw.fx = 0.85; fw.fy = 0.5;
    for (let t = 0; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.85, 0.5]), t); }
    run(0, 1500);
    d.liveEvent({ type: 'near_miss', team_side: 'home', attack_side: 'home' }, id => players.find(p => p.id === id));
    for (let t = 1250; t <= 12000; t += 250) { d.pushFrame(frame(players, [0.85, 0.5]), t); }
    let crossed = false, freekickWhileFlying = false, staged = false;
    const watch = () => {
        if (d.bp.x > 52.5) { crossed = true; }
        if (d.setPiece && d.setPiece.type === 'freekick') { staged = true; if (!crossed) { freekickWhileFlying = true; } }
    };
    run(1500, freekickAt - 1500, watch);
    d.liveEvent({ type: 'freekick', team_side: 'away', attack_side: 'away' }, id => players.find(p => p.id === id));
    run(freekickAt, 4000, watch);
    return { fw, crossed, freekickWhileFlying, staged };
}

test('a set piece from the next tick waits for the open-play shot to land', () => {
    // the shot goes at about 6.45 s and flies for about 0.5 s: the free kick lands mid-flight
    const r = shotThenFreekick(6600);
    assert.ok(r.fw.plays.includes('Kick'), 'the shooter shoots: ' + r.fw.plays);
    assert.ok(r.crossed, 'the shot reaches the goal line');
    assert.ok(!r.freekickWhileFlying, 'the free kick is not staged while the ball is in the air');
    assert.ok(r.staged, 'then the free kick is staged');
});

test('a set piece before the shot went (slow device): the shot goes first', () => {
    const r = shotThenFreekick(4000);
    assert.ok(r.fw.plays.includes('Kick'), 'the shooter shoots at once: ' + r.fw.plays);
    assert.ok(r.crossed, 'the shot reaches the goal line');
    assert.ok(!r.freekickWhileFlying, 'the free kick is not staged while the ball is in the air');
    assert.ok(r.staged, 'then the free kick is staged');
});

// The engine sends one staged frame for a set piece and then the resolution: the scene
// stages the kick between the two events.
function penaltySetup(outcome) {
    const s = setup();
    const gk = s.players.find(p => p.id === 200);
    gk.fx = 1.0; gk.fy = 0.5;
    const taker = s.players.find(p => p.id === 110);
    taker.fx = 0.87; taker.fy = 0.5;
    for (let t = 0; t <= 1500; t += 250) { s.d.pushFrame(frame(s.players, [0.895, 0.5]), t); }
    s.run(0, 2000);
    const byId = id => s.players.find(p => p.id === id);
    s.d.liveEvent({ type: 'penalty_awarded', team_side: 'home', attack_side: 'home' }, byId);
    s.run(2000, 1500);
    const spot = s.d.bp.clone();
    const takerAtBall = Math.hypot(taker.pos.x - (spot.x - 1.3), taker.pos.z - spot.z);
    s.d.liveEvent(Object.assign({ team_side: 'home', attack_side: 'home', player_id: 110 }, outcome), byId);
    return Object.assign(s, { gk, taker, spot, takerAtBall, byId });
}

test('penalty: the taker stands over the ball, the kick flies, the goal is celebrated on arrival', () => {
    const s = penaltySetup({ type: 'goal', home_score: 1, away_score: 0 });
    assert.ok(s.takerAtBall < 0.8, 'taker behind the ball: ' + s.takerAtBall);
    assert.ok(s.taker.plays.includes('Kick'));
    assert.ok(!s.d.cele, 'no celebration before the ball arrives');
    let maxX = -Infinity;
    s.run(3500, 2500, () => { maxX = Math.max(maxX, s.d.bp.x); });
    assert.ok(maxX > 52.5, 'ball crosses the goal line: ' + maxX);
    assert.ok(s.d.cele && s.d.cele.scorer.id === 110, 'scorer celebrates');
    assert.equal(s.d.score.home, 1);
});

test('penalty saved: the keeper dives toward the kick', () => {
    const s = penaltySetup({ type: 'gk_save' });
    s.run(3500, 2000);
    assert.ok(s.gk.plays.includes('Dive'), 'keeper dives: ' + s.gk.plays);
    assert.ok(!s.d.cele);
    assert.equal(s.d.setPiece, null, 'play handed back to the stream');
});

test('a staged set piece with no outcome gives play back to the stream', () => {
    const { players, d, run } = setup();
    for (let t = 0; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.8, 0.1]), t); }
    run(0, 1200);
    d.liveEvent({ type: 'corner', team_side: 'home', attack_side: 'home' }, id => players.find(p => p.id === id));
    assert.ok(d.setPiece);
    for (let t = 1250; t <= 19000; t += 250) { d.pushFrame(frame(players, [0.8, 0.1]), t); }
    run(1200, 17500);
    assert.equal(d.setPiece, null);
});

test('free kick: the taker is picked again on the staged frame (setpiece_setup)', () => {
    const { players, d, run } = setup();
    const byId = id => players.find(p => p.id === id);
    for (let t = 0; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.6, 0.5]), t); }
    run(0, 1200);
    d.liveEvent({ type: 'freekick', team_side: 'home', attack_side: 'home' }, byId);
    // staged frame: the ball on the free-kick spot, player 108 next to it
    const p8 = byId(108);
    p8.fx = 0.74; p8.fy = 0.3;
    for (let t = 1250; t <= 6000; t += 250) { d.pushFrame(frame(players, [0.75, 0.3]), t); }
    run(1200, 3000);
    d.liveEvent({ type: 'setpiece_setup', team_side: 'home', attack_side: 'home' }, byId);
    run(4200, 1500);
    assert.equal(d.setPiece.taker.id, 108);
    d.liveEvent({ type: 'near_miss', team_side: 'home', attack_side: 'home' }, byId);
    assert.ok(p8.plays.includes('Kick'));
    run(5700, 3000);
    assert.equal(d.setPiece, null);
});

test('shoot-out: scripted with no stream, every kick at one goal, no match goals added', () => {
    const { players, d, run } = setup();
    const byId = id => players.find(p => p.id === id);
    for (let t = 0; t <= 1000; t += 250) { d.pushFrame(frame(players, [0.5, 0.5]), t); }
    run(0, 1200);
    d.liveEvent({ type: 'penalty_shootout_start', team_side: 'home' }, byId);
    d.liveEvent({ type: 'penalty_shootout_taker', team_side: 'away', player_id: 209 }, byId);
    run(1200, 6000); // frames stop: positions come from the script
    const taker = byId(209), homeGk = byId(100);
    assert.ok(Math.abs(taker.pos.x - (52.5 - 11 - 1.3)) < 0.8, 'away taker on the spot facing +x: ' + taker.pos.x);
    assert.ok(Math.abs(homeGk.pos.x - 52.1) < 0.8, 'home keeper on the +x goal line: ' + homeGk.pos.x);
    assert.ok(players.filter(p => p.role !== 'GK' && p !== taker).every(p => Math.abs(p.pos.x) < 2.5), 'the rest in line on halfway');
    d.liveEvent({ type: 'penalty_shootout_saved', team_side: 'away' }, byId);
    run(7200, 2500);
    assert.ok(homeGk.plays.includes('Dive'));
    d.liveEvent({ type: 'penalty_shootout_taker', team_side: 'home', player_id: 110 }, byId);
    run(9700, 4000);
    d.liveEvent({ type: 'penalty_shootout_goal', team_side: 'home' }, byId);
    run(13700, 2500);
    assert.ok(byId(110).plays.includes('Kick') && byId(110).plays.includes('Cheer'));
    assert.deepEqual({ home: d.score.home, away: d.score.away }, { home: 0, away: 0 });
    assert.ok(!d.cele, 'no match celebration in a shoot-out');
});

test('ends_swapped is read from the stream (the camera turns, coordinates do not)', () => {
    const { players, d } = setup();
    d.pushFrame(frame(players, [0.5, 0.5], { ends_swapped: true }), 0);
    assert.equal(d.endsSwapped, true);
    d.pushFrame(frame(players, [0.5, 0.5]), 250);
    assert.equal(d.endsSwapped, false);
});
