'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');

function targets(event, positions, bp = 38, lane = 'l') {
    const window = { location: { search: '' }, localStorage: { getItem: () => null } };
    const probe = `    w.__possessionTest = function (event, positions, bp, lane) {
        playerMeshes = [
            { pid: 1112, name: 'Enrico Pinto', zone: 32 },
            { pid: 390, name: 'Giulio Martini', zone: 28 },
            { pid: 1271, name: 'Simone Iannone', zone: 36 }
        ].map(function (p) {
            var f = staticFrameOf({ side: 'away', zone: p.zone });
            return { pid: p.pid, side: 'away', gk: false, line: f.line,
                baseDepth: f.x, baseWidth: f.y, localDepth: f.localDepth,
                mesh: { visible: true, userData: { fullName: p.name } } };
        });
        ballMesh = { userData: {} }; camRot = 0; active = true;
        startLoop = function () {};
        onTick(bp, lane, 'away', positions, event);
        return { ball: ballMesh.userData, players: playerMeshes, carrierId: carrier ? carrier.pid : 0 };
    };\n`;
    vm.runInNewContext(source.replace('    w.GMPitch3D = {', probe + '    w.GMPitch3D = {'), {
        window, document: { readyState: 'loading', addEventListener() {} }
    });
    const result = window.__possessionTest(event, positions, bp, lane);
    return { ball: { ...result.ball }, players: result.players, carrierId: result.carrierId };
}

for (const type of ['midfield_duel', 'possession_control']) {
    test(`${type}: replay ball follows the identified actor, not the nearest teammate`, () => {
        const result = targets({ type, team_side: 'away', player_id: 1271 });
        const actor = result.players.find(player => player.pid === 1271);
        assert.equal(result.ball.tX, actor.tX);
        assert.equal(result.ball.tZ, actor.tZ + 2.6);
        assert.equal(result.carrierId, actor.pid);
    });
}

test('possession exactly at midfield is not confused with a centre restart', () => {
    const result = targets({ type: 'possession_control', team_side: 'away', player_id: 1271 }, null, 50);
    assert.equal(result.ball.tX, result.players[2].tX);
    assert.equal(result.ball.tZ, result.players[2].tZ + 2.6);
});

test('unknown IDs, mismatched teams and non-possession actors keep spatial fallback', () => {
    const baseline = targets(null).ball;
    for (const event of [
        { type: 'possession_control', team_side: 'away', player_id: 999 },
        { type: 'possession_control', team_side: 'home', player_id: 1271 },
        { type: 'goal', team_side: 'away', player_id: 1271 }
    ]) {
        assert.deepEqual(targets(event).ball, baseline);
    }
});

test('unambiguous legacy full name can identify the possessor without guessing from prose', () => {
    const result = targets({ type: 'midfield_duel', team_side: 'away', player_name: 'Simone Iannone' });
    assert.equal(result.ball.tX, result.players[2].tX);
    assert.equal(result.ball.tZ, result.players[2].tZ + 2.6);
});

test('authoritative live ball coordinates take precedence over event actor', () => {
    const positions = { players: [{ id: 1271, side: 'away', x: 0.6, y: 0.8 }], ball_x: 0.4, ball_y: 0.5 };
    const event = { type: 'possession_control', team_side: 'away', player_id: 1271 };
    assert.deepEqual(targets(event, positions).ball, targets(null, positions).ball);
    const result = targets(event, positions);
    assert.notEqual(result.ball.tX, result.players[2].tX);
});

test('geometric fallback uses the same carrier for the ball and gold marker', () => {
    const result = targets(null);
    const selected = result.players.find(p => p.pid === result.carrierId);
    assert.ok(selected);
    assert.equal(result.ball.tX, selected.tX);
    assert.ok(Math.abs(result.ball.tZ - selected.tZ - 2.6) < 1e-9);
});

test('neutral events clear the carrier rather than highlighting a random player', () => {
    for (const type of ['kickoff', 'goal_restart', 'half_time', 'substitution', 'penalty_shootout_taker', 'full_time']) {
        assert.equal(targets({ type, team_side: 'away', player_id: 1271 }).carrierId, 0);
    }
    assert.equal(targets(null, null, 50, 'c').carrierId, 0);
    assert.equal(targets(null, null, 100).carrierId, 0);
    for (const phase of ['not_started', 'half_time', 'extra_time_wait', 'shootout', 'finished']) {
        assert.equal(targets({ phase }).carrierId, 0);
    }
});

test('live marker follows authoritative ball geometry, not an unrelated event actor', () => {
    const positions = {
        players: [{ id: 1112, side: 'away', x: 0.6, y: 0.8 }, { id: 1271, side: 'away', x: 0.7, y: 0.2 }],
        ball_x: 0.6, ball_y: 0.2
    };
    assert.equal(targets({ type: 'midfield_duel', team_side: 'away', player_id: 1271 }, positions).carrierId, 1112);
    assert.equal(targets(null, { ...positions, centre_restart: true }).carrierId, 0);
    assert.equal(targets(null, { ...positions, ball_x: 0.2, ball_y: 0.1 }).carrierId, 0);
});
