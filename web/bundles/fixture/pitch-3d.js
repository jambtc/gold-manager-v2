/**
 * SIP-0281: 3D-only match pitch, driven by structured lineup state and live/replay signals.
 * Three.js loads on entry; unavailable WebGL retains commentary, controls and player lists.
 */
(function (w, d) {
    'use strict';

    var THREE_URL = '/bundles/three/three-0.128.0.min.js';
    var L = 100; // pitch length (world units, along z)
    var W = 64;  // pitch width  (along x)
    var COLORS = { home: 0xf59e0b, away: 0x60a5fa, gk: 0x9ca3af, ball: 0xffffff };
    var PLAYER_VISUAL_SCALE = 0.6885 * 0.85 * 0.85 * 0.95;
    var BALL_RADIUS = 1.5 * 0.6885 * 0.9 * 0.85;
    var LABEL_VISUAL_SCALE = 0.648;
    // Substitution animation (2026-09-29, redesigned after direct feedback): the first version spun
    // a brand-new mesh for ~0.8s at constant speed — "dura un istante e non è visibile a occhio
    // umano". Two fixes: (1) longer, eased rotation — slow->fast->slow via 1-cos(), not linear, so
    // it reads as a deliberate flourish instead of a flicker; (2) the outgoing player's OWN mesh is
    // reused for the incoming one (see buildScene's outgoingPool) instead of being deleted the
    // instant the scene rebuilds, which used to cut the animation short before it could be seen —
    // it keeps spinning throughout, morphing to the new jersey/name only at the fastest point
    // (paintPlayer, called from the rAF loop when t crosses 0.5).
    var SUB_SPIN_TOTAL_FRAMES = 90; // ~1.5s at 60fps
    var SUB_SPIN_TURNS = 3.5;
    // Exact rotation at progress t in [0,1]: 0 at t=0, SUB_SPIN_TURNS*2π at t=1, velocity (its
    // derivative) shaped like sin(πt) — zero at both ends, peak at t=0.5 — i.e. slow->fast->slow.
    function subSpinRotationAt(t) {
        return SUB_SPIN_TURNS * Math.PI * (1 - Math.cos(Math.PI * t));
    }

    // Testing aid (SIP-0267 tuning, 2026-09-24): ?pitch3d_home_only=1 hides the away team so the
    // manager can judge the home back line's depth without the visual noise of 22 overlapping
    // players. Debug-only, no effect unless the query param is present.
    var HOME_ONLY = /[?&]pitch3d_home_only=1(&|$)/.test(w.location.search);

    var active = false;
    var firstRender = true;
    var loading = false;
    var resizeObserver = null;
    var scene = null, camera = null, renderer = null, threeReady = false;
    // Live movement (slice 2): mesh refs + latest tick, animated toward targets in a rAF loop.
    var playerMeshes = [], ballMesh = null, ballShadowMesh = null, lastTick = null, rafId = null;
    var carrierMarkerMesh = null, carrier = null;
    var ballFlight = null, pendingBallEvent = null, lastBallEventKey = null;
    var penaltyStage = null;
    var freeKickStage = null, lastFreeKickAwardKey = null;
    // SIP-0306 Phase 3: buffered interpolation of the 4 Hz "positions" SSE snapshots (Phase 2),
    // kept separate from onTick's per-logical-tick state machine (fieldTransition/substitution/
    // penalty/free-kick staging) on purpose -- those already own .tX/.tZ while active and must
    // not be fought over by a 60fps feed that carries no event/staging context at all.
    var positionBuffer = [];
    var POSITION_RENDER_DELAY_MS = 350; // render slightly in the past so interpolation never runs dry
    var POSITION_MAX_EXTRAPOLATION_MS = 250;
    var POSITION_BUFFER_MAX_SAMPLES = 12;
    var lastPenaltyAwardKey = null;
    var fieldTransition = null, fieldTransitionSeen = {};
    var offFieldPlayers = {};
    var suppressFieldTransition = false;
    var presentationLineupsDirty = false;
    var highlightedPid = 0;
    var subWaiting = {}, subQueue = [], subActive = null, subSeen = {};
    var subDeferredTick = null, subDeferredEvent = null, subLineupsDirty = false;
    var subPausedAt = 0;
    var matchStyles = { home: 'balanced', away: 'balanced' };
    var MATCH_STYLES = ['ultra_defensive', 'very_defensive', 'defensive', 'balanced',
        'offensive', 'very_offensive', 'ultra_offensive'];
    var playerTooltip = null;
    var TEAM_KITS = {
        home: { body: '#b45309', shine: '#f59e0b' }, // gold gradient
        away: { body: '#1d4ed8', shine: '#60a5fa' }, // blue gradient
        gk:   { body: '#4b5563', shine: '#9ca3af' }  // grey
    };

    // Camera framing — the manager can adjust it live via the sliders; the choice is remembered
    // per browser (localStorage). Defaults chosen so the whole pitch (base included) is in frame.
    function loadNum(key, def) {
        try { var v = parseFloat(w.localStorage.getItem(key)); return isNaN(v) ? def : v; } catch (e) { return def; }
    }
    function saveNum(key, val) {
        try { w.localStorage.setItem(key, String(val)); } catch (e) { /* private mode: ignore */ }
    }
    var CAM_Y_RANGE = [15, 112, 180];
    var CAM_Z_RANGE = [5, 20, 320];
    var DISTANCE_CURVE = 1.32;
    var camY = loadNum('gm_pitch3d_camY', CAM_Y_RANGE[1]);
    var camZ = Math.max(CAM_Z_RANGE[0], Math.min(CAM_Z_RANGE[2], loadNum('gm_pitch3d_camZ', CAM_Z_RANGE[1])));
    var camRot = loadNum('gm_pitch3d_camRot', 0); // azimuth degrees (orbit around the pitch)
    // SIP-0306 change of ends: the worker keeps frame coordinates canonical (x=0 home goal line) and
    // flags `ends_swapped` per period; the view turns 180 degrees instead of remapping coordinates,
    // so every shot/set-piece animation below keeps working unchanged. Not a saved preference.
    var endsSwapped = false;
    function cameraAzimuth() { return (camRot + (endsSwapped ? 180 : 0)) * Math.PI / 180; }
    // Only raw worker frames carry the flag (interpolated buffer frames do not): read it there.
    function syncEndsSwapped(positions) {
        if (!positions || !Array.isArray(positions.players)) { return; }
        var next = positions.ends_swapped === true;
        if (next === endsSwapped) { return; }
        endsSwapped = next;
        updateCamera();
    }
    var CAM_PAN_KEY = 'gm_pitch3d_' + (cameraPanContext() || 'live') + '_pan';
    var camPan = cameraPanContext() ? loadCameraPan() : 0;

    function cameraPanContext() {
        var pitch = d.getElementById ? el('match-pitch') : null;
        var context = pitch ? pitch.getAttribute('data-camera-context') : '';
        return context === 'live' || context === 'replay' ? context : '';
    }

    function cameraPanValue(value) {
        var number = Number(value);
        return Number.isFinite(number) ? Math.max(-100, Math.min(100, number)) : 0;
    }

    function loadCameraPan() {
        try { return cameraPanValue(w.localStorage.getItem(CAM_PAN_KEY)); } catch (e) { return 0; }
    }

    function cameraSliderAt(value, range) {
        var clamped = Math.max(range[0], Math.min(range[2], value));
        return clamped <= range[1]
            ? 50 * (clamped - range[0]) / (range[1] - range[0])
            : 50 + 50 * (clamped - range[1]) / (range[2] - range[1]);
    }

    function cameraValueAt(progress, range) {
        var clamped = Math.max(0, Math.min(100, progress));
        return Math.round(clamped <= 50
            ? range[0] + (range[1] - range[0]) * clamped / 50
            : range[1] + (range[2] - range[1]) * (clamped - 50) / 50);
    }

    // Keep the near range usable while allowing a longer retreat toward the far limit.
    // The midpoint remains the saved default (20), so reset and initial slider stay centered.
    function distanceValueAt(progress) {
        var t = Math.max(0, Math.min(100, progress));
        if (t <= 50) {
            return Math.round(CAM_Z_RANGE[0] + (CAM_Z_RANGE[1] - CAM_Z_RANGE[0]) * t / 50);
        }
        t = (t - 50) / 50;
        return Math.round(CAM_Z_RANGE[1] + (CAM_Z_RANGE[2] - CAM_Z_RANGE[1]) * Math.pow(t, DISTANCE_CURVE));
    }

    function distanceSliderAt(value) {
        var clamped = Math.max(CAM_Z_RANGE[0], Math.min(CAM_Z_RANGE[2], value));
        if (clamped <= CAM_Z_RANGE[1]) {
            return 50 * (clamped - CAM_Z_RANGE[0]) / (CAM_Z_RANGE[1] - CAM_Z_RANGE[0]);
        }
        var t = (clamped - CAM_Z_RANGE[1]) / (CAM_Z_RANGE[2] - CAM_Z_RANGE[1]);
        return 50 + 50 * Math.pow(t, 1 / DISTANCE_CURVE);
    }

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

    // Teams keep their own display zones. Only the adapter mirrors away onto world coordinates.
    function readPlayers() {
        var teams = w.GMCombiPitch ? w.GMCombiPitch.lineups() : {};
        var out = [];
        ['home', 'away'].forEach(function (side) {
            ((teams[side] || {}).players || []).forEach(function (p) {
                var zone = parseInt(p.zone, 10);
                if (!(zone >= 1 && zone <= 64) || p.subbed_off || p.red_carded) { return; }
                var gk = zone === 64;
                var row = Math.floor((zone - 1) / 7) + 1, col = (zone - 1) % 7 + 1;
                var combinedZone = side === 'away' && !gk ? (9 - row) * 7 + (8 - col) : zone;
                var number = parseInt(p.number, 10);
                var parts = String(p.name || '').trim().split(/\s+/);
                var name = parts.length > 1 ? parts[0].charAt(0).toUpperCase() + '. ' + parts[parts.length - 1] : parts[0];
                out.push({ side: side, gk: gk, zone: gk ? 0 : combinedZone,
                    number: number >= 1 && number <= 99 ? number : 0,
                    name: name, fullName: String(p.name || ''), pid: parseInt(p.player_id, 10) || 0 });
            });
        });
        return out;
    }

    // The normalized depth is shared with positions.go: ten full-pitch mowing stripes,
    // Goal lines stay at .08/.92; keepers stand halfway into the drawn six-yard boxes.
    // .055 is the goal-area depth in pitchTexture(), mapped from texture to frame coordinates.
    var GOAL_LINE_FRAME_X = 0.08;
    var GK_FRAME_X = 0.10435; // mirrored for away; keep equal to positions.go gkFrameX
    var DISPLAY_ROW_DEPTH = [0.74, 0.69, 0.64, 0.55, 0.45, 0.35, 0.27, 0.21, 0.15];
    var LINE_GAP = 0.01;

    function limit(v, low, high) { return Math.max(low, Math.min(high, v)); }

    function staticFrameOf(pl) {
        if (pl.gk) {
            return { x: pl.side === 'home' ? GK_FRAME_X : 1 - GK_FRAME_X,
                y: 0.5, side: pl.side, line: 'gk', localDepth: GK_FRAME_X };
        }
        // Away cells in the shared DOM are point-mirrored by awayCombinedZone().
        // Undo that transform before looking up the team's own display row/column.
        var row = Math.floor((pl.zone - 1) / 7) + 1;
        var col = ((pl.zone - 1) % 7) + 1;
        if (pl.side === 'away') { row = 10 - row; col = 8 - col; }
        var localDepth = DISPLAY_ROW_DEPTH[row - 1];
        var line = row >= 7 ? 'defense' : (row >= 4 ? 'midfield' : 'attack');
        return { x: pl.side === 'home' ? localDepth : 1 - localDepth,
            y: 0.1 + (col - 1) / 6 * 0.8, side: pl.side, line: line, localDepth: localDepth };
    }

    function bandBounds(line, side) {
        var bounds = line === 'gk' ? [GOAL_LINE_FRAME_X, 0.13]
            : line === 'defense' ? [0.1, 0.3]
            : line === 'midfield' ? [0.3, 0.6] : [0.6, 0.8];
        return side === 'home' ? bounds : [1 - bounds[1], 1 - bounds[0]];
    }

    function constrainFrames(frames, ballDepth) {
        var front = limit(0.5 + 0.2 * (ballDepth - 0.5), 0.4, 0.6);
        var homeLast = -Infinity, awayLast = Infinity;
        frames.forEach(function (p) {
            var bounds = bandBounds(p.line, p.side);
            if (p.line === 'midfield') {
                if (p.side === 'home') { bounds[1] = Math.min(bounds[1], front - LINE_GAP); }
                else { bounds[0] = Math.max(bounds[0], front + LINE_GAP); }
            }
            p.x = limit(p.x, bounds[0], bounds[1]);
            if (p.line === 'defense') {
                if (p.side === 'home') { homeLast = Math.max(homeLast, p.x); }
                else { awayLast = Math.min(awayLast, p.x); }
            }
        });
        frames.forEach(function (p) {
            if (p.line !== 'attack') { return; }
            var bounds = bandBounds('attack', p.side);
            if (p.side === 'home' && awayLast !== Infinity) {
                bounds[1] = Math.min(bounds[1], awayLast - LINE_GAP);
            } else if (p.side === 'away' && homeLast !== -Infinity) {
                bounds[0] = Math.max(bounds[0], homeLast + LINE_GAP);
            }
            p.x = limit(p.x, bounds[0], bounds[1]);
        });
    }

    // Pitch markings drawn on a canvas texture (green + white lines/boxes/circle).
    function pitchTexture() {
        var cw = 512, ch = Math.round(cw * (L / W));
        var c = d.createElement('canvas');
        c.width = cw; c.height = ch;
        var g = c.getContext('2d');
        g.fillStyle = '#0b6b2e'; g.fillRect(0, 0, cw, ch);
        // Map each normalized frame boundary through the same world/plane transform
        // as frameWorldOf(). The outermost stripes are clipped at the plane edges.
        function textureRow(depth) {
            var z = (0.5 - depth) * L * 0.94;
            return (0.5 + z / GROUND_PLANE_L) * ch;
        }
        g.fillStyle = 'rgba(255,255,255,0.03)';
        for (var stripe = 0; stripe < 10; stripe += 2) {
            var top = textureRow((stripe + 1) / 10);
            g.fillRect(0, top, cw, textureRow(stripe / 10) - top);
        }
        g.strokeStyle = 'rgba(255,255,255,0.7)'; g.lineWidth = 3;
        var pad = cw * 0.04;
        g.strokeRect(pad, pad, cw - 2 * pad, ch - 2 * pad);
        g.beginPath(); g.moveTo(pad, ch / 2); g.lineTo(cw - pad, ch / 2); g.stroke();
        g.beginPath(); g.arc(cw / 2, ch / 2, cw * 0.12, 0, Math.PI * 2); g.stroke();
        var boxW = cw * 0.44, boxH = ch * 0.12, boxX = (cw - boxW) / 2;
        g.strokeRect(boxX, pad, boxW, boxH);
        g.strokeRect(boxX, ch - pad - boxH, boxW, boxH);
        // goal area (6-yard box)
        var gaW = cw * 0.24, gaH = ch * 0.055, gaX = (cw - gaW) / 2;
        g.strokeRect(gaX, pad, gaW, gaH);
        g.strokeRect(gaX, ch - pad - gaH, gaW, gaH);
        // spots (centre + two penalty spots)
        var psTop = pad + ch * 0.088, psBot = ch - pad - ch * 0.088;
        g.fillStyle = 'rgba(255,255,255,0.8)';
        [[cw / 2, ch / 2], [cw / 2, psTop], [cw / 2, psBot]].forEach(function (p) {
            g.beginPath(); g.arc(p[0], p[1], 2.5, 0, Math.PI * 2); g.fill();
        });
        // penalty arcs (the "D") + corner arcs
        var R = cw * 0.10;
        var arcStart = Math.asin(Math.min(1, (pad + boxH - psTop) / R));
        g.beginPath(); g.arc(cw / 2, psTop, R, arcStart, Math.PI - arcStart); g.stroke();
        g.beginPath(); g.arc(cw / 2, psBot, R, -Math.PI + arcStart, -arcStart); g.stroke();
        var cr = cw * 0.022;
        g.beginPath(); g.arc(pad, pad, cr, 0, Math.PI / 2); g.stroke();
        g.beginPath(); g.arc(cw - pad, pad, cr, Math.PI / 2, Math.PI); g.stroke();
        g.beginPath(); g.arc(pad, ch - pad, cr, -Math.PI / 2, 0); g.stroke();
        g.beginPath(); g.arc(cw - pad, ch - pad, cr, Math.PI, Math.PI * 1.5); g.stroke();
        var tex = new w.THREE.CanvasTexture(c);
        tex.anisotropy = 4;
        return tex;
    }

    // Procedural soccer-ball texture: white with scattered black pentagons.
    function soccerTexture() {
        var c = d.createElement('canvas'); c.width = 256; c.height = 256;
        var g = c.getContext('2d');
        g.fillStyle = '#f4f4f4'; g.fillRect(0, 0, 256, 256);
        function pent(cx, cy, r, rot) {
            g.beginPath();
            for (var i = 0; i < 5; i++) {
                var a = rot + i * 2 * Math.PI / 5 - Math.PI / 2;
                var x = cx + r * Math.cos(a), y = cy + r * Math.sin(a);
                if (i === 0) { g.moveTo(x, y); } else { g.lineTo(x, y); }
            }
            g.closePath(); g.fillStyle = '#141414'; g.fill();
        }
        var pts = [[46, 48], [130, 36], [212, 58], [36, 140], [128, 128], [220, 150], [66, 214], [168, 208]];
        for (var i = 0; i < pts.length; i++) { pent(pts[i][0], pts[i][1], 21, i * 0.7); }
        return new w.THREE.CanvasTexture(c);
    }

    function ballShadowTexture() {
        var c = d.createElement('canvas'); c.width = 64; c.height = 64;
        var g = c.getContext('2d');
        var fade = g.createRadialGradient(32, 32, 3, 32, 32, 30);
        fade.addColorStop(0, 'rgba(0,0,0,0.55)');
        fade.addColorStop(1, 'rgba(0,0,0,0)');
        g.fillStyle = fade;
        g.fillRect(0, 0, 64, 64);
        return new w.THREE.CanvasTexture(c);
    }

    function carrierTexture() {
        var c = d.createElement('canvas'); c.width = 128; c.height = 128;
        var g = c.getContext('2d');
        g.beginPath(); g.arc(64, 64, 37, 0, Math.PI * 2);
        g.strokeStyle = '#ffd54a'; g.lineWidth = 6;
        g.shadowColor = '#ffc107'; g.shadowBlur = 16; g.stroke();
        return new w.THREE.CanvasTexture(c);
    }

    function setCarrier(player) {
        carrier = player && player.mesh.visible ? player : null;
        emphasizePlayer(carrier ? carrier.pid : 0);
        if (!carrierMarkerMesh) { return; }
        carrierMarkerMesh.visible = false;
        if (carrier) {
            carrierMarkerMesh.position.set(carrier.mesh.position.x, 0.08, carrier.mesh.position.z);
        }
    }

    // Quiet name tag; the current carrier gets stronger emphasis.
    function makeLabel(text, emphasized) {
        var T = w.THREE;
        var font = (emphasized ? 'bold' : '500') + ' 30px Inter, Arial, sans-serif';
        var c = d.createElement('canvas');
        var g = c.getContext('2d');
        g.font = font;
        var padX = 9, h = 40;
        var tw = Math.max(10, Math.ceil(g.measureText(text).width));
        c.width = tw + padX * 2;
        c.height = h;
        g = c.getContext('2d'); // resizing the canvas resets the context
        g.font = font;
        g.fillStyle = emphasized ? 'rgba(0,0,0,0.68)' : 'rgba(0,0,0,0.35)';
        g.beginPath(); g.roundRect(0, 0, c.width, c.height, 6); g.fill();
        g.fillStyle = '#fff';
        g.textAlign = 'center'; g.textBaseline = 'middle';
        g.fillText(text, c.width / 2, c.height / 2 + 1);
        var sp = new T.Sprite(new T.SpriteMaterial({ map: new T.CanvasTexture(c), depthTest: false, transparent: true }));
        var Hlbl = 2.5 * LABEL_VISUAL_SCALE;
        sp.scale.set(Hlbl * c.width / c.height, Hlbl, 1);
        // Share the jersey's foot anchor; sprite-local centres stay aligned at any camera angle.
        sp.center.set(0.5, 1);
        sp.renderOrder = 999;        // always on top so the jersey never covers the name
        return sp;
    }

    function playerKit(pl) {
        var teams = w.GMCombiPitch ? w.GMCombiPitch.lineups() : {}, team = teams[pl.side] || {};
        var value = pl.gk ? team.goalkeeper_kit : team.kit;
        var fallback = pl.gk ? TEAM_KITS.gk : TEAM_KITS[pl.side] || TEAM_KITS.home;
        function hex(value, fallback) { return typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value) ? value : fallback; }
        return { left: hex(value && (pl.gk ? value.body : value.kit_left), fallback.body),
            right: hex(value && (pl.gk ? value.body : value.kit_right), pl.gk ? fallback.body : fallback.shine),
            number: hex(value && value.number_color, '#FFFFFF') };
    }

    // Hard split panels preserve crest colors even on a small camera-facing sprite.
    function playerSvg(kit, number) {
        var num = number ? String(Math.max(0, Math.min(99, Math.trunc(Number(number) || 0)))) : '';
        var outline = kit.number.toUpperCase() === '#FFFFFF' ? '#111827' : '#FFFFFF';
        var numTxt = num
            ? '<text x="22" y="29" text-anchor="middle" dominant-baseline="middle" fill="' + kit.number + '" stroke="' + outline + '" stroke-width="1" paint-order="stroke fill"'
              + ' font-size="11" font-weight="900" font-family="Inter,Arial,sans-serif">' + num + '</text>'
            : '';
        var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="118" height="129" viewBox="0 0 44 48">'
            + '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="0">'
            + '<stop offset="0%" stop-color="' + kit.left + '"/><stop offset="50%" stop-color="' + kit.left + '"/>'
            + '<stop offset="50%" stop-color="' + kit.right + '"/><stop offset="100%" stop-color="' + kit.right + '"/></linearGradient></defs>'
            + '<ellipse cx="22" cy="46" rx="9" ry="1.4" fill="rgba(0,0,0,0.28)"/>'
            // head
            + '<path d="M16.4,7.4 A5.6,5.6 0 0 1 27.6,7.4 Z" fill="#3a2a1c"/>'
            + '<circle cx="22" cy="8" r="5.4" fill="#f1c9a5"/>'
            // thin sleeves
            + '<path d="M7,20 Q4,23 6,29 L15,26 L13,14 Z" fill="' + kit.left + '" stroke="#111827" stroke-width="0.7"/>'
            + '<path d="M37,20 Q40,23 38,29 L29,26 L31,14 Z" fill="' + kit.right + '" stroke="#111827" stroke-width="0.7"/>'
            // shirt (shorter, rounded)
            + '<path d="M13,14 C15,22 15,22 14,40 Q14,42 16,42 L28,42 Q30,42 30,40 C29,22 29,22 31,14'
            + ' C26,18 18,18 13,14 Z" fill="url(#g)" stroke="#111827" stroke-width="0.8"/>'
            + '<path d="M17,13 Q22,18 27,13" fill="none" stroke="rgba(0,0,0,0.28)" stroke-width="0.8"/>'
            + numTxt
            + '</svg>';
        return 'data:image/svg+xml,' + encodeURIComponent(svg);
    }

    // Player figure: a camera-facing sprite of the jersey+head; name label (no number) below.
    // Builds (or rebuilds, for the substitution morph — see buildScene) one player's jersey sprite
    // + name label into an existing group. Split out of makePlayer so a substitution can repaint the
    // SAME group mid-spin instead of swapping to a brand-new mesh (which would cut the entrance
    // animation short the instant the DOM rebuilds — see SUB_SPIN_TOTAL_FRAMES's comment).
    function paintPlayer(g, pl) {
        var T = w.THREE;
        disposePlayerMeshChildren(g);
        while (g.children.length) { g.remove(g.children[0]); }
        g.userData = { pid: pl.pid, fullName: pl.fullName || pl.name,
            shortName: pl.name, emphasized: !!pl.pid && pl.pid === highlightedPid };
        var kit = playerKit(pl);
        var tex = new T.Texture();
        tex.minFilter = T.LinearFilter;
        var img = new Image();
        img.onload = function () {
            tex.image = img; tex.needsUpdate = true;
            if (active && renderer && scene && camera) { renderer.render(scene, camera); }
        };
        img.src = playerSvg(kit, pl.number);
        var sp = new T.Sprite(new T.SpriteMaterial({ map: tex, transparent: true }));
        var H = 9.03 * PLAYER_VISUAL_SCALE, ww = H * 44 / 48;
        sp.scale.set(ww, H, 1);
        sp.center.set(0.5, 0);
        sp.position.set(0, 0, 0); // bottom edge at the same anchor as the label's top edge
        g.add(sp);
        if (pl.name) { g.add(makeLabel(pl.name, g.userData.emphasized)); }
    }

    function disposePlayerMeshChildren(group) {
        group.children.forEach(function (child) {
            if (child.material) {
                if (child.material.map) { child.material.map.dispose(); }
                child.material.dispose();
            }
        });
    }

    function eventPlayer(event) {
        var side = event && event.team_side;
        var id = Number(event && event.player_id) || 0;
        var name = String(event && (event.player_name || event.scorer_name) || '');
        var matches = playerMeshes.filter(function (p) {
            return p.mesh.visible && p.side === side && (id > 0 ? p.pid === id : name && p.mesh.userData.fullName === name);
        });
        return matches.length === 1 ? matches[0] : null;
    }

    function onEvent(event) {
        if (freeKickStage && event && olderBallTick(event, freeKickStage.event) &&
            (event.type === 'freekick' || isBallShot(event))) { return; }
        if (freeKickStage && event && neutralEvent(event) && !olderBallTick(event, freeKickStage.event)) { finishFreeKick(false); }
        if (event && Number(event.sequence_version) === 1 && event.type === 'substitution_cancelled') {
            cancelSubstitution(event);
            return;
        }
        if (event && Number(event.sequence_version) === 1 && event.type === 'substitution_batch_start') {
            stageSubstitutes(event.pairs); return;
        }
        if (event && Number(event.sequence_version) === 1 && event.type === 'substitution') {
            stageSubstitutes(event.pairs);
            queueSubstitution(event); return;
        }
        if (isSubstituting()) { subDeferredEvent = event; return; }
        if (fieldTransition) { fieldTransition.event = event; return; }
        if (event && event.type === 'penalty_awarded') { stagePenalty(event); }
        if (event && event.type === 'freekick') { stageFreeKick(event); }
        if (freeKickStage && isFreeKickResult(event) && !isBallShot(event)) { finishFreeKick(true); }
        if (penaltyStage && event && neutralEvent(event)) { finishPenalty(false); }
        if (event && event.type === 'tactic_change') { setStyle(event.team_side, event.tactic); }
        if (formationPause(event) || (event && event.type === 'full_time')) { onTick(50, 'c', '', null, event); }
        if (neutralEvent(event)) {
            if (ballFlight && ballMesh) {
                ballMesh.userData.tX = ballMesh.position.x;
                ballMesh.userData.tZ = ballMesh.position.z;
            }
            ballFlight = null; pendingBallEvent = null;
            if (ballMesh) { ballMesh.position.y = BALL_RADIUS; }
        } else if (isBallShot(event)) {
            pendingBallEvent = event;
            // Polling can deliver the state before its event; SSE normally does the reverse.
            if (lastTick && !neutralEvent(lastTick.event) && sameBallTick(event, lastTick.event)) {
                animateBallEvent(event, lastTick.lane, lastTick.side);
            } else if (!olderBallTick(event, lastTick && lastTick.event)) {
                // Set-piece results may have no spatial state tick at all.
                animateBallEvent(event, lastTick ? lastTick.lane : 'c', event.attack_side || event.team_side);
            } else {
                pendingBallEvent = null;
            }
        }
        if (neutralEvent(event)) { setCarrier(null); }
        var actor = eventPlayer(event);
        emphasizePlayer(neutralEvent(event) ? 0 : carrier ? carrier.pid : actor ? actor.pid : 0);
        if (active && renderer) { renderer.render(scene, camera); }
    }

    function emphasizePlayer(pid) {
        highlightedPid = pid;
        playerMeshes.forEach(function (p) {
            var info = p.mesh.userData;
            var emphasized = !!p.pid && p.pid === highlightedPid;
            if (!info || info.emphasized === emphasized || !info.shortName) { return; }
            var previous = p.mesh.children[1];
            if (previous) {
                previous.material.map.dispose(); previous.material.dispose(); p.mesh.remove(previous);
            }
            info.emphasized = emphasized;
            p.mesh.add(makeLabel(info.shortName, emphasized));
        });
    }

    function playerAt(event) {
        if (!active || !renderer || !camera) { return null; }
        var rect = renderer.domElement.getBoundingClientRect();
        var ray = new w.THREE.Raycaster();
        ray.setFromCamera(new w.THREE.Vector2((event.clientX - rect.left) / rect.width * 2 - 1,
            -(event.clientY - rect.top) / rect.height * 2 + 1), camera);
        var meshes = playerMeshes.filter(function (p) { return p.mesh.visible; }).map(function (p) { return p.mesh; });
        var hits = ray.intersectObjects(meshes, true);
        return hits.length ? hits[0].object.parent : null;
    }

    function hidePlayerTooltip() { if (playerTooltip) { playerTooltip.hidden = true; } }

    function showPlayerTooltip(event) {
        var player = playerAt(event);
        if (!player || !player.userData.fullName) { hidePlayerTooltip(); return; }
        var container = el('pitch-3d-canvas');
        if (!playerTooltip) {
            playerTooltip = d.createElement('div'); playerTooltip.className = 'pitch-player-tooltip';
            playerTooltip.setAttribute('role', 'tooltip'); container.appendChild(playerTooltip);
        }
        playerTooltip.textContent = player.userData.fullName;
        playerTooltip.hidden = false;
        var rect = container.getBoundingClientRect();
        var left = Math.max(4, Math.min(rect.width - playerTooltip.offsetWidth - 4, event.clientX - rect.left + 8));
        var top = Math.max(4, Math.min(rect.height - playerTooltip.offsetHeight - 4, event.clientY - rect.top + 12));
        playerTooltip.style.left = left + 'px'; playerTooltip.style.top = top + 'px';
    }

    function hoverPlayer(event) { if (event.pointerType !== 'touch') { showPlayerTooltip(event); } }

    function leavePlayer(event) { if (event.pointerType !== 'touch') { hidePlayerTooltip(); } }

    function dismissPlayerTooltip(event) {
        var container = el('pitch-3d-canvas');
        if (container && !container.contains(event.target)) { hidePlayerTooltip(); }
    }

    function makePlayer(pl) {
        var g = new w.THREE.Group();
        paintPlayer(g, pl);
        return g;
    }

    // Pre-existing bug (2026-09-29, "tornato vecchi bug che sparisce giocatore" — reported live,
    // hit hardest during replay where lineup rebuilds happen often): buildScene has never removed a
    // player's OLD mesh from the scene when rebuilding — it only reset the playerMeshes reference
    // array, so every rebuild left the previous 22 sprites orphaned in `scene`, growing without
    // bound. Piled-up transparent sprites at nearly the same depth cause undefined draw-order/alpha
    // occlusion, which reads as a player randomly vanishing behind a stale duplicate. Every mesh not
    // reused for a substitution (see buildScene) must go through this on rebuild.
    function disposePlayerMesh(group) {
        group.traverse(function (obj) {
            if (obj.material) {
                if (obj.material.map) { obj.material.map.dispose(); }
                obj.material.dispose();
            }
            if (obj.geometry) { obj.geometry.dispose(); }
        });
        if (group.parent) { group.parent.remove(group); }
    }

    // SIP-0267 fix (2026-09-24): the field boundary used to be derived from the STATIC pitch
    // texture's own padding, matching where the drawn lines sit. That drifted away from where
    // players actually render once live positions started coming from the real per-tick frame
    // (frameWorldOf, added for live movement) — its scale is L*0.94/W*0.94, not the texture's.
    // The goal line stays at GOAL_LINE_FRAME_X while the GK stands inside the six-yard box.
    // Ground markings, posts, flags and player frames still share frameWorldOf's scale.
    var FIELD_X = W * 0.94 * 0.5;                    // half-width, at frame y=0/1 (the touchline)
    var FIELD_Z = L * 0.94 * (0.5 - GOAL_LINE_FRAME_X); // fixed goal line, independent of GK
    // The ground texture pads by a FIXED cw*0.04 (see pitchTexture): as a fraction of the plane's
    // own width that's exactly 0.04, but as a fraction of its length it's 0.04*(cw/ch) = 0.04*(W/L)
    // (ch is taller than cw by L/W). Size the plane so, after that padding, its drawn lines land
    // exactly on FIELD_X/FIELD_Z — texture, goals, flags and live players then all agree.
    var GROUND_PAD_FRAC_X = 0.04;
    var GROUND_PAD_FRAC_Z = 0.04 * (W / L);
    var GROUND_PLANE_W = FIELD_X / (0.5 - GROUND_PAD_FRAC_X);
    var GROUND_PLANE_L = FIELD_Z / (0.5 - GROUND_PAD_FRAC_Z);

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

    // Bug report (2026-09-29, screenshot): a faint bright line "dietro la porta" — the net panels
    // (back/top) were built with non-integer repeat counts (e.g. 2.288, 0.792), and RepeatWrapping
    // only tiles seamlessly on whole cycles: the leftover fractional cell wraps into a visible seam
    // right where the texture repeats. Rounding to whole cells removes the seam; a size mismatch of
    // well under one mesh cell (~0.6m) isn't visible on a net this size.
    function netMat(repX, repY) {
        var rx = Math.max(1, Math.round(repX));
        var ry = Math.max(1, Math.round(repY));
        return new w.THREE.MeshBasicMaterial({
            map: netTexture(rx, ry), transparent: true, side: w.THREE.DoubleSide, opacity: 0.9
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

    // Shared with the ball-depth clamp below (computeTargets/applyRealFrame): the net's own depth,
    // so a goal event can't place the ball past the net's back wall.
    var GOAL_HALF_WIDTH = 5.2, GOAL_HEIGHT = 3.6, GOAL_NET_DEPTH = 3.4;

    // A goal frame (posts + crossbar) ON the goal line, taller, with a draped net.
    function addGoal(scene, zEnd) {
        var T = w.THREE;
        var mat = new T.MeshStandardMaterial({ color: 0xffffff, roughness: 0.5 });
        var half = GOAL_HALF_WIDTH, hgt = GOAL_HEIGHT, r = 0.22, depth = GOAL_NET_DEPTH;
        var s = zEnd > 0 ? 1 : -1, netZ = zEnd + s * depth;
        // Bug report (2026-09-29, screenshot with the offending line traced in orange): the net's
        // and posts' base sat at EXACTLY y=0, the same height as the pitch plane — two surfaces at
        // an identical depth z-fight, which the GPU resolves by interleaving/blending both, reading
        // as a bright seam running along the whole net-meets-ground boundary. Lifting the goal's
        // base a hair above the pitch removes the coincidence; imperceptible next to a 3.6-tall goal.
        var Y_EPS = 0.04;
        var postGeo = new T.CylinderGeometry(r, r, hgt, 10);
        var lp = new T.Mesh(postGeo, mat); lp.position.set(-half, hgt / 2 + Y_EPS, zEnd); scene.add(lp);
        var rp = new T.Mesh(postGeo, mat); rp.position.set(half, hgt / 2 + Y_EPS, zEnd); scene.add(rp);
        var bar = new T.Mesh(new T.CylinderGeometry(r, r, half * 2, 10), mat);
        bar.rotation.z = Math.PI / 2; bar.position.set(0, hgt, zEnd); scene.add(bar);
        // net: back + top + two side triangles, uniform mesh cells (~0.6m) on every panel
        var dens = 0.22;
        var back = new T.Mesh(new T.PlaneGeometry(half * 2, hgt), netMat(half * 2 * dens, hgt * dens));
        back.position.set(0, hgt / 2 + Y_EPS, netZ); scene.add(back);
        var top = new T.Mesh(new T.PlaneGeometry(half * 2, depth), netMat(half * 2 * dens, depth * dens));
        top.rotation.x = -Math.PI / 2; top.position.set(0, hgt, zEnd + s * depth / 2); scene.add(top);
        var sideUv = [0, 0, 0, hgt * dens, depth * dens, 0];
        scene.add(makeTri([-half, Y_EPS, zEnd], [-half, hgt, zEnd], [-half, Y_EPS, netZ], sideUv, netMat(1, 1)));
        scene.add(makeTri([half, Y_EPS, zEnd], [half, hgt, zEnd], [half, Y_EPS, netZ], sideUv, netMat(1, 1)));
    }

    // A corner flag (pole + small flag) at a pitch corner.
    function addFlag(scene, x, z) {
        var T = w.THREE;
        var pole = new T.Mesh(new T.CylinderGeometry(0.12, 0.12, 3.4, 6),
            new T.MeshStandardMaterial({ color: 0xe5e7eb, roughness: 0.7 }));
        pole.position.set(x, 1.7, z); scene.add(pole);
        var flag = new T.Mesh(new T.PlaneGeometry(1.7, 1.05),
            new T.MeshStandardMaterial({ color: 0xef4444, roughness: 0.8, side: T.DoubleSide }));
        flag.position.set(x + (x > 0 ? -0.85 : 0.85), 3.0, z); scene.add(flag);
    }

    function addFieldExtras(scene) {
        addGoal(scene, FIELD_Z);
        addGoal(scene, -FIELD_Z);
        addFlag(scene, -FIELD_X, FIELD_Z); addFlag(scene, FIELD_X, FIELD_Z);
        addFlag(scene, -FIELD_X, -FIELD_Z); addFlag(scene, FIELD_X, -FIELD_Z);
    }

    function pitchFov(aspect) {
        // Narrow screens use a more top-down angle, so they need less FOV expansion.
        var baseAspect = 0.85;
        var halfAngle = 38 * Math.PI / 360;
        return aspect >= baseAspect ? 38
            : 2 * Math.atan(Math.tan(halfAngle) * baseAspect / aspect) * 180 / Math.PI;
    }

    function positionCamera() {
        var a = cameraAzimuth();
        var distance = camZ * (camera.aspect < 1 ? camera.aspect / 1.25 : 1);
        camera.position.set(Math.sin(a) * distance, camY, Math.cos(a) * distance);
        camera.lookAt(0, 0, 0);
        if (cameraPanContext() && camPan && w.THREE && camera.updateMatrixWorld) {
            var direction = camPan > 0 ? 1 : -1;
            var pan = camPan / 100 * cameraPanLimit(direction, a);
            camera.lookAt(Math.sin(a) * pan, 0, Math.cos(a) * pan);
        }
    }

    // Keep vertical field/goal/player bounds in view, preserving existing lateral crop and FOV.
    function cameraPanLimit(direction, angle) {
        function fits(offset) {
            camera.lookAt(Math.sin(angle) * offset, 0, Math.cos(angle) * offset);
            camera.updateMatrixWorld(true);
            for (var x = -1; x <= 1; x += 2) {
                for (var z = -1; z <= 1; z += 2) {
                    for (var y = -2; y <= 8; y += 10) {
                        var point = new w.THREE.Vector3(x * (FIELD_X + 5), y, z * (FIELD_Z + 6)).project(camera);
                        if (!Number.isFinite(point.x + point.y + point.z) ||
                            Math.abs(point.y) > 0.97 || Math.abs(point.z) > 1) { return false; }
                    }
                }
            }
            return true;
        }
        if (!fits(0)) { return 0; } // An already vertically cropped preset must not trigger auto zoom.
        var low = 0, high = Math.max(L, camZ);
        if (fits(direction * high)) { return high; }
        for (var i = 0; i < 20; i++) {
            var middle = (low + high) / 2;
            if (fits(direction * middle)) { low = middle; } else { high = middle; }
        }
        return low;
    }

    function buildScene(container) {
        var T = w.THREE;
        hidePlayerTooltip();
        disposeScene(true);
        scene = new T.Scene();
        // Grass everywhere: the void becomes pitch that fades into a green horizon (no black).
        scene.background = new T.Color(0x0b5527);
        scene.fog = new T.Fog(0x0b5527, 140, 360);

        var wPx = Math.max(1, container.clientWidth);
        var hPx = Math.max(1, container.clientHeight || Math.round(wPx * 1.5));

        camera = new T.PerspectiveCamera(pitchFov(wPx / hPx), wPx / hPx, 0.1, 1000);
        positionCamera();

        scene.add(new T.AmbientLight(0xffffff, 0.85));
        var dir = new T.DirectionalLight(0xffffff, 0.55);
        dir.position.set(30, 90, 40);
        scene.add(dir);

        // Pitch plane — sized (GROUND_PLANE_W/L) so the texture's drawn lines land exactly where
        // the goals/flags/live players actually are (see the comment above FIELD_X/FIELD_Z). It does
        // NOT reach far enough to cover the goal net's own depth (net back edge sits ~1.27 units past
        // this plane's edge — the padding ratio is fixed to keep the drawn lines aligned, so this
        // can't just be enlarged), so the plain `ground` plane below shows right behind each goal.
        var plane = new T.Mesh(
            new T.PlaneGeometry(GROUND_PLANE_W, GROUND_PLANE_L),
            // Bug report (2026-09-29, orange-annotated screenshot): `ground` used to sit 0.06 below
            // `plane` to avoid z-fighting where they overlap — that step created a lit vertical riser
            // exactly where the two planes meet, reading as "an extra white line outside the pitch"
            // right behind the goal (the one place the smaller `plane` doesn't reach). polygonOffset
            // is the correct fix for two coplanar overlapping surfaces: no gap, no riser, no z-fight.
            new T.MeshStandardMaterial({ map: pitchTexture(), roughness: 1, polygonOffset: true, polygonOffsetFactor: -1, polygonOffsetUnits: -1 })
        );
        plane.rotation.x = -Math.PI / 2;
        scene.add(plane);

        // Large grass plane extending past the lines, so the field continues to the horizon. Same
        // color as the pitch texture's own base fill (#0b6b2e) so the seam is invisible, and now
        // coplanar with `plane` (see polygonOffset above) instead of offset below it.
        var ground = new T.Mesh(new T.PlaneGeometry(600, 600),
            new T.MeshStandardMaterial({ color: 0x0b6b2e, roughness: 1 }));
        ground.rotation.x = -Math.PI / 2;
        scene.add(ground);

        addFieldExtras(scene); // goals + corner flags

        var previousByPid = {};
        var hadLineup = playerMeshes.length > 0;
        playerMeshes.forEach(function (p) {
            if (p.pid) { previousByPid[p.pid] = p; }
        });

        // Player figures; keep refs + base position so they can breathe with the ball.
        var players = readPlayers();
        var bases = players.map(staticFrameOf);
        var initial = bases.map(function (p) {
            return { x: p.x, y: p.y, side: p.side, line: p.line };
        });
        constrainFrames(initial, 0.5);

        // Substitutes reuse the mesh of whichever player left this rebuild (matched by id set, not
        // slot/zone — order doesn't matter, there's rarely more than one sub per rebuild) so their
        // entrance spin has something to keep spinning instead of being deleted on the spot.
        var newPidSet = {};
        for (var ni = 0; ni < players.length; ni++) {
            if (players[ni].pid) { newPidSet[players[ni].pid] = true; }
        }
        var outgoingPool = hadLineup
            ? playerMeshes.filter(function (p) { return p.pid && !newPidSet[p.pid]; })
            : [];

        playerMeshes = [];
        for (var i = 0; i < players.length; i++) {
            var pl = players[i];
            if (HOME_ONLY && pl.side === 'away') { continue; }
            var pos = frameWorldOf(initial[i]);
            var isNewEntrant = !!pl.pid && hadLineup && !previousByPid[pl.pid];
            var reused = (isNewEntrant && outgoingPool.length) ? outgoingPool.pop() : null;
            var group;
            if (reused) {
                // buildScene replaces `scene` with a brand-new THREE.Scene every call (see top of
                // this function) — the reused mesh still belongs to the OLD one, so it must be
                // re-added here or it renders nowhere at all. This was the actual cause of "sparisce
                // giocatore" (2026-09-29): the substitute's mesh existed and kept spinning in memory,
                // just never attached to the scene actually being rendered.
                group = reused.mesh;
                group.position.set(pos.x, 0, pos.z);
                scene.add(group);
            } else {
                if (pl.pid && previousByPid[pl.pid]) { disposePlayerMesh(previousByPid[pl.pid].mesh); }
                group = makePlayer(pl);
                group.position.set(pos.x, 0, pos.z);
                scene.add(group);
            }
            if (offFieldPlayers[pl.pid] || (previousByPid[pl.pid] && !previousByPid[pl.pid].mesh.visible)) { group.visible = false; }
            playerMeshes.push({ mesh: group, side: pl.side, gk: pl.gk, line: bases[i].line,
                pid: pl.pid, baseDepth: bases[i].x, localDepth: bases[i].localDepth,
                baseWidth: bases[i].y, tX: pos.x, tZ: pos.z,
                pendingFrame: !!pl.pid && hadLineup &&
                    (!previousByPid[pl.pid] || previousByPid[pl.pid].pendingFrame),
                spin: isNewEntrant && !(w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches)
                    ? { frame: 0, total: SUB_SPIN_TOTAL_FRAMES, swapped: !reused, morphTo: reused ? pl : null }
                    : null });
        }
        // Any outgoing mesh left unpaired (e.g. a red card with no substitute) has nothing to morph
        // into — remove it normally, same as before this reuse mechanism existed.
        outgoingPool.forEach(function (p) { disposePlayerMesh(p.mesh); });

        // Ball: 3D sphere with a soccer-ball texture (rolls in the animation loop).
        ballMesh = new T.Mesh(
            new T.SphereGeometry(BALL_RADIUS, 28, 28),
            new T.MeshStandardMaterial({ map: soccerTexture(), roughness: .55, metalness: 0 })
        );
        ballMesh.position.set(0, BALL_RADIUS, 0);
        ballMesh.userData = { tX: 0, tZ: 0 };
        scene.add(ballMesh);

        ballShadowMesh = new T.Mesh(
            new T.PlaneGeometry(BALL_RADIUS * 4.2, BALL_RADIUS * 4.2),
            new T.MeshBasicMaterial({ map: ballShadowTexture(), transparent: true, depthWrite: false })
        );
        ballShadowMesh.rotation.x = -Math.PI / 2;
        ballShadowMesh.position.set(-BALL_RADIUS * 0.55, 0.03, -BALL_RADIUS * 0.75);
        scene.add(ballShadowMesh);

        carrierMarkerMesh = new T.Mesh(
            new T.PlaneGeometry(14 * PLAYER_VISUAL_SCALE, 14 * PLAYER_VISUAL_SCALE),
            new T.MeshBasicMaterial({ map: carrierTexture(), transparent: true, depthWrite: false })
        );
        carrierMarkerMesh.rotation.x = -Math.PI / 2;
        carrierMarkerMesh.visible = false;
        carrier = null;
        scene.add(carrierMarkerMesh);

        if (!renderer) {
            renderer = new T.WebGLRenderer({ antialias: true });
            container.appendChild(renderer.domElement);
            renderer.domElement.addEventListener('webglcontextlost', contextLost);
            renderer.domElement.addEventListener('pointermove', hoverPlayer);
            renderer.domElement.addEventListener('pointerdown', showPlayerTooltip);
            renderer.domElement.addEventListener('pointerleave', leavePlayer);
        }
        renderer.setPixelRatio(Math.min(w.devicePixelRatio || 1, 2));
        renderer.setSize(wPx, hPx);

        if (lastTick) { onTick(lastTick.bp, lastTick.lane, lastTick.side, lastTick.positions, lastTick.event); }
        else { onTick(50, 'c', '', null, { type: 'pre_match' }); }
        renderer.render(scene, camera);
        startLoop();
    }

    // SIP-0267 (real movement): map one SIP-0259 frame player (x=depth 0..1 home-goal..away-goal,
    // y=width 0..1) into world coordinates. Independent of the DOM/zone heuristic below — the frame
    // already gives each of the 22 players a real, individually-varying position (worker-go
    // synthesizes it with per-role "reach" and lane drift, SIP-0267), so no team-block shift or
    // nearest-attacker snap is needed here: this is true per-player movement, not an approximation.
    // Width mirrors for away to match the 2D's own convention (each side's zones are authored from
    // its own attacking direction; away's "left" is the pitch's absolute right).
    function frameWorldOf(p) {
        var z = (0.5 - p.x) * L * 0.94;
        var y = p.side === 'away' ? (1 - p.y) : p.y;
        var x = (y - 0.5) * W * 0.94;
        return { x: x, z: z };
    }

    // Bug report (2026-09-30): on a goal, the ball's z came straight from the 0..1 depth formula
    // (frameWorldOf/computeTargets), which reaches the edge of the WHOLE 3D world (±L*0.94/2) — far
    // past the goal line (FIELD_Z) AND past the net's own back wall (FIELD_Z + GOAL_NET_DEPTH), so
    // the ball visibly flew out behind the net instead of stopping inside it. Same bug on both ends;
    // more noticeable on the near/camera-side goal, unnoticed on the far one. Clamp into the net.
    var NET_BACK_MARGIN = 0.25;
    function clampBallZ(z) {
        var netBack = FIELD_Z + GOAL_NET_DEPTH - NET_BACK_MARGIN;
        return Math.max(-netBack, Math.min(netBack, z));
    }

    // Cosmetic paths only: outcomes, players and recorded spatial signals stay unchanged.
    function ballFlightAt(flight, elapsed) {
        var t = Math.max(0, Math.min(1, elapsed / flight.duration));
        if (t === 1) { return { x: flight.to.x, z: flight.to.z, y: BALL_RADIUS }; }
        var from = flight.from, to = flight.to, height;
        if (flight.contact) {
            if (t < 0.55) {
                to = flight.contact; t /= 0.55;
                height = Math.sin(Math.PI * t) * 2.4;
            } else {
                from = flight.contact; t = (t - 0.55) / 0.45;
                height = Math.abs(Math.sin(Math.PI * t * 2)) * 2.2 * (1 - t);
            }
        } else {
            height = Math.sin(Math.PI * t) * 3;
        }
        return { x: from.x + (to.x - from.x) * t,
            z: from.z + (to.z - from.z) * t, y: BALL_RADIUS + height };
    }

    function sameBallTick(event, tick) {
        return !!event && !!tick && Number.isFinite(Number(event.minute)) &&
            Number(event.minute) === Number(tick.minute) &&
            (event.added_minute == null || tick.added_minute == null ||
                Number(event.added_minute) === Number(tick.added_minute));
    }

    function olderBallTick(event, tick) {
        if (!event || !tick || event.minute == null || tick.minute == null) { return false; }
        return Number(event.minute) < Number(tick.minute) ||
            (Number(event.minute) === Number(tick.minute) &&
                Number(event.added_minute || 0) < Number(tick.added_minute || 0));
    }

    function isPenaltyResult(event) {
        return !!event && (event.type === 'penalty_miss' ||
            ((event.origin === 'penalty' || event.is_penalty === true) &&
                ['goal', 'gk_save', 'near_miss'].indexOf(event.type) !== -1));
    }

    function isBallShot(event) {
        return !!event && (event.type === 'near_miss' || event.type === 'gk_save' || isPenaltyResult(event) ||
            (event.type === 'goal' && (event.origin === 'freekick' || isFreeKickResult(event))));
    }

    function isFreeKickResult(event) {
        if (!freeKickStage || !event || event.team_side !== freeKickStage.event.team_side ||
            olderBallTick(event, freeKickStage.event) ||
            ['goal', 'gk_save', 'near_miss', 'attack_attempt'].indexOf(event.type) < 0) { return false; }
        return event.origin === 'freekick' || event.set_piece === 'freekick' ||
            (!event.origin && !olderBallTick(event, freeKickStage.event) &&
                Number(event.minute) + Number(event.added_minute || 0) <=
                Number(freeKickStage.event.minute) + Number(freeKickStage.event.added_minute || 0) + 1);
    }

    function stageFreeKick(event) {
        if (!active || !ballMesh || (event.team_side !== 'home' && event.team_side !== 'away') ||
            olderBallTick(event, lastTick && lastTick.event) ||
            (freeKickStage && olderBallTick(event, freeKickStage.event))) { return; }
        var key = event.id != null ? String(event.id) : [event.minute, event.added_minute, event.team_side, event.player_id].join(':');
        if (key === lastFreeKickAwardKey) { return; }
        var taker = eventPlayer(event);
        if (!taker) { return; }
        finishPenalty(false); finishFreeKick(false);
        taker = eventPlayer(event);
        if (!taker) { return; }
        var direction = event.team_side === 'home' ? -1 : 1;
        var dx = -taker.tX, dz = direction * FIELD_Z - taker.tZ;
        var distance = Math.hypot(dx, dz) || 1;
        var ux = dx / distance, uz = dz / distance;
        var spot = { x: taker.tX + ux * 2.6, z: taker.tZ + uz * 2.6 };
        var wallDistance = Math.min(8, distance * 0.45);
        var wallX = spot.x + ux * wallDistance, wallZ = spot.z + uz * wallDistance;
        var defenders = playerMeshes.filter(function (p) { return p.mesh.visible && !p.gk && p.side !== event.team_side; });
        defenders.sort(function (a, b) {
            return Number(a.line !== 'defense') - Number(b.line !== 'defense') ||
                Math.hypot(a.tX - wallX, a.tZ - wallZ) - Math.hypot(b.tX - wallX, b.tZ - wallZ) || a.pid - b.pid;
        });
        freeKickStage = { event: event, started: Date.now(), spot: spot, taker: taker,
            wall: defenders.slice(0, 2), deferred: null,
            targets: playerMeshes.map(function (p) { return { player: p, x: p.tX, z: p.tZ }; }) };
        freeKickStage.wall.forEach(function (p, index) {
            var offset = (index - (freeKickStage.wall.length - 1) / 2) * 2.4;
            p.tX = Math.max(-FIELD_X + 2, Math.min(FIELD_X - 2, wallX - uz * offset));
            p.tZ = Math.max(-FIELD_Z + 2, Math.min(FIELD_Z - 2, wallZ + ux * offset));
        });
        lastFreeKickAwardKey = key;
        ballFlight = null; pendingBallEvent = null;
        ballMesh.userData.tX = spot.x; ballMesh.userData.tZ = spot.z;
        setCarrier(null); emphasizePlayer(taker.pid); startLoop();
    }

    function finishFreeKick(applyDeferred) {
        if (!freeKickStage) { return; }
        var stage = freeKickStage;
        freeKickStage = null;
        stage.targets.forEach(function (target) { target.player.tX = target.x; target.player.tZ = target.z; });
        if (applyDeferred && stage.deferred) {
            var tick = stage.deferred;
            onTick(tick.bp, tick.lane, tick.side, tick.positions, tick.event);
        }
        flushPresentationLineups();
    }

    function stagePenalty(event) {
        if (!active || !ballMesh || (event.team_side !== 'home' && event.team_side !== 'away')) { return; }
        if (olderBallTick(event, lastTick && lastTick.event)) { return; }
        var key = event.id != null ? String(event.id) : [event.minute, event.added_minute, event.team_side].join(':');
        if (key === lastPenaltyAwardKey) { return; }
        if (penaltyStage && sameBallTick(penaltyStage.event, event)) { return; }
        finishFreeKick(false);
        finishPenalty(false);
        var taker = eventPlayer(event);
        if (!taker && event.taker_name) {
            taker = playerMeshes.find(function (p) {
                return p.mesh.visible && p.side === event.team_side && p.mesh.userData.fullName === event.taker_name;
            });
        }
        if (!taker) { return; }
        lastPenaltyAwardKey = key;
        var direction = event.team_side === 'home' ? -1 : 1;
        var spot = direction * (FIELD_Z - GROUND_PLANE_L * 0.088);
        penaltyStage = { event: event, started: Date.now(), spot: spot, deferred: null,
            targets: playerMeshes.map(function (p) { return { player: p, x: p.tX, z: p.tZ }; }) };
        playerMeshes.forEach(function (p) {
            if (!p.mesh.visible) { return; }
            if (p === taker) { p.tX = 0; p.tZ = spot - direction * 1.5; }
            else if (p.gk && p.side !== event.team_side) { p.tX = 0; p.tZ = direction * (FIELD_Z - 0.5); }
            else if (!p.gk) {
                // All other players outside the area and the penalty arc, behind the spot.
                var boundary = Math.min(FIELD_Z - GROUND_PLANE_L * 0.12 - 2,
                    Math.abs(spot) - GROUND_PLANE_W * 0.10 - 2);
                p.tZ = direction * Math.min(direction * p.tZ, boundary);
            }
        });
        ballFlight = null; pendingBallEvent = null;
        ballMesh.userData.tX = 0; ballMesh.userData.tZ = spot;
        setCarrier(null); emphasizePlayer(taker.pid); startLoop();
    }

    function finishPenalty(applyDeferred) {
        if (!penaltyStage) { return; }
        var stage = penaltyStage;
        penaltyStage = null;
        stage.targets.forEach(function (target) { target.player.tX = target.x; target.player.tZ = target.z; });
        if (applyDeferred && stage.deferred) {
            var tick = stage.deferred;
            onTick(tick.bp, tick.lane, tick.side, tick.positions, tick.event);
        }
        flushPresentationLineups();
    }

    function flushPresentationLineups() {
        if (presentationLineupsDirty && !fieldTransition && !penaltyStage && !freeKickStage) {
            presentationLineupsDirty = false;
            onLineups();
        }
    }

    function transitionKind(event) {
        if (!event) { return ''; }
        if (['pre_match', 'kickoff', 'second_half_start', 'extra_time_start', 'extra_time_second_half_start'].indexOf(event.type) !== -1 ||
            event.phase === 'not_started') { return 'enter'; }
        if (['half_time', 'extra_time_interval', 'extra_time_half_time', 'full_time'].indexOf(event.type) !== -1 ||
            ['half_time', 'extra_time_wait', 'extra_time_half_time', 'finished'].indexOf(event.phase) !== -1) { return 'exit'; }
        return '';
    }

    function stageFieldTransition(event) {
        var kind = transitionKind(event);
        if (!kind || suppressFieldTransition) { return; }
        var phase = kind === 'enter' ?
            (['second_half_start', 'extra_time_start', 'extra_time_second_half_start'].indexOf(event.type) !== -1 ? event.type : 'pre_match') :
            (event.type === 'full_time' || event.phase === 'finished' ? 'full_time' :
                event.type === 'half_time_analysis' || event.phase === 'half_time' ? 'half_time' : event.type || event.phase);
        if (fieldTransitionSeen[phase] || !playerMeshes.length ||
            playerMeshes.some(function (p) { return !p.mesh.position; })) { return; }
        fieldTransitionSeen[phase] = true;
        var participants = playerMeshes.filter(function (p) { return p.mesh.visible || (kind === 'enter' && offFieldPlayers[p.pid]); });
        if (kind === 'exit') { participants.forEach(function (p) { offFieldPlayers[p.pid] = true; }); }
        if (w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            participants.forEach(function (p) {
                p.mesh.visible = kind === 'enter';
                if (kind === 'enter') { p.mesh.position.x = p.tX; p.mesh.position.z = p.tZ; }
            });
            if (kind === 'enter') { offFieldPlayers = {}; }
            return;
        }
        var entries = participants.map(function (p) {
            // One right-side midfield entrance; stable delays keep players staggered.
            var seed = (p.pid * 2654435761 + Number(event.minute || 0) * 97) >>> 0;
            var edge = { x: FIELD_X + 3, z: 0 };
            var from = kind === 'enter' ? edge : { x: p.mesh.position.x, z: p.mesh.position.z };
            var to = kind === 'enter' ? { x: p.tX, z: p.tZ } : edge;
            if (kind === 'enter') { p.mesh.position.x = from.x; p.mesh.position.z = from.z; p.mesh.visible = false; }
            return { player: p, from: from, to: to, delay: seed % 800 };
        });
        fieldTransition = { kind: kind, started: Date.now(), entries: entries, tick: null, event: null };
        ballFlight = null; pendingBallEvent = null; setCarrier(null); emphasizePlayer(0);
        startLoop();
    }

    function advanceFieldTransition(now) {
        if (!fieldTransition) { return false; }
        if (subPausedAt) { return false; }
        var stage = fieldTransition, complete = true;
        stage.entries.forEach(function (entry) {
            var progress = Math.max(0, Math.min(1, (now - stage.started - entry.delay) / 1400));
            var t = progress * progress * (3 - 2 * progress);
            var p = entry.player;
            p.mesh.visible = stage.kind === 'enter' ? progress > 0 : progress < 1;
            p.mesh.position.x = entry.from.x + (entry.to.x - entry.from.x) * t;
            p.mesh.position.z = entry.from.z + (entry.to.z - entry.from.z) * t;
            if (progress < 1) { complete = false; }
        });
        if (complete) {
            fieldTransition = null;
            if (stage.kind === 'enter') { offFieldPlayers = {}; }
            if (stage.event) { onEvent(stage.event); }
            if (stage.tick) { onTick(stage.tick.bp, stage.tick.lane, stage.tick.side, stage.tick.positions, stage.tick.event); }
            flushPresentationLineups();
        }
        return true;
    }

    function animateBallEvent(event, lane, side) {
        if (!ballMesh || !isBallShot(event) || neutralEvent(event)) { return; }
        side = event.attack_side === 'home' || event.attack_side === 'away' ? event.attack_side : side;
        if (event.attack_side !== 'home' && event.attack_side !== 'away' &&
            (event.team_side === 'home' || event.team_side === 'away')) { side = event.team_side; }
        if (side !== 'home' && side !== 'away') { return; }
        var key = event.id != null ? String(event.id) :
            [event.type, event.minute, event.added_minute, event.team_side, event.player_id].join(':');
        pendingBallEvent = null;
        if (lastBallEventKey === key) { return; }
        lastBallEventKey = key;
        lane = event.attack_lane === 'l' || event.attack_lane === 'c' || event.attack_lane === 'r' ? event.attack_lane : lane;
        // Missing/central lane uses a fixed right-side miss, never a random replay outcome.
        var flank = lane === 'l' ? -1 : 1;
        if (side === 'away') { flank *= -1; }
        var direction = side === 'home' ? -1 : 1;
        var contact = null, target;
        if (event.type === 'near_miss' || event.type === 'penalty_miss') {
            target = { x: flank * (GOAL_HALF_WIDTH + BALL_RADIUS + 3), z: direction * (FIELD_Z + 4) };
        } else if (event.type === 'goal') {
            target = { x: flank * GOAL_HALF_WIDTH * 0.5, z: direction * (FIELD_Z + GOAL_NET_DEPTH - NET_BACK_MARGIN) };
        } else {
            var keeper = playerMeshes.find(function (p) {
                return p.gk && p.side !== side && p.mesh.visible && Number.isFinite(p.tX) && Number.isFinite(p.tZ);
            });
            contact = keeper ? { x: keeper.tX, z: keeper.tZ } : { x: 0, z: direction * (FIELD_Z - 3) };
            target = { x: Math.max(-FIELD_X + 2, Math.min(FIELD_X - 2, contact.x + flank * 4)),
                z: Math.max(-FIELD_Z + 2, Math.min(FIELD_Z - 2, contact.z - direction * 7)) };
        }
        ballFlight = { from: { x: ballMesh.position.x, z: ballMesh.position.z }, contact: contact,
            to: target, event: event, started: Date.now(), duration: contact ? 1400 : 1100 };
        if (penaltyStage && isPenaltyResult(event) && event.team_side === penaltyStage.event.team_side) {
            ballFlight.from = { x: 0, z: penaltyStage.spot };
            ballFlight.started = Math.max(ballFlight.started, penaltyStage.started + 1000);
        }
        if (freeKickStage && isFreeKickResult(event)) {
            ballFlight.from = { x: freeKickStage.spot.x, z: freeKickStage.spot.z };
            ballFlight.started = Math.max(ballFlight.started, freeKickStage.started + 1000);
            if (freeKickStage.deferred && olderBallTick(freeKickStage.deferred.event, event)) {
                freeKickStage.deferred = null;
            }
        }
        ballMesh.userData.tX = target.x; ballMesh.userData.tZ = target.z;
        setCarrier(null);
        startLoop();
    }

    // Apply a real per-tick frame from the worker (live matches only). Returns true if it moved
    // at least the ball (i.e. a usable frame was present), so the caller can skip the fallback.
    function applyRealFrame(positions) {
        if (!positions || !Array.isArray(positions.players) || !ballMesh) { return false; }
        var byPid = {};
        for (var i = 0; i < playerMeshes.length; i++) {
            var p = playerMeshes[i];
            if (p.pid) { byPid[p.pid] = p; }
        }
        var matched = 0;
        var visible = {};
        for (var j = 0; j < positions.players.length; j++) {
            var fp = positions.players[j];
            var mesh = byPid[fp.id];
            if (!mesh) { continue; }
            // Also place old live frames at the new GK anchor until the worker is rebuilt.
            var pos = frameWorldOf(mesh.gk ? { x: mesh.baseDepth, y: fp.y, side: fp.side } : fp);
            mesh.tX = pos.x;
            mesh.tZ = pos.z;
            visible[fp.id] = true;
            mesh.pendingFrame = false;
            matched++;
        }
        if (matched === 0) { return false; } // DOM had no matching player_id (e.g. old cached page)
        for (var k = 0; k < playerMeshes.length; k++) {
            var current = playerMeshes[k];
            current.mesh.visible = !!visible[current.pid] || !!current.pendingFrame;
        }
        var ballPos = frameWorldOf({ x: positions.ball_x, y: positions.ball_y, side: 'home' });
        var clampedZ = clampBallZ(ballPos.z);
        var a = cameraAzimuth();
        ballMesh.userData.tX = ballPos.x + Math.sin(a) * 2.6; // nudge toward camera, see computeTargets
        ballMesh.userData.tZ = clampBallZ(clampedZ + Math.cos(a) * 2.6);
        if (positions.centre_restart === true) {
            ballMesh.userData.tX = 0;
            ballMesh.userData.tZ = 0;
        }
        return true;
    }

    // SIP-0306 Phase 3: true while a staged animation (substitution walk-on, field transition,
    // penalty or free-kick set-piece) already owns every mesh's .tX/.tZ target -- the same gate
    // onTick itself uses at its own entry points, reused here so the buffered feed never clobbers
    // a staged target mid-animation.
    function positionsSuspended() {
        return !!fieldTransition || isSubstituting() || !!penaltyStage || !!freeKickStage;
    }

    function lerp(a, b, t) { return a + (b - a) * t; }

    // Interpolates (t in [0,1]) or extrapolates (t>1, continuing the same velocity) between two
    // SIP-0259-shaped frames. Players present in only one frame (a substitute arriving, a red
    // card leaving) are taken as-is from whichever frame has them -- the same "no walk-on, no
    // fade-out" limitation already documented server-side (SpatialState.SetTarget), not a new one.
    function interpolatePositionFrames(a, b, t) {
        var out = { ball_x: lerp(a.ball_x, b.ball_x, t), ball_y: lerp(a.ball_y, b.ball_y, t), players: [] };
        var byKeyB = {};
        b.players.forEach(function (p) { byKeyB[p.id + '_' + p.side] = p; });
        var seenInA = {};
        a.players.forEach(function (pa) {
            var key = pa.id + '_' + pa.side;
            seenInA[key] = true;
            var pb = byKeyB[key];
            if (!pb) { out.players.push(pa); return; }
            out.players.push({ id: pa.id, side: pa.side, gk: pa.gk, x: lerp(pa.x, pb.x, t), y: lerp(pa.y, pb.y, t) });
        });
        b.players.forEach(function (pb) {
            if (!seenInA[pb.id + '_' + pb.side]) { out.players.push(pb); }
        });
        return out;
    }

    // Reads the position buffer at renderTime (already shifted POSITION_RENDER_DELAY_MS into the
    // past by the caller). Holds the earliest sample while the buffer is still filling, holds the
    // latest sample once extrapolation would run past POSITION_MAX_EXTRAPOLATION_MS, otherwise
    // interpolates between the two bracketing real samples -- never a raw, un-timed snap.
    function bufferedPositionFrameAt(renderTime) {
        var len = positionBuffer.length;
        if (!len) { return null; }
        var first = positionBuffer[0], last = positionBuffer[len - 1];
        if (renderTime <= first.t) { return first.frame; }
        if (renderTime >= last.t) {
            var aheadMs = renderTime - last.t;
            if (len < 2 || aheadMs > POSITION_MAX_EXTRAPOLATION_MS) { return last.frame; }
            var prev = positionBuffer[len - 2];
            var span = last.t - prev.t;
            if (span <= 0) { return last.frame; }
            return interpolatePositionFrames(prev.frame, last.frame, 1 + aheadMs / span);
        }
        for (var i = 0; i < len - 1; i++) {
            var s0 = positionBuffer[i], s1 = positionBuffer[i + 1];
            if (renderTime >= s0.t && renderTime <= s1.t) {
                var frac = s1.t > s0.t ? (renderTime - s0.t) / (s1.t - s0.t) : 0;
                return interpolatePositionFrames(s0.frame, s1.frame, frac);
            }
        }
        return last.frame;
    }

    // SIP-0306 Phase 3 entry point: one 4 Hz "positions" SSE snapshot (Phase 2), buffered for
    // smooth, correctly-timed playback instead of being applied immediately. Reduced-motion and
    // any staged animation both suspend AND clear the buffer (not just skip it), so resuming never
    // interpolates across a gap between a stale pre-suspend sample and a fresh post-suspend one.
    function feedPositions(positions) {
        if (!active || !positions || !Array.isArray(positions.players)) { return; }
        if (positionsSuspended() || (w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches)) {
            positionBuffer = [];
            return;
        }
        syncEndsSwapped(positions);
        positionBuffer.push({ t: Date.now(), frame: positions });
        if (positionBuffer.length > POSITION_BUFFER_MAX_SAMPLES) {
            positionBuffer.splice(0, positionBuffer.length - POSITION_BUFFER_MAX_SAMPLES);
        }
        startLoop();
    }

    // Dropping stale samples across a reconnect gap is the client half of SIP-0306's "reconnection
    // always resyncs" requirement; the server half is unchanged -- the next real "state" tick
    // (existing SIP-0259 broadcast, at most one MinSpacing away) still carries the authoritative
    // frame via onTick/applyRealFrame exactly as before Phase 3 existed.
    function resetPositionBuffer() { positionBuffer = []; }

    // Map the live signals (same as the 2D GMCombiPitch) to 3D targets. Fallback for when no real
    // per-player frame is available (replay has no live positions; pre-kickoff has no tick at all).
    function computeTargets(bp, lane, attackSide, event) {
        if (!ballMesh) { return; }
        bp = bp < 0 ? 0 : (bp > 100 ? 100 : bp);
        // Only possession events identify a carrier. A scorer, fouler or keeper is not
        // necessarily where the ball finishes; authoritative live frames bypass this fallback.
        var possessor = event && (event.type === 'possession_control' || event.type === 'midfield_duel')
            ? eventPlayer(event) : null;
        if (possessor && possessor.side !== attackSide) { possessor = null; }
        var centreBall = !possessor && bp === 50 && (lane === 'c' || !lane);
        // Ball depth: bp=100 -> far (away goal, -z); bp=0 -> near (home goal, +z).
        var bz = clampBallZ((0.5 - bp / 100) * L * 0.94);
        var bx = 0;
        if (lane === 'l' || lane === 'r') {
            var homeLeft = lane === 'l';
            var toLeft = (attackSide === 'away') ? !homeLeft : homeLeft;
            var distFromCenter = Math.abs(bp - 50) / 50;      // 0 mid .. 1 at a goal
            var off = (W * 0.30) * (1 - distFromCenter);       // full flank at midfield, 0 at goal
            bx = toLeft ? -off : off;
        }
        // Match the Go frame's shifts and constraints when no position frame exists
        // (pre-kickoff, replay and PHP matches).
        var depth = bp / 100;
        var homeShift = 0, awayShift = 0;
        if (attackSide === 'home') {
            homeShift = 0.12 * (depth - 0.5) * 2;
            awayShift = -0.06;
        } else if (attackSide === 'away') {
            awayShift = 0.12 * (0.5 - depth) * 2;
            homeShift = 0.06;
        }
        var frames = playerMeshes.map(function (p) {
            var reach = 0.4 + 0.6 * p.localDepth;
            var shift = p.side === 'home' ? homeShift : -awayShift;
            return { x: p.gk ? p.baseDepth : p.baseDepth + shift * reach,
                y: p.baseWidth, side: p.side, line: p.line };
        });
        constrainFrames(frames, depth);
        for (var i = 0; i < playerMeshes.length; i++) {
            var pos = frameWorldOf(frames[i]);
            playerMeshes[i].tX = pos.x;
            playerMeshes[i].tZ = pos.z;
        }
        // Ball to the nearest attacker's feet during build-up; at the goal keep it goal-ward.
        var designated = null;
        if (possessor) {
            bx = possessor.tX; bz = possessor.tZ;
            designated = possessor;
        } else if (!centreBall && (attackSide === 'home' || attackSide === 'away') && Math.abs(bp - 50) < 33) {
            var best = null, bestD = Infinity;
            for (var j = 0; j < playerMeshes.length; j++) {
                var q = playerMeshes[j];
                if (!q.mesh.visible || q.gk || q.side !== attackSide) { continue; }
                var dx = q.tX - bx, dz = (q.tZ - bz) * 1.4;
                var dd = dx * dx + dz * dz;
                if (dd < bestD) { bestD = dd; best = q; }
            }
            if (best) { bx = best.tX; bz = best.tZ; designated = best; }
        }
        // Nudge the ball slightly toward the camera so it sits IN FRONT of its own possessor
        // never hidden behind him), while an opponent actually between it and the camera — being
        // nearer — still covers it via the depth test.
        var a = cameraAzimuth();
        if (!centreBall) {
            bx += Math.sin(a) * 2.6;
            bz += Math.cos(a) * 2.6;
        }
        ballMesh.userData.tX = bx;
        ballMesh.userData.tZ = clampBallZ(bz);
        setCarrier(neutralEvent(event) ? null : designated);
    }

    function neutralEvent(event) {
        if (!event) { return false; }
        if (['not_started', 'half_time', 'extra_time_wait', 'extra_time_half_time',
            'shootout_wait', 'shootout', 'finished'].indexOf(event.phase) !== -1) { return true; }
        return ['pre_match', 'kickoff', 'goal_restart', 'half_time', 'half_time_analysis',
            'second_half_start', 'extra_time_interval', 'extra_time_start', 'extra_time_half_time',
            'extra_time_second_half_start', 'penalty_shootout_wait', 'penalty_shootout_start',
            'penalty_shootout_taker', 'penalty_shootout_goal', 'penalty_shootout_saved',
            'penalty_shootout_miss', 'penalty_shootout', 'full_time', 'full_time_analysis',
            'substitution', 'yellow_card', 'red_card', 'foul', 'injury'].indexOf(event.type) !== -1;
    }

    function compactness(style) {
        var index = MATCH_STYLES.indexOf(style);
        return index < 0 ? 1 : 1 + (index - 3) * (0.22 / 3);
    }

    // One cosmetic adapter for real frames and replay fallback; no simulation/randomness.
    function presentTargets(bp, attackSide, event) {
        var oldCarrier = carrier ? { x: carrier.tX, z: carrier.tZ } : null;
        var tick = (Number(event && event.minute) || 0) + (Number(event && event.added_minute) || 0);
        var frames = playerMeshes.filter(function (p) { return p.mesh.visible; }).map(function (p) {
            var depth = 0.5 - p.tZ / (L * 0.94);
            var local = p.side === 'away' ? 1 - depth : depth;
            var width = 0.5 + p.tX / (W * 0.94);
            if (p.side === 'away') { width = 1 - width; }
            if (!p.gk) {
                local = 0.3 + (local - 0.3) * compactness(matchStyles[p.side]);
                if (p.side === attackSide && !neutralEvent(event)) {
                    var phase = (Number(p.pid) || Number(p.baseWidth) * 100) * 0.73 + tick * 0.9;
                    var reach = p.line === 'defense' ? 0.018 : (p.line === 'midfield' ? 0.026 : 0.032);
                    local += Math.sin(phase) * reach;
                    width = limit(width + Math.cos(phase * 1.3) * reach, 0.02, 0.98);
                }
            }
            return { player: p, x: p.side === 'away' ? 1 - local : local,
                y: width, side: p.side, line: p.line };
        });
        constrainFrames(frames, bp / 100);
        frames.forEach(function (frame) {
            var position = frameWorldOf(frame);
            frame.player.tX = position.x; frame.player.tZ = position.z;
        });
        // Keep the authoritative carrier's ball/marker together after the visual adjustment.
        if (oldCarrier && ballMesh) {
            ballMesh.userData.tX += carrier.tX - oldCarrier.x;
            ballMesh.userData.tZ += carrier.tZ - oldCarrier.z;
        }
    }

    function isSubstituting() { return !!subActive || subQueue.length > 0 || Object.keys(subWaiting).length > 0; }

    function subKey(pair) { return Number(pair.batch_id) + ':' + Number(pair.in || (pair.sub_in && pair.sub_in.player_id)); }

    function stageSubstitutes(pairs) {
        if (!active || !scene || !Array.isArray(pairs) || (w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches)) { return; }
        pairs.slice(0, 10).forEach(function (pair) {
            if (!pair || !pair.sub_in || !['home', 'away'].includes(pair.team_side) || !(Number(pair.batch_id) > 0)) { return; }
            var key = subKey(pair), id = Number(pair.sub_in.player_id);
            if (!(id > 0) || subWaiting[key] || subSeen[key]) { return; }
            var outgoing = playerMeshes.find(function (p) { return p.side === pair.team_side && p.pid === Number(pair.out) && p.mesh.visible; });
            if (!outgoing) { return; } // Reconnected live already holds the authoritative XI.
            if (!isSubstituting()) {
                playerMeshes.forEach(function (p) { p.tX = p.mesh.position.x; p.tZ = p.mesh.position.z; });
                if (ballMesh) { ballMesh.userData.tX = ballMesh.position.x; ballMesh.userData.tZ = ballMesh.position.z; }
                ballFlight = null; pendingBallEvent = null; setCarrier(null);
            }
            var parts = String(pair.sub_in.name || '').trim().split(/\s+/);
            var pl = { pid: id, side: pair.team_side, gk: outgoing.gk,
                number: Math.max(0, Math.min(99, Number(pair.sub_in.number) || 0)),
                fullName: String(pair.sub_in.name || ''), name: parts.length > 1 ? parts[0].charAt(0) + '. ' + parts[parts.length - 1] : parts[0] };
            var mesh = makePlayer(pl);
            var index = Object.values(subWaiting).filter(function (p) { return p.pair.team_side === pair.team_side; }).length;
            var waiting = { x: FIELD_X + 4, z: (pair.team_side === 'home' ? 1 : -1) * (4 + index * 6) };
            mesh.position.set(waiting.x, 0, waiting.z);
            scene.add(mesh);
            subWaiting[key] = { mesh: mesh, player: pl, waiting: waiting, pair: pair };
        });
        if (camera && isSubstituting()) { camera.fov = pitchFov(camera.aspect) + 8; camera.updateProjectionMatrix(); }
        if (renderer) { renderer.render(scene, camera); }
    }

    function queueSubstitution(pair) {
        var key = subKey(pair);
        if (subSeen[key]) { return; }
        stageSubstitutes([pair]);
        if (!subWaiting[key]) { return; }
        subSeen[key] = true;
        subQueue.push(pair);
        startLoop();
    }

    function substitutionPath(from, waiting, target, exit, fraction) {
        var t = Math.max(0, Math.min(1, fraction));
        var outT = Math.min(1, t * 2), inT = Math.max(0, (t - 0.5) * 2);
        function tween(a, b, f) { var k = f * f * (3 - 2 * f); return { x: a.x + (b.x - a.x) * k, z: a.z + (b.z - a.z) * k }; }
        return { out: tween(from, exit, outT), incoming: tween(waiting, target, inT), outgoingVisible: t < 0.5, done: t === 1 };
    }

    function advanceSubstitution(now) {
        if (!subActive && subQueue.length) {
            var pair = subQueue.shift(), waiting = subWaiting[subKey(pair)];
            var outgoing = playerMeshes.find(function (p) { return p.pid === Number(pair.out) && p.side === pair.team_side; });
            if (!waiting || !outgoing) { cancelSubstitution(pair); return subQueue.length > 0; }
            subActive = { pair: pair, waiting: waiting, out: outgoing, started: subPausedAt || now,
                from: { x: outgoing.mesh.position.x, z: outgoing.mesh.position.z },
                target: { x: outgoing.tX, z: outgoing.tZ },
                exit: { x: FIELD_X + 3, z: pair.team_side === 'home' ? 4 : -4 } };
        }
        if (!subActive || subPausedAt) { return false; }
        var s = subActive, path = substitutionPath(s.from, s.waiting.waiting, s.target, s.exit, (now - s.started) / 4500);
        s.out.mesh.position.set(path.out.x, 0, path.out.z);
        s.out.mesh.visible = path.outgoingVisible;
        s.waiting.mesh.position.set(path.incoming.x, 0, path.incoming.z);
        if (path.done) {
            scene.remove(s.out.mesh); disposePlayerMesh(s.out.mesh);
            playerMeshes = playerMeshes.filter(function (p) { return p !== s.out; });
            playerMeshes.push(Object.assign({}, s.out, { mesh: s.waiting.mesh, pid: s.waiting.player.pid,
                tX: s.target.x, tZ: s.target.z, pendingFrame: true, spin: null }));
            delete subWaiting[subKey(s.pair)];
            subActive = null;
            finishSubstitutions();
        }
        return true;
    }

    function finishSubstitutions() {
        if (isSubstituting()) { return; }
        var tick = subDeferredTick, event = subDeferredEvent, dirty = subLineupsDirty;
        subDeferredTick = null; subDeferredEvent = null; subLineupsDirty = false;
        if (camera) { camera.fov = pitchFov(camera.aspect); camera.updateProjectionMatrix(); }
        w.setTimeout(function () {
            if (!active || isSubstituting()) { return; }
            if (dirty) { onLineups(); }
            if (event) { onEvent(event); }
            if (tick) { onTick(tick.bp, tick.lane, tick.side, tick.positions, tick.event); }
        }, 0);
    }

    function cancelSubstitution(pair) {
        var key = subKey(pair), waiting = subWaiting[key];
        subSeen[key] = true;
        subQueue = subQueue.filter(function (p) { return subKey(p) !== key; });
        if (subActive && subKey(subActive.pair) === key) {
            subActive.out.mesh.visible = true;
            subActive.out.mesh.position.set(subActive.from.x, 0, subActive.from.z);
            subActive = null;
        }
        if (waiting) { scene.remove(waiting.mesh); disposePlayerMesh(waiting.mesh); delete subWaiting[key]; }
        finishSubstitutions();
        if (renderer) { renderer.render(scene, camera); }
        if (subQueue.length) { startLoop(); }
    }

    function clearSubstitutions() {
        Object.keys(subWaiting).forEach(function (key) {
            var mesh = subWaiting[key].mesh;
            if (scene) { scene.remove(mesh); }
            disposePlayerMesh(mesh);
        });
        subWaiting = {}; subQueue = []; subActive = null; subSeen = {};
        subDeferredTick = null; subDeferredEvent = null; subLineupsDirty = false; subPausedAt = 0;
    }

    function setStyle(side, style) {
        if ((side !== 'home' && side !== 'away') || MATCH_STYLES.indexOf(style) < 0) { return; }
        if (matchStyles[side] === style) { return; }
        matchStyles[side] = style;
        if (w.GMCombiPitch && w.GMCombiPitch.setTactic) { w.GMCombiPitch.setTactic(side, style); }
        if (!active || !ballMesh) { return; }
        if (lastTick) { onTick(lastTick.bp, lastTick.lane, lastTick.side, lastTick.positions, lastTick.event); }
        else { computeTargets(50, 'c', ''); presentTargets(50, '', null); startLoop(); }
    }

    // Real frames determine carriers; cosmetic shot paths deliberately have no carrier.
    function frameCarrier(positions, attackSide, bp, event) {
        if (positions.centre_restart === true || neutralEvent(event) ||
            (!event && positions.ball_x === 0.5 && positions.ball_y === 0.5) ||
            (attackSide !== 'home' && attackSide !== 'away') || Math.abs(bp - 50) >= 33) {
            return null;
        }
        var ball = frameWorldOf({ x: positions.ball_x, y: positions.ball_y, side: 'home' });
        var best = null, distance = Infinity;
        playerMeshes.forEach(function (p) {
            if (!p.mesh.visible || p.pendingFrame || p.side !== attackSide) { return; }
            var dx = p.tX - ball.x, dz = p.tZ - ball.z;
            var candidate = dx * dx + dz * dz;
            if (candidate < distance) { best = p; distance = candidate; }
        });
        return distance <= 16 ? best : null;
    }

    function startLoop() {
        if (rafId != null) { return; }
        var step = function () {
            if (!active || !renderer || !scene) { rafId = null; return; }
            // SIP-0306 Phase 3: re-derive this frame's targets from the buffered "positions" stream,
            // timed POSITION_RENDER_DELAY_MS in the past, before the existing easing below chases
            // them. A no-op whenever nothing has been buffered yet (replay, pre-kickoff, reduced
            // motion) or a staged animation currently owns the targets instead.
            if (positionBuffer.length && !positionsSuspended()) {
                var buffered = bufferedPositionFrameAt(Date.now() - POSITION_RENDER_DELAY_MS);
                if (buffered) { applyRealFrame(buffered); }
            }
            var moved = false;
            var k = 0.12; // easing toward targets
            for (var i = 0; i < playerMeshes.length; i++) {
                var p = playerMeshes[i], m = p.mesh;
                if (fieldTransition) { continue; }
                if (subActive && p === subActive.out) { continue; }
                var nx = m.position.x + (p.tX - m.position.x) * k;
                var nz = m.position.z + (p.tZ - m.position.z) * k;
                if (Math.abs(nx - m.position.x) > 0.01 || Math.abs(nz - m.position.z) > 0.01) { moved = true; }
                m.position.x = nx; m.position.z = nz;
                if (p.spin) {
                    p.spin.frame++;
                    var t = p.spin.frame / p.spin.total;
                    if (t > 1) { t = 1; }
                    m.rotation.y = subSpinRotationAt(t);
                    if (!p.spin.swapped && t >= 0.5) {
                        p.spin.swapped = true;
                        paintPlayer(m, p.spin.morphTo); // reused mesh only: jersey/name -> the substitute
                    }
                    moved = true;
                    if (p.spin.frame >= p.spin.total) {
                        m.rotation.y = 0;
                        p.spin = null;
                    }
                }
            }
            if (carrier && carrierMarkerMesh) {
                setCarrier(carrier);
            }
            if (ballMesh) {
                var u = ballMesh.userData;
                var ox = ballMesh.position.x, oz = ballMesh.position.z;
                var bx = ox + (u.tX - ox) * k;
                var bz = oz + (u.tZ - oz) * k;
                var by = BALL_RADIUS;
                if (ballFlight && (penaltyStage || freeKickStage) && subPausedAt) {
                    bx = ox; bz = oz; by = ballMesh.position.y;
                } else if (ballFlight) {
                    var elapsed = Date.now() - ballFlight.started;
                    var sample = ballFlightAt(ballFlight, elapsed);
                    bx = sample.x; bz = sample.z; by = sample.y;
                    moved = true;
                    if (elapsed >= ballFlight.duration) {
                        ballFlight = null;
                        finishPenalty(true);
                        finishFreeKick(true);
                    }
                }
                var ddx = bx - ox, ddz = bz - oz;
                var dist = Math.sqrt(ddx * ddx + ddz * ddz);
                if (ballShadowMesh) {
                    ballShadowMesh.position.x = bx - BALL_RADIUS * 0.55;
                    ballShadowMesh.position.z = bz - BALL_RADIUS * 0.75;
                    ballShadowMesh.material.opacity = 1 / (1 + (by - BALL_RADIUS) * 0.2);
                }
                if (ballMesh.position.y !== by) { moved = true; }
                ballMesh.position.set(bx, by, bz);
                if (dist > 0.01) {
                    moved = true;
                    // Roll: spin about the horizontal axis perpendicular to the travel direction.
                    var axis = new w.THREE.Vector3(ddz, 0, -ddx).normalize();
                    ballMesh.rotateOnWorldAxis(axis, dist / BALL_RADIUS);
                }
            }
            if (advanceSubstitution(Date.now())) { moved = true; }
            if (advanceFieldTransition(Date.now())) { moved = true; }
            if (moved) {
                renderer.render(scene, camera);
                rafId = w.requestAnimationFrame(step);
            } else {
                rafId = null; // settled: idle until the next tick
            }
        };
        rafId = w.requestAnimationFrame(step);
    }

    function stopLoop() {
        if (rafId != null) { w.cancelAnimationFrame(rafId); rafId = null; }
    }

    function resize() {
        if (!active || !renderer || !camera) { return; }
        var container = el('pitch-3d-canvas');
        if (!container) { return; }
        var wPx = Math.max(1, container.clientWidth);
        var hPx = Math.max(1, container.clientHeight || Math.round(wPx * 1.5));
        camera.aspect = wPx / hPx;
        camera.fov = pitchFov(camera.aspect) + (isSubstituting() ? 8 : 0);
        camera.updateProjectionMatrix();
        positionCamera();
        renderer.setSize(wPx, hPx);
        renderer.render(scene, camera);
    }

    function updateCamera() {
        if (!camera || !renderer || !scene) { return; }
        positionCamera();
        renderer.render(scene, camera);
    }

    // Camera controls: the manager frames the view live; the choice is saved per browser.
    function camControls() {
        if (el('pitch-3d-dev')) { return; }
        var host = el('pitch-3d-controls') || el('pitch-3d-wrap');
        if (!host) { return; }
        var box = d.createElement('div');
        box.id = 'pitch-3d-dev';
        box.style.cssText = 'max-width:var(--gm-pitch-width, 460px);margin:.75rem auto 0;padding:.5rem 0;font-size:.7rem;color:#cbd5e1';
        box.innerHTML =
            '<div class="d-flex align-items-center justify-content-between mb-1">'
            + '<span class="text-white fw-bold" style="font-size:.72rem"><i class="bi bi-badge-3d text-gold me-1" aria-hidden="true"></i><span id="p3d-title"></span></span>'
            + '<button type="button" id="p3d-reset" class="btn btn-outline-secondary btn-sm p-0 d-inline-flex align-items-center justify-content-center" style="width:26px;height:26px;flex:none"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i></button>'
            + '</div>'
            + '<label style="display:block"><span id="p3d-y-label"></span>: <span id="p3d-y-val"></span>'
            + '<input type="range" id="p3d-y" min="0" max="100" step="0.1" style="width:100%"></label>'
            + '<label style="display:block"><span id="p3d-z-label"></span>: <span id="p3d-z-val"></span>'
            + '<input type="range" id="p3d-z" min="0" max="100" step="0.1" style="width:100%"></label>'
            + '<label style="display:block"><span id="p3d-r-label"></span>: <span id="p3d-r-val"></span>&deg;'
            + '<input type="range" id="p3d-r" min="-180" max="180" step="1" style="width:100%"></label>';
        host.appendChild(box);
        // Translated labels come from the view (data-* on the host) and are set as text, never as HTML.
        el('p3d-title').textContent = host.getAttribute('data-title') || '3D view';
        el('p3d-y-label').textContent = host.getAttribute('data-height-label') || 'Height (Y)';
        el('p3d-z-label').textContent = host.getAttribute('data-distance-label') || 'Distance (Z)';
        el('p3d-r-label').textContent = host.getAttribute('data-rotation-label') || 'Rotation';
        var yI = el('p3d-y'), zI = el('p3d-z'), rI = el('p3d-r');
        var reset = el('p3d-reset');
        var resetLabel = host.getAttribute('data-reset-label') || 'Reset';
        reset.title = resetLabel;
        reset.setAttribute('aria-label', resetLabel);
        var yV = el('p3d-y-val'), zV = el('p3d-z-val'), rV = el('p3d-r-val');
        yI.value = cameraSliderAt(camY, CAM_Y_RANGE);
        zI.value = distanceSliderAt(camZ);
        rI.value = camRot;
        yV.textContent = camY; zV.textContent = camZ; rV.textContent = camRot;
        yI.addEventListener('input', function () {
            camY = cameraValueAt(parseFloat(yI.value), CAM_Y_RANGE);
            yV.textContent = camY; saveNum('gm_pitch3d_camY', camY); updateCamera();
        });
        zI.addEventListener('input', function () {
            camZ = distanceValueAt(parseFloat(zI.value));
            zV.textContent = camZ; saveNum('gm_pitch3d_camZ', camZ); updateCamera();
        });
        rI.addEventListener('input', function () {
            camRot = parseFloat(rI.value); rV.textContent = camRot; saveNum('gm_pitch3d_camRot', camRot); updateCamera();
        });
        var panInput = null;
        function panLabel() {
            if (!panInput) { return; }
            var value = el('p3d-pan-val');
            value.textContent = camPan === 0 ? host.getAttribute('data-pan-center') || 'Centered' :
                (host.getAttribute(camPan > 0 ? 'data-pan-up' : 'data-pan-down') || (camPan > 0 ? 'Up' : 'Down')) + ' ' + Math.abs(camPan) + '%';
            panInput.setAttribute('aria-valuetext', value.textContent);
        }
        if (cameraPanContext()) {
            var panControl = d.createElement('label');
            panControl.style.display = 'block';
            panControl.appendChild(d.createTextNode((host.getAttribute('data-pan-label') || 'Vertical framing') + ': '));
            var panValue = d.createElement('span'); panValue.id = 'p3d-pan-val';
            panControl.appendChild(panValue);
            panInput = d.createElement('input'); panInput.type = 'range'; panInput.id = 'p3d-pan';
            panInput.min = '-100'; panInput.max = '100'; panInput.step = '1'; panInput.style.width = '100%';
            panInput.value = camPan;
            panControl.appendChild(panInput); box.appendChild(panControl); panLabel();
            panInput.addEventListener('input', function () {
                camPan = cameraPanValue(panInput.value); panLabel(); saveNum(CAM_PAN_KEY, camPan); updateCamera();
            });
        }
        reset.addEventListener('click', function () {
            camY = CAM_Y_RANGE[1]; camZ = CAM_Z_RANGE[1]; camRot = 0;
            yI.value = 50; zI.value = 50; rI.value = 0;
            yV.textContent = camY; zV.textContent = camZ; rV.textContent = camRot;
            saveNum('gm_pitch3d_camY', camY);
            saveNum('gm_pitch3d_camZ', camZ);
            saveNum('gm_pitch3d_camRot', camRot);
            if (panInput) { camPan = 0; panInput.value = 0; panLabel(); saveNum(CAM_PAN_KEY, camPan); }
            updateCamera();
        });
    }

    function showUnavailable() {
        active = false;
        loading = false;
        dispose();
        var wrap = el('pitch-3d-wrap'), message = el('pitch-3d-unavailable'), list = el('pitch-lineups');
        if (wrap) { wrap.hidden = true; }
        if (message) { message.hidden = false; }
        if (list) { list.hidden = false; list.open = true; }
    }

    function disposeScene(exceptPlayers) {
        if (!scene) { return; }
        scene.traverse(function (obj) {
            if (exceptPlayers && playerMeshes.some(function (p) { return p.mesh === obj || p.mesh.children.indexOf(obj) !== -1; })) { return; }
            if (obj.geometry) { obj.geometry.dispose(); }
            var materials = obj.material ? (Array.isArray(obj.material) ? obj.material : [obj.material]) : [];
            materials.forEach(function (material) {
                if (material.map) { material.map.dispose(); }
                material.dispose();
            });
        });
    }

    function dispose() {
        stopLoop();
        clearSubstitutions();
        hidePlayerTooltip();
        if (resizeObserver) { resizeObserver.disconnect(); resizeObserver = null; }
        disposeScene(false);
        if (renderer) {
            renderer.domElement.removeEventListener('webglcontextlost', contextLost);
            renderer.domElement.removeEventListener('pointermove', hoverPlayer);
            renderer.domElement.removeEventListener('pointerdown', showPlayerTooltip);
            renderer.domElement.removeEventListener('pointerleave', leavePlayer);
            renderer.dispose();
            renderer.domElement.remove();
        }
        renderer = null; scene = null; camera = null; playerMeshes = [];
        ballMesh = null; ballShadowMesh = null;
        penaltyStage = null;
        freeKickStage = null; lastFreeKickAwardKey = null;
        lastPenaltyAwardKey = null;
        fieldTransition = null; fieldTransitionSeen = {};
        offFieldPlayers = {};
        presentationLineupsDirty = false;
        ballFlight = null; pendingBallEvent = null; lastBallEventKey = null;
        carrierMarkerMesh = null; carrier = null;
    }

    function contextLost(event) { event.preventDefault(); showUnavailable(); }

    function rebuild(container) {
        try {
            buildScene(container);
            if (el('pitch-lineups')) { el('pitch-lineups').hidden = true; }
            if (firstRender && el('pitch-lineups')) { el('pitch-lineups').open = false; }
            firstRender = false;
        } catch (e) { showUnavailable(); }
    }

    function activate() {
        var container = el('pitch-3d-canvas');
        if (!container || !hasWebGL()) { showUnavailable(); return; }
        active = true;
        var wrap = el('pitch-3d-wrap'), message = el('pitch-3d-unavailable');
        if (el('pitch-lineups')) { el('pitch-lineups').hidden = true; }
        if (wrap) { wrap.hidden = false; }
        if (message) { message.hidden = true; }
        if (w.ResizeObserver && !resizeObserver) {
            resizeObserver = new w.ResizeObserver(function () { resize(); });
            resizeObserver.observe(container);
        }
        camControls();
        if (loading) { return; }
        if (threeReady) { rebuild(container); return; }
        loading = true;
        loadThree(function () {
            loading = false; threeReady = true;
            if (active) { rebuild(container); }
        }, showUnavailable);
    }

    function deactivate() { active = false; dispose(); }

    // Live signal from GMCombiPitch.moveBall — same bp/lane/side as the 2D pitch, PLUS (live
    // matches only) the real SIP-0259 per-player frame. When the frame is present and matches at
    // least one player, it drives all 22 players individually (true movement, no heuristic); the
    // bp/lane/side block-shift only fires as a fallback (replay, or a frame with no id match).
    function formationPause(event) {
        return !!event && (['not_started', 'half_time', 'extra_time_wait', 'extra_time_half_time'].indexOf(event.phase) !== -1 ||
            ['pre_match', 'kickoff', 'goal_restart', 'half_time', 'half_time_analysis', 'second_half_start',
                'extra_time_interval', 'extra_time_start', 'extra_time_half_time', 'extra_time_second_half_start'].indexOf(event.type) !== -1);
    }

    function restartTaker(event) {
        if (!event || ['kickoff', 'goal_restart', 'second_half_start', 'extra_time_start',
            'extra_time_second_half_start'].indexOf(event.type) < 0) { return null; }
        var midfielders = playerMeshes.filter(function (p) {
            return p.mesh.visible && p.side === event.team_side && p.line === 'midfield';
        });
        midfielders.sort(function (a, b) { return Math.abs(a.baseWidth - 0.5) - Math.abs(b.baseWidth - 0.5) || a.pid - b.pid; });
        if (!midfielders.length) { return null; }
        var central = midfielders.filter(function (p) {
            return Math.abs(p.baseWidth - 0.5) <= Math.abs(midfielders[0].baseWidth - 0.5) + 0.15;
        });
        // Stable pseudo-random choice: repeated SSE/state updates must not swap the taker.
        var seed = String(event.id || '') + ':' + String(event.minute || 0) + ':' + String(event.added_minute || 0) + ':' + event.team_side;
        var hash = 0;
        for (var i = 0; i < seed.length; i++) { hash = (hash * 31 + seed.charCodeAt(i)) >>> 0; }
        return central[hash % central.length];
    }

    function onTick(bp, lane, attackSide, positions, event) {
        if (fieldTransition) {
            fieldTransition.tick = { bp: bp, lane: lane, side: attackSide, positions: positions, event: event };
            return;
        }
        if (isSubstituting()) {
            subDeferredTick = { bp: bp, lane: lane, side: attackSide, positions: positions, event: event };
            return;
        }
        if (event && event.type === 'freekick') {
            stageFreeKick(event);
            if (freeKickStage) { return; }
        }
        if (freeKickStage && olderBallTick(event, freeKickStage.event)) { return; }
        if (freeKickStage && !ballFlight && event &&
            Number(event.minute) + Number(event.added_minute || 0) >
                Number(freeKickStage.event.minute) + Number(freeKickStage.event.added_minute || 0) + 1) {
            finishFreeKick(false);
        }
        if (freeKickStage && !neutralEvent(event)) {
            if (isFreeKickResult(event) && isBallShot(event)) { animateBallEvent(event, lane, attackSide); }
            else if (isFreeKickResult(event)) { finishFreeKick(false); }
            else { freeKickStage.deferred = { bp: bp, lane: lane, side: attackSide, positions: positions, event: event }; }
            if (freeKickStage) { return; }
        }
        if (freeKickStage) { finishFreeKick(false); }
        if (event && event.type === 'penalty_awarded') {
            stagePenalty(event);
            if (penaltyStage) { return; }
        }
        if (penaltyStage && !ballFlight && event && !isPenaltyResult(event) &&
            Number(event.minute) > Number(penaltyStage.event.minute) + 1) {
            // A historical/missing outcome must not freeze the viewer indefinitely.
            finishPenalty(false);
        }
        if (penaltyStage && !neutralEvent(event)) {
            if (isPenaltyResult(event)) { animateBallEvent(event, lane, attackSide); }
            else { penaltyStage.deferred = { bp: bp, lane: lane, side: attackSide, positions: positions, event: event }; }
            return;
        }
        if (penaltyStage) { finishPenalty(false); }
        if (event && !event.type && lastTick && lastTick.event && lastTick.event.minute != null &&
            formationPause(lastTick.event) && sameBallTick(lastTick.event, event)) {
            event = Object.assign({}, lastTick.event, event);
        }
        var paused = formationPause(event);
        if (paused) { bp = 50; lane = 'c'; attackSide = ''; positions = null; }
        lastTick = { bp: bp, lane: lane, side: attackSide, positions: positions, event: event };
        if (!active || !ballMesh) { return; }
        var ongoing = ballFlight;
        if ((positions && positions.centre_restart === true) || neutralEvent(event) ||
            (event && event.type && !isBallShot(event))) {
            ongoing = null; ballFlight = null; pendingBallEvent = null;
        } else if (ongoing && ongoing.event.minute != null && event && event.minute != null && !sameBallTick(ongoing.event, event)) {
            ongoing = null; ballFlight = null; // Keep a newly queued shot for this tick.
        }
        syncEndsSwapped(positions);
        if (!applyRealFrame(positions)) {
            computeTargets(bp, lane, attackSide, event);
        } else {
            setCarrier(frameCarrier(positions, attackSide, bp, event));
        }
        playerMeshes.forEach(function (p) { if (offFieldPlayers[p.pid]) { p.mesh.visible = false; } });
        presentTargets(bp, attackSide, event);
        if (paused) {
            // Kickoff/interval formations stay in their own half; normal role bands resume on play.
            playerMeshes.forEach(function (p) {
                if (p.gk) { return; }
                var depth = 0.5 - p.tZ / (L * 0.94);
                var local = (p.side === 'away' ? 1 - depth : depth) * 0.6;
                local = Math.min(0.48, local);
                p.tZ = (0.5 - (p.side === 'away' ? 1 - local : local)) * L * 0.94;
            });
            ballMesh.userData.tX = 0; ballMesh.userData.tZ = 0;
            setCarrier(null);
            var taker = restartTaker(event);
            if (taker) {
                taker.tX = 0;
                taker.tZ = event.team_side === 'home' ? 1.2 : -1.2;
            }
        }
        if (ongoing) {
            ballMesh.userData.tX = ongoing.to.x; ballMesh.userData.tZ = ongoing.to.z;
            setCarrier(null);
        }
        var shot = event && event.type ? event : pendingBallEvent;
        if (shot && !(positions && positions.centre_restart === true) &&
            ((event && event.type) || sameBallTick(shot, event))) {
            animateBallEvent(shot, lane, attackSide);
        } else if (pendingBallEvent && event && Number(event.minute) > Number(pendingBallEvent.minute)) {
            pendingBallEvent = null;
        }
        stageFieldTransition(event);
        if (renderer && scene && camera) { renderer.render(scene, camera); }
        startLoop();
    }

    // Structured lineups changed (formations loaded / substitution).
    function onLineups() {
        if (fieldTransition || penaltyStage || freeKickStage) { presentationLineupsDirty = true; return; }
        if (isSubstituting()) { subLineupsDirty = true; return; }
        var teams = w.GMCombiPitch ? w.GMCombiPitch.lineups() : {};
        ['home', 'away'].forEach(function (side) {
            var style = teams[side] && teams[side].tactic;
            matchStyles[side] = MATCH_STYLES.indexOf(style) < 0 ? 'balanced' : style;
        });
        if (!active || !threeReady) { return; }
        var container = el('pitch-3d-canvas');
        if (container) { rebuild(container); }
        startLoop(); // in case a substitution's entrance spin needs to run right away
    }

    function reset() {
        fieldTransition = null; fieldTransitionSeen = {};
        offFieldPlayers = {};
        presentationLineupsDirty = false;
        finishPenalty(false);
        finishFreeKick(false); lastFreeKickAwardKey = null;
        lastPenaltyAwardKey = null;
        var hadSubstitutions = isSubstituting();
        clearSubstitutions();
        ballFlight = null; pendingBallEvent = null; lastBallEventKey = null;
        if (ballMesh) { ballMesh.position.y = BALL_RADIUS; }
        setCarrier(null);
        onEvent(null);
        hidePlayerTooltip();
        lastTick = null;
        positionBuffer = []; // SIP-0306 Phase 3: a reset (match switch/reload) invalidates any buffered samples
        if (hadSubstitutions) { onLineups(); }
        playerMeshes.forEach(function (p) {
            if (p.spin && p.spin.morphTo) { paintPlayer(p.mesh, p.spin.morphTo); }
            p.spin = null; p.pendingFrame = false; p.mesh.visible = true;
            p.mesh.rotation.y = 0;
        });
        if (active && ballMesh) {
            suppressFieldTransition = true;
            try { onTick(50, 'c', '', null, { type: 'pre_match' }); }
            finally { suppressFieldTransition = false; }
        }
    }

    function wire() {
        if (!el('pitch-3d-canvas')) { return; }
        d.addEventListener('pointerdown', dismissPlayerTooltip);
        w.addEventListener('resize', resize);
        w.addEventListener('pagehide', deactivate);
        w.addEventListener('pageshow', function (event) { if (event.persisted) { activate(); } });
        activate();
    }

    if (d.readyState === 'loading') {
        d.addEventListener('DOMContentLoaded', wire);
    } else {
        wire();
    }

    w.GMPitch3D = {
        activate: activate, deactivate: deactivate, isActive: function () { return active; },
        onTick: onTick, onLineups: onLineups, reset: reset, onEvent: onEvent, setStyle: setStyle,
        isSubstituting: isSubstituting, feedPositions: feedPositions, resetPositionBuffer: resetPositionBuffer,
        isPresentationBusy: function () { return !!fieldTransition || !!((penaltyStage || freeKickStage) && ballFlight); },
        setPlaybackPaused: function (paused) {
            if (paused && !subPausedAt) { subPausedAt = Date.now(); }
            else if (!paused && subPausedAt) {
                var pausedFor = Date.now() - subPausedAt;
                if (subActive) { subActive.started += pausedFor; }
                if (fieldTransition) { fieldTransition.started += pausedFor; }
                if (penaltyStage) {
                    penaltyStage.started += pausedFor;
                    if (ballFlight) { ballFlight.started += pausedFor; }
                }
                if (freeKickStage) {
                    freeKickStage.started += pausedFor;
                    if (ballFlight) { ballFlight.started += pausedFor; }
                }
                subPausedAt = 0; startLoop();
            }
        },
        restartTakerName: function (event) {
            var taker = restartTaker(event);
            return taker && taker.mesh.userData ? taker.mesh.userData.fullName || '' : '';
        }
    };
}(window, document));
