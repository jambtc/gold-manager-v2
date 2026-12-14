'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');

function load() {
    const teams = { home: { tactic: 'balanced' }, away: { tactic: 'balanced' } };
    const window = { location: { search: '' }, localStorage: { getItem: () => null },
        GMCombiPitch: { lineups: () => teams, setTactic: (side, style) => { teams[side].tactic = style; } } };
    const hook = `    w.__movementTest = {
        init: function () {
            active = true; startLoop = function () {};
            ballMesh = { userData: {}, position: { x: 0, y: BALL_RADIUS, z: 0 } };
            playerMeshes = [];
            ['home', 'away'].forEach(function (side) {
                [64, 60, 44, 32, 24, 4, 11].forEach(function (zone, index) {
                    var f = staticFrameOf({ side: side, zone: side === 'home' || zone === 64 ? zone : 64 - zone, gk: zone === 64 });
                    playerMeshes.push({ pid: playerMeshes.length + 1, side: side, gk: zone === 64, line: f.line,
                        baseDepth: f.x, baseWidth: f.y, localDepth: f.localDepth, mesh: { visible: true } });
                });
            });
        }, tick: onTick, style: setStyle, event: onEvent, lineups: onLineups, factor: compactness,
        state: function () { return { players: playerMeshes, ball: ballMesh.userData, carrier: carrier, styles: matchStyles }; }
    };\n`;
    vm.runInNewContext(source.replace('    w.GMPitch3D = {', hook + '    w.GMPitch3D = {'), {
        window, document: { readyState: 'loading', addEventListener() {}, getElementById: () => null }
    });
    window.__movementTest.init();
    return window.__movementTest;
}

function snapshot(h) {
    return h.state().players.map(p => ({ id: p.pid, side: p.side, line: p.line,
        x: .5 - p.tZ / 94, width: p.tX, z: p.tZ }));
}

test('interval ignores stale live frames and kickoff restores own-half shape', () => {
    const h = load();
    h.tick(90, 'r', 'home', null, { minute: 45, type: 'attack_attempt' });
    h.event({ type: 'half_time', minute: 45 });
    const interval = snapshot(h);
    interval.forEach(p => assert.ok(p.side === 'home' ? p.z > 0 : p.z < 0));
    assert.equal(h.state().ball.tX, 0);
    assert.equal(h.state().ball.tZ, 0);
    assert.equal(h.state().carrier, null);
    h.tick(90, 'r', 'home', { ball_x: .9, ball_y: .8 }, { phase: 'half_time' });
    assert.deepEqual(snapshot(h), interval);
    h.tick(50, 'c', '', null, { type: 'second_half_start' });
    assert.deepEqual(snapshot(h), interval);
    for (const type of ['pre_match', 'kickoff', 'goal_restart']) {
        h.tick(80, 'r', 'away', null, { type });
        assert.deepEqual(snapshot(h), interval);
        assert.equal(h.state().ball.tZ, 0);
    }
    h.tick(60, 'c', 'home', null, { minute: 46, type: 'possession_control', player_id: 4, team_side: 'home' });
    assert.notDeepEqual(snapshot(h), interval);
});

test('kickoff and goal restart bring the central midfielder of the taking side to the ball', () => {
    for (const side of ['home', 'away']) for (const type of ['kickoff', 'goal_restart', 'second_half_start']) {
        const h = load();
        h.tick(90, 'l', side, null, { type, team_side: side });
        const candidates = h.state().players.filter(p => p.side === side && p.line === 'midfield');
        const takers = candidates.filter(p => p.tX === 0 && p.tZ === (side === 'home' ? 1.2 : -1.2));
        assert.equal(takers.length, 1);
        const shape = snapshot(h);
        h.tick(90, 'l', side, null, { type, team_side: side });
        assert.deepEqual(snapshot(h), shape);
        assert.equal(h.state().ball.tZ, 0);
        assert.equal(h.state().carrier, null);
        h.state().players.forEach(p => assert.ok(p.side === 'home' ? p.tZ > 0 : p.tZ < 0));
    }
});

test('style has seven continuous factors and safe balanced fallback', () => {
    const h = load();
    const styles = ['ultra_defensive', 'very_defensive', 'defensive', 'balanced', 'offensive', 'very_offensive', 'ultra_offensive'];
    const factors = styles.map(s => h.factor(s));
    assert.equal(factors[3], 1);
    for (let i = 1; i < factors.length; i++) assert.ok(factors[i] > factors[i - 1]);
    assert.equal(h.factor('unknown'), 1);
});

for (const side of ['home', 'away']) {
    test(`${side}: defensive shape shortens, offensive stretches; goalkeeper does not move`, () => {
        const h = load();
        h.tick(50, 'c', '', null, { minute: 0, type: 'kickoff' });
        const initialGK = snapshot(h).find(p => p.side === side && p.line === 'gk');
        const spans = [];
        for (const style of ['ultra_defensive', 'balanced', 'ultra_offensive']) {
            h.style(side, style);
            const players = snapshot(h).filter(p => p.side === side && p.line !== 'gk');
            spans.push(Math.max(...players.map(p => p.x)) - Math.min(...players.map(p => p.x)));
            assert.deepEqual(snapshot(h).find(p => p.side === side && p.line === 'gk'), initialGK);
        }
        assert.ok(spans[0] < spans[1] && spans[1] < spans[2], spans.join(','));
    });

    test(`${side}: possession players move individually between ticks; defending block stays unchanged`, () => {
        const h = load();
        h.tick(side === 'home' ? 60 : 40, 'c', side, null, { minute: 20 });
        const first = snapshot(h);
        h.tick(side === 'home' ? 60 : 40, 'c', side, null, { minute: 21 });
        const second = snapshot(h);
        const shifts = second.filter(p => p.side === side && p.line !== 'gk')
            .map(p => Math.round((p.width - first.find(q => q.id === p.id).width) * 1000));
        assert.ok(new Set(shifts).size > 2);
        assert.deepEqual(second.filter(p => p.side !== side && p.line !== 'attack'),
            first.filter(p => p.side !== side && p.line !== 'attack'));
        assert.deepEqual(second.filter(p => p.side !== side).map(p => p.width),
            first.filter(p => p.side !== side).map(p => p.width), 'defending forwards only follow mandatory depth limits');
        h.tick(side === 'home' ? 60 : 40, 'c', side, null, { minute: 21 });
        assert.deepEqual(snapshot(h), second, 'same tick remains deterministic');
    });
}

test('all styles and possession extremes respect department bands and opposing lines', () => {
    for (const side of ['home', 'away']) for (const style of ['ultra_defensive', 'balanced', 'ultra_offensive']) {
        const h = load(); h.style('home', style); h.style('away', style);
        for (const bp of [0, 50, 100]) {
            h.tick(bp, 'l', side, null, { minute: 25 });
            const players = snapshot(h);
            for (const p of players) {
                const local = p.side === 'home' ? p.x : 1 - p.x;
                const bounds = { gk: [.08, .13], defense: [.1, .3], midfield: [.3, .6], attack: [.6, .8] }[p.line];
                assert.ok(local >= bounds[0] - 1e-9 && local <= bounds[1] + 1e-9);
            }
            const line = (team, dept) => players.filter(p => p.side === team && p.line === dept).map(p => p.x);
            assert.ok(Math.max(...line('home', 'midfield')) < Math.min(...line('away', 'midfield')));
            assert.ok(Math.max(...line('home', 'attack')) < Math.min(...line('away', 'defense')));
            assert.ok(Math.min(...line('away', 'attack')) > Math.max(...line('home', 'defense')));
        }
    }
});

test('neutral phases do not oscillate and invalid styles do not alter state', () => {
    const h = load();
    h.tick(50, 'c', 'home', null, { minute: 45, phase: 'half_time' });
    const first = snapshot(h);
    h.tick(50, 'c', 'home', null, { minute: 45, added_minute: 1, phase: 'half_time' });
    assert.deepEqual(snapshot(h), first);
    h.style('home', 'invalid'); h.style('invalid', 'offensive');
    assert.equal(h.state().styles.home, 'balanced');
});

test('tactic events apply to either side and style survives lineup refresh/substitution', () => {
    const h = load();
    h.tick(60, 'c', 'home', null, { minute: 10 });
    h.event({ type: 'tactic_change', team_side: 'away', tactic: 'ultra_defensive' });
    h.lineups();
    assert.equal(h.state().styles.away, 'ultra_defensive');
});

test('real frame is not mutated; carrier and ball receive the same visual displacement', () => {
    const h = load(); h.style('home', 'ultra_offensive');
    const positions = { players: [{ id: 4, side: 'home', x: .45, y: .5 }, { id: 11, side: 'away', x: .65, y: .5 }],
        ball_x: .45, ball_y: .5 };
    const frozen = JSON.stringify(positions);
    h.tick(60, 'c', 'home', positions, { minute: 14 });
    assert.equal(JSON.stringify(positions), frozen);
    const s = h.state(); assert.equal(s.carrier.pid, 4);
    assert.ok(Math.abs(s.ball.tX - s.carrier.tX) < 1e-9);
    assert.ok(Math.abs(s.ball.tZ - s.carrier.tZ - 2.6) < 1e-9);
});
