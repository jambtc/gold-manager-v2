'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'web/bundles/layout/pwa.js'), 'utf8');

// Issue #85: the update dialog had no way to dismiss it without reloading. "Later"/Esc close it
// without reloading, leave a non-blocking toast, and the dialog does not resurface for the same
// worker version within the session (sessionStorage); a new version resurfaces it. Minimal DOM +
// manual async flushing, no browser, matching the existing tests/js/*.test.js convention.

function makeClassList() {
    const set = new Set();
    return {
        add(c) { set.add(c); },
        remove(c) { set.delete(c); },
        contains(c) { return set.has(c); },
        toggle(c, force) { if (force) set.add(c); else set.delete(c); }
    };
}

function node(id) {
    const el = {
        id,
        disabled: false,
        style: {},
        dataset: {},
        listeners: {},
        addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); },
        removeEventListener(type, fn) {
            if (!this.listeners[type]) return;
            this.listeners[type] = this.listeners[type].filter(f => f !== fn);
        },
        click() { (this.listeners.click || []).forEach(fn => fn()); }
    };
    el.classList = makeClassList();
    return el;
}

function makeSessionStorage() {
    const store = {};
    return {
        getItem(k) { return Object.prototype.hasOwnProperty.call(store, k) ? store[k] : null; },
        setItem(k, v) { store[k] = String(v); },
        removeItem(k) { delete store[k]; }
    };
}

function makeFetch(versionText) {
    return function fetchMock() {
        return Promise.resolve({ text: () => Promise.resolve(versionText) });
    };
}

function makeWorker() {
    return { scriptURL: '/sw.js', state: 'installed', posted: false, postMessage() { this.posted = true; } };
}

// loadPwa() drives the "already waiting" path (reg.waiting set when register() resolves),
// which is enough to cover every acceptance scenario for issue #85.
function loadPwa(options) {
    const opts = options || {};
    const ids = ['pwa-update-banner', 'pwa-update-msg', 'pwa-reload-btn', 'pwa-later-btn',
        'pwa-update-toast', 'pwa-toast-reload-btn', 'pwa-offline-banner'];
    const elements = {};
    ids.forEach(id => { elements[id] = node(id); });
    elements['pwa-update-banner'].classList.add('d-none');
    elements['pwa-update-banner'].dataset.updateMessage = 'A new version of Gold Manager is available.';
    elements['pwa-update-toast'].classList.add('d-none');

    const documentListeners = {};
    const documentStub = {
        activeElement: null,
        getElementById: id => elements[id] || null,
        addEventListener(type, fn) { (documentListeners[type] = documentListeners[type] || []).push(fn); },
        removeEventListener(type, fn) {
            if (!documentListeners[type]) return;
            documentListeners[type] = documentListeners[type].filter(f => f !== fn);
        }
    };
    Object.keys(elements).forEach(id => {
        elements[id].focus = () => { documentStub.activeElement = elements[id]; };
    });

    const worker = makeWorker();
    const registration = { waiting: worker, installing: null, addEventListener() {} };
    const sessionStorageMock = opts.sessionStorage || makeSessionStorage();
    const navigatorListeners = {};

    const sandbox = {
        window: { location: { pathname: '/site/index', search: '' }, addEventListener() {} },
        document: documentStub,
        navigator: {
            serviceWorker: {
                register() { return Promise.resolve(registration); },
                addEventListener(type, fn) { (navigatorListeners[type] = navigatorListeners[type] || []).push(fn); },
                controller: {}
            }
        },
        fetch: makeFetch(opts.versionText != null ? opts.versionText : "const APP_VERSION = '2026.12.26-1';"),
        sessionStorage: sessionStorageMock,
        setTimeout() { return 0; },
        clearTimeout() {},
        console
    };

    vm.runInNewContext(source, sandbox);

    return { elements, documentStub, documentListeners, sessionStorage: sessionStorageMock, worker };
}

function fireKeydown(documentListeners, props) {
    const event = Object.assign({
        key: '', keyCode: 0, shiftKey: false, defaultPrevented: false,
        preventDefault() { this.defaultPrevented = true; }
    }, props);
    (documentListeners.keydown || []).forEach(fn => fn(event));
    return event;
}

// register().then(...) -> showUpdateModal -> resolvePendingVersion -> fetch().then().then(done)
// is several microtask hops deep; two macrotask turns reliably flush all of it.
async function flush() {
    await new Promise(resolve => setTimeout(resolve, 0));
    await new Promise(resolve => setTimeout(resolve, 0));
}

test('the dialog opens with focus on Reload now', async () => {
    const r = loadPwa();
    await flush();
    assert.equal(r.elements['pwa-update-banner'].classList.contains('d-none'), false);
    assert.equal(r.documentStub.activeElement, r.elements['pwa-reload-btn']);
});

test('Later dismisses the dialog without reloading and shows the toast', async () => {
    const r = loadPwa();
    await flush();
    assert.equal(r.elements['pwa-update-banner'].classList.contains('d-none'), false, 'dialog is open before Later');

    r.elements['pwa-later-btn'].click();

    assert.equal(r.elements['pwa-update-banner'].classList.contains('d-none'), true, 'modal closes');
    assert.equal(r.elements['pwa-update-toast'].classList.contains('d-none'), false, 'toast appears');
    assert.equal(r.worker.posted, false, 'no skipWaiting was posted');
});

test('Esc dismisses the dialog without reloading and shows the toast', async () => {
    const r = loadPwa();
    await flush();

    fireKeydown(r.documentListeners, { key: 'Escape', keyCode: 27 });

    assert.equal(r.elements['pwa-update-banner'].classList.contains('d-none'), true, 'modal closes');
    assert.equal(r.elements['pwa-update-toast'].classList.contains('d-none'), false, 'toast appears');
});

test('focus returns to the element that had it before the dialog opened', async () => {
    const r = loadPwa();
    const previouslyFocused = node('some-page-field');
    previouslyFocused.focus = () => { r.documentStub.activeElement = previouslyFocused; };
    r.documentStub.activeElement = previouslyFocused;

    await flush(); // the dialog opens here, capturing previouslyFocused before moving focus to Reload now
    assert.equal(r.documentStub.activeElement, r.elements['pwa-reload-btn'], 'initial focus moved to Reload now');

    fireKeydown(r.documentListeners, { key: 'Escape', keyCode: 27 });
    assert.equal(r.documentStub.activeElement, previouslyFocused, 'focus returns to what had it before the dialog opened');
});

test('Tab is trapped between Reload now and Later while the dialog is open', async () => {
    const r = loadPwa();
    await flush();

    r.documentStub.activeElement = r.elements['pwa-later-btn'];
    fireKeydown(r.documentListeners, { key: 'Tab', keyCode: 9, shiftKey: false });
    assert.equal(r.documentStub.activeElement, r.elements['pwa-reload-btn'], 'Tab from the last item wraps to the first');

    r.documentStub.activeElement = r.elements['pwa-reload-btn'];
    fireKeydown(r.documentListeners, { key: 'Tab', keyCode: 9, shiftKey: true });
    assert.equal(r.documentStub.activeElement, r.elements['pwa-later-btn'], 'Shift+Tab from the first item wraps to the last');
});

test('the dialog does not resurface for the same worker version within the session', async () => {
    const sessionStorage = makeSessionStorage();
    const versionText = "const APP_VERSION = '2026.12.26-7';";

    const first = loadPwa({ sessionStorage, versionText });
    await flush();
    first.elements['pwa-later-btn'].click();
    assert.equal(first.elements['pwa-update-toast'].classList.contains('d-none'), false);

    const second = loadPwa({ sessionStorage, versionText });
    await flush();
    assert.equal(second.elements['pwa-update-banner'].classList.contains('d-none'), true, 'dialog stays hidden for the dismissed version');
    assert.equal(second.elements['pwa-update-toast'].classList.contains('d-none'), false, 'the toast still tells the user an update is ready');
});

test('a new worker version resurfaces the dialog even after a previous one was dismissed', async () => {
    const sessionStorage = makeSessionStorage();

    const first = loadPwa({ sessionStorage, versionText: "const APP_VERSION = '2026.12.26-7';" });
    await flush();
    first.elements['pwa-later-btn'].click();

    const second = loadPwa({ sessionStorage, versionText: "const APP_VERSION = '2026.12.26-8';" });
    await flush();
    assert.equal(second.elements['pwa-update-banner'].classList.contains('d-none'), false, 'a new version reopens the dialog');
});
