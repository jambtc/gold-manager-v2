/**
 * SIP-0267 — static probable lineup (window.GM_OPPONENT_SLOTS), 3D by default.
 * The pitch uses a canvas texture; players use the same billboard jersey and name treatment as
 * live/replay. The match renderer itself depends on live frames, so this scene stays independent.
 * SIP-0281: without WebGL or Three.js only the player list remains available.
 */
(function (w, d) {
    'use strict';

    var THREE_URL = '/bundles/three/three-0.128.0.min.js';
    var active = false;
    var loading = false;
    var threeReady = false;
    var disposeScene = function () {};

    var TEAM_KITS = {
        home: { body: '#b45309', shine: '#f59e0b' },
        away: { body: '#1d4ed8', shine: '#60a5fa' },
        gk: { body: '#4b5563', shine: '#9ca3af' }
    };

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

    function shortName(fullName) {
        var parts = String(fullName || '').trim().split(/\s+/);
        if (parts.length <= 1) { return fullName || ''; }
        return parts[0].charAt(0).toUpperCase() + '. ' + parts[parts.length - 1];
    }

    // Real 3D goal frames + corner flags — same construction as pitch-heatmap-3d.js's addGoal/
    // addFlag (itself ported from the fixture's pitch-3d.js), scaled to this card's plane.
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
        var s = planeW / 64;
        var pole = new T.Mesh(new T.CylinderGeometry(0.12 * s, 0.12 * s, 3.4 * s, 6),
            new T.MeshStandardMaterial({ color: 0xe5e7eb, roughness: 0.7 }));
        pole.position.set(x, 1.7 * s, z); scene.add(pole);
        var flag = new T.Mesh(new T.PlaneGeometry(1.7 * s, 1.05 * s),
            new T.MeshStandardMaterial({ color: 0xef4444, roughness: 0.8, side: T.DoubleSide }));
        flag.position.set(x + (x > 0 ? -0.85 * s : 0.85 * s), 3.0 * s, z); scene.add(flag);
    }

    // Only pitch markings belong in the ground texture; players are camera-facing sprites.
    function pitchTexture() {
        var cw = 512, ch = Math.round(cw * 1.42);
        var c = d.createElement('canvas');
        c.width = cw; c.height = ch;
        var g = c.getContext('2d');
        g.fillStyle = '#0b6b2e'; g.fillRect(0, 0, cw, ch);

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
            g.strokeRect(penX, penY, penW, penH);
            var boxW = cw * (24 / 70), boxH = ch * (5 / 90), boxX = cw * (23 / 70);
            var boxY = atTop ? ch * (2 / 90) : ch - ch * (2 / 90) - boxH;
            g.strokeRect(boxX, boxY, boxW, boxH);
            var spotY = atTop ? ch * (13 / 90) : ch * (77 / 90);
            g.beginPath(); g.arc(cw * 0.5, spotY, cw * 0.01, 0, Math.PI * 2);
            g.fillStyle = 'rgba(255,255,255,.6)'; g.fill();
            var arcR = cw * (8 / 70);
            var edgeDist = atTop ? (penY + penH - spotY) : (spotY - penY);
            var theta = Math.acos(Math.min(1, edgeDist / arcR));
            var dirAngle = atTop ? Math.PI / 2 : -Math.PI / 2;
            g.strokeStyle = 'rgba(255,255,255,.55)';
            g.beginPath(); g.arc(cw * 0.5, spotY, arcR, dirAngle - theta, dirAngle + theta); g.stroke();
        }
        goalEnd(true);
        goalEnd(false);

        var cr = cw * (5 / 70);
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.beginPath(); g.arc(pad, pad, cr, 0, Math.PI / 2); g.stroke();
        g.beginPath(); g.arc(cw - pad, pad, cr, Math.PI / 2, Math.PI); g.stroke();
        g.beginPath(); g.arc(pad, ch - pad, cr, -Math.PI / 2, 0); g.stroke();
        g.beginPath(); g.arc(cw - pad, ch - pad, cr, Math.PI, Math.PI * 1.5); g.stroke();

        var tex = new w.THREE.CanvasTexture(c);
        tex.anisotropy = 4;
        return { texture: tex, aspect: cw / ch };
    }

    function goalLineZ(planeH, textureAspect) {
        return planeH * (0.5 - textureAspect * (2 / 70));
    }

    function slotWorld(zone, gkZone, planeW, planeH, reverse) {
        var u, v;
        if (zone === gkZone) {
            u = 0.5;
            v = 0.11 * 0.65;
        } else {
            var row = Math.floor((zone - 1) / 7) + 1;
            var col = (zone - 1) % 7;
            u = (col + 0.5) / 7;
            v = 0.11 + (9 - row + 0.58) * (0.89 / 9);
        }
        return [(u - 0.5) * planeW, (v - 0.5) * planeH * (reverse ? -1 : 1)];
    }

    function kitForSlot(zone, gkZone) {
        return zone === gkZone ? TEAM_KITS.gk : TEAM_KITS[w.GM_OPPONENT_SIDE === 'home' ? 'home' : 'away'];
    }

    function playerSvg(kit, number) {
        var n = Number(number);
        var num = Number.isInteger(n) && n >= 1 && n <= 99 ? String(n) : '';
        var numTxt = num
            ? '<text x="22" y="29" text-anchor="middle" dominant-baseline="middle" fill="#fff"'
              + ' font-size="11" font-weight="900" font-family="Inter,Arial,sans-serif">' + num + '</text>'
            : '';
        var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="118" height="129" viewBox="0 0 44 48">'
            + '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">'
            + '<stop offset="0%" stop-color="' + kit.shine + '"/>'
            + '<stop offset="100%" stop-color="' + kit.body + '"/></linearGradient></defs>'
            + '<ellipse cx="22" cy="46" rx="9" ry="1.4" fill="rgba(0,0,0,0.28)"/>'
            + '<path d="M16.4,7.4 A5.6,5.6 0 0 1 27.6,7.4 Z" fill="#3a2a1c"/>'
            + '<circle cx="22" cy="8" r="5.4" fill="#f1c9a5"/>'
            + '<path d="M7,20 Q4,23 6,29 L15,26 L13,14 Z" fill="url(#g)" stroke="rgba(0,0,0,0.22)" stroke-width="0.5"/>'
            + '<path d="M37,20 Q40,23 38,29 L29,26 L31,14 Z" fill="url(#g)" stroke="rgba(0,0,0,0.22)" stroke-width="0.5"/>'
            + '<path d="M13,14 C15,22 15,22 14,40 Q14,42 16,42 L28,42 Q30,42 30,40 C29,22 29,22 31,14'
            + ' C26,18 18,18 13,14 Z" fill="url(#g)" stroke="rgba(0,0,0,0.22)" stroke-width="0.5"/>'
            + '<path d="M17,13 Q22,18 27,13" fill="none" stroke="rgba(0,0,0,0.28)" stroke-width="0.8"/>'
            + numTxt + '</svg>';
        return 'data:image/svg+xml,' + encodeURIComponent(svg);
    }

    function makeLabel(name, scale, literal) {
        var T = w.THREE;
        var c = d.createElement('canvas');
        var g = c.getContext('2d');
        g.font = 'bold 30px Inter, Arial, sans-serif';
        var text = literal ? String(name) : shortName(name);
        c.width = Math.max(10, Math.ceil(g.measureText(text).width)) + 18;
        c.height = 40;
        g = c.getContext('2d');
        g.font = 'bold 30px Inter, Arial, sans-serif';
        if (literal) {
            g.fillStyle = '#f1f5f9';
            g.beginPath(); g.roundRect(0, 0, c.width, c.height, 8); g.fill();
        } else {
            g.fillStyle = 'rgba(0,0,0,0.68)'; g.fillRect(0, 0, c.width, c.height);
        }
        g.fillStyle = literal ? '#000' : '#fff'; g.textAlign = 'center'; g.textBaseline = 'middle';
        g.fillText(text, c.width / 2, c.height / 2 + 1);
        var sp = new T.Sprite(new T.SpriteMaterial({ map: new T.CanvasTexture(c), depthTest: false, transparent: true }));
        var h = 2.5 * 0.648 * scale * 1.3;
        sp.scale.set(h * c.width / c.height, h, 1);
        sp.center.set(0.5, 1);
        sp.renderOrder = 999;
        return sp;
    }

    function makePlayer(slot, kit, scale, rerender) {
        var T = w.THREE;
        var group = new T.Group();
        var tex = new T.Texture();
        tex.minFilter = T.LinearFilter;
        var img = new Image();
        img.onload = function () { tex.image = img; tex.needsUpdate = true; rerender(); };
        img.src = playerSvg(kit, slot.number);
        var sp = new T.Sprite(new T.SpriteMaterial({ map: tex, transparent: true }));
        var h = 9.03 * 0.6885 * scale;
        sp.scale.set(h * 44 / 48, h, 1);
        sp.center.set(0.5, 0);
        group.add(sp);
        if (slot.name) { group.add(makeLabel(slot.name, scale)); }
        if (slot.score !== undefined) {
            var c = d.createElement('canvas'); c.width = 180; c.height = 52;
            var g = c.getContext('2d');
            g.fillStyle = 'rgba(0,0,0,.8)'; g.fillRect(0, 0, 180, 52);
            g.fillStyle = '#fbbf24'; g.font = 'bold 26px Arial'; g.textAlign = 'center';
            g.fillText(String(slot.score) + (slot.roles && slot.roles.length ? ' ' + slot.roles.map(function(role) { return role.charAt(0); }).join(' ') : '')
                + (slot.bonus > 0 ? ' +' + slot.bonus : ''), 90, 29);
            g.fillStyle = '#334155'; g.fillRect(6, 40, 168, 6);
            g.fillStyle = slot.fit >= 70 ? '#4ade80' : '#fbbf24'; g.fillRect(6, 40, 168 * Math.max(0, Math.min(100, Number(slot.fit) || 0)) / 100, 6);
            var status = new T.Sprite(new T.SpriteMaterial({ map: new T.CanvasTexture(c), depthTest: false, transparent: true }));
            status.scale.set(scale * 8, scale * 8 * 52 / 180, 1);
            // Sprite anchors keep this row below the name even with a near-vertical camera.
            status.center.set(0.5, 1 + (2.5 * 0.648 * 1.3) / (8 * 52 / 180));
            status.renderOrder = 1000; group.add(status);
        }
        return group;
    }

    function buildScene(container, slots, gkZone, options) {
        var standalone = !options;
        options = options || {};
        var T = w.THREE;
        var scene = new T.Scene();
        scene.background = new T.Color(0x0b1220);

        var wPx = Math.max(1, container.clientWidth);
        var hPx = Math.max(1, container.clientHeight || Math.round(wPx * 1.5));
        var camera = new T.PerspectiveCamera(35, wPx / hPx, 0.1, 100);
        camera.position.set(0, 12, 2.2);
        camera.lookAt(0, 0, 0);

        scene.add(new T.AmbientLight(0xffffff, 0.85));
        var dir = new T.DirectionalLight(0xffffff, 0.55);
        dir.position.set(3, 9, 4);
        scene.add(dir);

        var tex = pitchTexture();
        var planeH = 6, planeW = planeH * tex.aspect;
        var plane = new T.Mesh(
            new T.PlaneGeometry(planeW, planeH),
            new T.MeshBasicMaterial({ map: tex.texture })
        );
        plane.rotation.x = -Math.PI / 2;
        scene.add(plane);

        // Posts stand on the painted end lines, which are inset from the plane edge.
        var endLineZ = goalLineZ(planeH, tex.aspect);
        addGoal(scene, -endLineZ, planeW);
        addGoal(scene, endLineZ, planeW);
        addFlag(scene, -planeW / 2, -planeH / 2, planeW);
        addFlag(scene, planeW / 2, -planeH / 2, planeW);
        addFlag(scene, -planeW / 2, planeH / 2, planeW);
        addFlag(scene, planeW / 2, planeH / 2, planeW);

        var renderer = new T.WebGLRenderer({ antialias: true });
        renderer.setPixelRatio(w.devicePixelRatio || 1);
        renderer.setSize(wPx, hPx);
        var disposed = false;
        var rerender = function () { if (!disposed) { renderer.render(scene, camera); } };
        var scale = planeW / 64;
        var pickables = [], highlights = [], zoneMeshes = [], zoneBorders = [], roleBorders = [], staffObjects = [], playerPreviews = {};
        var animation = null, bestZones = [];
        if (options.editable) {
            for (var zoneId = 1; zoneId <= 64; zoneId++) {
                var centre = slotWorld(zoneId, gkZone, planeW, planeH, options.reverse);
                var cellW = planeW / 7 * 0.97, cellH = planeH * 0.89 / 9 * 0.97;
                var cell = new T.Mesh(new T.PlaneGeometry(cellW, cellH),
                    new T.MeshBasicMaterial({ color: 0xfbbf24, transparent: true, opacity: 0, side: T.DoubleSide, depthWrite: false }));
                cell.rotation.x = -Math.PI / 2; cell.position.set(centre[0], 0.035, centre[1]);
                cell.userData.zone = zoneId; scene.add(cell); zoneMeshes.push(cell);
                var border = new T.LineSegments(new T.EdgesGeometry(cell.geometry),
                    new T.LineBasicMaterial({ color: 0xffffff, transparent: true, opacity: 0.15 }));
                border.rotation.copy(cell.rotation); border.position.copy(cell.position); scene.add(border); zoneBorders.push(border);
                var inner = new T.LineSegments(new T.EdgesGeometry(new T.PlaneGeometry(cellW * 0.82, cellH * 0.82)),
                    new T.LineBasicMaterial({ color: 0x38bdf8 }));
                inner.rotation.copy(cell.rotation); inner.position.copy(cell.position); inner.position.y += 0.01;
                inner.visible = false; scene.add(inner); roleBorders.push(inner);
            }
            ['att_l', 'att_c', 'att_r', 'mid_l', 'mid_c', 'mid_r', 'def_l', 'def_c', 'def_r', 'gk'].forEach(function(key, index) {
                var zone = index === 9 ? 64 : (Math.floor(index / 3) * 3 + 1) * 7 + [1.5, 4, 6.5][index % 3];
                var xy = slotWorld(zone, gkZone, planeW, planeH, options.reverse);
                var delta = Number((options.quadrantDelta || {})[key]) || 0;
                var label = makeLabel(String((options.quadrants || {})[key] || 0) + ' (' + (delta >= 0 ? '+' : '') + delta + ')', scale, true);
                label.position.set(xy[0], 0.05, xy[1]); label.visible = false; scene.add(label); staffObjects.push(label);
            });
        }
        slots.forEach(function (slot) {
            var zone = Number(slot.zone);
            if (!Number.isInteger(zone) || (zone !== gkZone && (zone < 1 || zone > 63))) { return; }
            var xy = slotWorld(zone, gkZone, planeW, planeH, options.reverse);
            var positionKits = { GK: {body:'#b45309',shine:'#f59e0b'}, DF: TEAM_KITS.away,
                MF: {body:'#15803d',shine:'#4ade80'}, WG: {body:'#6d28d9',shine:'#a78bfa'}, FW: {body:'#b91c1c',shine:'#f87171'} };
            var kit = options.positionKits ? (positionKits[slot.position] || positionKits.MF)
                : options.side ? (zone === gkZone ? TEAM_KITS.gk : TEAM_KITS[options.side]) : kitForSlot(zone, gkZone);
            var player = makePlayer(slot, kit, scale, rerender);
            if (options.editable && Number(slot.player_id) > 0) {
                playerPreviews[Number(slot.player_id)] = { image: playerSvg(kit, slot.number), name: String(slot.name || '') };
            }
            player.position.set(xy[0], 0.02, xy[1]);
            scene.add(player);
            player.children.forEach(function (child) { child.userData.playerId = Number(slot.player_id); child.userData.zone = zone; pickables.push(child); });
            var ring = new T.Mesh(new T.RingGeometry(scale * 3.5, scale * 4.1, 32),
                new T.MeshBasicMaterial({ color: 0xfbbf24, side: T.DoubleSide }));
            ring.rotation.x = -Math.PI / 2;
            ring.position.set(xy[0], 0.03, xy[1]);
            ring.visible = false;
            ring.userData.playerId = Number(slot.player_id);
            highlights.push(ring);
            scene.add(ring);
        });
        container.innerHTML = '';
        container.appendChild(renderer.domElement);
        var resize = function () {
            if (disposed) { return; }
            var width = Math.max(1, container.clientWidth), height = Math.max(1, container.clientHeight);
            camera.aspect = width / height;
            camera.updateProjectionMatrix();
            renderer.setSize(width, height);
            rerender();
        };
        var observer = w.ResizeObserver ? new w.ResizeObserver(resize) : null;
        if (observer) { observer.observe(container); }
        var fail = function (event) {
            event.preventDefault();
            dispose();
            if (options.onUnavailable) { options.onUnavailable(); }
            else { active = false; setAvailable(false); }
        };
        renderer.domElement.addEventListener('webglcontextlost', fail);
        var dispose = function () {
            if (disposed) { return; }
            disposed = true;
            if (animation !== null) { w.cancelAnimationFrame(animation); }
            if (observer) { observer.disconnect(); }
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
            if (standalone) { disposeScene = function () {}; }
        };
        if (standalone) { disposeScene = dispose; }
        var raycaster = new T.Raycaster(), pointer = new T.Vector2();
        var handle = {
            canvas: renderer.domElement,
            playerPreview: function(playerId) { return disposed ? null : (playerPreviews[Number(playerId)] || null); },
            pick: function (clientX, clientY) {
                if (disposed) { return null; }
                var rect = renderer.domElement.getBoundingClientRect();
                if (!rect.width || !rect.height || clientX < rect.left || clientX > rect.right || clientY < rect.top || clientY > rect.bottom) { return null; }
                pointer.set((clientX - rect.left) / rect.width * 2 - 1, -(clientY - rect.top) / rect.height * 2 + 1);
                raycaster.setFromCamera(pointer, camera);
                var hits = raycaster.intersectObjects(pickables);
                return hits.length ? hits[0].object.userData.playerId : null;
            },
            pickZone: function(clientX, clientY) {
                if (disposed) return null;
                handle.pick(clientX, clientY);
                var rect = renderer.domElement.getBoundingClientRect();
                if (!rect.width || !rect.height || clientX < rect.left || clientX > rect.right || clientY < rect.top || clientY > rect.bottom) return null;
                var players = raycaster.intersectObjects(pickables);
                if (players.length) return players[0].object.userData.zone;
                var cells = raycaster.intersectObjects(zoneMeshes);
                return cells.length ? cells[0].object.userData.zone : null;
            },
            highlightZones: function(selectedZone, hoverZone, absolute, roleSafe, staff) {
                bestZones = absolute || [];
                zoneMeshes.forEach(function(cell, index) {
                    var zone = index + 1, best = bestZones.indexOf(zone) !== -1;
                    cell.material.opacity = selectedZone === zone ? 0.3 : hoverZone === zone ? 0.15 : 0;
                    zoneBorders[index].material.color.set(best ? 0xfbbf24 : 0xffffff);
                    zoneBorders[index].material.opacity = best ? 1 : 0.15;
                    roleBorders[index].visible = (roleSafe || []).indexOf(zone) !== -1;
                });
                staffObjects.forEach(function(object) { object.visible = !!staff; });
                if (animation !== null) { w.cancelAnimationFrame(animation); animation = null; }
                function pulse(time) {
                    if (disposed || !bestZones.length) return;
                    bestZones.forEach(function(zone) { if (zoneBorders[zone - 1]) zoneBorders[zone - 1].material.opacity = 0.55 + 0.45 * Math.sin(time / 150); });
                    rerender(); animation = w.requestAnimationFrame(pulse);
                }
                if (bestZones.length) animation = w.requestAnimationFrame(pulse);
                rerender();
            },
            highlight: function (selectedId, assignedIds) {
                highlights.forEach(function (ring) {
                    var selected = ring.userData.playerId === selectedId;
                    ring.visible = selected || assignedIds.indexOf(ring.userData.playerId) !== -1;
                    ring.material.color.set(selected ? 0xfbbf24 : 0xef4444);
                });
                rerender();
            },
            dispose: dispose
        };
        try {
            renderer.render(scene, camera);
        } catch (error) { dispose(); throw error; }
        return handle;
    }

    function setAvailable(available) {
        var wrap3d = el('oa-pitch-3d-wrap');
        if (wrap3d) { wrap3d.hidden = !available; }
        var message = el('oa-pitch-unavailable');
        if (message) { message.hidden = available; }
    }

    function activate() {
        var container = el('oa-pitch-3d-canvas');
        var slots = w.GM_OPPONENT_SLOTS;
        var gkZone = w.GM_OPPONENT_GK_ZONE;
        if (!container || !Array.isArray(slots) || !gkZone) { return; }
        active = true;
        setAvailable(true);
        if (loading) { return; }
        var build = function () {
            try { buildScene(container, slots, gkZone); }
            catch (e) { active = false; disposeScene(); setAvailable(false); }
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

    // SIP-0307 lot 12: the view ships the lineup as JSON instead of an inline script.
    function readData() {
        var source = el('oa-pitch-data');
        if (!source || Array.isArray(w.GM_OPPONENT_SLOTS)) { return; }
        try {
            var data = JSON.parse(source.textContent || '{}');
            w.GM_OPPONENT_SLOTS = Array.isArray(data.slots) ? data.slots : [];
            w.GM_OPPONENT_GK_ZONE = data.gkZone;
            w.GM_OPPONENT_SIDE = data.side;
        } catch (e) { w.GM_OPPONENT_SLOTS = []; }
    }

    function wire() {
        readData();
        if (!el('oa-pitch-3d-canvas') || !Array.isArray(w.GM_OPPONENT_SLOTS) || !w.GM_OPPONENT_SLOTS.length) { return; }
        if (w.addEventListener) {
            w.addEventListener('pagehide', function () { active = false; disposeScene(); setAvailable(false); });
            w.addEventListener('pageshow', function (event) { if (event.persisted && hasWebGL()) { activate(); } });
        }
        if (!hasWebGL()) { setAvailable(false); return; }
        activate();
    }

    w.GMStaticPitch3D = { available: hasWebGL, load: loadThree, create: buildScene };

    if (d.readyState === 'loading') {
        d.addEventListener('DOMContentLoaded', wire);
    } else {
        wire();
    }
}(window, document));
