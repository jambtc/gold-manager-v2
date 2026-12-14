'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');

function load() {
    const window = { location: { search: '' }, localStorage: { getItem: () => null } };
    const hook = `    w.__flightTest = {
        init: function () {
            active = true; startLoop = function () {};
            ballMesh = { userData: {}, position: { x: 0, y: BALL_RADIUS, z: 0 } };
            playerMeshes = ['home', 'away'].map(function (side) {
                return { pid: side === 'home' ? 1 : 2, side: side, gk: true, mesh: { visible: true, rotation: {} },
                    baseDepth: side === 'home' ? 0.05 : 0.95, baseWidth: 0.5, localDepth: 0.05, line: 'gk' };
            });
        },
        tick: onTick, event: onEvent, reset: reset, sample: ballFlightAt,
        state: function () { return { flight: ballFlight, pending: pendingBallEvent,
            ball: ballMesh.userData, carrier: carrier, radius: BALL_RADIUS, fieldZ: FIELD_Z,
            netBack: FIELD_Z + GOAL_NET_DEPTH - NET_BACK_MARGIN, goalWidth: GOAL_HALF_WIDTH }; }
    };\n`;
    vm.runInNewContext(source.replace('    w.GMPitch3D = {', hook + '    w.GMPitch3D = {'), {
        window, document: { readyState: 'loading', addEventListener() {} }
    });
    window.__flightTest.init();
    return window.__flightTest;
}

for (const side of ['home', 'away']) {
    test(`${side}: miss crosses goal line beside the posts, mirrored by lane`, () => {
        for (const lane of ['l', 'c', 'r']) {
            const h = load();
            h.tick(side === 'home' ? 85 : 15, lane, side, null, { id: 1, type: 'near_miss' });
            const s = h.state();
            assert.ok(s.flight);
            assert.ok(Math.abs(s.flight.to.z) > s.fieldZ + s.radius);
            assert.ok(Math.abs(s.flight.to.x) > s.goalWidth + s.radius);
            assert.equal(Math.sign(s.flight.to.z), side === 'home' ? -1 : 1);
            assert.equal(Math.sign(s.flight.to.x), (lane === 'l' ? -1 : 1) * (side === 'home' ? 1 : -1));
            assert.equal(s.carrier, null);
            const end = h.sample(s.flight, s.flight.duration);
            assert.equal(end.y, s.radius);
            assert.equal(end.z, s.flight.to.z);
        }
    });

    test(`${side}: save reaches keeper then reverses with diminishing bounces`, () => {
        const h = load();
        h.tick(side === 'home' ? 88 : 12, 'l', side, null, { id: 2, type: 'gk_save' });
        const s = h.state(), f = s.flight;
        const contact = h.sample(f, f.duration * .55);
        assert.ok(Math.abs(contact.z - f.contact.z) < 1e-8);
        assert.equal(contact.y, s.radius);
        assert.ok(Math.abs(f.to.z) < Math.abs(f.contact.z));
        assert.ok(h.sample(f, f.duration * .6625).y > h.sample(f, f.duration * .8875).y);
        assert.equal(h.sample(f, f.duration).y, s.radius);
    });

    test(`${side}: goals remain inside the net even after camera offset`, () => {
        const h = load();
        h.tick(side === 'home' ? 100 : 0, 'c', side, null, { type: 'goal' });
        assert.equal(h.state().flight, null);
        assert.ok(Math.abs(h.state().ball.tZ) <= h.state().netBack);
    });
}

test('live shot works with either event/state delivery order; duplicate does not restart', () => {
    for (const eventFirst of [true, false]) {
        const h = load(), event = { id: 7, minute: 12, type: 'near_miss', team_side: 'home' };
        const tick = () => h.tick(85, 'r', 'home', null, { minute: 12, phase: 'first_half' });
        if (eventFirst) { h.event(event); tick(); } else { tick(); h.event(event); }
        const initial = h.state().flight;
        assert.ok(initial);
        tick(); h.event(event);
        assert.equal(h.state().flight, initial);
        assert.equal(h.state().ball.tZ, initial.to.z);
    }
});

test('a new live shot queued before the next state survives interruption of the old flight', () => {
    const h = load();
    h.tick(85, 'l', 'home', null, { id: 14, minute: 30, type: 'near_miss' });
    const old = h.state().flight;
    h.event({ id: 15, minute: 31, type: 'gk_save' });
    h.tick(88, 'r', 'home', null, { minute: 31, phase: 'first_half' });
    assert.ok(h.state().flight);
    assert.notEqual(h.state().flight, old);
    assert.equal(h.state().flight.event.id, 15);
    assert.ok(h.state().flight.contact);
});

test('authoritative frame moves players while the event animates the ball', () => {
    const h = load();
    const positions = { players: [{ id: 1, x: .05, y: .5, side: 'home' }], ball_x: .85, ball_y: .5 };
    h.tick(85, 'r', 'home', positions, { type: 'near_miss', id: 8 });
    assert.ok(h.state().flight);
    h.tick(50, 'c', 'home', { ...positions, centre_restart: true, ball_x: .5, ball_y: .5 }, { minute: 13 });
    assert.equal(h.state().flight, null);
    assert.equal(h.state().ball.tX, 0);
    assert.equal(h.state().ball.tZ, 0);
    h.tick(50, 'c', 'home', { ...positions, centre_restart: true, ball_x: .5, ball_y: .5 }, { type: 'near_miss', id: 99 });
    assert.equal(h.state().flight, null, 'centre restart takes precedence over inconsistent shot metadata');
});

test('live goal frames without event type also stay within net after camera offset', () => {
    const h = load();
    h.tick(0, 'c', 'away', { players: [{ id: 1, side: 'home', x: .05, y: .5 }], ball_x: 0, ball_y: .5 }, { minute: 19 });
    assert.ok(Math.abs(h.state().ball.tZ) <= h.state().netBack);
});

test('reset, next possession and neutral phases cancel flight; stale event cannot attach to next tick', () => {
    for (const type of ['goal_restart', 'possession_control', 'half_time', 'full_time']) {
        const h = load();
        h.tick(85, 'r', 'home', null, { id: 9, type: 'near_miss' });
        h.tick(50, 'c', 'home', null, { type });
        assert.equal(h.state().flight, null);
    }
    const h = load();
    h.event({ id: 10, minute: 11, type: 'near_miss' });
    h.tick(85, 'l', 'home', null, { minute: 12 });
    assert.equal(h.state().pending, null);
    assert.equal(h.state().flight, null);
    h.tick(85, 'l', 'home', null, { id: 11, type: 'near_miss' });
    h.reset();
    assert.equal(h.state().flight, null);
    h.tick(85, 'l', 'home', null, { id: 11, type: 'near_miss' });
    assert.ok(h.state().flight, 'replaying after reset can animate the same event');
});

test('invalid side and non-shot events never start cosmetic flight', () => {
    const h = load();
    h.tick(85, 'l', 'invalid', null, { type: 'near_miss' });
    assert.equal(h.state().flight, null);
    h.tick(85, 'l', 'home', null, { type: 'attack_attempt' });
    assert.equal(h.state().flight, null);
});

test('fixture 13220: Primavera free-kick miss starts without a minute-9 spatial state', () => {
    const h = load();
    h.tick(74, 'r', 'home', null, { minute: 8 });
    h.event({ id: 471394, minute: 8, type: 'freekick', team_side: 'home', player_id: 2583 });
    const shot = { id: 471395, minute: 9, type: 'near_miss', team_side: 'home', player_id: 2583, origin: 'freekick' };
    h.event(shot);
    const flight = h.state().flight;
    assert.ok(flight);
    assert.ok(Math.abs(flight.to.z) > h.state().fieldZ);
    assert.equal(h.state().carrier, null);
    h.event(shot);
    assert.equal(h.state().flight, flight);
});

test('event-only shots use their own attacking side and reject older clock events', () => {
    const h = load();
    h.tick(74, 'l', 'home', null, { minute: 8 });
    h.event({ id: 100, minute: 9, type: 'near_miss', team_side: 'away' });
    assert.ok(h.state().flight.to.z > 0);
    h.tick(60, 'c', 'away', null, { minute: 45, added_minute: 2 });
    h.event({ id: 101, minute: 45, added_minute: 1, type: 'near_miss', team_side: 'home' });
    assert.equal(h.state().flight, null);
});

test('set-piece result owns direction even when previous state has same minute and opposite side', () => {
    for (const origin of ['penalty', 'freekick']) {
        const h = load();
        h.tick(74, 'l', 'home', null, { minute: 9 });
        h.event({ id: 105, minute: 9, type: 'goal', team_side: 'away', origin });
        assert.ok(h.state().flight.to.z > 0);
        assert.ok(Math.abs(h.state().flight.to.z) <= h.state().netBack);
    }
});

for (const side of ['home', 'away']) {
    for (const type of ['penalty_miss', 'gk_save', 'goal']) {
        test(`${side}: penalty ${type} animates without spatial state`, () => {
            const h = load();
            h.event({ id: 200, minute: 9, type, team_side: side, origin: 'penalty' });
            const s = h.state();
            assert.ok(s.flight);
            assert.equal(Math.sign(s.flight.to.z), side === 'home' ? -1 : 1);
            if (type === 'penalty_miss') assert.ok(Math.abs(s.flight.to.x) > s.goalWidth);
            if (type === 'gk_save') assert.ok(s.flight.contact);
            if (type === 'goal') assert.ok(Math.abs(s.flight.to.z) <= s.netBack);
        });
    }
}

test('stoppage-time shots do not bind to a different added minute', () => {
    const h = load();
    h.tick(85, 'l', 'home', null, { minute: 45, added_minute: 2 });
    h.event({ id: 12, type: 'near_miss', minute: 45, added_minute: 1 });
    assert.equal(h.state().flight, null);
    h.tick(85, 'l', 'home', null, { minute: 45, added_minute: 2 });
    assert.equal(h.state().flight, null);
    h.event({ id: 13, type: 'near_miss', minute: 45, added_minute: 2 });
    assert.ok(h.state().flight);
    h.tick(60, 'c', 'home', null, { minute: 45, added_minute: 3 });
    assert.equal(h.state().flight, null, 'next live clock interrupts previous shot');
});
