'use strict';

// Issue #68: the vendored SweetAlert2 build shipped an upstream geo-targeted
// block that locks the page and plays remote audio. Keep it out of the bundle.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', '..');
const dir = path.join(root, 'web', 'bundles', 'sweetalert');

test('vendored SweetAlert2 has no geo-targeted page lock or remote audio', () => {
    for (const name of fs.readdirSync(dir).filter(n => n.endsWith('.js'))) {
        const source = fs.readFileSync(path.join(dir, name), 'utf8');
        assert.ok(!source.includes('swal-initiation'), name);
        assert.ok(!/pointerEvents\s*=\s*"none"/.test(source), name);
        assert.ok(!/createElement\(\s*"audio"\s*\)/.test(source), name);
        assert.ok(!/https?:\/\/[^"'\s]+\.mp3/.test(source), name);
        assert.ok(!/navigator\.language/.test(source), name);
    }
});

test('vendored SweetAlert2 still exposes the library', () => {
    const source = fs.readFileSync(path.join(dir, 'sweetalert2.all.min.js'), 'utf8');
    assert.match(source, /sweetalert2 v11\.19\.1/);
    assert.match(source, /\.Sweetalert2=t\(\)/);
    assert.match(source, /Un\.prototype\.disableButtons=Nt/);
});
