/**
 * SIP-0264 / SIP-0271 — Stadium 3D view (in-browser Three.js, no Unreal needed).
 *
 * Ports the SAME per-level rules already implemented in
 * components/InfrastructureImageHelper::stadiumSvg() (SIP-0239) to simple 3D geometry instead of
 * inline SVG: stand height grows with level, a second stand tier from level 2, floodlights from
 * level 3, a roof from level 4, a big screen from level 5, gold trim from level 6. Same level
 * thresholds, same data (window.GM_STADIUM_LEVEL), just rendered as 3D primitives — no new rules
 * invented.
 *
 * SIP-0271 redesign: the 3D view is now the ONLY rendering (no 2D/toggle, no manual camera
 * sliders — fixed camera, close to top-down, so the seats/external shape read clearly without
 * requiring the manager to find the right angle). The pitch and stand are built around an actual
 * RECTANGLE (SIP-0215/pitch-3d.js's own length:width ratio), not a circle — a football pitch is
 * rectangular. Stands use concrete terraces and instanced seat pans/backs; the exterior facade
 * has separate window panels. Seats are not painted onto vertical walls.
 *
 * SIP-0279 step 2: the 7 purchasable stadium amenities (parking, museum, shopping mall, gates,
 * roof upgrade, heated pitch, screen upgrade) are rendered INSIDE this same scene/canvas, not as
 * separate per-card previews (that was the step-1 interim, now replaced) — each one occupies its
 * own clear patch of ground around the bowl so it never overlaps the pitch, the stand, or another
 * amenity, and each grows in detail across its 3 levels (window.GM_STADIUM_AMENITIES, a
 * {type: level} map; level 0 = not built = nothing drawn).
 */
(function (w, d) {
    'use strict';

    var THREE_URL = '/bundles/three/three-0.128.0.min.js';
    var loading = false;
    var threeReady = false;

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

    // SIP-0271: fixed camera, close to top-down — no more manual sliders. Elevation angle
    // atan(camY/camZ) ~= 52 degrees (was ~25 degrees, a pitch-side shot); camRot=0 keeps the pitch
    // rectangle aligned with the viewport instead of skewed into a diamond, closer to how real
    // stadium aerials are usually framed. Revised after a first visual check (2026-10-01): the
    // steeper 68-degree version looked near-vertical and made the stand's bulk hard to read.
    var camY = 13, camZ = 10, camRot = 0;

    var renderer = null, scene = null, camera = null;

    function updateCamera() {
        if (!camera || !renderer || !scene) { return; }
        var a = camRot * Math.PI / 180;
        var T = w.THREE;
        var bounds = new T.Box3().setFromObject(scene);
        var center = bounds.getCenter(new T.Vector3());
        var direction = new T.Vector3(Math.sin(a) * camZ, camY, Math.cos(a) * camZ).normalize();
        camera.position.copy(center).add(direction);
        camera.lookAt(center);
        // Fit all campus corners, including the exterior buildings, on every resize.
        var inverseRotation = camera.quaternion.clone().invert();
        var tanY = Math.tan(camera.fov * Math.PI / 360);
        var tanX = tanY * camera.aspect;
        var distance = 1;
        [bounds.min.x, bounds.max.x].forEach(function (x) {
            [bounds.min.y, bounds.max.y].forEach(function (y) {
                [bounds.min.z, bounds.max.z].forEach(function (z) {
                    var point = new T.Vector3(x, y, z).sub(center).applyQuaternion(inverseRotation);
                    distance = Math.max(distance, point.z + Math.max(Math.abs(point.x) / tanX, Math.abs(point.y) / tanY));
                });
            });
        });
        camera.position.copy(center).addScaledVector(direction, distance * 1.12);
        camera.lookAt(center);
        renderer.render(scene, camera);
    }

    // Pitch texture: border + halfway line + centre circle, sized to an actual rectangle
    // (halfX = width/2, halfZ = length/2) instead of the old circle-shaped canvas.
    function pitchTexture(T, halfX, halfZ) {
        var scale = 160;
        var cw = Math.max(2, Math.round(halfX * 2 * scale));
        var ch = Math.max(2, Math.round(halfZ * 2 * scale));
        var c = d.createElement('canvas'); c.width = cw; c.height = ch;
        var g = c.getContext('2d');
        for (var stripe = 0; stripe < 12; stripe++) {
            g.fillStyle = stripe % 2 ? '#318653' : '#287a47';
            g.fillRect(0, stripe * ch / 12, cw, ch / 12);
        }
        g.strokeStyle = 'rgba(255,255,255,.9)'; g.lineWidth = 3;
        g.strokeRect(4, 4, cw - 8, ch - 8);
        [4, ch - 4].forEach(function (z) {
            var sign = z < ch / 2 ? 1 : -1;
            g.strokeRect(cw * 0.2, z, cw * 0.6, sign * ch * 0.16);
            g.strokeRect(cw * 0.36, z, cw * 0.28, sign * ch * 0.055);
        });
        g.beginPath(); g.moveTo(4, ch / 2); g.lineTo(cw - 4, ch / 2); g.stroke();
        g.beginPath(); g.arc(cw / 2, ch / 2, Math.min(cw, ch) * 0.18, 0, Math.PI * 2); g.stroke();
        var texture = new T.CanvasTexture(c);
        texture.encoding = T.sRGBEncoding;
        return texture;
    }

    function lawnTexture(T) {
        var canvas = d.createElement('canvas'); canvas.width = canvas.height = 512;
        var ctx = canvas.getContext('2d');
        ctx.fillStyle = '#739367'; ctx.fillRect(0, 0, 512, 512);
        var seed = 271;
        for (var i = 0; i < 12000; i++) {
            ctx.fillStyle = i % 2 ? 'rgba(36,72,40,.12)' : 'rgba(203,220,164,.18)';
            seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
            var x = (seed >>> 16) & 511;
            seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
            ctx.fillRect(x, (seed >>> 16) & 511, 2, 2);
        }
        var texture = new T.CanvasTexture(canvas);
        texture.wrapS = texture.wrapT = T.RepeatWrapping;
        texture.repeat.set(4, 4);
        texture.encoding = T.sRGBEncoding;
        return texture;
    }

    function buildSeatingTier(T, scene, innerX, innerZ, radius, rows, depth, rise, baseY) {
        var concrete = new T.MeshStandardMaterial({ color: 0xc9cdd0, roughness: 0.95 });
        var seats = [];
        for (var row = 0; row < rows; row++) {
            var offset = (row + 1) * depth;
            var step = new T.Mesh(roundedRingGeometry(T, innerX + offset, innerZ + offset,
                radius + offset, depth + 0.015, 0.07), concrete);
            step.rotation.x = -Math.PI / 2;
            step.position.y = baseY + row * rise;
            scene.add(step);
            var outline = roundedRectShape(T, innerX + offset - depth / 2,
                innerZ + offset - depth / 2, radius + offset - depth / 2);
            var points = outline.getSpacedPoints(Math.ceil((innerX + innerZ + offset * 2) * 4 / 0.15));
            points.slice(0, -1).forEach(function (p, index) {
                // Regular aisle gaps keep seating readable instead of a solid coloured band.
                if (index % 28 >= 25) { return; }
                seats.push({ x: p.x, z: p.y, y: baseY + row * rise + 0.08,
                    color: index % 56 < 8 ? 0xf0f2f1 : (row % 4 === 0 ? 0xe7b34d : 0x23789f) });
            });
        }
        var material = new T.MeshStandardMaterial({ roughness: 0.6 });
        var pans = new T.InstancedMesh(new T.BoxGeometry(0.105, 0.035, 0.105), material, seats.length);
        var backs = new T.InstancedMesh(new T.BoxGeometry(0.105, 0.105, 0.025), material, seats.length);
        pans.name = 'stadium:seat-pans'; backs.name = 'stadium:seat-backs';
        var dummy = new T.Object3D();
        seats.forEach(function (seat, index) {
            dummy.position.set(seat.x, seat.y, seat.z);
            dummy.lookAt(0, seat.y, 0);
            dummy.updateMatrix(); pans.setMatrixAt(index, dummy.matrix);
            dummy.translateZ(-0.04); dummy.position.y += 0.05;
            dummy.updateMatrix(); backs.setMatrixAt(index, dummy.matrix);
            var color = new T.Color(seat.color);
            pans.setColorAt(index, color); backs.setColorAt(index, color);
        });
        scene.add(pans); scene.add(backs);
    }

    function buildFacade(T, scene, halfX, halfZ, radius, height) {
        var shell = new T.Mesh(roundedRingGeometry(T, halfX, halfZ, radius, 0.12, height),
            new T.MeshStandardMaterial({ color: 0xe2e5e7, roughness: 0.75 }));
        shell.rotation.x = -Math.PI / 2;
        scene.add(shell);
        var points = roundedRectShape(T, halfX + 0.015, halfZ + 0.015, radius).getSpacedPoints(84);
        var windows = new T.InstancedMesh(new T.BoxGeometry(0.26, height * 0.5, 0.025),
            new T.MeshStandardMaterial({ color: 0x486f80, metalness: 0.35, roughness: 0.3 }), points.length - 1);
        windows.name = 'stadium:facade-windows';
        var dummy = new T.Object3D();
        points.slice(0, -1).forEach(function (p, index) {
            dummy.position.set(p.x, height * 0.42, p.y);
            dummy.lookAt(0, height * 0.42, 0); dummy.updateMatrix();
            windows.setMatrixAt(index, dummy.matrix);
        });
        scene.add(windows);
        [-1.4, 0, 1.4].forEach(function (x) {
            var door = new T.Mesh(new T.BoxGeometry(0.6, 0.42, 0.06),
                new T.MeshStandardMaterial({ color: 0x233f4b, roughness: 0.3, metalness: 0.2 }));
            door.position.set(x, 0.21, halfZ + 0.04); scene.add(door);
            var awning = new T.Mesh(new T.BoxGeometry(0.8, 0.055, 0.38),
                new T.MeshStandardMaterial({ color: 0xc1c9cb, metalness: 0.3, roughness: 0.5 }));
            awning.position.set(x, 0.47, halfZ + 0.13); scene.add(awning);
        });
    }

    function buildPitchGoals(T, scene, halfZ) {
        var white = new T.MeshStandardMaterial({ color: 0xf5f5ed, roughness: 0.5 });
        [-1, 1].forEach(function (sign) {
            var z = sign * (halfZ - 0.03);
            [-0.34, 0.34].forEach(function (x) {
                var post = new T.Mesh(new T.CylinderGeometry(0.018, 0.018, 0.3, 8), white);
                post.position.set(x, 0.15, z); scene.add(post);
            });
            var bar = new T.Mesh(new T.CylinderGeometry(0.018, 0.018, 0.7, 8), white);
            bar.rotation.z = Math.PI / 2; bar.position.set(0, 0.3, z); scene.add(bar);
            var net = new T.Mesh(new T.BoxGeometry(0.68, 0.28, 0.18),
                new T.MeshBasicMaterial({ color: 0xdde5df, wireframe: true, transparent: true, opacity: 0.5 }));
            net.position.set(0, 0.14, z + sign * 0.09); scene.add(net);
        });
    }

    // SIP-0271: seat-row texture for the stand walls — a repeating block pattern of coloured
    // "seats" (gold/blue/dark, app theme colours, not a specific team's) instead of a flat fill,
    // so the stand actually reads as rows of seats from the near-top-down camera.
    function seatTexture(T) {
        var cols = 24, rows = 6, cellW = 8, cellH = 8;
        var cw = cols * cellW, ch = rows * cellH;
        var c = d.createElement('canvas'); c.width = cw; c.height = ch;
        var g = c.getContext('2d');
        g.fillStyle = '#1f2937'; g.fillRect(0, 0, cw, ch);
        var palette = ['#f59e0b', '#1d4ed8', '#374151'];
        for (var r = 0; r < rows; r++) {
            for (var col = 0; col < cols; col++) {
                var block = Math.floor(col / 4) % palette.length;
                g.fillStyle = palette[block];
                g.fillRect(col * cellW + 1, r * cellH + 1, cellW - 2, cellH - 2);
            }
        }
        var tex = new T.CanvasTexture(c);
        tex.wrapS = tex.wrapT = T.RepeatWrapping;
        return tex;
    }

    // SIP-0271 revision (visual feedback: a rectangle of straight boxes reads as "too square" —
    // a real stadium bowl has rounded corners, close to an oval around the rectangular pitch).
    // Builds a rounded-rectangle outline (straight sides + quarter-circle corners) as a THREE.Shape,
    // used both as the ring's outer boundary and (smaller) as its inner hole.
    function roundedRectShape(T, halfX, halfZ, radius) {
        var r = Math.max(0.01, Math.min(radius, halfX, halfZ));
        var x0 = -halfX, x1 = halfX, y0 = -halfZ, y1 = halfZ;
        var shape = new T.Shape();
        shape.moveTo(x0 + r, y0);
        shape.lineTo(x1 - r, y0);
        shape.absarc(x1 - r, y0 + r, r, -Math.PI / 2, 0, false);
        shape.lineTo(x1, y1 - r);
        shape.absarc(x1 - r, y1 - r, r, 0, Math.PI / 2, false);
        shape.lineTo(x0 + r, y1);
        shape.absarc(x0 + r, y1 - r, r, Math.PI / 2, Math.PI, false);
        shape.lineTo(x0, y0 + r);
        shape.absarc(x0 + r, y0 + r, r, Math.PI, Math.PI * 1.5, false);
        return shape;
    }

    // A solid ring (outer rounded-rect minus a smaller inner rounded-rect hole), extruded to
    // `height` — the stand/trim/tier are all this same shape at different sizes, so the straight
    // sides and the rounded corners are ONE continuous surface, no seams between box and corner
    // pieces. Lies flat on the ground after rotation.x = -PI/2 (local extrude depth -> world Y).
    function roundedRingGeometry(T, outerHalfX, outerHalfZ, outerRadius, ringWidth, height) {
        var outer = roundedRectShape(T, outerHalfX, outerHalfZ, outerRadius);
        var innerHalfX = Math.max(0.05, outerHalfX - ringWidth);
        var innerHalfZ = Math.max(0.05, outerHalfZ - ringWidth);
        var innerRadius = Math.max(0.05, outerRadius - ringWidth);
        outer.holes.push(roundedRectShape(T, innerHalfX, innerHalfZ, innerRadius));
        return new T.ExtrudeGeometry(outer, { depth: height, bevelEnabled: false, curveSegments: 16 });
    }

    // ── SIP-0279 step 2: stadium amenities, rendered inside the SAME scene ──────────────────────
    // One detailed group per type, placed in a dedicated clear patch of ground around the bowl
    // (west side: parking; NE/SE exterior corners: museum/shopping mall; north/south exterior:
    // gates; east inner rim: screen upgrade; above the roof: roof upgrade; on the pitch: heated
    // pitch) so nothing ever overlaps. Each scales in piece-count/size across levels 1-3, same
    // level thresholds as ClubInfrastructure::COSTS/DAYS (3 levels) — no new rule invented.

    var AMENITY_ACCENT = { museum: '#eab308', shopping_mall: '#38bdf8' };

    // Building facade texture shared by museum/shopping_mall: wall + a window grid that grows
    // with level — same visual language as club-infrastructure-3d.js's buildingTexture(), kept
    // local here since this bundle doesn't depend on that one.
    function amenityBuildingTexture(T, accent, cols, floors) {
        var cw = 128, ch = 160;
        var c = d.createElement('canvas'); c.width = cw; c.height = ch;
        var g = c.getContext('2d');
        g.fillStyle = '#d9ddd9'; g.fillRect(0, 0, cw, ch);
        g.fillStyle = 'rgba(255,255,255,.05)'; g.fillRect(4, 4, cw - 8, ch - 8);
        g.strokeStyle = accent; g.lineWidth = 3; g.strokeRect(4, 4, cw - 8, ch - 8);
        var floorH = (ch - 12) / floors;
        g.globalAlpha = 0.85;
        g.fillStyle = '#52798b';
        for (var r = 0; r < floors; r++) {
            for (var col = 0; col < cols; col++) {
                var wx = cols === 1 ? cw / 2 - 5 : 10 + col * ((cw - 20) / Math.max(1, cols - 1)) - 5;
                var wy = 8 + r * floorH;
                g.fillRect(wx, wy, 10, Math.max(5, floorH - 8));
            }
        }
        g.globalAlpha = 1;
        return new T.CanvasTexture(c);
    }

    function parkingTexture(T, rows, cols) {
        var cellPx = 36;
        var cw = Math.max(2, rows * cellPx), ch = Math.max(2, cols * cellPx);
        var c = d.createElement('canvas'); c.width = cw; c.height = ch;
        var g = c.getContext('2d');
        g.fillStyle = '#27272a'; g.fillRect(0, 0, cw, ch);
        g.strokeStyle = 'rgba(250,204,21,.7)'; g.lineWidth = 2;
        var r2;
        for (r2 = 0; r2 <= rows; r2++) {
            g.beginPath(); g.moveTo(r2 * cellPx, 0); g.lineTo(r2 * cellPx, ch); g.stroke();
        }
        for (r2 = 0; r2 <= cols; r2++) {
            g.beginPath(); g.moveTo(0, r2 * cellPx); g.lineTo(cw, r2 * cellPx); g.stroke();
        }
        return new T.CanvasTexture(c);
    }

    // A small distinct car (body + cabin + 4 wheels), not a plain box.
    function buildCar(T, scene, x, z, color) {
        var body = new T.Mesh(new T.BoxGeometry(0.42, 0.14, 0.2), new T.MeshStandardMaterial({ color: color, roughness: 0.5 }));
        body.position.set(x, 0.09, z);
        scene.add(body);
        var cabin = new T.Mesh(new T.BoxGeometry(0.22, 0.1, 0.17), new T.MeshStandardMaterial({ color: 0x1f2937, roughness: 0.3 }));
        cabin.position.set(x - 0.02, 0.19, z);
        scene.add(cabin);
        var wheelMat = new T.MeshStandardMaterial({ color: 0x111827 });
        [[-0.14, -0.09], [-0.14, 0.09], [0.14, -0.09], [0.14, 0.09]].forEach(function (off) {
            var wheel = new T.Mesh(new T.CylinderGeometry(0.045, 0.045, 0.045, 10), wheelMat);
            wheel.rotation.z = Math.PI / 2;
            wheel.position.set(x + off[0], 0.045, z + off[1]);
            scene.add(wheel);
        });
    }

    // Level 1: 4 cars (1 row). Level 2: 8 cars (2 rows) + lit "P" sign. Level 3: 12 cars (3 rows).
    function buildParkingLot(T, scene, level, standHalfX) {
        var cols = 4, rows = level;
        var lotX = -(standHalfX + 1.6);
        var cellW = 0.5, cellD = 0.28;
        var ground = new T.Mesh(
            new T.PlaneGeometry(rows * cellW + 0.3, cols * cellD + 0.3),
            new T.MeshBasicMaterial({ map: parkingTexture(T, rows, cols) })
        );
        ground.rotation.x = -Math.PI / 2;
        ground.position.set(lotX, 0.005, 0);
        scene.add(ground);
        var colors = [0xef4444, 0x3b82f6, 0x22c55e, 0xf59e0b, 0xe5e7eb, 0x8b5cf6];
        var n = 0;
        for (var r = 0; r < rows; r++) {
            for (var c2 = 0; c2 < cols; c2++) {
                var xx = lotX + (r - (rows - 1) / 2) * cellW;
                var zz = (c2 - (cols - 1) / 2) * cellD;
                buildCar(T, scene, xx, zz, colors[n % colors.length]);
                n++;
            }
        }
        if (level >= 2) {
            var poleH = 0.5;
            var pole = new T.Mesh(new T.CylinderGeometry(0.02, 0.02, poleH, 6), new T.MeshStandardMaterial({ color: 0x9ca3af }));
            pole.position.set(lotX, poleH / 2, cols * cellD / 2 + 0.3);
            scene.add(pole);
            var sign = new T.Mesh(new T.BoxGeometry(0.16, 0.16, 0.02),
                new T.MeshStandardMaterial({ color: 0x1d4ed8, emissive: level >= 3 ? 0x1d4ed8 : 0x000000, emissiveIntensity: 0.5 }));
            sign.position.set(lotX, poleH, cols * cellD / 2 + 0.3);
            scene.add(sign);
        }
    }

    // NE exterior corner: a small classical building (pediment + columns), growing with level.
    function buildMuseum(T, scene, level, standHalfX, standHalfZ) {
        var accent = AMENITY_ACCENT.museum;
        var bodyW = 0.9 + level * 0.15, bodyD = 0.7, bodyH = 0.4;
        var x = standHalfX + 1.8, z = standHalfZ + 1.6;
        var body = new T.Mesh(new T.BoxGeometry(bodyW, bodyH, bodyD),
            new T.MeshStandardMaterial({ map: amenityBuildingTexture(T, accent, 2 + level, 2), roughness: 0.8 }));
        body.position.set(x, bodyH / 2, z);
        scene.add(body);
        var halfW = bodyW / 2, roofH = 0.16;
        var slopeLen = Math.sqrt(halfW * halfW + roofH * roofH);
        var angle = Math.atan2(roofH, halfW);
        var roofMat = new T.MeshStandardMaterial({ color: 0xe5e7eb, roughness: 0.6, side: T.DoubleSide });
        [1, -1].forEach(function (sign) {
            var slab = new T.Mesh(new T.BoxGeometry(slopeLen, 0.03, bodyD + 0.1), roofMat);
            slab.position.set(x + sign * halfW / 2, bodyH + roofH / 2, z);
            slab.rotation.z = sign * angle;
            scene.add(slab);
        });
        var colCount = level >= 2 ? 4 : 2;
        var colMat = new T.MeshStandardMaterial({ color: 0xf8fafc, roughness: 0.5 });
        for (var i = 0; i < colCount; i++) {
            var cx = x + (i - (colCount - 1) / 2) * (bodyW / colCount);
            var col = new T.Mesh(new T.CylinderGeometry(0.035, 0.035, bodyH, 10), colMat);
            col.position.set(cx, bodyH / 2, z + bodyD / 2 + 0.08);
            scene.add(col);
        }
        if (level >= 2) {
            var steps = new T.Mesh(new T.BoxGeometry(bodyW + 0.1, 0.04, 0.16), new T.MeshStandardMaterial({ color: 0xd1d5db }));
            steps.position.set(x, 0.02, z + bodyD / 2 + 0.2);
            scene.add(steps);
        }
        if (level >= 3) {
            var dome = new T.Mesh(new T.SphereGeometry(0.14, 12, 8, 0, Math.PI * 2, 0, Math.PI / 2),
                new T.MeshStandardMaterial({ color: 0xeab308, roughness: 0.4 }));
            dome.position.set(x, bodyH + roofH, z);
            scene.add(dome);
            var pole = new T.Mesh(new T.CylinderGeometry(0.012, 0.012, 0.3, 6), new T.MeshStandardMaterial({ color: 0x9ca3af }));
            pole.position.set(x + halfW - 0.05, bodyH + roofH + 0.15, z - bodyD / 2 + 0.05);
            scene.add(pole);
            var flag = new T.Mesh(new T.PlaneGeometry(0.14, 0.09), new T.MeshBasicMaterial({ color: accent, side: T.DoubleSide }));
            flag.position.set(x + halfW + 0.02, bodyH + roofH + 0.27, z - bodyD / 2 + 0.05);
            scene.add(flag);
        }
    }

    // SE exterior corner: a bigger modern glass-front block, growing with level.
    function buildShoppingMall(T, scene, level, standHalfX, standHalfZ) {
        var accent = AMENITY_ACCENT.shopping_mall;
        var bodyW = 1.3 + level * 0.2, bodyD = 0.9, bodyH = 0.5;
        var x = standHalfX + 0.7, z = -(standHalfZ + 1.6);
        var body = new T.Mesh(new T.BoxGeometry(bodyW, bodyH, bodyD),
            new T.MeshStandardMaterial({ map: amenityBuildingTexture(T, accent, 3 + level, 2), roughness: 0.7 }));
        body.position.set(x, bodyH / 2, z);
        scene.add(body);
        var glass = new T.Mesh(new T.PlaneGeometry(bodyW * 0.85, bodyH * 0.7),
            new T.MeshStandardMaterial({ color: 0x38bdf8, transparent: true, opacity: 0.35, roughness: 0.1 }));
        glass.position.set(x, bodyH * 0.5, z + bodyD / 2 + 0.01);
        scene.add(glass);
        var awning = new T.Mesh(new T.BoxGeometry(bodyW * 0.5, 0.03, 0.2), new T.MeshStandardMaterial({ color: accent }));
        awning.position.set(x, bodyH * 0.45, z + bodyD / 2 + 0.14);
        scene.add(awning);
        if (level >= 2) {
            var wing = new T.Mesh(new T.BoxGeometry(bodyW * 0.4, bodyH * 0.7, bodyD * 0.8),
                new T.MeshStandardMaterial({ map: amenityBuildingTexture(T, accent, 2, 1), roughness: 0.7 }));
            wing.position.set(x + bodyW / 2 + bodyW * 0.2, bodyH * 0.35, z);
            scene.add(wing);
            var sign = new T.Mesh(new T.BoxGeometry(bodyW * 0.5, 0.12, 0.03),
                new T.MeshStandardMaterial({ color: 0x0f172a, emissive: level >= 3 ? 0x38bdf8 : 0x000000, emissiveIntensity: 0.6 }));
            sign.position.set(x, bodyH + 0.08, z);
            scene.add(sign);
        }
        if (level >= 3) {
            var canopy = new T.Mesh(new T.BoxGeometry(bodyW * 0.6, 0.03, 0.3), new T.MeshStandardMaterial({ color: 0x9ca3af }));
            canopy.position.set(x, 0.28, z + bodyD / 2 + 0.4);
            scene.add(canopy);
            [-bodyW * 0.25, bodyW * 0.25].forEach(function (dx) {
                var post = new T.Mesh(new T.CylinderGeometry(0.02, 0.02, 0.28, 6), new T.MeshStandardMaterial({ color: 0x9ca3af }));
                post.position.set(x + dx, 0.14, z + bodyD / 2 + 0.4);
                scene.add(post);
            });
        }
    }

    // One gate arch (2 pillars + lintel), lanterns from level 2, a crest medallion at level 3.
    function buildGateArch(T, scene, x, z, level) {
        var pillarH = 0.3 + level * 0.05;
        var pillarMat = new T.MeshStandardMaterial({ color: 0x78716c, roughness: 0.6 });
        [-0.22, 0.22].forEach(function (dx) {
            var pillar = new T.Mesh(new T.BoxGeometry(0.08, pillarH, 0.08), pillarMat);
            pillar.position.set(x + dx, pillarH / 2, z);
            scene.add(pillar);
        });
        var arch = new T.Mesh(new T.BoxGeometry(0.52, 0.06, 0.08), pillarMat);
        arch.position.set(x, pillarH, z);
        scene.add(arch);
        if (level >= 2) {
            var lanternMat = new T.MeshStandardMaterial({ color: 0xf59e0b, emissive: 0xf59e0b, emissiveIntensity: 0.6 });
            [-0.22, 0.22].forEach(function (dx) {
                var lantern = new T.Mesh(new T.SphereGeometry(0.03, 8, 8), lanternMat);
                lantern.position.set(x + dx, pillarH - 0.05, z);
                scene.add(lantern);
            });
        }
        if (level >= 3) {
            var medallion = new T.Mesh(new T.CircleGeometry(0.07, 16), new T.MeshStandardMaterial({ color: 0xf59e0b, side: T.DoubleSide }));
            medallion.position.set(x, pillarH + 0.1, z);
            scene.add(medallion);
        }
    }

    // South exterior gate from level 1, north exterior gate added from level 2.
    function buildGates(T, scene, level, standHalfZ) {
        buildGateArch(T, scene, 0, -(standHalfZ + 1.7), level);
        if (level >= 2) {
            buildGateArch(T, scene, 0, standHalfZ + 1.7, level);
        }
    }

    // Bracing struts closing the 4 roof-plane corner gaps (level 1), translucent corner infill
    // panels (level 2), visible support trusses around the full ring (level 3) — additive to the
    // automatic per-stadium-level roof, not a replacement (SIP-0279 decision #3).
    function buildRoofUpgrade(T, scene, level, standHalfX, standHalfZ, standH) {
        var corners = [[1, 1], [1, -1], [-1, 1], [-1, -1]];
        corners.forEach(function (c) {
            var strut = new T.Mesh(new T.BoxGeometry(0.55, 0.04, 0.08), new T.MeshStandardMaterial({ color: 0x9ca3af, roughness: 0.6 }));
            strut.position.set(c[0] * standHalfX * 0.78, standH + 0.6, c[1] * standHalfZ * 0.78);
            strut.rotation.y = Math.atan2(c[1] * standHalfZ, c[0] * standHalfX) + Math.PI / 4;
            scene.add(strut);
        });
        if (level >= 2) {
            corners.forEach(function (c) {
                var panel = new T.Mesh(new T.PlaneGeometry(0.75, 0.75),
                    new T.MeshStandardMaterial({ color: 0x38bdf8, transparent: true, opacity: 0.3, side: T.DoubleSide }));
                panel.position.set(c[0] * standHalfX * 0.92, standH + 0.65, c[1] * standHalfZ * 0.92);
                panel.rotation.y = Math.atan2(c[1] * standHalfZ, c[0] * standHalfX);
                panel.rotation.x = Math.PI / 2 - 0.3;
                scene.add(panel);
            });
        }
        if (level >= 3) {
            var trussMat = new T.MeshStandardMaterial({ color: 0x6b7280, roughness: 0.7 });
            for (var i = 0; i < 8; i++) {
                var ang = (i / 8) * Math.PI * 2;
                var truss = new T.Mesh(new T.CylinderGeometry(0.015, 0.015, 0.5, 6), trussMat);
                truss.position.set(Math.cos(ang) * standHalfX * 0.85, standH + 0.35, Math.sin(ang) * standHalfZ * 0.85);
                truss.rotation.x = Math.PI / 2;
                scene.add(truss);
            }
        }
    }

    // A thin warm glow ring around the pitch border (level 1, reusing the same rounded-rect ring
    // geometry as the stand), underfloor heating pipe lines across the pitch (level 2), steam
    // puffs at the 4 corners (level 3) — purely cosmetic, same as the existing weather system.
    function buildHeatedPitchGlow(T, scene, level, fieldHalfX, fieldHalfZ) {
        var glowMat = new T.MeshBasicMaterial({ color: 0xf97316, transparent: true, opacity: 0.12 + level * 0.08, side: T.DoubleSide });
        var glow = new T.Mesh(roundedRingGeometry(T, fieldHalfX + 0.25, fieldHalfZ + 0.25, 0.5, 0.2, 0.01), glowMat);
        glow.rotation.x = -Math.PI / 2;
        glow.position.y = 0.02;
        scene.add(glow);
        if (level >= 2) {
            var pipeMat = new T.MeshBasicMaterial({ color: 0xfb923c, transparent: true, opacity: 0.5 });
            var lines = 5;
            for (var i = 0; i < lines; i++) {
                var zz = (i - (lines - 1) / 2) * (fieldHalfZ * 1.4 / lines);
                var pipe = new T.Mesh(new T.PlaneGeometry(fieldHalfX * 1.8, 0.02), pipeMat);
                pipe.rotation.x = -Math.PI / 2;
                pipe.position.set(0, 0.015, zz);
                scene.add(pipe);
            }
        }
        if (level >= 3) {
            var steamMat = new T.MeshBasicMaterial({ color: 0xffffff, transparent: true, opacity: 0.35 });
            [[1, 1], [1, -1], [-1, 1], [-1, -1]].forEach(function (c) {
                var puff = new T.Mesh(new T.SphereGeometry(0.12, 8, 8), steamMat);
                puff.position.set(c[0] * fieldHalfX * 0.85, 0.15, c[1] * fieldHalfZ * 0.85);
                scene.add(puff);
            });
        }
    }

    // East inner rim, facing the pitch — a SECOND screen distinct from the one already automatic
    // from stadium level 5 (which sits at the far -Z end), so the two never overlap. Lattice truss
    // legs from level 2, small flanking side-screens at level 3.
    function buildScreenUpgrade(T, scene, level, standHalfX, standH) {
        var screenW = 0.9 + level * 0.25, screenH = 0.5 + level * 0.12;
        var x = standHalfX - 0.1;
        var screen = new T.Mesh(new T.BoxGeometry(0.06, screenH, screenW), new T.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.6 }));
        screen.position.set(x, standH + 0.55, 0);
        scene.add(screen);
        var frame = new T.Mesh(new T.PlaneGeometry(screenW + 0.06, screenH + 0.06),
            new T.MeshBasicMaterial({ color: 0xf59e0b, side: T.DoubleSide }));
        frame.rotation.y = Math.PI / 2;
        frame.position.set(x - 0.001, standH + 0.55, 0);
        scene.add(frame);
        if (level >= 2) {
            var trussMat = new T.MeshStandardMaterial({ color: 0x6b7280, roughness: 0.7 });
            [-1, 1].forEach(function (side) {
                var leg = new T.Mesh(new T.CylinderGeometry(0.02, 0.02, 0.5, 6), trussMat);
                leg.position.set(x, standH + 0.3, side * screenW / 2);
                scene.add(leg);
            });
        }
        if (level >= 3) {
            [-1, 1].forEach(function (side) {
                var small = new T.Mesh(new T.BoxGeometry(0.04, screenH * 0.6, screenW * 0.35), new T.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.6 }));
                small.position.set(x, standH + 0.5, side * (screenW / 2 + screenW * 0.25));
                scene.add(small);
            });
        }
    }

    function buildAmenities(T, scene, amenities, standHalfX, standHalfZ, standH, fieldHalfX, fieldHalfZ) {
        if (!amenities) { return; }
        if (amenities.parking > 0) { buildParkingLot(T, scene, amenities.parking, standHalfX); }
        if (amenities.museum > 0) { buildMuseum(T, scene, amenities.museum, standHalfX, standHalfZ); }
        if (amenities.shopping_mall > 0) { buildShoppingMall(T, scene, amenities.shopping_mall, standHalfX, standHalfZ); }
        if (amenities.gates > 0) { buildGates(T, scene, amenities.gates, standHalfZ); }
        if (amenities.roof_upgrade > 0) { buildRoofUpgrade(T, scene, amenities.roof_upgrade, standHalfX, standHalfZ, standH); }
        if (amenities.heated_pitch > 0) { buildHeatedPitchGlow(T, scene, amenities.heated_pitch, fieldHalfX, fieldHalfZ); }
        if (amenities.screen_upgrade > 0) { buildScreenUpgrade(T, scene, amenities.screen_upgrade, standHalfX, standH); }
    }

    function buildCampus(T, scene, infrastructure) {
        var terrain = new T.Mesh(new T.PlaneGeometry(28, 23),
            new T.MeshStandardMaterial({ map: lawnTexture(T), roughness: 1 }));
        terrain.rotation.x = -Math.PI / 2;
        terrain.position.y = -0.04;
        scene.add(terrain);
        var sidewalkMat = new T.MeshStandardMaterial({ color: 0xd3d2cc, roughness: 0.95 });
        var roadMat = new T.MeshStandardMaterial({ color: 0x62686d, roughness: 1 });
        [-8, 8].forEach(function (x) {
            var walk = new T.Mesh(new T.BoxGeometry(1.05, 0.035, 21), sidewalkMat);
            walk.position.set(x, -0.05, 0); scene.add(walk);
            var road = new T.Mesh(new T.PlaneGeometry(0.65, 21), roadMat);
            road.rotation.x = -Math.PI / 2;
            road.position.set(x, -0.02, 0);
            scene.add(road);
        });
        [-9, 9].forEach(function (z) {
            var walk = new T.Mesh(new T.BoxGeometry(26, 0.035, 1.05), sidewalkMat);
            walk.position.set(0, -0.05, z); scene.add(walk);
            var road = new T.Mesh(new T.PlaneGeometry(26, 0.65), roadMat);
            road.rotation.x = -Math.PI / 2;
            road.position.set(0, -0.02, z);
            scene.add(road);
        });
        var trunkMat = new T.MeshStandardMaterial({ color: 0x675448, roughness: 1 });
        var leafMat = new T.MeshStandardMaterial({ color: 0x315b30, roughness: 1 });
        [-13.25, 13.25].forEach(function (x) {
            [-8, -3, 3, 8].forEach(function (z) {
                var trunk = new T.Mesh(new T.CylinderGeometry(0.06, 0.08, 0.55, 8), trunkMat);
                trunk.position.set(x, 0.27, z); scene.add(trunk);
                var crown = new T.Mesh(new T.SphereGeometry(0.42, 16, 12), leafMat);
                crown.scale.set(1, 1.35, 1); crown.position.set(x, 0.86, z); scene.add(crown);
            });
        });
        var slots = [
            ['medical_center', -11, -6], ['physio_room', -11, 0], ['training_fields', -11, 6],
            ['performance_lab', 11, -6], ['academy_support', 11, 0], ['media_room', 11, 6]
        ];
        slots.forEach(function (slot) {
            var data = infrastructure && infrastructure[slot[0]];
            var maxLevel = data && Number(data.maxLevel);
            var level = data && Number(data.level);
            if (!Number.isInteger(maxLevel) || maxLevel < 1 || !Number.isInteger(level) || level < 1) { return; }
            level = Math.min(level, maxLevel);
            var group = new T.Group();
            group.name = 'infrastructure:' + slot[0];
            group.userData.level = level;
            var pad = new T.Mesh(new T.PlaneGeometry(3, 3),
                new T.MeshStandardMaterial({ color: slot[0] === 'training_fields' ? 0x15803d : 0xa7afb5, roughness: 1 }));
            pad.rotation.x = -Math.PI / 2;
            pad.position.y = -0.01;
            group.add(pad);
            w.GMInfrastructure3D.build(T, group, slot[0], level, maxLevel);
            var scale = 1.2 + 0.35 * level / maxLevel;
            group.scale.setScalar(scale);
            group.position.set(slot[1], 0, slot[2]);
            scene.add(group);
        });
    }

    function buildScene(container, level, amenities) {
        var T = w.THREE;
        var lvl = Math.max(1, level);
        // Same thresholds as InfrastructureImageHelper::stadiumSvg() (SIP-0239).
        var standH = lvl >= 2 ? 1.2 + Math.min(5, lvl) * 0.07 : 0.75;
        var hasSecondTier = lvl >= 2;
        var hasLights = lvl >= 3;
        var hasRoof = lvl >= 4;
        var hasScreen = lvl >= 5;
        var trimColor = lvl >= 6 ? 0xf59e0b : 0x9ca3af;

        scene = new T.Scene();
        scene.background = new T.Color(0x18242c);

        var wPx = Math.max(1, container.clientWidth);
        var hPx = Math.max(1, container.clientHeight || Math.round(wPx * 0.75));
        camera = new T.PerspectiveCamera(42, wPx / hPx, 0.1, 200);

        scene.add(new T.HemisphereLight(0xcce4f1, 0x6d785d, 0.6));
        var dir = new T.DirectionalLight(0xfff4df, 0.9);
        dir.position.set(-10, 18, 9);
        dir.castShadow = true;
        dir.shadow.mapSize.set(wPx < 600 ? 1024 : 2048, wPx < 600 ? 1024 : 2048);
        dir.shadow.camera.left = dir.shadow.camera.bottom = -22;
        dir.shadow.camera.right = dir.shadow.camera.top = 22;
        dir.shadow.camera.far = 60;
        dir.shadow.bias = -0.0003;
        dir.shadow.normalBias = 0.025;
        scene.add(dir);
        buildCampus(T, scene, w.GM_STADIUM_INFRASTRUCTURE);

        // SIP-0271: an actual rectangle (X = width, Z = length, same axis convention as
        // pitch-3d.js), not a circle. Proportions close to a real pitch (width:length ~= 0.65:1).
        var fieldHalfX = 2.6, fieldHalfZ = 4.0;
        var ground = new T.Mesh(
            new T.PlaneGeometry(fieldHalfX * 2, fieldHalfZ * 2),
            new T.MeshStandardMaterial({ map: pitchTexture(T, fieldHalfX, fieldHalfZ), roughness: 1 })
        );
        ground.rotation.x = -Math.PI / 2;
        scene.add(ground);
        buildPitchGoals(T, scene, fieldHalfZ);

        // Stand: a rounded-rectangle ring around the pitch — close to an oval, not a squared-off
        // box (SIP-0271 2nd revision, visual feedback: straight-box corners read as "too square").
        var gap = 0.8;             // pitch edge -> stand inner face
        var ringWidth = 1.75;
        var cornerRadius = 2.35;
        var innerHalfX = fieldHalfX + gap, innerHalfZ = fieldHalfZ + gap;
        var outerHalfX = innerHalfX + ringWidth, outerHalfZ = innerHalfZ + ringWidth;
        var apron = new T.Mesh(roundedRingGeometry(T, outerHalfX + 0.5, outerHalfZ + 0.5,
            cornerRadius + 0.5, ringWidth + 1.25, 0.025),
            new T.MeshStandardMaterial({ color: 0xb5b7b4, roughness: 1 }));
        apron.rotation.x = -Math.PI / 2; apron.position.y = -0.005; scene.add(apron);
        buildSeatingTier(T, scene, innerHalfX, innerHalfZ, 0.6,
            6 + Math.min(3, lvl), 0.13, 0.085, 0.07);
        buildFacade(T, scene, outerHalfX, outerHalfZ, cornerRadius, standH);

        // Trim ring at the top edge, gold from level 6 (same rule as before, now following the
        // rounded profile instead of 4 disconnected box bars).
        var trimMat = new T.MeshStandardMaterial({ color: trimColor, roughness: 0.4 });
        var trimMesh = new T.Mesh(
            roundedRingGeometry(T, outerHalfX + 0.05, outerHalfZ + 0.05, cornerRadius + 0.05, 0.17, 0.08),
            trimMat
        );
        trimMesh.rotation.x = -Math.PI / 2;
        trimMesh.position.y = standH;
        scene.add(trimMesh);

        // Second tier from level 2: a lighter, slightly larger (set-back) upper ring.
        if (hasSecondTier) {
            buildSeatingTier(T, scene, innerHalfX + 1.12, innerHalfZ + 1.12, 1.72,
                5, 0.11, 0.085, 0.92);
        }

        // Floodlights/roof/screen below still reason in terms of the rectangle's corners/sides —
        // kept as the straight-box approximation (SIP-0271: "forma semplice" is enough for these).
        var standHalfX = outerHalfX, standHalfZ = outerHalfZ;
        var wallThickness = ringWidth;

        // Floodlights from level 3: 4 corner towers (pole + lit head), same construction pattern
        // as pitch-3d.js's corner flags, repositioned to the rectangle's corners (now clearing the
        // thicker stand).
        if (hasLights) {
            var corners = [[1, 1], [1, -1], [-1, 1], [-1, -1]];
            for (var i = 0; i < corners.length; i++) {
                var lx = corners[i][0] * (standHalfX + wallThickness * 0.5 + 0.4);
                var lz = corners[i][1] * (standHalfZ + wallThickness * 0.5 + 0.4);
                var poleH = standH + 1.2;
                var pole = new T.Mesh(new T.CylinderGeometry(0.05, 0.05, poleH, 6),
                    new T.MeshStandardMaterial({ color: 0x9ca3af, roughness: 0.7 }));
                pole.position.set(lx, poleH / 2, lz);
                scene.add(pole);
                var head = new T.Mesh(new T.BoxGeometry(0.45, 0.22, 0.18),
                    new T.MeshStandardMaterial({ color: 0xf59e0b, emissive: 0xf59e0b, emissiveIntensity: 0.6, roughness: 0.4 }));
                head.position.set(lx, poleH, lz);
                head.lookAt(0, poleH, 0);
                scene.add(head);
            }
        }

        // Continuous canopy above the outer rows; central seating and pitch remain inspectable.
        if (hasRoof) {
            var canopy = new T.Mesh(roundedRingGeometry(T, standHalfX + 0.18, standHalfZ + 0.18,
                cornerRadius + 0.18, 0.65, 0.07),
                new T.MeshStandardMaterial({ color: 0xf0f2ee, metalness: 0.25, roughness: 0.4 }));
            canopy.rotation.x = -Math.PI / 2;
            canopy.position.y = standH + 0.4; scene.add(canopy);
            [[1, 1], [1, -1], [-1, 1], [-1, -1]].forEach(function (corner) {
                var support = new T.Mesh(new T.CylinderGeometry(0.035, 0.045, standH + 0.4, 12),
                    new T.MeshStandardMaterial({ color: 0x8d9da5, metalness: 0.45, roughness: 0.4 }));
                support.position.set(corner[0] * (standHalfX - 0.5), (standH + 0.4) / 2,
                    corner[1] * (standHalfZ - 0.5));
                scene.add(support);
            });
        }

        // Big screen from level 5: a dark panel with a gold frame, above the opposite end.
        if (hasScreen) {
            var screenW = 1.3, screenH = 0.75;
            var screen = new T.Mesh(new T.BoxGeometry(screenW, screenH, 0.06),
                new T.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.6 }));
            screen.position.set(0, standH + 0.55, -(standHalfZ - 0.1));
            scene.add(screen);
            var frame = new T.Mesh(new T.PlaneGeometry(screenW + 0.06, screenH + 0.06),
                new T.MeshBasicMaterial({ color: 0xf59e0b, side: T.DoubleSide }));
            frame.position.copy(screen.position); frame.position.z += 0.001;
            scene.add(frame);
        }

        // SIP-0279 step 2: stadium amenities, added to this same scene.
        buildAmenities(T, scene, amenities, standHalfX, standHalfZ, standH, fieldHalfX, fieldHalfZ);

        scene.traverse(function (object) {
            if (!object.isMesh) { return; }
            object.receiveShadow = true;
            object.castShadow = !object.isInstancedMesh && object.geometry.type !== 'PlaneGeometry';
        });

        if (!renderer) {
            renderer = new T.WebGLRenderer({ antialias: true });
            container.appendChild(renderer.domElement);
        }
        renderer.shadowMap.enabled = true;
        renderer.shadowMap.type = T.PCFSoftShadowMap;
        renderer.outputEncoding = T.sRGBEncoding;
        renderer.toneMapping = T.ACESFilmicToneMapping;
        renderer.toneMappingExposure = 0.85;
        renderer.setPixelRatio(Math.min(2, w.devicePixelRatio || 1));
        renderer.setSize(wPx, hPx);
        updateCamera();
    }

    // SIP-0271: no more 2D fallback to switch to — a plain message instead of a silent empty box.
    function showUnavailable(container) {
        container.textContent = '3D non disponibile su questo browser.';
        container.style.display = 'flex';
        container.style.alignItems = 'center';
        container.style.justifyContent = 'center';
        container.style.color = '#94a3b8';
        container.style.fontSize = '.8rem';
        container.style.textAlign = 'center';
        container.style.padding = '1rem';
    }

    function activate(container, level, amenities) {
        if (threeReady) { buildScene(container, level, amenities); return; }
        if (loading) { return; }
        loading = true;
        loadThree(function () {
            loading = false; threeReady = true;
            buildScene(container, level, amenities);
        }, function () {
            loading = false;
            showUnavailable(container);
        });
    }

    function wire() {
        var container = el('stadium-3d-canvas');
        var level = w.GM_STADIUM_LEVEL;
        if (!container || typeof level !== 'number') { return; }
        if (!hasWebGL() || !w.GMInfrastructure3D) { showUnavailable(container); return; }
        activate(container, level, w.GM_STADIUM_AMENITIES || null);
        w.addEventListener('resize', function () {
            if (!renderer || !camera) { return; }
            var c = el('stadium-3d-canvas');
            if (!c) { return; }
            var wPx = Math.max(1, c.clientWidth);
            var hPx = Math.max(1, c.clientHeight || Math.round(wPx * 0.75));
            camera.aspect = wPx / hPx;
            camera.updateProjectionMatrix();
            renderer.setSize(wPx, hPx);
            updateCamera();
        });
    }

    if (d.readyState === 'loading') {
        d.addEventListener('DOMContentLoaded', wire);
    } else {
        wire();
    }
}(window, document));
