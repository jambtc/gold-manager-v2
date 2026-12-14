'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');

function load(reduced = false) {
    let now = 1000;
    const window = { location: { search: '' }, localStorage: { getItem: () => null },
        matchMedia: () => ({ matches: reduced }) };
    const hook = `    w.__presentation = {
        init: function () {
            active = true; startLoop = function () {};
            ballMesh = { userData: {}, position: { x: 0, y: BALL_RADIUS, z: 0 } };
            playerMeshes = ['home', 'away'].flatMap(function (side, index) {
                return [true, false, false].map(function (gk, i) {
                    var frame = staticFrameOf({ side: side, zone: gk ? 64 : i === 1 ? 38 : 11, gk: gk });
                    var pos = frameWorldOf(frame), pid = index * 3 + i + 1;
                    return { pid: pid, side: side, gk: gk, line: frame.line,
                        baseDepth: frame.x, localDepth: frame.localDepth, baseWidth: frame.y,
                        tX: pos.x, tZ: pos.z, mesh: { visible: true, children: [], rotation: {},
                            position: { x: pos.x, z: pos.z }, userData: { fullName: 'Player ' + pid } } };
                });
            });
        }, advance: advanceFieldTransition, finishPenalty: finishPenalty,
        state: function () { return { stage: fieldTransition, penalty: penaltyStage, players: playerMeshes,
            ball: ballMesh, flight: ballFlight, fieldX: FIELD_X, fieldZ: FIELD_Z,
            boxDepth: GROUND_PLANE_L * .12, arc: GROUND_PLANE_W * .10 }; }
    };\n`;
    vm.runInNewContext(source.replace('    w.GMPitch3D = {', hook + '    w.GMPitch3D = {'), {
        window, Date: { now: () => now }, document: { readyState: 'loading', addEventListener() {}, getElementById: () => null }
    });
    window.__presentation.init();
    return { api: window.GMPitch3D, h: window.__presentation, time: value => { now = value; } };
}

for (const side of ['home', 'away']) {
    test(`${side}: penalty clears area and arc, stages taker, defers frames, restores targets`, () => {
        const { api, h } = load();
        api.onTick(75, 'c', side, null, { minute: 8 });
        const targets = h.state().players.map(p => [p.tX, p.tZ]);
        const takerID = side === 'home' ? 3 : 6;
        api.onEvent({ id: 1, type: 'penalty_awarded', minute: 8, team_side: side, player_id: takerID });
        const s = h.state(), direction = side === 'home' ? -1 : 1;
        assert.ok(s.penalty);
        assert.equal(s.ball.userData.tX, 0);
        assert.equal(s.ball.userData.tZ, s.penalty.spot);
        for (const p of s.players) {
            if (p.gk || p.pid === takerID) continue;
            assert.ok(direction * p.tZ < s.fieldZ - s.boxDepth);
            assert.ok(direction * p.tZ < Math.abs(s.penalty.spot) - s.arc);
        }
        const taker = s.players.find(p => p.pid === takerID);
        assert.equal(taker.tX, 0);
        assert.ok(Math.abs(taker.tZ - s.penalty.spot) < 2);
        api.onTick(90, 'r', side, null, { minute: 9 });
        assert.equal(taker.tX, 0, 'state cannot displace the taker before the shot');
        api.onEvent({ id: 2, type: 'penalty_miss', origin: 'penalty', minute: 9, team_side: side });
        assert.equal(h.state().flight.from.z, s.penalty.spot);
        assert.ok(h.state().flight.started >= s.penalty.started + 1000);
        h.finishPenalty(false);
        assert.equal(h.state().penalty, null);
        h.state().players.forEach((p, i) => assert.deepEqual([p.tX, p.tZ], targets[i]));
        api.onEvent({ id: 1, type: 'penalty_awarded', minute: 8, team_side: side, player_id: takerID });
        assert.equal(h.state().penalty, null, 'duplicate award cannot replay a completed penalty');
    });
}

test('missing penalty outcome cannot freeze following play indefinitely', () => {
    const { api, h } = load();
    api.onEvent({ id: 1, type: 'penalty_awarded', minute: 8, team_side: 'home', player_id: 3 });
    api.onTick(60, 'c', 'away', null, { minute: 10, type: 'possession_control' });
    assert.equal(h.state().penalty, null);
});

test('entrance is staggered from right midfield sideline into own halves; kickoff waits for everyone', () => {
    const { api, h, time } = load();
    api.onEvent({ type: 'pre_match', minute: 0 });
    const s = h.state();
    assert.equal(s.stage.kind, 'enter');
    assert.ok(new Set(s.stage.entries.map(e => e.delay)).size > 1);
    s.players.forEach(p => {
        assert.equal(p.mesh.position.x, s.fieldX + 3);
        assert.equal(p.mesh.position.z, 0);
        assert.equal(p.mesh.visible, false);
        assert.ok(p.side === 'home' ? p.tZ > 0 : p.tZ < 0);
    });
    api.onEvent({ type: 'kickoff', minute: 0, team_side: 'home' });
    assert.equal(api.isPresentationBusy(), true);
    time(4000); h.advance(4000);
    assert.equal(api.isPresentationBusy(), false);
    assert.equal(h.state().players.every(p => p.mesh.visible), true);
    api.onEvent({ type: 'kickoff', minute: 0, team_side: 'home' });
    assert.equal(h.state().stage, null, 'duplicate kickoff cannot replay entrance');
});

test('interval exits, second-half entrance, full-time exits; duplicate interval is harmless', () => {
    const { api, h, time } = load();
    api.onEvent({ type: 'half_time', minute: 45 });
    assert.equal(h.state().stage.kind, 'exit');
    h.state().stage.entries.forEach(entry => {
        assert.equal(entry.to.x, h.state().fieldX + 3);
        assert.equal(entry.to.z, 0);
    });
    time(4000); h.advance(4000);
    assert.equal(h.state().players.every(p => !p.mesh.visible), true);
    api.onTick(50, 'c', '', null, { phase: 'half_time', minute: 45 });
    assert.equal(h.state().stage, null);
    api.onEvent({ type: 'second_half_start', minute: 45, team_side: 'away' });
    assert.equal(h.state().stage.kind, 'enter');
    time(7000); h.advance(7000);
    assert.equal(h.state().players.every(p => p.mesh.visible), true);
    api.onEvent({ type: 'full_time', minute: 90 });
    time(10000); h.advance(10000);
    assert.equal(h.state().players.every(p => !p.mesh.visible), true);
});

test('pause freezes entrance, reset clears it; reduced motion uses immediate placement', () => {
    const { api, h, time } = load();
    api.onEvent({ type: 'pre_match', minute: 0 });
    time(1500); h.advance(1500);
    const before = h.state().players.map(p => [p.mesh.position.x, p.mesh.position.z]);
    api.setPlaybackPaused(true); time(3500); h.advance(3500);
    h.state().players.forEach((p, i) => assert.deepEqual([p.mesh.position.x, p.mesh.position.z], before[i]));
    api.setPlaybackPaused(false); h.advance(3500);
    h.state().players.forEach((p, i) => assert.deepEqual([p.mesh.position.x, p.mesh.position.z], before[i]));
    api.reset(); assert.equal(api.isPresentationBusy(), false);
    const reduced = load(true);
    reduced.api.onEvent({ type: 'half_time', minute: 45 });
    assert.equal(reduced.h.state().stage, null);
    assert.equal(reduced.h.state().players.every(p => !p.mesh.visible), true);
    reduced.api.onEvent({ type: 'second_half_start', minute: 45, team_side: 'home' });
    assert.equal(reduced.h.state().players.every(p => p.mesh.visible), true);
});

test('an absent/sent-off player is not resurrected by second-half entrance', () => {
    const { api, h, time } = load();
    h.state().players[2].mesh.visible = false;
    api.onEvent({ type: 'half_time', minute: 45 });
    time(4000); h.advance(4000);
    api.onEvent({ type: 'second_half_start', minute: 45, team_side: 'home' });
    time(7000); h.advance(7000);
    assert.equal(h.state().players[2].mesh.visible, false);
    assert.equal(h.state().players.filter(p => p.mesh.visible).length, 5);
});
