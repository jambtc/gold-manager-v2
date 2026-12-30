/* SIP-0320: animated 3D match view for the replay (phase 1) and the live match (phase 2).
 * Same window.GMPitch3D contract as the old scene it replaced in SIP-0320 phase 3 (replay.js, live.js and
 * live-replay-common.js talk to it), with rigged players and a broadcast camera. Replay: a
 * director turns each event into play. Live: the Go engine's streamed positions move the
 * players and the director adds the animations. Three.js and the modules below load on
 * demand, versioned like this file. */
(function (w, d) {
    'use strict';

    var self = d.currentScript;
    var SRC = self ? self.src : '';
    var BASE = SRC.replace(/[^/]*$/, '');
    var VERSION = SRC.indexOf('?') >= 0 ? SRC.slice(SRC.indexOf('?')) : '';
    var THREE_URL = '/bundles/three/three-0.128.0.min.js';
    var CHAIN = [
        '/bundles/three/GLTFLoader-r128.js', '/bundles/three/SkeletonUtils-r128.js',
        BASE + 'world.js', BASE + 'players.js', BASE + 'director.js',
        BASE + 'replay-adapter.js', BASE + 'replay-director.js', BASE + 'live-director.js'
    ];
    var MODEL_URL = BASE + 'players.glb' + VERSION;

    var active = false, loading = false, ready = false, paused = false;
    var world = null, lib = null, players = [], director = null, script = null, kits = null;
    var rafId = null, lastT = 0, camMode = 'tv', snap = true, resizeObs = null, goalSide = 1;
    var camPos = null, camLook = null, markersOn = false;
    var reduceMotion = !!(w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches);

    function el(id) { return d.getElementById(id); }
    function clamp(v, a, b) { return Math.max(a, Math.min(b, v)); }

    // The live page streams positions; the replay page hands over events.
    function isLive() {
        var pitch = el('match-pitch');
        return !!pitch && pitch.getAttribute('data-camera-context') === 'live';
    }

    function playerById(id) {
        id = Number(id);
        return players.filter(function (p) { return Number(p.id) === id; })[0] || null;
    }

    function hasWebGL() {
        try {
            var c = d.createElement('canvas');
            return !!(w.WebGLRenderingContext && (c.getContext('webgl') || c.getContext('experimental-webgl')));
        } catch (e) { return false; }
    }

    function showUnavailable() {
        active = false;
        if (el('pitch-3d-wrap')) { el('pitch-3d-wrap').hidden = true; }
        if (el('pitch-3d-unavailable')) { el('pitch-3d-unavailable').hidden = false; }
        if (el('pitch-lineups')) { el('pitch-lineups').hidden = false; }
    }

    function loadScript(url, done, fail) {
        var s = d.createElement('script');
        s.src = url;
        s.async = false;
        s.onload = done;
        s.onerror = fail;
        d.head.appendChild(s);
    }

    function loadAll(done, fail) {
        var queue = (w.THREE ? [] : [THREE_URL]).concat(w.GMReplayDirector ? [] : CHAIN.map(function (u) {
            return u.indexOf(BASE) === 0 ? u + VERSION : u;
        }));
        (function next() {
            if (!queue.length) { done(); return; }
            loadScript(queue.shift(), next, fail);
        }());
    }

    // Kits: the number colour must read on the shirt; fall back to black or white.
    function luminance(c) {
        var col = new w.THREE.Color(c);
        return 0.2126 * col.r + 0.7152 * col.g + 0.0722 * col.b;
    }
    function readable(kit) {
        var n = kit.number != null ? kit.number : 0xffffff;
        if (Math.abs(luminance(n) - luminance(kit.shirt)) > 0.35) { return n; }
        return luminance(kit.shirt) > 0.5 ? 0x141414 : 0xffffff;
    }

    function lineups() {
        return w.GMCombiPitch && w.GMCombiPitch.lineups ? w.GMCombiPitch.lineups() : {};
    }

    function clearPlayers() {
        players.forEach(function (p) {
            world.scene.remove(p.group);
            if (p.marker && p.marker.parent) { p.marker.parent.remove(p.marker); }
        });
        players = [];
    }

    // (Re)builds both XIs from the page's lineups and starts a fresh director at kick-off.
    function buildTeams() {
        var T = w.THREE;
        clearPlayers();
        script = w.GMReplayAdapter.build({ formations: lineups(), events: [] });
        kits = {};
        ['home', 'away'].forEach(function (side) {
            var kit = Object.assign({}, script[side].kit), gk = Object.assign({}, script[side].gk);
            kit.number = readable(kit); gk.number = readable(gk);
            kits[side] = { kit: kit, gk: gk };
            script[side].players.forEach(function (sp, i) {
                var p = w.GMPlayers.create(lib, { id: sp.id, team: side, role: sp.role, number: sp.number, name: sp.name, kit: sp.role === 'GK' ? gk : kit });
                p.base = { x: sp.x, z: sp.z };
                p.zone = sp.zone;
                p.seed = i * 1.7 + (side === 'home' ? 0 : 0.9);
                world.scene.add(p.group);
                players.push(p);
            });
        });
        if (players.filter(function (p) { return p.team === 'home'; }).length < 1 || players.filter(function (p) { return p.team === 'away'; }).length < 1) {
            director = null;
            return;
        }
        if (isLive()) {
            director = new w.GMLiveDirector(players, world.ball, { event: function () {} });
        } else {
            director = new w.GMReplayDirector(players, world.ball, { event: function () {} }, { beats: [] });
            // the page's replay clock drives the beats: never walk a script of our own
            director.pushed = true;
        }
        markersOn = null; // new markers: refresh their visibility next frame
        snap = true;
        void T;
    }

    // Camera rig, as in the prototype: TV follows the ball from the main stand and tightens in
    // the box; Tactical is top-down; Goal sits behind the goal nearest the ball. On a portrait
    // canvas TV runs along the length and Tactical rotates the pitch.
    // Live frames flag a change of ends (ends_swapped): coordinates stay canonical, the view
    // turns 180 degrees, so each team still attacks the way it does on the pitch. The goal
    // camera already sits behind the goal nearest the ball.
    function cameraGoal(focus, attackDir, portrait) {
        if (camMode === 'goal' || !director || !director.endsSwapped) { return cameraRig(focus, attackDir, portrait); }
        var g = cameraRig({ x: -focus.x, z: -focus.z }, -attackDir, portrait);
        [g.pos, g.look, g.up].forEach(function (v) { v.x = -v.x; v.z = -v.z; });
        return g;
    }

    function cameraRig(focus, attackDir, portrait) {
        var T = w.THREE, L = w.GMWorld.L, W = w.GMWorld.W;
        var bx = focus.x, bz = focus.z;
        var pos = new T.Vector3(), look = new T.Vector3(), up = new T.Vector3(0, 1, 0), fov;
        if (camMode === 'tactical') {
            pos.set(bx * 0.25, portrait ? 125 : 95, bz * 0.2 + 0.01);
            look.set(bx * 0.25, 0, bz * 0.2);
            up.set(portrait ? 1 : 0, 0, portrait ? 0 : -1);
            fov = portrait ? 46 : 40;
        } else if (camMode === 'goal') {
            if (bx > 12) { goalSide = 1; } else if (bx < -12) { goalSide = -1; }
            var s = goalSide || attackDir || 1;
            pos.set(s * (L / 2 + 12), 8.5, bz * 0.3);
            look.set(bx * 0.55 + s * 8, 0, bz * 0.7);
            fov = portrait ? 56 : 40;
        } else if (portrait) {
            pos.set(clamp(bx - 30, -L / 2 - 6, L / 2 - 24), 19, bz * 0.5);
            look.set(bx + 8, 0, bz * 0.9);
            fov = 42;
        } else {
            pos.set(bx * 0.82, 27, -(W / 2 + 33));
            look.set(bx * 0.95, 0, bz * 0.55 + 2);
            fov = 23 - clamp((Math.abs(bx) - 22) / 26, 0, 1) * 5;
        }
        return { pos: pos, look: look, up: up, fov: fov };
    }

    function updateCamera(dt) {
        var T = w.THREE, cam = world.camera;
        var focus = director && director.focusPoint ? director.focusPoint() : world.ball.position;
        var portrait = cam.aspect < 0.85;
        var g = cameraGoal(focus, director && director.team === 'away' ? -1 : 1, portrait);
        if (!camPos) { camPos = g.pos.clone(); camLook = g.look.clone(); }
        var k = snap || reduceMotion ? 1 : 1 - Math.exp(-dt * 2.2);
        var kl = snap || reduceMotion ? 1 : 1 - Math.exp(-dt * 3.5);
        camPos.lerp(g.pos, k);
        camLook.lerp(g.look, kl);
        cam.position.copy(camPos);
        cam.up.lerp(g.up, snap ? 1 : 0.1).normalize();
        cam.lookAt(camLook);
        if (Math.abs(cam.fov - g.fov) > 0.01) {
            cam.fov += (g.fov - cam.fov) * (snap ? 1 : Math.min(1, dt * 3));
            cam.updateProjectionMatrix();
        }
        var sun = world.lights.sun;
        sun.target.position.set(clamp(focus.x * 0.5, -25, 25), 0, 0);
        sun.position.copy(sun.target.position).add(new T.Vector3(-0.45, 0.78, 0.42).normalize().multiplyScalar(120));
        snap = false;
    }

    function updateBallAndMarkers() {
        var bp = director ? director.bp : world.ball.position;
        var bs = clamp(world.camera.position.distanceTo(bp) / 55, 1, 1.35);
        world.ball.scale.setScalar(bs);
        world.ball.position.y = bp.y + (bs - 1) * 0.11;
        var blob = world.ball.userData.blob;
        blob.position.x = bp.x; blob.position.z = bp.z;
        blob.scale.setScalar(bs * (1 + bp.y * 0.25));
        blob.material.opacity = clamp(1 - bp.y * 0.3, 0.25, 1);
        var tac = camMode === 'tactical';
        if (tac !== markersOn) {
            markersOn = tac;
            players.forEach(function (p) {
                if (!p.marker) { return; }
                if (!p.marker.parent) { world.scene.add(p.marker); }
                p.marker.visible = tac;
            });
        }
        if (tac) {
            var portrait = world.camera.aspect < 0.85;
            players.forEach(function (p) {
                if (!p.marker) { return; }
                p.marker.position.set(p.pos.x, 0.04, p.pos.z);
                p.marker.rotation.set(-Math.PI / 2, 0, portrait ? -Math.PI / 2 : 0);
            });
        }
    }

    function frame(now) {
        rafId = null;
        if (!active || !world) { return; }
        var raw = lastT ? Math.min((now - lastT) / 1000, 0.05) : 0;
        lastT = now;
        if (director && !paused && raw > 0) {
            // before kick-off the teams wait in their halves; play starts with the first event
            if (director.started) {
                var steps = Math.ceil(raw / (1 / 60));
                for (var i = 0; i < steps; i++) { director.update(raw / steps); }
            }
            players.forEach(function (p) { p.update(raw, director.bp); });
        } else if (director && paused) {
            // Paused (also right after a seek rebuilt the teams): hold the current pose without
            // advancing time, so freshly built players do not stand in the rig's bind pose.
            players.forEach(function (p) { p.update(0, director.bp); });
        }
        updateCamera(raw);
        w.GMWorld.updateRoofs(world);
        w.GMWorld.tickWeather(world, raw);
        updateBallAndMarkers();
        world.renderer.render(world.scene, world.camera);
        rafId = w.requestAnimationFrame(frame);
    }

    function startLoop() {
        if (rafId === null && active) { lastT = 0; rafId = w.requestAnimationFrame(frame); }
    }

    function resize() {
        var c = el('pitch-3d-canvas');
        if (!world || !c || !c.clientWidth || !c.clientHeight) { return; }
        world.renderer.setSize(c.clientWidth, c.clientHeight);
        world.camera.aspect = c.clientWidth / c.clientHeight;
        world.camera.updateProjectionMatrix();
        snap = true;
    }

    // Camera switch: three buttons with labels from the view (translated server-side).
    function buildControls() {
        var host = el('pitch-3d-controls');
        if (!host || host.getAttribute('data-match3d') === '1') { return; }
        host.setAttribute('data-match3d', '1');
        host.textContent = '';
        var group = d.createElement('div');
        group.className = 'match3d-cams';
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', host.getAttribute('data-camera-label') || '');
        // same look as the replay speed buttons: gold when selected
        function mark(b, on) {
            b.setAttribute('aria-pressed', String(on));
            b.classList.toggle('btn-gold', on);
            b.classList.toggle('btn-outline-secondary', !on);
        }
        [['tv', 'data-cam-tv'], ['tactical', 'data-cam-tactical'], ['goal', 'data-cam-goal']].forEach(function (item) {
            var b = d.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-sm match3d-cam';
            b.textContent = host.getAttribute(item[1]) || item[0];
            b.setAttribute('data-cam', item[0]);
            mark(b, item[0] === camMode);
            b.addEventListener('click', function () {
                camMode = item[0]; snap = true;
                group.querySelectorAll('.match3d-cam').forEach(function (x) { mark(x, x === b); });
            });
            group.appendChild(b);
        });
        host.appendChild(group);
        // #146: full-screen button next to the cameras (bundles/match-3d/fullscreen.js)
        if (w.GMMatchFullscreen) { w.GMMatchFullscreen.mount(host); }
    }

    function activate() {
        var container = el('pitch-3d-canvas');
        if (!container || !hasWebGL()) { showUnavailable(); return; }
        active = true;
        container.classList.add('match3d-canvas');
        if (el('pitch-lineups')) { el('pitch-lineups').hidden = true; }
        if (el('pitch-3d-wrap')) { el('pitch-3d-wrap').hidden = false; }
        if (el('pitch-3d-unavailable')) { el('pitch-3d-unavailable').hidden = true; }
        buildControls();
        if (ready) { build(container); return; }
        if (loading) { return; }
        loading = true;
        loadAll(function () {
            w.GMPlayers.load(MODEL_URL).then(function (loaded) {
                lib = loaded; loading = false; ready = true;
                if (active) { build(container); }
            }).catch(showUnavailable);
        }, showUnavailable);
    }

    function build(container) {
        if (world) { return; }
        world = w.GMWorld.create(container);
        var pitch = el('match-pitch');
        w.GMWorld.applyWeather(world, pitch ? pitch.getAttribute('data-weather') : '',
            !!pitch && pitch.getAttribute('data-heated-pitch') === '1', !reduceMotion);
        camPos = null;
        resize();
        buildTeams();
        if (w.ResizeObserver) {
            resizeObs = new w.ResizeObserver(resize);
            resizeObs.observe(container);
        }
        startLoop();
    }

    function deactivate() {
        active = false;
        if (rafId !== null) { w.cancelAnimationFrame(rafId); rafId = null; }
        if (resizeObs) { resizeObs.disconnect(); resizeObs = null; }
        if (world) { clearPlayers(); w.GMWorld.dispose(world); }
        world = null; director = null;
    }

    function onEvent(ev) {
        if (!ev || !director || !script) { return; }
        if (director.live) { director.liveEvent(ev, playerById); } else { director.push(w.GMReplayAdapter.beat(ev, script)); }
        startLoop();
    }

    // Live positions from the 4 Hz stream. The frame carried by each state tick goes through
    // onTick below, and is used only when the stream is missing or for a restart.
    function feedPositions(frame) {
        if (director && director.live) { director.pushFrame(frame, Date.now()); startLoop(); }
    }

    function onTick(bp, lane, side, positions) {
        if (director && director.live && positions && Array.isArray(positions.players)) {
            director.pushTickFrame(positions, Date.now());
            startLoop();
        }
    }

    // Lineups changed. Before kick-off (live) or before the first event (replay) the XIs are
    // rebuilt. During the match a substitute keeps the zone of the player he replaces: he
    // takes over that body (new id, name and number), wherever it is on the pitch.
    function onLineups() {
        if (!world || !lib) { return; }
        var live = director && director.live && director.buf.length;
        if (!director || (!director.started || (director.live && !live))) { buildTeams(); return; }
        var l = lineups();
        ['home', 'away'].forEach(function (side) {
            ((l[side] && l[side].players) || []).forEach(function (lp) {
                var p = players.filter(function (x) { return x.team === side && x.zone === parseInt(lp.zone, 10); })[0];
                if (!p || Number(p.id) === Number(lp.player_id)) { return; }
                p.id = lp.player_id;
                p.name = lp.name;
                if (p.setNumber && lp.number) { p.setNumber(lp.number); }
            });
        });
    }

    // Who takes a kick-off, for the commentary: a central midfielder of that side, the same
    // stable pick for repeated updates of one event (same rule as the SIP-0281 pitch).
    function restartTakerName(ev) {
        if (!ev || ['kickoff', 'goal_restart', 'second_half_start', 'extra_time_start',
            'extra_time_second_half_start'].indexOf(ev.type) < 0) { return ''; }
        var mids = players.filter(function (p) { return p.team === ev.team_side && p.role === 'MF' && p.group.visible; })
            .sort(function (a, b) { return Math.abs(a.base.z) - Math.abs(b.base.z) || a.id - b.id; });
        if (!mids.length) { return ''; }
        var central = mids.filter(function (p) { return Math.abs(p.base.z) <= Math.abs(mids[0].base.z) + 0.15 * 68; });
        var seed = String(ev.id || '') + ':' + String(ev.minute || 0) + ':' + String(ev.added_minute || 0) + ':' + ev.team_side;
        var hash = 0;
        for (var i = 0; i < seed.length; i++) { hash = (hash * 31 + seed.charCodeAt(i)) >>> 0; }
        return central[hash % central.length].name || '';
    }

    function reset() {
        if (!world || !lib) { return; }
        buildTeams();
    }

    function wire() {
        if (!el('pitch-3d-canvas')) { return; }
        w.addEventListener('pagehide', deactivate);
        w.addEventListener('pageshow', function (e) { if (e.persisted) { activate(); } });
        activate();
    }

    if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', wire); } else { wire(); }

    w.GMPitch3D = {
        activate: activate, deactivate: deactivate, isActive: function () { return active; },
        onTick: onTick, onLineups: onLineups, reset: reset, onEvent: onEvent,
        setStyle: function () {}, isSubstituting: function () { return false; },
        feedPositions: feedPositions,
        resetPositionBuffer: function () { if (director && director.live) { director.resetBuffer(); } },
        // only the replay waits for the scene; the live match never stops for it
        isPresentationBusy: function () { return !!(director && !director.live && director.isBusy()); },
        setPlaybackPaused: function (p) { paused = !!p; },
        restartTakerName: restartTakerName,
        // runs the scene clock without drawing (headless checks on software rendering)
        advance: function (sec) {
            if (!director) { return; }
            for (var t = 0; t < Math.min(+sec || 0, 600); t += 1 / 60) {
                if (director.started) { director.update(1 / 60); }
                players.forEach(function (p) { p.update(1 / 60, director.bp); });
            }
        },
        // read-only snapshot for tests and diagnostics
        state: function () {
            return director ? {
                ready: true, started: !!director.started, finished: !!director.finished,
                score: { home: director.score.home, away: director.score.away },
                live: !!director.live, frames: director.buf ? director.buf.length : 0, swapped: !!director.endsSwapped,
                players: players.length, queued: director.queue ? director.queue.length : 0,
                beat: director.currentBeat ? director.currentBeat.type : null, camera: camMode,
                busy: director.isBusy(), pause: +(director.pause || 0).toFixed(2), hold: +(director.hold || 0).toFixed(2),
                beatT: +(director.beatT || 0).toFixed(2), shotDone: !!(director.plan && director.plan.shotDone),
                flight: director.flight ? director.flight.kind : null, pending: director.pending ? director.pending.opts.kind : null
            } : { ready: false };
        }
    };
}(window, document));
