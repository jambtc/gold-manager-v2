# Shared Three.js Runtime

- File: `three-0.128.0.min.js`, Three.js 0.128.0, unchanged from the existing
  Hall of Fame local dependency. No version upgrade or new dependency.
- Original source: https://cdn.jsdelivr.net/npm/three@0.128.0/build/three.min.js
- SHA-256: `9274bbcec8d96168626c732b5d31c775aa8cfb7eaa0599bec0c175908a2c1ce2`
- License: MIT, retained verbatim in `THREE-LICENSE.txt`.
- Pitch, opponent, player heatmap, stadium and infrastructure renderers load
  `/bundles/three/three-0.128.0.min.js` lazily. Hall of Fame registers ThreeJsAsset
  before its trophy renderer. Both paths use this single source copy.
- SIP-0320 animated replay (`/bundles/match-3d/match-3d.js`) also loads, on demand:
  - `GLTFLoader-r128.js`, Three.js 0.128.0 `examples/js/loaders/GLTFLoader.js`, unchanged.
    SHA-256: `5c15967ba830918a9caea6338712c994c354bccd4edc4569bde411c3ec06a3e6`
  - `SkeletonUtils-r128.js`, Three.js 0.128.0 `examples/js/utils/SkeletonUtils.js`, unchanged.
    SHA-256: `cc2e2e1a3183ab55169d185565f86f43f80c6dfafe73610d991e741ea990ac1a`
  - Both MIT, same `THREE-LICENSE.txt`.
  - `/bundles/match-3d/players.glb`: one rigged mannequin with its animation clips, from the
    Quaternius Universal Animation Library (CC0 1.0, `match-3d/QUATERNIUS-LICENSE.txt`).
    SHA-256: `096eac6c2bf27bc485752c87e04655410d804e80b3312858b6fd08a296b68e71`
- Existing WebGL/load-failure fallbacks remain active. This is local hosting,
  not a vulnerability certification or removal of unrelated third-party CDNs.
