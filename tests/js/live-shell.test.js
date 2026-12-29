'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/live-shell.js'), 'utf8');

function element(attrs = {}) {
    return {
        attrs: { ...attrs }, style: {}, children: [], handlers: {}, events: [], disabled: false, hidden: false,
        classList: { toggle() {}, contains() { return false; } },
        getAttribute(key) { return Object.prototype.hasOwnProperty.call(this.attrs, key) ? this.attrs[key] : null; },
        setAttribute(key, value) { this.attrs[key] = String(value); },
        addEventListener(type, handler) { this.handlers[type] = handler; },
        dispatchEvent(event) { this.events.push(event.type); return true; },
        appendChild(child) { this.children.push(child); return child; },
        querySelector(selector) {
            const id = /data-event-id="(\d+)"/.exec(selector);
            return id ? this.children.find(c => c.attrs['data-event-id'] === id[1]) || null : null;
        },
    };
}

function load({ duration = '90' } = {}) {
    const markers = element({ 'data-duration': duration });
    const style = element(); Object.assign(style, { min: '0', max: '6', value: '3' });
    const down = element({ 'data-step-target': 'live-style-slider', 'data-step': '-1' });
    const up = element({ 'data-step-target': 'live-style-slider', 'data-step': '1' });
    const byId = { 'live-shell': element(), 'live-markers': markers, 'live-style-slider': style };
    const document = {
        getElementById: id => byId[id] || null,
        createElement: () => element(),
        querySelectorAll: selector => {
            if (selector === '[data-step-target]') return [down, up];
            if (selector === '#live-markers [data-minute]') return markers.children;
            if (selector === '#live-style-slider, #live-effort-slider') return [style];
            return [];
        },
    };
    const window = { dispatchEvent() {} };
    vm.runInNewContext(source, { window, document, Event: class { constructor(type) { this.type = type; } } });
    return { shell: window.GMLiveShell, markers, style, down, up };
}

test('markers: only timeline events, one per event id, half time at 45', () => {
    const h = load();
    h.shell.addMarker({ id: 7, type: 'goal', minute: 30 });
    h.shell.addMarker({ id: 7, type: 'goal', minute: 30 });
    h.shell.addMarker({ id: 8, type: 'near_miss', minute: 31 });
    h.shell.addMarker({ id: 9, type: 'half_time', minute: 47 });
    assert.equal(h.markers.children.length, 2);
    assert.equal(h.markers.children[0].className, 'gm-replay-marker is-goal');
    assert.equal(h.markers.children[1].attrs['data-minute'], '45');
    assert.equal(h.markers.children[1].style.left, '50%');
});

test('extra time stretches the track and keeps each marker on its minute', () => {
    const h = load();
    h.shell.addMarker({ id: 1, type: 'red_card', minute: 60 });
    h.shell.setDuration(120);
    assert.equal(h.markers.children[0].style.left, '50%');
    const late = load({ duration: '120' });
    late.shell.addMarker({ id: 2, type: 'goal', minute: 90 });
    assert.equal(late.markers.children[0].style.left, '75%');
});

test('steppers move the hidden range one notch and fire input then change, stopping at the ends', () => {
    const h = load();
    h.up.handlers.click();
    assert.equal(h.style.value, '4');
    assert.deepEqual(h.style.events, ['input', 'change']);
    h.style.value = '0'; h.shell.syncSteppers();
    assert.equal(h.down.disabled, true);
    h.down.handlers.click();
    assert.equal(h.style.value, '0');
    assert.equal(h.style.events.length, 2, 'no event past the end');
    h.style.disabled = true; h.shell.syncSteppers();
    assert.equal(h.up.disabled, true, 'locked at full time');
});
