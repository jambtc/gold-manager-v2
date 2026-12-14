# Hall of Fame assets

- Three.js 0.128.0 is shared with all pitch/stadium renderers through
  `assets/ThreeJsAsset.php`. Versioned library, provenance and MIT license are
  retained in `web/bundles/three`; no runtime CDN request is needed.
- Trophy geometry and studio reflection panels in `trophy-3d.js` are original
  procedural Gold Manager assets; no downloaded trophy models or third-party logos.
- `trophy.png` is a screenshot of the original league trophy rendered by
  Three.js, used when WebGL is unavailable. Regenerate locally with
  `GM_E2E_CAPTURE_TROPHY=1` and `tests/browser/hall-of-fame.cjs`.
