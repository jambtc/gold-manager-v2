'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/replay.js'), 'utf8');

// Issue #40: the public replay waits for Start, hides the result until the end and a reset during a
// goal celebration must not restart the clock. Minimal DOM + manual timers, no browser.
function node(id) {
    return {
        id,
        disabled: false,
        hidden: false,
        textContent: '',
        innerHTML: '',
        className: '',
        style: {},
        firstChild: null,
        parentElement: null,
        listeners: {},
        _children: {},
        addEventListener(type, fn) { this.listeners[type] = fn; },
        click() { if (!this.disabled && this.listeners.click) { this.listeners.click(); } },
        insertBefore() {},
        appendChild() {},
        remove() {},
        getAttribute() { return null; },
        querySelector(selector) { return this._children[selector] || null; }
    };
}

function loadReplay(config) {
    const ids = ['btn-play', 'btn-pause', 'btn-reset', 'match-clock', 'stat-minute', 'event-log', 'match-phase'];
    const elements = {};
    ids.forEach(id => { elements[id] = node(id); });
    elements['btn-pause'].disabled = true;
    const reveal = [node('final-result'), node('events-card')];
    reveal.forEach(n => { n.hidden = true; });

    let nextId = 1;
    const intervals = new Map();
    const timeouts = new Map();
    const documentStub = {
        body: node('body'),
        getElementById: id => elements[id] || null,
        querySelectorAll: selector => (selector === '[data-replay-reveal]' ? reveal : []),
        createElement: () => node('created')
    };
    const windowStub = {
        GM_REPLAY_CONFIG: Object.assign({ fixtureId: '1', events: [], labels: {}, eventLabels: {} }, config || {}),
        location: { search: '' }
    };
    const sandbox = {
        window: windowStub,
        document: documentStub,
        URLSearchParams,
        console,
        Math,
        Date,
        requestAnimationFrame() {},
        setInterval(fn) { const id = nextId++; intervals.set(id, fn); return id; },
        clearInterval(id) { intervals.delete(id); },
        setTimeout(fn) { const id = nextId++; timeouts.set(id, fn); return id; },
        clearTimeout(id) { timeouts.delete(id); }
    };
    vm.runInNewContext(source, sandbox);
    return {
        elements,
        reveal,
        intervals,
        tickAll(times) {
            for (let i = 0; i < times; i++) { [...intervals.values()].forEach(fn => fn()); }
        },
        flushTimeouts() {
            const pending = [...timeouts.values()];
            timeouts.clear();
            pending.forEach(fn => fn());
        }
    };
}

test('without autostart the replay waits for Start: button enabled, clock idle', () => {
    const r = loadReplay();
    assert.equal(r.elements['btn-play'].disabled, false);
    assert.equal(r.elements['btn-pause'].disabled, true);
    assert.equal(r.intervals.size, 0, 'no clock running before Start');
    r.elements['btn-play'].click();
    assert.equal(r.intervals.size, 1);
    assert.equal(r.elements['btn-play'].disabled, true);
    assert.equal(r.elements['btn-pause'].disabled, false);
});

test('result stays hidden while playing and is revealed only at the end', () => {
    const r = loadReplay({ events: [{ minute: 90, added_minute: 0, type: 'full_time', team_side: 'home' }] });
    r.elements['btn-play'].click();
    r.tickAll(45);
    assert.deepEqual(r.reveal.map(n => n.hidden), [true, true]);
    r.elements['btn-pause'].click();
    assert.deepEqual(r.reveal.map(n => n.hidden), [true, true], 'pause is not the end');
    r.elements['btn-play'].click();
    r.tickAll(60);
    assert.deepEqual(r.reveal.map(n => n.hidden), [false, false]);
    r.elements['btn-reset'].click();
    assert.deepEqual(r.reveal.map(n => n.hidden), [true, true], 'reset hides the result again');
});

test('reset during a goal celebration does not restart the clock', () => {
    const r = loadReplay({ events: [{ minute: 3, added_minute: 0, type: 'goal', team_side: 'home', detail: '' }] });
    r.elements['btn-play'].click();
    r.tickAll(3);
    assert.equal(r.intervals.size, 0, 'celebration holds the clock');
    r.elements['btn-reset'].click();
    r.flushTimeouts();
    assert.equal(r.intervals.size, 0, 'celebration end must not resume after reset');
    assert.equal(r.elements['btn-play'].disabled, false);
    assert.equal(r.elements['btn-pause'].disabled, true);
    assert.equal(r.elements['match-clock'].textContent, "0'");
});

test('a goal celebration without reset still resumes the replay', () => {
    const r = loadReplay({ events: [{ minute: 3, added_minute: 0, type: 'goal', team_side: 'home', detail: '' }] });
    r.elements['btn-play'].click();
    r.tickAll(3);
    r.flushTimeouts();
    assert.equal(r.intervals.size, 1);
    assert.equal(r.elements['btn-pause'].disabled, false);
});
