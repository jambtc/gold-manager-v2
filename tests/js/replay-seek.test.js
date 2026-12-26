'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.js'), 'utf8');

// SIP-0304 §3: jumping to a minute applies the events up to the cursor in silence.
function node(id) {
    return {
        id, disabled: false, hidden: false, textContent: '', innerHTML: '', className: '', style: {},
        firstChild: null, parentElement: null, listeners: {}, _children: {},
        addEventListener(type, fn) { this.listeners[type] = fn; },
        click() { if (!this.disabled && this.listeners.click) { this.listeners.click(); } },
        insertBefore() {}, appendChild() {}, remove() {}, getAttribute() { return null; },
        querySelector(selector) { return this._children[selector] || null; }
    };
}

function loadReplay(events) {
    const ids = ['btn-play', 'btn-pause', 'btn-reset', 'match-clock', 'stat-minute', 'event-log', 'match-phase',
        'home-score', 'away-score', 'stat-home-goals', 'stat-away-goals', 'match-progress-bar'];
    const elements = {};
    ids.forEach(id => { elements[id] = node(id); });
    elements['btn-pause'].disabled = true;
    elements['btn-play']._children.span = node('btn-play-span');
    const reveal = [node('final-result')];
    reveal[0].hidden = true;
    const timeouts = new Map();
    const intervals = new Map();
    let nextId = 1;
    const ticks = [];
    const windowStub = {
        GM_REPLAY_CONFIG: { fixtureId: '1', events, labels: {}, eventLabels: {} },
        location: { search: '' },
        GMReplayView: { onEvent() {}, reset() {}, onTick(now, max) { ticks.push([now, max]); } }
    };
    vm.runInNewContext(source, {
        window: windowStub,
        document: {
            body: node('body'),
            getElementById: id => elements[id] || null,
            querySelectorAll: selector => (selector === '[data-replay-reveal]' ? reveal : []),
            createElement: () => node('created')
        },
        URLSearchParams, console, Math, Date,
        requestAnimationFrame() {},
        setInterval(fn) { const id = nextId++; intervals.set(id, fn); return id; },
        clearInterval(id) { intervals.delete(id); },
        setTimeout(fn) { const id = nextId++; timeouts.set(id, fn); return id; },
        clearTimeout(id) { timeouts.delete(id); }
    });
    return { window: windowStub, elements, reveal, timeouts, intervals, ticks };
}

const EVENTS = [
    { minute: 3, added_minute: 0, type: 'goal', team_side: 'home', detail: '' },
    { minute: 40, added_minute: 0, type: 'goal', team_side: 'away', detail: '' },
    { minute: 90, added_minute: 0, type: 'full_time', team_side: 'home' }
];

test('seek forward updates score and clock without a goal celebration', () => {
    const r = loadReplay(EVENTS);
    r.window.seekReplay(20);
    assert.equal(String(r.elements['home-score'].textContent), '1');
    assert.equal(String(r.elements['away-score'].textContent), '0');
    assert.equal(r.elements['match-clock'].textContent, "20'");
    assert.equal(r.timeouts.size, 0, 'no celebration timers');
    assert.equal(r.intervals.size, 0, 'the replay stays paused at the cursor');
    assert.equal(r.elements['btn-play'].disabled, false);
    assert.deepEqual(r.ticks[r.ticks.length - 1], [20, 90]);
    assert.equal(r.reveal[0].hidden, true, 'no spoiler before the end');
});

test('seek to the end reveals the result, seek back to kick-off hides it again', () => {
    const r = loadReplay(EVENTS);
    r.window.seekReplay(90);
    assert.equal(String(r.elements['away-score'].textContent), '1');
    assert.equal(r.reveal[0].hidden, false);
    r.window.seekReplay(0);
    assert.equal(String(r.elements['home-score'].textContent), '0');
    assert.equal(r.reveal[0].hidden, true);
    assert.equal(r.elements['match-clock'].textContent, "0'");
});

test('Start after a seek continues from the cursor', () => {
    const r = loadReplay(EVENTS);
    r.window.seekReplay(30);
    r.elements['btn-play'].click();
    assert.equal(r.intervals.size, 1);
    [...r.intervals.values()][0]();
    assert.equal(r.elements['match-clock'].textContent, "31'");
});

test('play button label toggles between Start and Resume', () => {
    const r = loadReplay(EVENTS);
    const label = r.elements['btn-play']._children.span;
    assert.equal(label.textContent, '', 'no label change before anything happens');

    r.elements['btn-play'].click();
    r.elements['btn-pause'].click();
    assert.equal(label.textContent, 'Resume', 'pausing a started replay offers to resume it');

    r.elements['btn-reset'].click();
    assert.equal(label.textContent, 'Start', 'reset goes back to the beginning');

    r.window.seekReplay(30);
    assert.equal(label.textContent, 'Resume', 'seeking mid-match leaves the replay paused there');

    r.window.seekReplay(0);
    assert.equal(label.textContent, 'Start', 'seeking back to kick-off is the same as not having started');
});
