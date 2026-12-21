/**
 * SIP-0271 step 2 — Club infrastructure 3D objects (in-browser Three.js, no Unreal needed).
 *
 * Ports the SAME per-level rules already implemented in
 * components/InfrastructureImageHelper::infraSvg()/emblem() (SIP-0239) to simple 3D geometry
 * instead of inline SVG: building body grows in floors with level, windows grow in columns, a
 * per-type emblem (medical cross, physio wave, training pitch, lab flask, academy badge, media
 * mic) sits on a roof plaque, a gold flag appears near max level, an empty plot (level 0) is a
 * bare marked lot. Same thresholds, same accent colours (TYPE_ACCENT) — no new rules invented.
 *
 * 3D replaces the SVG entirely (no toggle), same choice already made for /stadium/view (SIP-0271
 * part 1). One Three.js load for the whole page, then one small static scene/renderer per
 * building card (no continuous render loop — these don't move).
 */
(function (w, d) {
    'use strict';

    var THREE_URL = '/bundles/three/three-0.128.0.min.js';
    var loading = false;
    var threeReady = false;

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

    // Same palette as InfrastructureImageHelper::TYPE_ACCENT — not reinvented.
    var ACCENT = {
        medical_center: '#ef4444',
        physio_room: '#22c55e',
        training_fields: '#16a34a',
        performance_lab: '#3b82f6',
        academy_support: '#a855f7',
        media_room: '#f59e0b'
    };

    // Mechanical port of InfrastructureImageHelper::emblem()'s per-type SVG path to Canvas2D:
    // same shape, same accent colour, no new glyph invented.
    function drawEmblem(g, type, cx, cy, accent) {
        g.strokeStyle = accent; g.fillStyle = accent; g.lineWidth = 2;
        switch (type) {
            case 'medical_center':
                g.fillRect(cx - 2, cy - 6, 4, 12);
                g.fillRect(cx - 6, cy - 2, 12, 4);
                break;
            case 'physio_room':
                g.beginPath();
                g.moveTo(cx - 6, cy);
                g.quadraticCurveTo(cx, cy - 8, cx + 6, cy);
                g.stroke();
                break;
            case 'training_fields':
                g.strokeRect(cx - 7, cy - 4, 14, 8);
                g.beginPath(); g.moveTo(cx, cy - 4); g.lineTo(cx, cy + 4); g.stroke();
                break;
            case 'performance_lab':
                g.beginPath();
                g.moveTo(cx - 3, cy - 6); g.lineTo(cx - 3, cy - 2);
                g.lineTo(cx - 7, cy + 6); g.lineTo(cx + 7, cy + 6);
                g.lineTo(cx + 3, cy - 2); g.lineTo(cx + 3, cy - 6);
                g.closePath(); g.stroke();
                break;
            case 'academy_support':
                g.beginPath();
                g.moveTo(cx, cy - 6); g.lineTo(cx + 8, cy - 2);
                g.lineTo(cx, cy + 2); g.lineTo(cx - 8, cy - 2);
                g.closePath(); g.fill();
                break;
            case 'media_room':
                g.beginPath(); g.arc(cx, cy + 3, 2, 0, Math.PI * 2); g.fill();
                g.beginPath(); g.arc(cx, cy, 5, Math.PI, 0); g.stroke();
                g.beginPath(); g.arc(cx, cy, 8, Math.PI, 0); g.stroke();
                break;
            default:
                g.beginPath(); g.arc(cx, cy, 3, 0, Math.PI * 2); g.fill();
        }
    }

    // Light facade, glazing and type emblem; window density follows the existing level rules.
    function buildingTexture(T, type, level, floors) {
        var cw = 256, ch = 320;
        var c = d.createElement('canvas'); c.width = cw; c.height = ch;
        var g = c.getContext('2d');
        var accent = ACCENT[type] || '#f59e0b';

        g.fillStyle = '#e7e5df'; g.fillRect(0, 0, cw, ch);
        g.fillStyle = '#d2d4d2'; g.fillRect(4, 4, cw - 8, ch - 8);
        g.strokeStyle = accent; g.lineWidth = 4; g.strokeRect(4, 4, cw - 8, ch - 8);

        // SIP-0239 formula: cols = min(4, 2 + intdiv(level, 2)).
        var cols = Math.min(4, 2 + Math.floor(level / 2));
        var floorH = (ch - 36) / floors;
        g.globalAlpha = 0.85;
        g.fillStyle = '#436576';
        for (var r = 0; r < floors; r++) {
            for (var col = 0; col < cols; col++) {
                var wx = cols === 1 ? cw / 2 - 4 : 10 + col * ((cw - 20) / Math.max(1, cols - 1)) - 4;
                var wy = 32 + r * floorH;
                g.fillRect(wx, wy, 18, Math.max(4, floorH - 10));
            }
        }
        g.globalAlpha = 1;

        // Roof plaque with the type's emblem.
        g.fillStyle = '#f7f7f2';
        g.beginPath(); g.arc(cw / 2, 18, 14, 0, Math.PI * 2); g.fill();
        g.strokeStyle = accent; g.lineWidth = 2; g.stroke();
        drawEmblem(g, type, cw / 2, 18, accent);

        var tex = new T.CanvasTexture(c);
        tex.encoding = T.sRGBEncoding;
        return tex;
    }

    // Bug report (2026-10-01, screenshot): all 6 types were the same box with a flat roof — only
    // the wall colour/emblem differed, so they read as interchangeable "crates", not distinct
    // buildings. Each type now gets its own body/roof shape plus ONE real distinguishing prop
    // (concrete references researched per type — see "Revisione" in SIP-0271): medical = flat roof
    // + a large red cross + entrance canopy; physio = a shorter body + a glass wall + a recovery
    // pool beside it; training_fields = no building at all, a pitch patch with a goal and (from
    // level 3) a corner floodlight; performance_lab = a single-pitch sloped roof + blue glass + a
    // roof-mounted screen panel; academy_support = a gabled (two-slope) roof + a flagpole; media_room
    // = a flat roof + a tilted satellite dish + an antenna mast. `buildingTexture()` (windows +
    // emblem roundel) still dresses every boxy body, unchanged — only the shape/props are new.

    function addBoxBody(T, scene, type, level, floors, bodyW, bodyD, bodyH) {
        var mat = new T.MeshStandardMaterial({ map: buildingTexture(T, type, level, floors), roughness: 0.85 });
        var roof = new T.MeshStandardMaterial({ color: 0xa7b2b8, metalness: 0.15, roughness: 0.65 });
        var body = new T.Mesh(new T.BoxGeometry(bodyW, bodyH, bodyD), [mat, mat, roof, roof, mat, mat]);
        body.position.y = bodyH / 2;
        scene.add(body);
        return body;
    }

    function buildMedicalCenter(T, scene, type, level, floors) {
        var bodyW = 1.1, bodyD = 0.85, bodyH = floors * 0.28;
        addBoxBody(T, scene, type, level, floors, bodyW, bodyD, bodyH);
        var crossMat = new T.MeshStandardMaterial({ color: 0xef4444, emissive: 0x7f1d1d, emissiveIntensity: 0.3 });
        var vBar = new T.Mesh(new T.BoxGeometry(0.1, 0.35, 0.03), crossMat);
        vBar.position.set(0, bodyH * 0.6, bodyD / 2 + 0.02);
        scene.add(vBar);
        var hBar = new T.Mesh(new T.BoxGeometry(0.35, 0.1, 0.03), crossMat);
        hBar.position.set(0, bodyH * 0.6, bodyD / 2 + 0.02);
        scene.add(hBar);
        var canopy = new T.Mesh(new T.BoxGeometry(0.5, 0.03, 0.25), new T.MeshStandardMaterial({ color: 0xe5e7eb }));
        canopy.position.set(0, 0.32, bodyD / 2 + 0.15);
        scene.add(canopy);
        var postMat = new T.MeshStandardMaterial({ color: 0x9ca3af });
        [-0.2, 0.2].forEach(function (dx) {
            var post = new T.Mesh(new T.CylinderGeometry(0.02, 0.02, 0.3, 6), postMat);
            post.position.set(dx, 0.15, bodyD / 2 + 0.25);
            scene.add(post);
        });
    }

    function buildPhysioRoom(T, scene, type, level, floors) {
        var bodyW = 1.1, bodyD = 0.85, bodyH = Math.max(0.3, (floors - 1) * 0.22 + 0.3);
        addBoxBody(T, scene, type, level, floors, bodyW, bodyD, bodyH);
        var glass = new T.Mesh(new T.PlaneGeometry(bodyW * 0.8, bodyH * 0.7),
            new T.MeshStandardMaterial({ color: 0x67e8f9, transparent: true, opacity: 0.35, roughness: 0.1 }));
        glass.position.set(0, bodyH / 2, bodyD / 2 + 0.01);
        scene.add(glass);
        var pool = new T.Mesh(new T.BoxGeometry(0.6, 0.03, 0.45), new T.MeshStandardMaterial({ color: 0x0ea5e9, roughness: 0.2 }));
        pool.position.set(bodyW / 2 + 0.4, 0.015, 0);
        scene.add(pool);
    }

    function buildTrainingFields(T, scene, level) {
        var lineMat = new T.MeshBasicMaterial({ color: 0xffffff });
        var centerLine = new T.Mesh(new T.PlaneGeometry(1.6, 0.02), lineMat);
        centerLine.rotation.x = -Math.PI / 2;
        centerLine.position.set(0, 0.01, 0);
        scene.add(centerLine);
        var postMat = new T.MeshStandardMaterial({ color: 0xf8fafc });
        var postH = 0.22, postSpan = 0.45;
        [-postSpan / 2, postSpan / 2].forEach(function (dx) {
            var post = new T.Mesh(new T.CylinderGeometry(0.015, 0.015, postH, 6), postMat);
            post.position.set(dx, postH / 2, 0.75);
            scene.add(post);
        });
        var bar = new T.Mesh(new T.CylinderGeometry(0.015, 0.015, postSpan, 6), postMat);
        bar.rotation.z = Math.PI / 2;
        bar.position.set(0, postH, 0.75);
        scene.add(bar);
        if (level >= 2) {
            [-postSpan / 2, postSpan / 2].forEach(function (dx) {
                var post = new T.Mesh(new T.CylinderGeometry(0.015, 0.015, postH, 6), postMat);
                post.position.set(dx, postH / 2, -0.75);
                scene.add(post);
            });
            var secondBar = new T.Mesh(new T.CylinderGeometry(0.015, 0.015, postSpan, 6), postMat);
            secondBar.rotation.z = Math.PI / 2;
            secondBar.position.set(0, postH, -0.75);
            scene.add(secondBar);
        }
        if (level >= 3) {
            var poleH = 0.6;
            var pole = new T.Mesh(new T.CylinderGeometry(0.02, 0.02, poleH, 6), new T.MeshStandardMaterial({ color: 0x9ca3af }));
            pole.position.set(0.9, poleH / 2, 0.75);
            scene.add(pole);
            var head = new T.Mesh(new T.BoxGeometry(0.12, 0.06, 0.04),
                new T.MeshStandardMaterial({ color: 0xf59e0b, emissive: 0xf59e0b, emissiveIntensity: 0.5 }));
            head.position.set(0.9, poleH, 0.75);
            scene.add(head);
        }
        if (level >= 4) {
            var shelter = new T.Mesh(new T.BoxGeometry(0.6, 0.05, 0.25),
                new T.MeshStandardMaterial({ color: 0x94a3b8 }));
            shelter.position.set(-1, 0.22, 0);
            scene.add(shelter);
            var bench = new T.Mesh(new T.BoxGeometry(0.55, 0.1, 0.15),
                new T.MeshStandardMaterial({ color: 0x2563eb }));
            bench.position.set(-1, 0.05, 0);
            scene.add(bench);
        }
    }

    function buildPerformanceLab(T, scene, type, level, floors) {
        var bodyW = 1.1, bodyD = 0.85, bodyH = floors * 0.26;
        addBoxBody(T, scene, type, level, floors, bodyW, bodyD, bodyH);
        var roof = new T.Mesh(new T.PlaneGeometry(bodyW + 0.1, 0.95),
            new T.MeshStandardMaterial({ color: 0x1e3a8a, roughness: 0.5, side: T.DoubleSide }));
        roof.rotation.x = Math.PI / 2 - 0.5;
        roof.position.set(0, bodyH + 0.12, 0.1);
        scene.add(roof);
        var glass = new T.Mesh(new T.PlaneGeometry(bodyW * 0.7, bodyH * 0.6),
            new T.MeshStandardMaterial({ color: 0x3b82f6, transparent: true, opacity: 0.35 }));
        glass.position.set(0, bodyH * 0.5, bodyD / 2 + 0.01);
        scene.add(glass);
        var screen = new T.Mesh(new T.BoxGeometry(0.3, 0.18, 0.02),
            new T.MeshStandardMaterial({ color: 0x0f172a, emissive: 0x1d4ed8, emissiveIntensity: 0.25 }));
        screen.position.set(0.25, bodyH + 0.3, -0.1);
        screen.rotation.x = -0.3;
        scene.add(screen);
    }

    function buildAcademySupport(T, scene, type, level, floors, accent) {
        var bodyW = 1.0, bodyD = 0.8, bodyH = floors * 0.26;
        addBoxBody(T, scene, type, level, floors, bodyW, bodyD, bodyH);
        var roofH = 0.18, halfW = bodyW / 2;
        var slopeLen = Math.sqrt(halfW * halfW + roofH * roofH);
        var angle = Math.atan2(roofH, halfW);
        var roofMat = new T.MeshStandardMaterial({ color: 0x581c87, roughness: 0.6, side: T.DoubleSide });
        [1, -1].forEach(function (sign) {
            var slab = new T.Mesh(new T.BoxGeometry(slopeLen, 0.03, bodyD + 0.06), roofMat);
            slab.position.set(sign * halfW / 2, bodyH + roofH / 2, 0);
            slab.rotation.z = sign * angle;
            scene.add(slab);
        });
        var pole = new T.Mesh(new T.CylinderGeometry(0.015, 0.015, 0.35, 6), new T.MeshStandardMaterial({ color: 0xe5e7eb }));
        pole.position.set(bodyW / 2 - 0.1, bodyH + roofH + 0.175, 0.2);
        scene.add(pole);
        var flag = new T.Mesh(new T.PlaneGeometry(0.16, 0.1), new T.MeshBasicMaterial({ color: accent, side: T.DoubleSide }));
        flag.position.set(bodyW / 2 - 0.02, bodyH + roofH + 0.3, 0.2);
        scene.add(flag);
    }

    function buildMediaRoom(T, scene, type, level, floors) {
        var bodyW = 1.1, bodyD = 0.85, bodyH = floors * 0.26;
        addBoxBody(T, scene, type, level, floors, bodyW, bodyD, bodyH);
        var dish = new T.Mesh(new T.CylinderGeometry(0.16, 0.02, 0.08, 16, 1, true),
            new T.MeshStandardMaterial({ color: 0xe5e7eb, side: T.DoubleSide, roughness: 0.5 }));
        dish.rotation.x = Math.PI / 2 + 0.5;
        dish.position.set(-0.25, bodyH + 0.15, 0);
        scene.add(dish);
        var feed = new T.Mesh(new T.BoxGeometry(0.03, 0.03, 0.12), new T.MeshStandardMaterial({ color: 0x374151 }));
        feed.position.set(-0.25, bodyH + 0.28, 0.1);
        feed.rotation.x = 0.5;
        scene.add(feed);
        var mast = new T.Mesh(new T.CylinderGeometry(0.012, 0.012, 0.45, 6), new T.MeshStandardMaterial({ color: 0x9ca3af }));
        mast.position.set(0.3, bodyH + 0.225, -0.1);
        scene.add(mast);
    }

    function buildTypedInfrastructure(T, scene, type, level, maxLevel) {
        // SIP-0289 #7 (revised 2026-12-19 — user preferred wider over taller): the main
        // tower stops growing at level 5, same cap as before DEP-09 (Math.min(5, level+1)).
        // Levels 6-10 instead grow a second wing sideways (see below), so the progression
        // stays visible without the main body/windows/roof/emblem ever changing proportions.
        var floors = Math.min(5, level + 1);
        // Wing height also used to grow forever with level; freeze it at the level-5 value
        // so "taller" stops exactly where the main tower stops, and only width keeps growing.
        var heightLevel = Math.min(level, 5);
        var accent = ACCENT[type] || '#f59e0b';
        switch (type) {
            case 'physio_room': buildPhysioRoom(T, scene, type, level, floors); break;
            case 'training_fields': buildTrainingFields(T, scene, level); break;
            case 'performance_lab': buildPerformanceLab(T, scene, type, level, floors); break;
            case 'academy_support': buildAcademySupport(T, scene, type, level, floors, accent); break;
            case 'media_room': buildMediaRoom(T, scene, type, level, floors); break;
            case 'medical_center':
            default:
                buildMedicalCenter(T, scene, type, level, floors);
        }
        var wingH = 0.35 + heightLevel * 0.06;
        if (level >= 3 && type !== 'training_fields') {
            var wing = addBoxBody(T, scene, type, level, 2, 0.5, 0.65, wingH);
            wing.position.set(-0.75, wingH / 2, 0);
        }
        if (level >= 6 && type !== 'training_fields') {
            // SIP-0289 #7: a second wing on the opposite side, whose WIDTH (not height)
            // grows with level 6-10 — the building gets wider, not taller, past level 5.
            // Its inner edge stays fixed against the main body (same spot the old
            // level>=3 wing's outer edge would sit if mirrored); only the outer edge
            // moves outward as level rises, so this never overlaps the main body.
            var wideW = 0.3 + (level - 5) * 0.08;
            var wideWing = addBoxBody(T, scene, type, level, 2, wideW, 0.65, wingH);
            wideWing.position.set(0.75 + (wideW - 0.5) / 2, wingH / 2, 0);
        }
        if (level >= maxLevel && type !== 'training_fields') {
            var solar = new T.Mesh(new T.BoxGeometry(0.35, 0.04, 0.24),
                new T.MeshStandardMaterial({ color: 0x2563eb, metalness: 0.3, roughness: 0.3 }));
            solar.position.set(-0.75, wingH + 0.05, 0);
            solar.rotation.z = -0.15;
            scene.add(solar);
        }
    }

    w.GMInfrastructure3D = { build: buildTypedInfrastructure };

    function buildScene(container, type, level, maxLevel) {
        var T = w.THREE;
        var lvl = Math.max(0, level);

        var scene = new T.Scene();
        scene.background = new T.Color(0x0b1220);

        // Bug report (2026-10-01): the container used to collapse to 0 width (CSS: max-width
        // without a width, inside a column flex card — fixed in the view), producing a 1x1 canvas
        // that rendered but was invisible. Falling back to a real default instead of 1px here too,
        // so a future CSS regression degrades to "wrong size" rather than "invisible".
        var wPx = container.clientWidth || 160;
        var hPx = container.clientHeight || wPx;

        scene.add(new T.AmbientLight(0xffffff, 0.85));
        var dir = new T.DirectionalLight(0xffffff, 0.55);
        dir.position.set(3, 5, 2);
        scene.add(dir);

        var ground = new T.Mesh(new T.PlaneGeometry(4, 4),
            new T.MeshStandardMaterial({ color: type === 'training_fields' ? 0x15803d : 0x111827, roughness: 1 }));
        ground.rotation.x = -Math.PI / 2;
        scene.add(ground);

        // SIP-0289 #7: built content goes in its own Group, kept separate from the ground
        // plane, so the camera fit below measures only what actually grows with level —
        // the 4x4 ground is an intentionally oversized backdrop (always wider than any
        // building) and would otherwise anchor every shot to its own footprint instead.
        var content = new T.Group();
        scene.add(content);

        if (lvl <= 0) {
            // Empty plot (infraSvg(): dashed rectangle + a plus sign) — a bare marked lot, same for
            // every type (nothing to distinguish yet — nothing has been built).
            var plot = new T.Mesh(new T.BoxGeometry(1.4, 0.03, 0.9),
                new T.MeshStandardMaterial({ color: 0x374151, roughness: 1 }));
            plot.position.y = 0.015;
            content.add(plot);
            var markerMat = new T.MeshStandardMaterial({ color: 0x6b7280 });
            var vBar = new T.Mesh(new T.BoxGeometry(0.04, 0.28, 0.04), markerMat);
            vBar.position.y = 0.16; content.add(vBar);
            var hBar = new T.Mesh(new T.BoxGeometry(0.18, 0.04, 0.04), markerMat);
            hBar.position.y = 0.2; content.add(hBar);
        } else {
            buildTypedInfrastructure(T, content, type, lvl, maxLevel);
        }

        // SIP-0289 #7: the camera used to sit at a fixed position/target tuned for the old
        // 5-floor cap. Levels 6-10 can now be noticeably wider (the sideways wing grows
        // instead of the tower), so fit the camera to the built content's real bounding box
        // instead — distance is floored at the original fixed camera's own distance from the
        // origin, so levels 0-5 render pixel-identical to before; only the wider level 6-10
        // footprint pulls the camera back further. Generic to any growth axis, so it would
        // keep working even if a future change grew height again instead of width.
        var box = new T.Box3().setFromObject(content);
        var size = box.getSize(new T.Vector3());
        var center = box.getCenter(new T.Vector3());
        var span = Math.max(size.y, size.x, size.z * 0.6);
        var dist = Math.max(4.7043, span * 2.3);
        var camDir = new T.Vector3(2.6, 2.4, 3.1).normalize();
        var camera = new T.PerspectiveCamera(42, wPx / hPx, 0.1, 50);
        camera.position.copy(camDir.multiplyScalar(dist));
        camera.lookAt(center.x, Math.max(0.8, center.y * 0.65), center.z);

        var renderer = new T.WebGLRenderer({ antialias: true });
        renderer.setPixelRatio(w.devicePixelRatio || 1);
        renderer.setSize(wPx, hPx);
        container.appendChild(renderer.domElement);
        renderer.render(scene, camera);
    }

    function showUnavailable(container) {
        container.textContent = '3D non disponibile su questo browser.';
        container.style.display = 'flex';
        container.style.alignItems = 'center';
        container.style.justifyContent = 'center';
        container.style.color = '#94a3b8';
        container.style.fontSize = '.72rem';
        container.style.textAlign = 'center';
        container.style.padding = '.5rem';
    }

    function initAll() {
        var nodes = d.querySelectorAll('.infra-3d-wrap');
        if (!nodes.length) { return; }
        if (!hasWebGL()) {
            nodes.forEach(showUnavailable);
            return;
        }
        var build = function () {
            nodes.forEach(function (container) {
                buildScene(
                    container,
                    container.getAttribute('data-infra-type'),
                    parseInt(container.getAttribute('data-infra-level'), 10) || 0,
                    parseInt(container.getAttribute('data-infra-max-level'), 10) || 0
                );
            });
        };
        if (threeReady) { build(); return; }
        if (loading) { return; }
        loading = true;
        loadThree(function () {
            loading = false; threeReady = true;
            build();
        }, function () {
            loading = false;
            nodes.forEach(showUnavailable);
        });
    }

    if (d.readyState === 'loading') {
        d.addEventListener('DOMContentLoaded', initAll);
    } else {
        initAll();
    }
}(window, document));
