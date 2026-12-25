'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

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
    for (const file of ['views/fixture/_pitch_grid_combined.php', 'web/bundles/fixture/live-replay-common.js', 'web/bundles/match-3d/match-3d.js', 'web/bundles/fixture/replay.js']) {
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

test('a sent-off player (red_carded) stays in the lineup data', () => {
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
    // The lineup/roster side keeps both players: a sent-off player is not removed from the data
    // (the live scene drops him when the engine stops streaming his position).
    assert.equal(window.GMCombiPitch.lineups().home.players.length, 2);
});
