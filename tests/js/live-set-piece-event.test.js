'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/live.js'), 'utf8');
const start = source.indexOf('    function normalizeStreamEvent(payload) {');
const end = source.indexOf('    function startEventStream()', start);
assert.ok(start > 0 && end > start);
const normalize = vm.runInNewContext('(' + source.slice(start, end).trim() + ')');

test('live set-piece metadata survives SSE normalization', () => {
    for (const origin of ['freekick', 'penalty', 'corner']) {
        const event = normalize({ type: 'event', event_type: 'goal', id: 42, minute: 79,
            team_side: 'home', player_id: 7, origin, is_penalty: origin === 'penalty',
            attack_side: 'home', attack_lane: 'r' });
        assert.equal(event.type, 'goal');
        assert.equal(event.origin, origin);
        assert.equal(event.is_penalty, origin === 'penalty');
        assert.equal(event.attack_side, 'home');
        assert.equal(event.attack_lane, 'r');
        assert.equal(event.player_id, 7);
    }
});

test('ordinary events retain neutral defaults and non-events stay rejected', () => {
    const event = normalize({ type: 'event', event_type: 'possession', minute: 5 });
    assert.equal(event.origin, null);
    assert.equal(event.is_penalty, false);
    assert.equal(event.attack_side, null);
    assert.equal(event.attack_lane, null);
    assert.equal(normalize({ type: 'state' }), null);
    assert.equal(normalize(null), null);
});
