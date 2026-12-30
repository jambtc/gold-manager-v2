'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

// SIP-0270 step 3: replayAttackLane()/moveReplayBall() read the spatial signal persisted by
// steps 1-2 (attack_lane/attack_lane_source/attack_side/ball_position) before falling back to
// the legacy detail.side / BALL_DEPTH heuristics, and never call Math.random() for a missing lane.
function loadReplayHooks(configOverrides) {
    const calls = [];
    const highlighted = [];
    const windowStub = {
        GM_REPLAY_CONFIG: Object.assign({ events: [], fixtureId: '1' }, configOverrides || {}),
        location: { search: '' },
        GMFixtureEventUi: null,
        GMPitch3D: { onEvent: event => highlighted.push(event) },
        GMCombiPitch: { moveBall: (...args) => { calls.push(args); } }
    };
    const elStub = { addEventListener() {}, querySelectorAll: () => [], classList: { add() {}, remove() {} } };
    const documentStub = {
        getElementById: () => null,
        querySelectorAll: () => [],
        addEventListener() {},
        createElement: () => elStub
    };
    const sandbox = { window: windowStub, document: documentStub, URLSearchParams, console, setTimeout, clearTimeout };

    const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.js'), 'utf8');
    const hook = '    function tick() {';
    assert.ok(source.includes(hook), 'hook point for test exposure not found — replay.js structure changed');
    const patched = source.replace(
        hook,
        '    window.__replayTestHooks = { replayAttackLane: replayAttackLane, moveReplayBall: moveReplayBall, tick: tick, showTypes: SHOW_TYPES };\n' + hook
    );
    vm.runInNewContext(patched, sandbox);
    return { hooks: windowStub.__replayTestHooks, calls, highlighted };
}

test('the replay commentary shows offsides and set-piece setups, as the live one does (#138)', () => {
    const { hooks } = loadReplayHooks();
    for (const type of ['setpiece_setup', 'offside', 'offside_trap_success', 'offside_trap_fail', 'freekick']) {
        assert.ok(hooks.showTypes.has(type), type + ' must reach the replay commentary');
    }
});

test('replayAttackLane prefers a persisted attack_lane paired with a valid attack_side', () => {
    const { hooks } = loadReplayHooks();
    const lane = hooks.replayAttackLane({ attack_lane: 'l', attack_side: 'home', side: 'R' });
    assert.equal(lane, 'l');
});

test('replayAttackLane ignores an attack_lane with no valid attack_side', () => {
    const { hooks } = loadReplayHooks();
    const lane = hooks.replayAttackLane({ attack_lane: 'l', attack_side: null, side: 'R' });
    assert.equal(lane, 'r', 'should fall back to legacy side, not trust an orphaned attack_lane');
});

test('replayAttackLane falls back to legacy detail.side, lowercased', () => {
    const { hooks } = loadReplayHooks();
    assert.equal(hooks.replayAttackLane({ side: 'C' }), 'c');
});

test('replayAttackLane defaults to centre, never randomizes, when nothing is recorded', () => {
    const { hooks } = loadReplayHooks();
    for (let i = 0; i < 20; i++) {
        assert.equal(hooks.replayAttackLane({}), 'c');
    }
});

test('moveReplayBall uses the persisted ball_position and attack_side when present', () => {
    const { hooks, calls } = loadReplayHooks();
    hooks.moveReplayBall({ type: 'goal', attack_side: 'away', attack_lane: 'r', ball_position: 12.5 });
    assert.equal(calls.length, 1);
    const [bp, lane, side] = calls[0];
    assert.equal(bp, 12.5);
    assert.equal(lane, 'r');
    assert.equal(side, 'away');
});

test('moveReplayBall falls back to BALL_DEPTH when ball_position is missing', () => {
    const { hooks, calls } = loadReplayHooks();
    hooks.moveReplayBall({ type: 'goal', team_side: 'home' });
    assert.equal(calls.length, 1);
    assert.equal(calls[0][0], 100, 'goal depth (1.0) for the home side should map to bp=100');
});

test('moveReplayBall does nothing for a non-ball event with no persisted position', () => {
    const { hooks, calls } = loadReplayHooks();
    hooks.moveReplayBall({ type: 'substitution', team_side: 'home' });
    assert.equal(calls.length, 0);
});

test('moveReplayBall is deterministic across repeated calls for the same event', () => {
    const { hooks, calls } = loadReplayHooks();
    const ev = { type: 'midfield_duel', team_side: 'away' };
    hooks.moveReplayBall(ev);
    hooks.moveReplayBall(ev);
    hooks.moveReplayBall(ev);
    assert.equal(calls.length, 3);
    assert.deepEqual(calls[0], calls[1]);
    assert.deepEqual(calls[1], calls[2]);
});

test('hidden possession events update emphasis and pass their identity to the renderer', () => {
    const event = { minute: 1, type: 'possession_control', team_side: 'away', player_id: 390 };
    const { hooks, calls, highlighted } = loadReplayHooks({ events: [event] });
    hooks.tick();
    assert.equal(highlighted.length, 1);
    assert.equal(highlighted[0], event);
    assert.equal(calls.length, 1);
    assert.equal(calls[0][3], null, 'no fabricated live frame');
    assert.equal(calls[0][4], event, 'renderer receives the same event identity');
});
