'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/live-replay-common.js'), 'utf8');
const sandbox = { window: {}, document: { getElementById: () => null } };
vm.runInNewContext(source, sandbox);
const clock = sandbox.window.GMMatchClock;

test('clock formats historic and stoppage minutes', () => {
    assert.equal(clock.format(45), '45');
    assert.equal(clock.format(45, 2), '45+2');
    assert.equal(clock.format(120, 3), '120+3');
});

test('replay keeps added time separate from next period', () => {
    const events = [
        { minute: 45, added_minute: 1 }, { minute: 45, added_minute: 2 },
        { minute: 46 }, { minute: 90, added_minute: 3 },
        { minute: 91 }, { minute: 105, added_minute: 1 },
        { minute: 106 }, { minute: 120, added_minute: 2 }
    ];
    const timeline = clock.timeline(events);
    assert.deepEqual(events.map(event => timeline.at(event)), [46, 47, 48, 95, 96, 111, 112, 128]);
    assert.equal(clock.format(timeline.display(47).minute, timeline.display(47).added), '45+2');
    assert.equal(clock.format(timeline.display(48).minute, timeline.display(48).added), '46');
    assert.equal(clock.format(timeline.display(128).minute, timeline.display(128).added), '120+2');
});

test('legacy replay timeline is unchanged', () => {
    const timeline = clock.timeline([{ minute: 45 }, { minute: 90 }]);
    assert.equal(timeline.at({ minute: 46 }), 46);
    assert.equal(timeline.at({ minute: 90 }), 90);
});

test('live clock never regresses on delayed events and resets at next base minute', () => {
    const live = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/live.js'), 'utf8');
    const start = live.indexOf('    function updateClock(');
    const end = live.indexOf('\n    function ', start + 10);
    const minuteElement = { textContent: '' };
    const context = {
        currentMin: 45, currentAdded: 1, activePhase: 'first_half',
        window: sandbox.window,
        document: { getElementById: id => id === 'match-minute' ? minuteElement : null }
    };
    vm.runInNewContext(live.slice(start, end), context);
    context.updateClock(45, 3);
    assert.equal(minuteElement.textContent, '45+3');
    context.updateClock(45, 1);
    assert.equal(minuteElement.textContent, '45+3');
    context.updateClock(44, 0);
    assert.equal(minuteElement.textContent, '45+3');
    context.updateClock(46, 0);
    assert.equal(minuteElement.textContent, '46');
});

test('3D centre restart never snaps ball to nearest player or nudges it off the spot', () => {
    const pitch = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');
    const hook = '    w.GMPitch3D = {';
    const probe = `    w.__restartPosition = function (side) {
        ballMesh = { userData: {} };
        playerMeshes = [{ side: side, gk: false, localDepth: 0.5, baseDepth: 0.5,
            baseWidth: 0.3, line: 'midfield', mesh: { visible: true } }];
        computeTargets(50, 'c', side);
        return { x: ballMesh.userData.tX, z: ballMesh.userData.tZ };
    };\n`;
    const window = { location: { search: '' }, localStorage: { getItem: () => null } };
    vm.runInNewContext(pitch.replace(hook, probe + hook), {
        window, document: { readyState: 'loading', addEventListener() {} }
    });
    for (const side of ['home', 'away']) {
        const position = window.__restartPosition(side);
        assert.equal(position.x, 0);
        assert.equal(position.z, 0);
    }
});
