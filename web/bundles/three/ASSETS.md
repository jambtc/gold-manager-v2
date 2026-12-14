# Shared Three.js Runtime

- File: `three-0.128.0.min.js`, Three.js 0.128.0, unchanged from the existing
  Hall of Fame local dependency. No version upgrade or new dependency.
- Original source: https://cdn.jsdelivr.net/npm/three@0.128.0/build/three.min.js
- SHA-256: `9274bbcec8d96168626c732b5d31c775aa8cfb7eaa0599bec0c175908a2c1ce2`
- License: MIT, retained verbatim in `THREE-LICENSE.txt`.
- Pitch, opponent, player heatmap, stadium and infrastructure renderers load
  `/bundles/three/three-0.128.0.min.js` lazily. Hall of Fame registers ThreeJsAsset
  before its trophy renderer. Both paths use this single source copy.
- Existing WebGL/load-failure fallbacks remain active. This is local hosting,
  not a vulnerability certification or removal of unrelated third-party CDNs.
