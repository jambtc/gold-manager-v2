const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'web/bundles/marking/marking.js'), 'utf8');

function harness(options = {}) {
    function element(dataset = {}) {
        return { dataset, value: '', hidden: false, disabled: false, textContent: '', listeners: {}, attributes: {},
            addEventListener(type, fn) { this.listeners[type] = fn; },
            setAttribute(key, value) { this.attributes[key] = value; },
            removeAttribute(key) { delete this.attributes[key]; },
            setPointerCapture() {},
            fire(type, event = {}) { this.listeners[type]?.({ preventDefault() {}, ...event }); }
        };
    }
    const config = { fixtureId: 7, canEdit: true, ownSlots: [], opponentSlots: [], gkZone: 64, ownSide: 'away',
        markerIds: [1, 2], targetIds: [3, 4], markings: [], assignUrl: '/marking/assign', removeUrl: '/marking/remove',
        csrfParam: '_csrf', csrfToken: 'test-token', messages: { selectMarker: 'select', limit: 'limit', error: 'error', network: 'network' }, ...options.config };
    const ids = {};
    ['marking-config', 'marking-page', 'marking-status', 'marking-next-slot',
        'marking-unavailable', 'marking-own-canvas', 'marking-opponent-canvas'].forEach(id => { ids[id] = element(); });
    const pitches = [element(), element()];
    pitches.forEach(p => { p.hidden = true; });
    ids['marking-config'].textContent = JSON.stringify(config);
    const own = element({ side: 'own', playerId: '1' }), opponent = element({ side: 'opponent', playerId: '3' });
    const remove = element({ markingId: '9' });
    ids['marking-page'].querySelectorAll = selector => selector === '.marking-player' ? [own, opponent]
        : selector === '.marking-remove' ? [remove] : selector === '.marking-pitch' ? pitches : [own, opponent];
    const calls = [], scenes = [], events = {};
    let resolveFetch;
    const window = { location: { href: 'http://localhost/marking/index', reload() { calls.push('reload'); } },
        addEventListener(type, fn) { events[type] = fn; },
        fetch(url, request) { calls.push({ url, request }); return new Promise(resolve => { resolveFetch = resolve; }); },
        GMStaticPitch3D: {
            available: () => options.available !== false,
            load(cb, fail) { options.loadFail ? fail() : cb(); },
            create(container, slots, gkZone, settings) {
                if (options.renderFail) { throw new Error('renderer failed'); }
                const scene = { canvas: element(), settings, disposed: false,
                    pick(x) { return x; }, highlight(selected, assigned) { this.selected = selected; this.assigned = assigned; },
                    dispose() { this.disposed = true; } };
                scenes.push(scene); return scene;
            }
        }
    };
    const document = { ...element(), readyState: 'complete', getElementById: id => ids[id],
        removeEventListener(type) { delete this.listeners[type]; } };
    vm.runInNewContext(source, { window, document, URL, URLSearchParams });
    return { ids, own, opponent, remove, pitches, calls, scenes, events, config, document,
        async respond(success) { resolveFetch({ ok: true, json: async () => ({ success }) }); await new Promise(resolve => setImmediate(resolve)); } };
}

test('3D-only view serializes safely, removes quick form and preserves native removal', () => {
    const view = fs.readFileSync(path.join(root, 'views/marking/index.php'), 'utf8');
    assert.match(view, /Json::htmlEncode\(\$config\)/);
    assert.doesNotMatch(view, /marking-form|marking-quick-assignment|Quick assignment form/);
    assert.match(view, /Html::beginForm\(\['\/marking\/remove'/);
    assert.doesNotMatch(view, /pitch-zone|pitch-grid|onclick=|<svg/);
});

test('selection, assignment, CSRF and pending-request guard', async () => {
    const h = harness();
    h.opponent.fire('click'); assert.equal(h.ids['marking-status'].textContent, 'select');
    h.own.fire('click'); assert.equal(h.own.attributes['aria-pressed'], 'true');
    h.opponent.fire('click'); h.opponent.fire('click');
    assert.equal(h.calls.length, 1);
    assert.equal(h.calls[0].request.method, 'POST');
    const body = new URLSearchParams(h.calls[0].request.body);
    assert.equal(body.get('_csrf'), 'test-token'); assert.equal(body.get('marker_id'), '1'); assert.equal(body.get('marked_id'), '3');
    await h.respond(false);
    assert.equal(h.ids['marking-status'].textContent, 'error'); assert.equal(h.own.disabled, false);
});

test('3D pitches show when available and the next slot names the selected marker', () => {
    const h = harness({ config: { ownSlots: [{ player_id: 1, name: 'Rossi' }],
        messages: { selectMarker: 's', limit: 'l', error: 'e', network: 'n', freeSlot: 'Free', chooseTarget: '{name}: pick' } } });
    assert.ok(h.pitches.every(p => !p.hidden));
    assert.equal(h.ids['marking-next-slot'].textContent, 'Free');
    h.own.fire('click'); assert.equal(h.ids['marking-next-slot'].textContent, 'Rossi: pick');
    h.own.fire('click'); assert.equal(h.ids['marking-next-slot'].textContent, 'Free');
});

test('maximum 3 blocks a new pair but allows replacement', () => {
    const h = harness({ config: { markings: [{ markerId: 11, targetId: 13 }, { markerId: 12, targetId: 14 }, { markerId: 15, targetId: 16 }] } });
    h.own.fire('click'); h.opponent.fire('click'); assert.equal(h.calls.length, 0);
    assert.equal(h.ids['marking-status'].textContent, 'limit');
    const replacement = harness({ config: { markings: [{ markerId: 1, targetId: 13 }, { markerId: 12, targetId: 14 }, { markerId: 15, targetId: 16 }] } });
    replacement.own.fire('click'); replacement.opponent.fire('click'); assert.equal(replacement.calls.length, 1);
});

test('read-only match rejects all client mutations', () => {
    const h = harness({ config: { canEdit: false } });
    h.own.fire('click'); h.opponent.fire('click'); h.remove.fire('submit'); assert.equal(h.calls.length, 0);
});

test('opposite orientation and cross-scene drag use player identity', () => {
    const h = harness();
    assert.equal(h.scenes[0].settings.reverse, true); assert.equal(h.scenes[0].settings.side, 'away');
    assert.equal(h.scenes[1].settings.side, 'home');
    h.scenes[0].canvas.fire('pointerdown', { button: 0, clientX: 1, clientY: 0, pointerId: 1 });
    h.document.fire('pointerup', { clientX: 3, clientY: 50 });
    assert.equal(h.calls.length, 1);
});

test('player lists and remove still work without WebGL or CDN', () => {
    for (const options of [{ available: false }, { loadFail: true }, { renderFail: true }]) {
        const h = harness({ ...options, config: { markings: [{ id: 9, markerId: 2, targetId: 4 }] } });
        assert.ok(h.pitches.every(p => p.hidden)); assert.equal(h.ids['marking-unavailable'].hidden, false);
        h.own.fire('click'); h.opponent.fire('click'); assert.equal(h.calls.length, 1);
        const remove = harness({ ...options, config: { markings: [{ id: 9, markerId: 2, targetId: 4 }] } });
        remove.remove.fire('submit'); assert.match(remove.calls[0].url, /remove\?id=9/);
    }
});

test('context loss disposes both scenes, bfcache restores them', () => {
    const h = harness();
    h.scenes[0].settings.onUnavailable();
    assert.ok(h.scenes.slice(0, 2).every(scene => scene.disposed));
    assert.ok(h.pitches.every(p => p.hidden));
    h.events.pageshow({ persisted: true }); assert.equal(h.scenes.length, 4);
});
