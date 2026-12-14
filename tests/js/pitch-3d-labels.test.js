'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');

function renderer() {
    const paints = [];
    class Sprite {
        constructor(material) { this.material = material; this.scale = { set() {} }; this.center = { set() {} }; }
    }
    const window = { location: { search: '' }, localStorage: { getItem: () => null }, THREE: {
        Sprite, CanvasTexture: class { dispose() {} },
        SpriteMaterial: class { constructor(options) { Object.assign(this, options); } dispose() {} }
    } };
    const document = { readyState: 'loading', addEventListener() {}, createElement: () => ({ getContext: () => ({
        font: '', fillStyle: '', measureText: text => ({ width: text.length * 10 }), beginPath() {},
        roundRect(...args) { paints.push({ type: 'rounded', args }); },
        fill() { paints.push({ type: 'background', color: this.fillStyle }); },
        fillText(text) { paints.push({ type: 'text', text, font: this.font, color: this.fillStyle }); }
    }) }) };
    const probe = `    w.__labels = { makeLabel: makeLabel, setPlayers: function (p) { playerMeshes = p; },
        highlighted: function () { return highlightedPid; } };\n`;
    vm.runInNewContext(source.replace('    w.GMPitch3D = {', probe + '    w.GMPitch3D = {'), { window, document });
    return { window, paints };
}

test('normal labels use 35 percent rounded background and medium-weight white text', () => {
    const { window, paints } = renderer();
    window.__labels.makeLabel('E. Luca', false);
    assert.ok(paints.some(p => p.type === 'rounded' && p.args.at(-1) === 6));
    assert.ok(paints.some(p => p.color === 'rgba(0,0,0,0.35)'));
    assert.ok(paints.some(p => p.type === 'text' && p.font.startsWith('500 ') && p.color === '#fff'));
    window.__labels.makeLabel('E. Luca', true);
    assert.ok(paints.some(p => p.color === 'rgba(0,0,0,0.68)'));
    assert.ok(paints.some(p => p.type === 'text' && p.font.startsWith('bold ')));
});

test('event emphasis uses identity or unique full name, never guesses from commentary', () => {
    const { window } = renderer();
    const player = (pid, side, name) => ({ pid, side, mesh: {
        visible: true, userData: { fullName: name, shortName: 'E. Luca', emphasized: false },
        children: [{}, window.__labels.makeLabel('E. Luca')],
        remove(child) { this.children.splice(this.children.indexOf(child), 1); },
        add(child) { this.children.push(child); }
    } });
    const players = [player(1, 'home', 'Eugenio Luca'), player(2, 'away', 'Eugenio Luca')];
    window.__labels.setPlayers(players);
    window.GMPitch3D.onEvent({ team_side: 'home', player_id: 1 });
    assert.equal(window.__labels.highlighted(), 1);
    assert.equal(players[0].mesh.userData.emphasized, true);
    assert.equal(players[1].mesh.userData.emphasized, false);
    window.GMPitch3D.onEvent({ team_side: 'away', player_name: 'Eugenio Luca' });
    assert.equal(window.__labels.highlighted(), 2);
    window.GMPitch3D.onEvent({ team_side: 'home', description: 'Eugenio Luca gestisce palla' });
    assert.equal(window.__labels.highlighted(), 0);
    players.push(player(3, 'home', 'Eugenio Luca'));
    window.GMPitch3D.onEvent({ team_side: 'home', player_name: 'Eugenio Luca' });
    assert.equal(window.__labels.highlighted(), 0);
    window.GMPitch3D.onEvent({ team_side: 'home', player_id: 3 });
    assert.equal(window.__labels.highlighted(), 3);
});
