/**
 * SIP-0267 — "Field experience" heatmap, 3D top-down view (player/view).
 *
 * This card is a numeric heatmap (a value per pitch zone), not a live formation with player
 * jerseys — a different data shape from the fixture live/replay combined pitch, so it does NOT
 * reuse pitch-3d.js (which reads player figures from that page's DOM/live frame). Instead the same
 * cells the 2D grid already renders (window.GM_PLAYER_HEATMAP, set by views/player/view.php) are
 * baked into one canvas texture — the same "draw on a 2D canvas, map as a 3D plane texture"
 * technique pitch-3d.js already uses for the pitch markings — and shown from a fixed, steep,
 * top-down camera (no orbit/zoom controls: this is a stat readout, not a live scene).
 * SIP-0281: only 3D; the server-rendered values table is the accessible alternative.
 */
(function (w, d) {
    'use strict';

    var THREE_URL = '/bundles/three/three-0.128.0.min.js';
    var active = false;
    var loading = false;
    var threeReady = false;
    var disposeScene = function () {};

    function el(id) { return d.getElementById(id); }

    function hasWebGL() {
        try {
            var c = d.createElement('canvas');
            return !!(w.WebGLRenderingContext && (c.getContext('webgl') || c.getContext('experimental-webgl')));
        } catch (e) {
            return false;
        }
    }

    function loadThree(cb, fail) {
        if (w.THREE) { cb(); return; }
        var s = d.createElement('script');
        s.src = THREE_URL;
        s.async = true;
        s.onload = function () { cb(); };
        s.onerror = function () { if (fail) { fail(); } };
        d.head.appendChild(s);
    }

    // Real 3D goal frames (posts + crossbar + net) and corner flags, ported from
    // web/bundles/fixture/pitch-3d.js's addGoal/addFlag (same construction, scaled down to this
    // card's much smaller plane) — real geometry reads better than a flat line in the texture, per
    // the fixture 3D view this is modeled on.
    function netTexture(repX, repY) {
        var c = d.createElement('canvas'); c.width = 64; c.height = 64;
        var g = c.getContext('2d');
        g.strokeStyle = 'rgba(255,255,255,0.85)'; g.lineWidth = 1;
        for (var i = 0; i <= 64; i += 8) {
            g.beginPath(); g.moveTo(i + 0.5, 0); g.lineTo(i + 0.5, 64); g.stroke();
            g.beginPath(); g.moveTo(0, i + 0.5); g.lineTo(64, i + 0.5); g.stroke();
        }
        var tex = new w.THREE.CanvasTexture(c);
        tex.wrapS = tex.wrapT = w.THREE.RepeatWrapping;
        tex.repeat.set(repX, repY);
        return tex;
    }
    function netMat(repX, repY) {
        return new w.THREE.MeshBasicMaterial({
            map: netTexture(repX, repY), transparent: true, side: w.THREE.DoubleSide, opacity: 0.9
        });
    }
    function makeTri(a, b, c, uv, mat) {
        var T = w.THREE;
        var geo = new T.BufferGeometry();
        geo.setAttribute('position', new T.Float32BufferAttribute([a[0], a[1], a[2], b[0], b[1], b[2], c[0], c[1], c[2]], 3));
        geo.setAttribute('uv', new T.Float32BufferAttribute(uv, 2));
        geo.computeVertexNormals();
        return new T.Mesh(geo, mat);
    }
    // half/hgt/r/depth scaled from pitch-3d.js's fixture-size goal (half=5.2 on a 64-wide pitch) to
    // this card's smaller plane; the posts span 16/70 of the texture width.
    function addGoal(scene, zEnd, planeW) {
        var T = w.THREE;
        var mat = new T.MeshStandardMaterial({ color: 0xffffff, roughness: 0.5 });
        var half = planeW * (16 / 70) / 2, hgt = half * 0.7, r = half * 0.045, depth = half * 0.65;
        var s = zEnd > 0 ? 1 : -1, netZ = zEnd + s * depth;
        var postGeo = new T.CylinderGeometry(r, r, hgt, 8);
        var lp = new T.Mesh(postGeo, mat); lp.position.set(-half, hgt / 2, zEnd); scene.add(lp);
        var rp = new T.Mesh(postGeo, mat); rp.position.set(half, hgt / 2, zEnd); scene.add(rp);
        var bar = new T.Mesh(new T.CylinderGeometry(r, r, half * 2, 8), mat);
        bar.rotation.z = Math.PI / 2; bar.position.set(0, hgt, zEnd); scene.add(bar);
        var dens = 1.2 / half;
        var back = new T.Mesh(new T.PlaneGeometry(half * 2, hgt), netMat(half * 2 * dens, hgt * dens));
        back.position.set(0, hgt / 2, netZ); scene.add(back);
        var top = new T.Mesh(new T.PlaneGeometry(half * 2, depth), netMat(half * 2 * dens, depth * dens));
        top.rotation.x = -Math.PI / 2; top.position.set(0, hgt, zEnd + s * depth / 2); scene.add(top);
        var sideUv = [0, 0, 0, hgt * dens, depth * dens, 0];
        scene.add(makeTri([-half, 0, zEnd], [-half, hgt, zEnd], [-half, 0, netZ], sideUv, netMat(1, 1)));
        scene.add(makeTri([half, 0, zEnd], [half, hgt, zEnd], [half, 0, netZ], sideUv, netMat(1, 1)));
    }
    function addFlag(scene, x, z, planeW) {
        var T = w.THREE;
        var s = planeW / 64; // same proportion as pitch-3d.js's fixture-scale flag
        var pole = new T.Mesh(new T.CylinderGeometry(0.12 * s, 0.12 * s, 3.4 * s, 6),
            new T.MeshStandardMaterial({ color: 0xe5e7eb, roughness: 0.7 }));
        pole.position.set(x, 1.7 * s, z); scene.add(pole);
        var flag = new T.Mesh(new T.PlaneGeometry(1.7 * s, 1.05 * s),
            new T.MeshStandardMaterial({ color: 0xef4444, roughness: 0.8, side: T.DoubleSide }));
        flag.position.set(x + (x > 0 ? -0.85 * s : 0.85 * s), 3.0 * s, z); scene.add(flag);
    }

    // Mirrors views/player/view.php's $cellColor/$cellBgAlpha thresholds.
    function cellColor(v) {
        if (v >= 70) { return '#4ade80'; }
        if (v >= 45) { return '#f59e0b'; }
        if (v >= 25) { return '#60a5fa'; }
        return 'rgba(255,255,255,.35)';
    }
    function cellBg(v) {
        var a = Math.max(0, Math.min(0.35, (v / 99) * 0.35));
        if (v >= 70) { return 'rgba(34,197,94,' + a.toFixed(3) + ')'; }
        if (v >= 45) { return 'rgba(245,158,11,' + a.toFixed(3) + ')'; }
        if (v >= 25) { return 'rgba(96,165,250,' + a.toFixed(3) + ')'; }
        return 'transparent';
    }

    // Draws the pitch (green + lines) with the heatmap cells baked in: same 9-row x 7-col grid +
    // GK cell as the 2D view, attack at the top (matches the 2D card's "ATTACK" label placement).
    function heatmapTexture(cells) {
        var byZone = {};
        var maxTotal = -Infinity;
        for (var i = 0; i < cells.length; i++) {
            byZone[cells[i].zone] = cells[i];
            if (cells[i].total > maxTotal) { maxTotal = cells[i].total; }
        }

        var cw = 512, ch = Math.round(cw * 1.42); // 9 rows + GK row, roughly the 2D grid's ratio
        var c = d.createElement('canvas');
        c.width = cw; c.height = ch;
        var g = c.getContext('2d');
        g.fillStyle = '#0b6b2e'; g.fillRect(0, 0, cw, ch);

        // Pitch markings retain the historical 70x90 proportions: border, halfway line,
        // centre circle, penalty areas, six-yard boxes, spots and corner arcs.
        g.strokeStyle = 'rgba(255,255,255,.55)'; g.lineWidth = 3;
        var pad = cw * (2 / 70);
        g.strokeRect(pad, pad, cw - 2 * pad, ch - 2 * pad);
        g.beginPath(); g.moveTo(pad, ch * 0.5); g.lineTo(cw - pad, ch * 0.5); g.stroke();
        g.beginPath(); g.arc(cw * 0.5, ch * 0.5, cw * (8 / 70), 0, Math.PI * 2); g.stroke();
        g.beginPath(); g.arc(cw * 0.5, ch * 0.5, cw * 0.006, 0, Math.PI * 2); g.fillStyle = 'rgba(255,255,255,.6)'; g.fill();

        function goalEnd(atTop) {
            var penW = cw * (42 / 70), penH = ch * (15 / 90), penX = cw * (14 / 70);
            var penY = atTop ? ch * (2 / 90) : ch - ch * (2 / 90) - penH;
            g.strokeStyle = 'rgba(255,255,255,.55)';
            g.strokeRect(penX, penY, penW, penH); // penalty area (18-yard box)

            var boxW = cw * (24 / 70), boxH = ch * (5 / 90), boxX = cw * (23 / 70);
            var boxY = atTop ? ch * (2 / 90) : ch - ch * (2 / 90) - boxH;
            g.strokeRect(boxX, boxY, boxW, boxH); // goal area (6-yard box)

            var spotY = atTop ? ch * (13 / 90) : ch * (77 / 90);
            g.beginPath(); g.arc(cw * 0.5, spotY, cw * 0.01, 0, Math.PI * 2);
            g.fillStyle = 'rgba(255,255,255,.6)'; g.fill(); // penalty spot

            // Penalty arc ("D"): same radius as the centre circle (9.15m real-life standard,
            // matching the circle radius drawn above), clipped to the part outside the penalty
            // area — computed from this texture's own box/spot geometry (not a copied constant,
            // since this card's proportions differ from the fixture 3D pitch's).
            var arcR = cw * (8 / 70);
            var edgeDist = atTop ? (penY + penH - spotY) : (spotY - penY);
            var theta = Math.acos(Math.min(1, edgeDist / arcR));
            var dirAngle = atTop ? Math.PI / 2 : -Math.PI / 2; // "away from goal" on canvas
            g.strokeStyle = 'rgba(255,255,255,.55)';
            g.beginPath(); g.arc(cw * 0.5, spotY, arcR, dirAngle - theta, dirAngle + theta); g.stroke();

            // The goal itself is a real 3D object (addGoal, added in buildScene), not a flat rect
            // here — matches the fixture 3D view this card is modeled on.
        }
        goalEnd(true);
        goalEnd(false);

        var cr = cw * (5 / 70);
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.beginPath(); g.arc(pad, pad, cr, 0, Math.PI / 2); g.stroke();
        g.beginPath(); g.arc(cw - pad, pad, cr, Math.PI / 2, Math.PI); g.stroke();
        g.beginPath(); g.arc(pad, ch - pad, cr, -Math.PI / 2, 0); g.stroke();
        g.beginPath(); g.arc(cw - pad, ch - pad, cr, Math.PI, Math.PI * 1.5); g.stroke();

        var gkH = ch * 0.11;
        var gridH = ch - gkH;
        var cellW = cw / 7, cellH = gridH / 9;

        function drawCell(x, y, w2, h2, cell) {
            var v = cell ? cell.total : 0;
            g.fillStyle = cellBg(v);
            g.fillRect(x, y, w2, h2);
            g.strokeStyle = 'rgba(255,255,255,.12)';
            g.lineWidth = 1;
            g.strokeRect(x + 0.5, y + 0.5, w2 - 1, h2 - 1);
            if (!cell) { return; }
            // Gold border on the best cell(s) — mirrors $bestBorder in views/player/view.php
            // (box-shadow inset gold on every cell tied at the max total).
            if (v === maxTotal) {
                g.strokeStyle = '#f59e0b'; g.lineWidth = 3;
                g.strokeRect(x + 2, y + 2, w2 - 4, h2 - 4);
            }
            g.fillStyle = cellColor(v);
            g.font = 'bold ' + Math.round(h2 * 0.34) + 'px Inter, Arial, sans-serif';
            g.textAlign = 'center'; g.textBaseline = 'middle';
            g.fillText(String(v), x + w2 / 2, y + h2 / 2 - (cell.bonus > 0 ? h2 * 0.08 : 0));
            if (cell.bonus > 0) {
                g.fillStyle = 'rgba(255,255,255,.65)';
                g.font = Math.round(h2 * 0.18) + 'px Inter, Arial, sans-serif';
                g.fillText('+' + cell.bonus, x + w2 / 2, y + h2 * 0.72);
            }
        }

        // Attack row (row 1) at the TOP, defense (row 9) toward the GK at the BOTTOM.
        for (var row = 1; row <= 9; row++) {
            for (var col = 1; col <= 7; col++) {
                var zone = (row - 1) * 7 + col;
                drawCell((col - 1) * cellW, (row - 1) * cellH, cellW, cellH, byZone[zone]);
            }
        }
        // GK row, centered, below the grid.
        var gkW = cellW * 1.3, gkX = (cw - gkW) / 2;
        drawCell(gkX, gridH, gkW, gkH, byZone[64]);

        var tex = new w.THREE.CanvasTexture(c);
        tex.anisotropy = 4;
        return { texture: tex, aspect: cw / ch };
    }

    function goalLineZ(planeH, textureAspect) {
        return planeH * (0.5 - textureAspect * (2 / 70));
    }

    function heatmapZone(u, v) {
        if (u < 0 || u >= 1 || v <= 0 || v > 1) { return null; }
        var y = 1 - v;
        if (y >= 0.89) { return Math.abs(u - 0.5) <= 1.3 / 14 ? 64 : null; }
        return Math.floor(y / (0.89 / 9)) * 7 + Math.floor(u * 7) + 1;
    }

    function showDetail(zone, cells) {
        var readout = el('player-heat-detail');
        if (!readout) { return; }
        var cell = cells.find(function (item) { return item.zone === zone; });
        if (!cell) { return; }
        var labels = w.GM_PLAYER_HEATMAP_LABELS || {};
        readout.textContent = ['zone', 'base', 'bonusQ', 'bonusC', 'total'].map(function (key) {
            return (labels[key] || key) + ': ' + cell[key];
        }).join(' · ');
    }

    function buildScene(container, cells) {
        var T = w.THREE;
        var scene = new T.Scene();
        scene.background = new T.Color(0x0b1220);

        var wPx = Math.max(1, container.clientWidth);
        var hPx = Math.max(1, container.clientHeight || Math.round(wPx * 1.5));
        var camera = new T.PerspectiveCamera(35, wPx / hPx, 0.1, 100);
        // Steep, mostly top-down: a small tilt (not perfectly vertical) so the flat plane still
        // reads as a 3D object rather than an indistinguishable flat image. Distance sized so the
        // (portrait) plane fully fits the (portrait) container with margin on every side.
        camera.position.set(0, 12, 2.2);
        camera.lookAt(0, 0, 0);

        scene.add(new T.AmbientLight(0xffffff, 0.85));
        var dir = new T.DirectionalLight(0xffffff, 0.55);
        dir.position.set(3, 9, 4);
        scene.add(dir);

        var heat = heatmapTexture(cells);
        // heat.aspect = width/height of the texture (<1: portrait, narrower than tall) — multiply,
        // don't divide, or the plane comes out wider than tall and the camera crops the sides.
        var planeH = 6, planeW = planeH * heat.aspect;
        var plane = new T.Mesh(
            new T.PlaneGeometry(planeW, planeH),
            new T.MeshBasicMaterial({ map: heat.texture })
        );
        plane.rotation.x = -Math.PI / 2;
        scene.add(plane);

        // The painted end line is inset by 2/70 of texture width, not at the plane edge.
        var endLineZ = goalLineZ(planeH, heat.aspect);
        addGoal(scene, -endLineZ, planeW);
        addGoal(scene, endLineZ, planeW);
        addFlag(scene, -planeW / 2, -planeH / 2, planeW);
        addFlag(scene, planeW / 2, -planeH / 2, planeW);
        addFlag(scene, -planeW / 2, planeH / 2, planeW);
        addFlag(scene, planeW / 2, planeH / 2, planeW);

        var renderer = new T.WebGLRenderer({ antialias: true });
        renderer.setPixelRatio(w.devicePixelRatio || 1);
        renderer.setSize(wPx, hPx);
        container.innerHTML = '';
        container.appendChild(renderer.domElement);
        var ray = new T.Raycaster();
        var pointer = new T.Vector2();
        var inspect = function (event) {
            var rect = renderer.domElement.getBoundingClientRect();
            pointer.set((event.clientX - rect.left) / rect.width * 2 - 1, 1 - (event.clientY - rect.top) / rect.height * 2);
            ray.setFromCamera(pointer, camera);
            var hit = ray.intersectObject(plane)[0];
            if (hit) { showDetail(heatmapZone(hit.uv.x, hit.uv.y), cells); }
        };
        renderer.domElement.addEventListener('pointermove', inspect);
        renderer.domElement.addEventListener('click', inspect);
        var resize = function () {
            if (!active) { return; }
            var width = Math.max(1, container.clientWidth), height = Math.max(1, container.clientHeight);
            camera.aspect = width / height;
            camera.updateProjectionMatrix();
            renderer.setSize(width, height);
            renderer.render(scene, camera);
        };
        var observer = w.ResizeObserver ? new w.ResizeObserver(resize) : null;
        if (observer) { observer.observe(container); }
        var fail = function (event) { event.preventDefault(); active = false; disposeScene(); setAvailable(false); };
        renderer.domElement.addEventListener('webglcontextlost', fail);
        disposeScene = function () {
            if (observer) { observer.disconnect(); }
            renderer.domElement.removeEventListener('pointermove', inspect);
            renderer.domElement.removeEventListener('click', inspect);
            renderer.domElement.removeEventListener('webglcontextlost', fail);
            scene.traverse(function (object) {
                if (object.geometry) { object.geometry.dispose(); }
                if (object.material) {
                    if (object.material.map) { object.material.map.dispose(); }
                    object.material.dispose();
                }
            });
            renderer.dispose();
            container.innerHTML = '';
            disposeScene = function () {};
        };
        renderer.render(scene, camera);
    }

    function setAvailable(available) {
        var wrap3d = el('player-heat-3d-wrap');
        if (wrap3d) { wrap3d.hidden = !available; }
        var message = el('player-heat-unavailable');
        if (message) { message.hidden = available; }
        var values = el('player-heat-values');
        if (values) { values.open = !available; }
    }

    function activate() {
        var container = el('player-heat-3d-canvas');
        var cells = w.GM_PLAYER_HEATMAP;
        if (!container || !Array.isArray(cells)) { return; }
        active = true;
        if (loading) { return; }
        var build = function () {
            try {
                setAvailable(true);
                buildScene(container, cells);
            } catch (e) {
                active = false;
                disposeScene();
                setAvailable(false);
            }
        };
        if (threeReady) { build(); return; }
        loading = true;
        loadThree(function () {
            loading = false; threeReady = true;
            if (active) { build(); }
        }, function () {
            loading = false;
            active = false; setAvailable(false);
        });
    }

    function wire() {
        if (!el('player-heat-3d-canvas') || !Array.isArray(w.GM_PLAYER_HEATMAP)) { return; }
        if (d.querySelectorAll) {
            d.querySelectorAll('[data-heat-zone]').forEach(function (row) {
                row.addEventListener('focus', function () { showDetail(Number(row.dataset.heatZone), w.GM_PLAYER_HEATMAP); });
            });
        }
        if (w.addEventListener) {
            w.addEventListener('pagehide', function () { active = false; disposeScene(); setAvailable(false); });
            w.addEventListener('pageshow', function (event) { if (event.persisted && hasWebGL()) { activate(); } });
        }
        if (!hasWebGL()) { setAvailable(false); return; }
        activate();
    }

    if (d.readyState === 'loading') {
        d.addEventListener('DOMContentLoaded', wire);
    } else {
        wire();
    }
}(window, document));
