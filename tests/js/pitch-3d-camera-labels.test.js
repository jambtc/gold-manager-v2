'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');

const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'web/bundles/fixture/pitch-3d.js'), 'utf8');

// Issue #40 follow-up: the 3D camera panel (visible on live and replay) takes its labels from the
// view's data-* attributes, as text nodes, with English fallbacks instead of hardcoded Italian.
function node(id) {
    return {
        id, value: '', textContent: '', innerHTML: '', title: '', style: {}, attrs: {},
        setAttribute(name, value) { this.attrs[name] = value; },
        addEventListener() {}, appendChild() {}
    };
}

function renderPanel(hostAttrs) {
    const nodes = {};
    ['p3d-title', 'p3d-y-label', 'p3d-z-label', 'p3d-r-label', 'p3d-y', 'p3d-z', 'p3d-r',
        'p3d-y-val', 'p3d-z-val', 'p3d-r-val', 'p3d-reset'].forEach(id => { nodes[id] = node(id); });
    let attached = false;
    const host = node('pitch-3d-controls');
    host.getAttribute = name => (Object.prototype.hasOwnProperty.call(hostAttrs, name) ? hostAttrs[name] : null);
    host.appendChild = box => { attached = true; nodes.box = box; };
    const document = {
        readyState: 'loading',
        addEventListener() {},
        createElement: () => node('created'),
        createTextNode: text => ({ text }),
        getElementById: id => {
            if (id === 'pitch-3d-controls') { return host; }
            if (id === 'pitch-3d-dev') { return attached ? nodes.box : null; }
            return attached ? (nodes[id] || null) : null;
        }
    };
    const window = { location: { search: '' }, localStorage: { getItem: () => null, setItem() {} } };
    const probe = '    w.__camControls = camControls;\n';
    vm.runInNewContext(source.replace('    w.GMPitch3D = {', probe + '    w.GMPitch3D = {'), { window, document });
    window.__camControls();
    return nodes;
}

test('camera panel labels come from the view and are written as text', () => {
    const nodes = renderPanel({
        'data-title': 'Vista 3D <b>',
        'data-height-label': 'Altezza (Y)',
        'data-distance-label': 'Distanza (Z)',
        'data-rotation-label': 'Rotazione',
        'data-reset-label': 'Ripristina'
    });
    assert.equal(nodes['p3d-title'].textContent, 'Vista 3D <b>');
    assert.equal(nodes['p3d-title'].innerHTML, '', 'labels never go through innerHTML');
    assert.equal(nodes['p3d-y-label'].textContent, 'Altezza (Y)');
    assert.equal(nodes['p3d-z-label'].textContent, 'Distanza (Z)');
    assert.equal(nodes['p3d-r-label'].textContent, 'Rotazione');
    assert.equal(nodes['p3d-reset'].attrs['aria-label'], 'Ripristina');
});

test('without view labels the panel falls back to English, never hardcoded Italian', () => {
    const nodes = renderPanel({});
    assert.equal(nodes['p3d-title'].textContent, '3D view');
    assert.equal(nodes['p3d-y-label'].textContent, 'Height (Y)');
    assert.equal(nodes['p3d-z-label'].textContent, 'Distance (Z)');
    assert.equal(nodes['p3d-r-label'].textContent, 'Rotation');
    assert.ok(!/Vista 3D|Altezza|Distanza|Rotazione/.test(source));
});

test('the shared pitch partial translates every camera panel label with Yii::t', () => {
    const partial = fs.readFileSync(path.join(root, 'views/fixture/_pitch_grid_combined.php'), 'utf8');
    for (const [attr, key] of [['data-title', '3D view'], ['data-height-label', 'Height (Y)'],
        ['data-distance-label', 'Distance (Z)'], ['data-rotation-label', 'Rotation']]) {
        assert.ok(partial.includes(`${attr}="<?= Html::encode(Yii::t('app', '${key}')) ?>"`), attr);
    }
});
