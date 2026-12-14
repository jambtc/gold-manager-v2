'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const rendererSource = read('web/bundles/fixture/pitch-3d.js');

function common() {
    const initial = {
        home: { team_name: '<script>Home</script>', players: [{ player_id: 1, zone: 59, name: '<img src=x>', number: 3, position: 'DF' }] },
        away: { team_name: 'Away', players: [{ player_id: 2, zone: 1, name: 'Away forward', number: 9, position: 'FW' }] }
    };
    const lists = { 'pitch-home-players': { appendChild() {} }, 'pitch-away-players': { appendChild() {} } };
    const calls = [];
    const window = { GMPitch3D: {
        onLineups: () => calls.push('lineups'), onTick: (...args) => calls.push(args), reset: () => calls.push('reset')
    } };
    const document = {
        getElementById: id => id === 'match-pitch' ? { getAttribute: () => JSON.stringify(initial) } : lists[id] || null,
        createElement: () => ({ textContent: '' })
    };
    vm.runInNewContext(read('web/bundles/fixture/live-replay-common.js'), { window, document });
    return { window, calls };
}

test('match markup and scripts contain no 2D field or DOM-based player data', () => {
    for (const file of ['views/fixture/_pitch_grid_combined.php', 'web/bundles/fixture/live-replay-common.js', 'web/bundles/fixture/pitch-3d.js', 'web/bundles/fixture/replay.js']) {
        assert.doesNotMatch(read(file), /pitch-2d-wrap|pitch-grid-combined|pitch-3d-toggle|combi-player|combi-ball/);
    }
    assert.match(read('views/fixture/_pitch_grid_combined.php'), /Html::encode\(Json::htmlEncode\(\$teams\)\)/);
});

test('2D partial and global field styles are gone; roster selection remains', () => {
    assert.equal(fs.existsSync(path.join(root, 'views/fixture/_pitch_grid_static.php')), false);
    const css = read('web/css/site.css');
    assert.doesNotMatch(css, /\.pitch-container|\.pitch-zone|\.pitch-grid|\.pitch-gk-row|\.pitch-center-circle/);
    assert.match(css, /\.gm-bench-player\.selected/);
    assert.match(css, /#list-drop-zone \[draggable\]/);
});

test('substitution uses player identity and preserves zone; reset restores kickoff XI', () => {
    const { window, calls } = common();
    window.GMCombiPitch.applySubstitution('home', 1, { player_id: 3, zone: 1, name: 'New', number: 4 });
    assert.equal(window.GMCombiPitch.lineups().home.players[0].player_id, 3);
    assert.equal(window.GMCombiPitch.lineups().home.players[0].zone, 59);
    window.GMCombiPitch.applySubstitution('invalid', 3, { player_id: 4 });
    window.GMCombiPitch.applySubstitution('home', 99, { player_id: 4 });
    assert.equal(window.GMCombiPitch.lineups().home.players[0].player_id, 3);
    window.GMCombiPitch.reset();
    assert.equal(window.GMCombiPitch.lineups().home.players[0].player_id, 1);
    assert.equal(calls.at(-1), 'reset');
    window.GMCombiPitch.moveBall(120, 'r', 'away', { players: [] });
    assert.equal(calls.at(-1)[0], 100);
});

test('3D adapter keeps identities and point-mirrors away display zones', () => {
    const { window } = common();
    window.location = { search: '' }; window.localStorage = { getItem: () => null };
    const source = rendererSource.replace('    w.GMPitch3D = {', '    w.__readPlayers = readPlayers;\n    w.GMPitch3D = {');
    vm.runInNewContext(source, { window, document: { readyState: 'loading', addEventListener() {} } });
    const players = window.__readPlayers();
    assert.equal(players[0].pid, 1); assert.equal(players[0].zone, 59);
    assert.equal(players[1].pid, 2); assert.equal(players[1].zone, 63);
    assert.equal(players[1].name, 'A. forward');
});

test('a sent-off player (red_carded) is excluded from the pitch like a subbed-off one, not from the lineup list', () => {
    const initial = {
        home: { team_name: 'Home', players: [
            { player_id: 1, zone: 59, name: 'Still On', number: 3, position: 'DF' },
            { player_id: 5, zone: 10, name: 'Sent Off', number: 6, position: 'MF', red_carded: true }
        ] },
        away: { team_name: 'Away', players: [{ player_id: 2, zone: 1, name: 'Away forward', number: 9, position: 'FW' }] }
    };
    const lists = { 'pitch-home-players': { appendChild() {} }, 'pitch-away-players': { appendChild() {} } };
    const window = { GMPitch3D: { onLineups() {} } };
    const document = {
        getElementById: id => id === 'match-pitch' ? { getAttribute: () => JSON.stringify(initial) } : lists[id] || null,
        createElement: () => ({ textContent: '' })
    };
    vm.runInNewContext(read('web/bundles/fixture/live-replay-common.js'), { window, document });
    // The lineup/roster side keeps both players — a sent-off player is not removed from the data.
    assert.equal(window.GMCombiPitch.lineups().home.players.length, 2);

    window.location = { search: '' }; window.localStorage = { getItem: () => null };
    const source = rendererSource.replace('    w.GMPitch3D = {', '    w.__readPlayers = readPlayers;\n    w.GMPitch3D = {');
    vm.runInNewContext(source, { window, document: { readyState: 'loading', addEventListener() {} } });
    const onPitch = window.__readPlayers();
    // Only the pitch renderer excludes them, same treatment as subbed_off.
    assert.equal(onPitch.length, 2);
    assert.ok(onPitch.every(p => p.pid !== 5));
});

test('reused incoming mesh waits for first frame; replay reset finalizes jersey and rotation', () => {
    assert.doesNotMatch(rendererSource, /pendingFrame: !reused/);
    assert.match(rendererSource, /pendingFrame: !!pl.pid && hadLineup/);
    const window = { location: { search: '' }, localStorage: { getItem: () => null } };
    const probe = `    w.__resetTest = function () {
        var painted = null;
        paintPlayer = function (mesh, player) { painted = player.pid; };
        playerMeshes = [{ mesh: { visible: false, rotation: { y: 3 } },
            pendingFrame: true, spin: { morphTo: { pid: 7 } } }];
        reset();
        return { painted: painted, player: playerMeshes[0] };
    };\n`;
    vm.runInNewContext(rendererSource.replace('    w.GMPitch3D = {', probe + '    w.GMPitch3D = {'), {
        window, document: { readyState: 'loading', addEventListener() {} }
    });
    const result = window.__resetTest();
    assert.equal(result.painted, 7);
    assert.equal(result.player.spin, null);
    assert.equal(result.player.mesh.rotation.y, 0);
    assert.equal(result.player.mesh.visible, true);
});

for (const failure of ['webgl', 'cdn', 'renderer']) {
    test(`${failure} failure opens textual lineups without blocking tick forwarding`, () => {
        const elements = { 'pitch-3d-canvas': {}, 'pitch-3d-wrap': { hidden: true },
            'pitch-3d-unavailable': { hidden: true }, 'pitch-lineups': { open: false, hidden: true }, 'pitch-3d-dev': {} };
        const window = { location: { search: '' }, localStorage: { getItem: () => null }, addEventListener() {} };
        if (failure !== 'webgl') { window.WebGLRenderingContext = function () {}; }
        if (failure === 'renderer') { window.THREE = {}; }
        const document = { readyState: 'loading', addEventListener() {},
            getElementById: id => elements[id],
            createElement: tag => tag === 'canvas' ? { getContext: () => ({}) } : {},
            head: { appendChild: script => script.onerror() } };
        vm.runInNewContext(rendererSource, { window, document });
        window.GMPitch3D.activate();
        assert.equal(window.GMPitch3D.isActive(), false);
        assert.equal(elements['pitch-3d-wrap'].hidden, true);
        assert.equal(elements['pitch-3d-unavailable'].hidden, false);
        assert.equal(elements['pitch-lineups'].open, true);
        assert.equal(elements['pitch-lineups'].hidden, false);
        assert.doesNotThrow(() => window.GMPitch3D.onTick(50, 'c', 'home'));
    });
}
