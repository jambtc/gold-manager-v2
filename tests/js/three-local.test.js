'use strict';

const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const root = path.resolve(__dirname, '../..');
const read = name => fs.readFileSync(path.join(root, name), 'utf8');

test('all lazy 3D renderers use the same pinned local runtime', () => {
    for (const file of ['match-3d/match-3d.js', 'fixture/opponent-pitch-3d.js',
        'player/pitch-heatmap-3d.js', 'stadium/stadium-3d.js',
        'club-infrastructure/club-infrastructure-3d.js']) {
        const source = read(`web/bundles/${file}`);
        assert.match(source, /var THREE_URL = '\/bundles\/three\/three-0\.128\.0\.min\.js';/);
        assert.doesNotMatch(source, /https?:\/\/[^'"\s]*three@/);
    }
});

test('shared vendor runtime and MIT license are preserved', () => {
    const source = fs.readFileSync(path.join(root, 'web/bundles/three/three-0.128.0.min.js'));
    assert.equal(createHash('sha256').update(source).digest('hex'),
        '9274bbcec8d96168626c732b5d31c775aa8cfb7eaa0599bec0c175908a2c1ce2');
    assert.match(read('web/bundles/three/THREE-LICENSE.txt'), /MIT License/);
    assert.match(read('assets/ThreeJsAsset.php'), /three-0\.128\.0\.min\.js/);
    const hall = read('assets/HallOfFameAsset.php');
    assert.match(hall, /ThreeJsAsset::class/);
    assert.doesNotMatch(hall, /'three\.min\.js'/);
});
