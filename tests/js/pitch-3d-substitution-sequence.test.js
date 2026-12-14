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
        matchMedia: () => ({ matches: reduced }), setTimeout() {}, GMCombiPitch: { lineups: () => ({}) } };
    const hook = `    w.__subs = {
        init: function () {
            active = true; startLoop = function () {};
            scene = { add: function () {}, remove: function () {} };
            ballMesh = { position: { x: 2, y: BALL_RADIUS, z: 3 }, userData: {} };
            makePlayer = function (pl) { return { visible: true, children: [], traverse: function () {}, rotation: { y: 0 }, userData: { pid: pl.pid },
                position: { x: 0, z: 0, set: function (x,y,z) { this.x=x; this.z=z; } } }; };
            playerMeshes = ['home','away'].map(function (side,index) {
                var frame = staticFrameOf({ side: side, zone: 38, gk: false });
                var mesh = makePlayer({pid:index+1}); mesh.position.set(index?8:-8,0,index?-12:12);
                return { pid:index+1, side:side, mesh:mesh, line:frame.line, gk:false, baseDepth:frame.x,
                    baseWidth:frame.y, localDepth:frame.localDepth, tX:mesh.position.x,tZ:mesh.position.z };
            });
        }, step: advanceSubstitution, path: substitutionPath,
        state: function () { return { waiting:subWaiting,queue:subQueue,current:subActive,players:playerMeshes,ball:ballMesh,edge:FIELD_X }; }
    };\n`;
    vm.runInNewContext(source.replace('    w.GMPitch3D = {', hook + '    w.GMPitch3D = {'), {
        window, Date: { now: () => now }, document: { readyState: 'loading', addEventListener() {}, getElementById: () => null }
    });
    window.__subs.init();
    return { api: window.GMPitch3D, h: window.__subs, time: t => { now = t; } };
}
function pair(side, out, id, index = 0) {
    return { type: 'substitution', sequence_version: 1, batch_id: 77, pair_index: index, team_side: side,
        out, in: id, sub_in: { player_id: id, name: `Reserve ${id}`, number: 9, position: 'MF' } };
}

test('outgoing crosses the touchline before incoming starts, with eased separate paths', () => {
    const { h } = load();
    const from = { x: -8, z: 12 }, waiting = { x: 30, z: 4 }, target = from, exit = { x: 29, z: 4 };
    for (const t of [0, .1, .25, .49, .5]) {
        const p = h.path(from, waiting, target, exit, t);
        assert.equal(p.incoming.x, waiting.x); assert.equal(p.incoming.z, waiting.z);
    }
    const halfway = h.path(from, waiting, target, exit, .5);
    assert.equal(halfway.out.x, exit.x); assert.equal(halfway.outgoingVisible, false);
    const end = h.path(from, waiting, target, exit, 1);
    assert.equal(end.incoming.x, target.x); assert.equal(end.incoming.z, target.z); assert.equal(end.done, true);
});

test('all reserves wait outside; pairs run sequentially; state frames and ball stay frozen', () => {
    const { api, h } = load();
    const first = pair('home', 1, 11), second = pair('away', 2, 12, 1);
    api.onEvent({ type: 'substitution_batch_start', sequence_version: 1, pairs: [first, second] });
    assert.equal(Object.keys(h.state().waiting).length, 2);
    Object.values(h.state().waiting).forEach(p => assert.ok(p.mesh.position.x > h.state().edge));
    api.onEvent(first); api.onEvent(second); api.onEvent(first);
    assert.equal(h.state().queue.length, 2, 'duplicate cannot replay a pair');
    h.step(1000);
    const waitingPosition = h.state().waiting['77:11'].mesh.position.x;
    h.step(3000);
    assert.equal(h.state().waiting['77:11'].mesh.position.x, waitingPosition);
    api.onTick(100, 'r', 'away', null, { minute: 80 });
    assert.equal(h.state().ball.userData.tX, 2); assert.equal(h.state().ball.userData.tZ, 3);
    h.step(5500);
    assert.equal(h.state().players.some(p => p.pid === 1), false);
    assert.equal(h.state().players.some(p => p.pid === 11), true);
    assert.equal(h.state().players.some(p => p.pid === 2), true);
    h.step(5501); assert.equal(h.state().current.out.pid, 2);
    h.step(10001);
    assert.equal(api.isSubstituting(), false);
    assert.equal(h.state().players.length, 2);
});

test('pause freezes active movement and reset clears staging and duplicate history', () => {
    const { api, h, time } = load();
    const event = pair('home', 1, 11);
    api.onEvent(event); h.step(1000); h.step(1500);
    const position = h.state().current.out.mesh.position.x;
    time(1500); api.setPlaybackPaused(true); h.step(3500);
    assert.equal(h.state().current.out.mesh.position.x, position);
    time(3500); api.setPlaybackPaused(false); h.step(3500);
    assert.equal(h.state().current.out.mesh.position.x, position);
    api.reset();
    assert.equal(api.isSubstituting(), false);
    assert.equal(Object.keys(h.state().waiting).length, 0);
    api.onEvent(event); assert.equal(h.state().queue.length, 1);
});

test('reduced motion and historical substitutions do not stage extra meshes', () => {
    const { api, h } = load(true);
    api.onEvent(pair('home', 1, 11));
    assert.equal(api.isSubstituting(), false);
    assert.equal(Object.keys(h.state().waiting).length, 0);
    const ordinary = load(); ordinary.api.onEvent({ type: 'substitution', team_side: 'home', player_id: 11 });
    assert.equal(ordinary.api.isSubstituting(), false);
});

test('cancelled staged pair is removed without blocking subsequent ticks', () => {
    const { api, h } = load();
    const event = pair('home', 1, 11);
    api.onEvent({ type:'substitution_batch_start', sequence_version:1, pairs:[event] });
    api.onEvent(Object.assign({}, event, { type:'substitution_cancelled' }));
    assert.equal(api.isSubstituting(), false);
    assert.equal(h.state().players[0].pid, 1);
    api.onEvent(event);
    assert.equal(api.isSubstituting(), false, 'cancelled replay cannot resurrect staging');
});
