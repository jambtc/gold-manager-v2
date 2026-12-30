'use strict';

// Issue #137: on some Chromium GPUs content under a mask-image is painted black (the
// collapsed commentary and the scrollable tables at 540 px). Fades are drawn as layers.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..', '..');

function cssFiles(dir) {
    return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) { return cssFiles(full); }
        return entry.name.endsWith('.css') && !entry.name.endsWith('.min.css') ? [full] : [];
    });
}

test('no stylesheet of the app uses mask-image', () => {
    const files = [...cssFiles(path.join(root, 'web/css')), ...cssFiles(path.join(root, 'web/bundles'))]
        .filter((f) => !/bootstrap|vendor|sweetalert/i.test(f));
    const offenders = files.filter((f) => /(^|[^-\w])(-webkit-)?mask(-image)?\s*:/m.test(fs.readFileSync(f, 'utf8')))
        .map((f) => path.relative(root, f));
    assert.deepEqual(offenders, []);
});

test('the scroll hint marks a wrapper, not the scrolling table', () => {
    const app = fs.readFileSync(path.join(root, 'web/bundles/layout/app.js'), 'utf8');
    assert.match(app, /gm-scroll-edge/);
    assert.match(app, /wrap\.classList\.toggle\('gm-more-right'/);
    assert.doesNotMatch(app, /\bel\.classList\.toggle\('gm-more-/);
});
