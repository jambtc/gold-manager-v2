/* Players: Quaternius mannequin (CC0) cloned 22 times, kit painted by body zone in the
 * shader, locomotion blended by speed, one-shot actions (kick, header, tackle, fall,
 * celebrate, goalkeeper dive/throw) on top. */
(function (w) {
    'use strict';
    var T = w.THREE;

    var LOCO = ['Idle_Loop', 'Walk_Loop', 'Jog_Fwd_Loop', 'Sprint_Loop'];
    // Ground speed (m/s) at which each loop's feet do not slide; tuned by eye.
    var LOCO_SPEED = [0, 1.45, 3.9, 7.2];

    var SKIN = [0xf1c7a5, 0xe0ac83, 0xc68a5f, 0x9c6741, 0x6e4529, 0x4a2e1c];
    var HAIR = [0x1b130d, 0x2b1d12, 0x4a3020, 0x6b4a2b, 0xb08a55, 0x0d0d0d, 0x8a8a86];

    function hex(c) { return new T.Color(c); }
    // GLTFLoader strips reserved characters from node names ("DEF-thigh.L" -> "DEF-thighL").
    function bn(name) { return T.PropertyBinding.sanitizeNodeName(name); }

    // Rig facts measured on the bind pose, used by the kit shader and the procedural clips.
    function measureRig(root) {
        var bones = {};
        root.traverse(function (o) { if (o.isBone) { bones[o.name] = o; } });
        root.updateMatrixWorld(true);
        var wp = function (n) {
            var b = bones[bn(n)];
            if (!b) { throw new Error('Bone not found: ' + n); }
            var v = new T.Vector3(); b.getWorldPosition(v); return v;
        };
        var mesh = null;
        root.traverse(function (o) { if (o.isSkinnedMesh && !mesh) { mesh = o; } });
        var box = new T.Box3();
        root.traverse(function (o) { if (o.isSkinnedMesh) { o.geometry.computeBoundingBox(); box.union(o.geometry.boundingBox); } });
        var toeL = wp('DEF-toe.L'), footL = wp('DEF-foot.L');
        return {
            bones: bones,
            height: box.max.y - box.min.y,
            minY: box.min.y,
            hips: wp('DEF-hips').y,
            knee: wp('DEF-shin.L').y,
            ankle: footL.y,
            neck: wp('DEF-neck').y,
            head: wp('DEF-head').y,
            top: box.max.y,
            shoulderX: Math.abs(wp('DEF-upper_arm.L').x),
            elbowX: Math.abs(wp('DEF-forearm.L').x),
            elbowY: wp('DEF-forearm.L').y,
            wristX: Math.abs(wp('DEF-hand.L').x),
            forwardZ: Math.sign(toeL.z - footL.z) || 1
        };
    }

    // One material per player: zones decided on the bind-pose position (attribute `position`
    // is unskinned), so the kit follows the body when it moves.
    function kitMaterial(rig, kit, skin, hair, number) {
        // r128: skinned meshes need skinning: true on their material (removed in r129+)
        var mat = new T.MeshStandardMaterial({ color: 0xffffff, roughness: 0.78, metalness: 0, skinning: true });
        var u = {
            uShirt: { value: hex(kit.shirt) }, uShorts: { value: hex(kit.shorts) }, uSocks: { value: hex(kit.socks) },
            uTrim: { value: hex(kit.trim || kit.shorts) }, uSkin: { value: hex(skin) }, uHair: { value: hex(hair) },
            uBoots: { value: hex(kit.boots || 0x141414) },
            uY: { value: new T.Vector4(rig.hips, rig.knee, rig.ankle, rig.neck) },
            uY2: { value: new T.Vector4(rig.head, rig.top, rig.minY, rig.height) },
            uX: { value: new T.Vector4(rig.shoulderX, rig.elbowX, rig.wristX, rig.elbowY) },
            uFwd: { value: rig.forwardZ }, uNumber: { value: number || null }, uHasNumber: { value: number ? 1 : 0 }
        };
        mat.userData.u = u;
        mat.onBeforeCompile = function (sh) {
            Object.keys(u).forEach(function (k) { sh.uniforms[k] = u[k]; });
            sh.vertexShader = 'varying vec3 vBind;\n' + sh.vertexShader.replace('#include <begin_vertex>', '#include <begin_vertex>\n vBind = position;');
            sh.fragmentShader = [
                'varying vec3 vBind;',
                'uniform vec3 uShirt, uShorts, uSocks, uTrim, uSkin, uHair, uBoots;',
                'uniform vec4 uY, uY2, uX; uniform float uFwd; uniform sampler2D uNumber; uniform float uHasNumber;',
                'vec3 kitColor(){',
                '  float y = vBind.y, ax = abs(vBind.x), H = uY2.w;',
                '  float hips = uY.x, knee = uY.y, ankle = uY.z, neck = uY.w, head = uY2.x, top = uY2.y;',
                '  float waist = hips + 0.035 * H;',
                '  if (y < ankle + 0.035 * H) return uBoots;',
                '  if (y < knee - 0.035 * H) return (y > knee - 0.07 * H) ? uTrim : uSocks;',
                '  float arm = step(uX.x * 0.92, ax);',
                '  if (arm > 0.5 && y > hips) {',
                '    if (ax < uX.y + 0.012 * H) return uShirt;',
                '    if (ax < uX.y + 0.028 * H) return uTrim;',
                '    return uSkin;',
                '  }',
                '  if (y < knee + 0.55 * (hips - knee)) return uSkin;',
                '  if (y < waist) return uShorts;',
                '  if (y < neck - 0.005 * H) {',
                '    vec3 c = uShirt;',
                '    if (uHasNumber > 0.5 && vBind.z * uFwd < -0.02 * H) {',
                '      vec2 uv = vec2(vBind.x / (0.20 * H) + 0.5, (y - (waist + 0.06 * H)) / (0.17 * H));',
                '      if (uv.x > 0.0 && uv.x < 1.0 && uv.y > 0.0 && uv.y < 1.0) { float n = texture2D(uNumber, vec2(1.0 - uv.x, uv.y)).a; c = mix(c, uTrim, n); }',
                '    }',
                '    return c;',
                '  }',
                '  if (y > head + 0.62 * (top - head) && vBind.z * uFwd < 0.03 * H) return uHair;',
                '  if (y > head + 0.80 * (top - head)) return uHair;',
                '  return uSkin;',
                '}',
                sh.fragmentShader
            ].join('\n').replace('vec4 diffuseColor = vec4( diffuse, opacity );', 'vec4 diffuseColor = vec4( kitColor(), opacity );');
        };
        mat.userData.kit = u;
        return mat;
    }

    function markerTexture(kit, n) {
        var c = document.createElement('canvas');
        c.width = c.height = 96;
        var g = c.getContext('2d');
        var shirt = '#' + new T.Color(kit.shirt).getHexString();
        var num = '#' + new T.Color(kit.number != null ? kit.number : 0xffffff).getHexString();
        g.beginPath(); g.arc(48, 48, 44, 0, Math.PI * 2);
        g.fillStyle = shirt; g.fill();
        g.lineWidth = 6; g.strokeStyle = 'rgba(10,14,22,0.85)'; g.stroke();
        g.font = '800 46px system-ui, sans-serif';
        g.textAlign = 'center'; g.textBaseline = 'middle';
        g.fillStyle = num;
        g.fillText(String(n || ''), 48, 51);
        var t = new T.CanvasTexture(c);
        return t;
    }

    function numberTexture(n, color) {
        var c = document.createElement('canvas');
        c.width = 128; c.height = 128;
        var g = c.getContext('2d');
        g.font = '900 104px system-ui, "Arial Narrow", sans-serif';
        g.textAlign = 'center'; g.textBaseline = 'middle';
        g.fillStyle = color != null ? '#' + new T.Color(color).getHexString() : '#fff';
        g.fillText(String(n), 64, 70);
        var t = new T.CanvasTexture(c);
        t.flipY = true;
        return t;
    }

    // Procedural clip on the mannequin: per-bone rotations (degrees) in the CHARACTER frame
    // (x = right, y = up, z = forward), chained down the hierarchy so a shin follows its thigh.
    function makePoseClip(name, rig, duration, spec, bindLocal) {
        var times = {};
        var raw = spec;
        spec = {};
        Object.keys(raw).forEach(function (b) { spec[bn(b)] = raw[b]; });
        Object.keys(spec).forEach(function (b) { spec[b].forEach(function (k) { times[k[0]] = true; }); });
        var ts = Object.keys(times).map(Number).sort(function (a, b) { return a - b; });
        var order = [];
        rig.bones[bn('DEF-hips')].traverse(function (o) { if (o.isBone) { order.push(o); } });
        var fwd = rig.forwardZ;
        var sample = function (keys, t) {
            if (!keys) { return null; }
            if (t <= keys[0][0]) { return keys[0][1]; }
            for (var i = 1; i < keys.length; i++) {
                if (t <= keys[i][0]) {
                    var a = keys[i - 1], b = keys[i], f = (t - a[0]) / (b[0] - a[0]);
                    f = f * f * (3 - 2 * f);
                    return [0, 1, 2].map(function (j) { return a[1][j] + (b[1][j] - a[1][j]) * f; });
                }
            }
            return keys[keys.length - 1][1];
        };
        var deg = Math.PI / 180;
        var tracks = {};
        ts.forEach(function (t) {
            var worldNew = {};
            order.forEach(function (bone) {
                var parentW = bone.parent && worldNew[bone.parent.name] ? worldNew[bone.parent.name] : (function () {
                    var q = new T.Quaternion(); if (bone.parent) { bone.parent.getWorldQuaternion(q); } return q;
                })();
                var local = bindLocal[bone.name];
                var base = parentW.clone().multiply(local);
                var e = sample(spec[bone.name], t);
                if (e) {
                    // character frame: x right, y up, z forward (mirror x/z if the rig faces -Z)
                    var r = new T.Quaternion().setFromEuler(new T.Euler(e[0] * deg * fwd, e[1] * deg, e[2] * deg * fwd, 'YXZ'));
                    base = r.multiply(base);
                    var loc = parentW.clone().invert().multiply(base);
                    (tracks[bone.name] = tracks[bone.name] || []).push(t, loc);
                }
                worldNew[bone.name] = base;
            });
        });
        var kf = Object.keys(tracks).map(function (b) {
            var arr = tracks[b], tt = [], vv = [];
            for (var i = 0; i < arr.length; i += 2) { tt.push(arr[i]); vv.push(arr[i + 1].x, arr[i + 1].y, arr[i + 1].z, arr[i + 1].w); }
            return new T.QuaternionKeyframeTrack(b + '.quaternion', tt, vv);
        });
        return new T.AnimationClip(name, duration, kf);
    }

    // Kick: plant, wind-up, strike through the ball, follow-through. Contact at ~0.34 s.
    function proceduralClips(rig, bindLocal) {
        var clips = {};
        clips.Kick = makePoseClip('Kick', rig, 0.75, {
            'DEF-thigh.R': [[0, [0, 0, 0]], [0.22, [-38, 0, 0]], [0.34, [55, 0, -4]], [0.5, [70, 0, -6]], [0.75, [5, 0, 0]]],
            'DEF-shin.R': [[0, [0, 0, 0]], [0.22, [-85, 0, 0]], [0.34, [-12, 0, 0]], [0.5, [-25, 0, 0]], [0.75, [-5, 0, 0]]],
            'DEF-foot.R': [[0, [0, 0, 0]], [0.22, [20, 0, 0]], [0.34, [-25, 0, 0]], [0.75, [0, 0, 0]]],
            'DEF-thigh.L': [[0, [0, 0, 0]], [0.3, [12, 0, 0]], [0.75, [0, 0, 0]]],
            'DEF-shin.L': [[0, [0, 0, 0]], [0.3, [-22, 0, 0]], [0.75, [0, 0, 0]]],
            'DEF-spine.001': [[0, [0, 0, 0]], [0.22, [-8, 10, 0]], [0.4, [14, -12, 0]], [0.75, [0, 0, 0]]],
            'DEF-upper_arm.L': [[0, [0, 0, 0]], [0.3, [-30, 0, -55]], [0.75, [0, 0, 0]]],
            'DEF-upper_arm.R': [[0, [0, 0, 0]], [0.3, [35, 0, 35]], [0.75, [0, 0, 0]]]
        }, bindLocal);
        // Pass: shorter swing, side-foot.
        clips.Pass = makePoseClip('Pass', rig, 0.55, {
            'DEF-thigh.R': [[0, [0, 0, 0]], [0.16, [-22, -10, 0]], [0.26, [30, 14, 0]], [0.38, [38, 16, 0]], [0.55, [0, 0, 0]]],
            'DEF-shin.R': [[0, [0, 0, 0]], [0.16, [-50, 0, 0]], [0.26, [-10, 0, 0]], [0.55, [0, 0, 0]]],
            'DEF-foot.R': [[0, [0, 0, 0]], [0.26, [0, 35, 0]], [0.55, [0, 0, 0]]],
            'DEF-spine.001': [[0, [0, 0, 0]], [0.26, [6, -6, 0]], [0.55, [0, 0, 0]]],
            'DEF-upper_arm.L': [[0, [0, 0, 0]], [0.26, [-15, 0, -35]], [0.55, [0, 0, 0]]]
        }, bindLocal);
        // Header: arms up for balance, neck snaps forward at contact (~0.32 s).
        clips.Header = makePoseClip('Header', rig, 0.7, {
            'DEF-spine.002': [[0, [0, 0, 0]], [0.2, [-16, 0, 0]], [0.34, [22, 0, 0]], [0.7, [0, 0, 0]]],
            'DEF-neck': [[0, [0, 0, 0]], [0.2, [-20, 0, 0]], [0.32, [30, 0, 0]], [0.7, [0, 0, 0]]],
            'DEF-upper_arm.L': [[0, [0, 0, 0]], [0.22, [-40, 0, -70]], [0.7, [0, 0, 0]]],
            'DEF-upper_arm.R': [[0, [0, 0, 0]], [0.22, [-40, 0, 70]], [0.7, [0, 0, 0]]],
            'DEF-thigh.L': [[0, [0, 0, 0]], [0.25, [35, 0, 0]], [0.7, [0, 0, 0]]],
            'DEF-shin.L': [[0, [0, 0, 0]], [0.25, [-60, 0, 0]], [0.7, [0, 0, 0]]]
        }, bindLocal);
        // Goalkeeper dive pose: body stretched, both arms reaching overhead (side set at runtime
        // by rolling the whole player); legs trail.
        clips.Dive = makePoseClip('Dive', rig, 1.3, {
            'DEF-upper_arm.L': [[0, [0, 0, 0]], [0.18, [-160, 0, -10]], [1.0, [-160, 0, -10]], [1.3, [-120, 0, -20]]],
            'DEF-upper_arm.R': [[0, [0, 0, 0]], [0.18, [-160, 0, 10]], [1.0, [-160, 0, 10]], [1.3, [-120, 0, 20]]],
            'DEF-forearm.L': [[0, [0, 0, 0]], [0.18, [-10, 0, 0]], [1.3, [-10, 0, 0]]],
            'DEF-forearm.R': [[0, [0, 0, 0]], [0.18, [-10, 0, 0]], [1.3, [-10, 0, 0]]],
            'DEF-spine.002': [[0, [0, 0, 0]], [0.2, [-10, 0, 0]], [1.3, [-6, 0, 0]]],
            'DEF-thigh.L': [[0, [0, 0, 0]], [0.2, [25, 0, 0]], [1.3, [10, 0, 0]]],
            'DEF-shin.L': [[0, [0, 0, 0]], [0.2, [-60, 0, 0]], [1.3, [-30, 0, 0]]],
            'DEF-thigh.R': [[0, [0, 0, 0]], [0.2, [-8, 0, 0]], [1.3, [0, 0, 0]]]
        }, bindLocal);
        // Celebrations, arms never above ~100 degrees. Cheer: fist pump with the right arm.
        clips.Cheer = makePoseClip('Cheer', rig, 0.9, {
            'DEF-upper_arm.R': [[0, [-25, 0, 20]], [0.3, [-95, 0, 25]], [0.6, [-30, 0, 20]], [0.9, [-25, 0, 20]]],
            'DEF-forearm.R': [[0, [-70, 0, 0]], [0.3, [-100, 0, 0]], [0.9, [-70, 0, 0]]],
            'DEF-upper_arm.L': [[0, [10, 0, -20]], [0.45, [-15, 0, -25]], [0.9, [10, 0, -20]]],
            'DEF-forearm.L': [[0, [-40, 0, 0]], [0.9, [-40, 0, 0]]],
            'DEF-spine.002': [[0, [-4, 0, 0]], [0.3, [6, 0, 0]], [0.9, [-4, 0, 0]]]
        }, bindLocal);
        // Cheer2: arms open wide at shoulder height, swaying, chest out.
        clips.Cheer2 = makePoseClip('Cheer2', rig, 1.4, {
            'DEF-upper_arm.L': [[0, [-10, 0, -72]], [0.7, [-20, 0, -62]], [1.4, [-10, 0, -72]]],
            'DEF-upper_arm.R': [[0, [-10, 0, 72]], [0.7, [-20, 0, 62]], [1.4, [-10, 0, 72]]],
            'DEF-forearm.L': [[0, [-15, 0, 0]], [1.4, [-15, 0, 0]]],
            'DEF-forearm.R': [[0, [-15, 0, 0]], [1.4, [-15, 0, 0]]],
            'DEF-spine.002': [[0, [-10, 0, 6]], [0.7, [-10, 0, -6]], [1.4, [-10, 0, 6]]],
            'DEF-neck': [[0, [-12, 0, 0]], [1.4, [-12, 0, 0]]]
        }, bindLocal);
        // Goalkeeper ready stance: knees bent, hands forward.
        clips.GkReady = makePoseClip('GkReady', rig, 1, {
            'DEF-thigh.L': [[0, [28, 0, -6]], [1, [28, 0, -6]]], 'DEF-thigh.R': [[0, [28, 0, 6]], [1, [28, 0, 6]]],
            'DEF-shin.L': [[0, [-50, 0, 0]], [1, [-50, 0, 0]]], 'DEF-shin.R': [[0, [-50, 0, 0]], [1, [-50, 0, 0]]],
            'DEF-foot.L': [[0, [22, 0, 0]], [1, [22, 0, 0]]], 'DEF-foot.R': [[0, [22, 0, 0]], [1, [22, 0, 0]]],
            'DEF-spine.001': [[0, [24, 0, 0]], [1, [24, 0, 0]]],
            'DEF-upper_arm.L': [[0, [-45, 0, -30]], [1, [-45, 0, -30]]], 'DEF-upper_arm.R': [[0, [-45, 0, 30]], [1, [-45, 0, 30]]],
            'DEF-forearm.L': [[0, [-35, 0, 0]], [1, [-35, 0, 0]]], 'DEF-forearm.R': [[0, [-35, 0, 0]], [1, [-35, 0, 0]]]
        }, bindLocal);
        return clips;
    }

    function Player(opts) {
        this.id = opts.id;
        this.team = opts.team;          // 'home' | 'away'
        this.role = opts.role;          // 'GK' | 'DF' | 'MF' | 'FW'
        this.number = opts.number;
        this.name = opts.name;
        this.root = opts.root;
        this.group = new T.Group();
        this.group.add(this.root);
        this.mixer = new T.AnimationMixer(this.root);
        this.clips = opts.clips;
        this.loco = LOCO.map(function (n) {
            var a = this.mixer.clipAction(opts.clips[n]);
            a.play(); a.setEffectiveWeight(n === 'Idle_Loop' ? 1 : 0);
            return a;
        }, this);
        this.phase = Math.random();
        // each player has his own stride: cadence varies a few percent around the clip
        this.stride = 0.92 + Math.random() * 0.16;
        this.pos = new T.Vector3();
        this.vel = new T.Vector3();
        this.yaw = 0;
        this.targetYaw = 0;
        this.speed = 0;
        this.oneShot = null;
        this.diveSide = 0;
        this.diveT = 0;
        this.gkReady = null;
        if (this.role === 'GK') {
            this.gkReady = this.mixer.clipAction(opts.clips.GkReady);
            this.gkReady.play(); this.gkReady.setEffectiveWeight(0);
        }
    }

    Player.prototype.setPosition = function (x, z) { this.pos.set(x, 0, z); this.group.position.copy(this.pos); };

    // Plays a one-shot clip blended over locomotion; `onContact` fires at `contactAt` seconds.
    Player.prototype.play = function (name, opts) {
        opts = opts || {};
        var clip = this.clips[name];
        if (!clip) { return; }
        if (this.oneShot) { this.oneShot.action.fadeOut(0.1); }
        var a = this.mixer.clipAction(clip);
        a.reset();
        a.setLoop(opts.loop ? T.LoopRepeat : T.LoopOnce, opts.loop ? Infinity : 1);
        a.clampWhenFinished = true;
        a.timeScale = opts.timeScale || 1;
        a.setEffectiveWeight(1);
        a.fadeIn(opts.fadeIn != null ? opts.fadeIn : 0.12);
        a.play();
        this.oneShot = { action: a, name: name, t: 0, dur: clip.duration / a.timeScale, hold: opts.hold || 0, full: !!opts.full, loop: !!opts.loop };
        if (name === 'Dive') {
            // side: +1/-1 along the keeper's local x; reach: metres the hips travel sideways;
            // height: ball height at the intercept; rise: seconds to full stretch
            this.diveSide = opts.side || 1; this.diveT = 0;
            this.dive = { reach: opts.reach != null ? opts.reach : 1.4, height: opts.height != null ? opts.height : 0.6, rise: opts.rise || 0.38 };
            this.recover = null;
        }
    };

    Player.prototype.busy = function () { return !!this.oneShot && this.oneShot.full; };

    // Called every frame with the desired ground velocity (from the director or real data).
    Player.prototype.update = function (dt, faceTarget) {
        var sp = Math.hypot(this.vel.x, this.vel.z);
        this.speed += (sp - this.speed) * Math.min(1, dt * 6);
        if (sp > 0.35) {
            this.targetYaw = Math.atan2(this.vel.x, this.vel.z);
        } else if (faceTarget) {
            this.targetYaw = Math.atan2(faceTarget.x - this.pos.x, faceTarget.z - this.pos.z);
        }
        if (this.yawLock != null) {
            // keeper set for a shot: square to the shooter until he is back on his feet
            this.yaw = this.targetYaw = this.yawLock;
        } else {
            var dy = Math.atan2(Math.sin(this.targetYaw - this.yaw), Math.cos(this.targetYaw - this.yaw));
            var turn = (this.speed > 5 ? 4.5 : 8) * dt;
            this.yaw += Math.max(-turn, Math.min(turn, dy));
        }

        // 1D blend between neighbouring loops; all loops share one normalised phase so the
        // feet stay in step while the weights change.
        var s = this.speed, idx = 0;
        while (idx < LOCO_SPEED.length - 2 && s > LOCO_SPEED[idx + 1]) { idx++; }
        var f = Math.max(0, Math.min(1, (s - LOCO_SPEED[idx]) / (LOCO_SPEED[idx + 1] - LOCO_SPEED[idx])));
        if (s > LOCO_SPEED[3]) { idx = 2; f = 1; }
        var cycle = 0;
        var weights = [0, 0, 0, 0];
        weights[idx] = 1 - f; weights[idx + 1] = f;
        for (var i = 1; i < 4; i++) {
            if (weights[i] > 0) {
                var rate = s / LOCO_SPEED[i];
                cycle += weights[i] * rate / this.loco[i].getClip().duration;
            }
        }
        var oneShotW = 0;
        if (this.oneShot) {
            var o = this.oneShot;
            o.t += dt;
            var end = o.dur + o.hold;
            if (!o.loop && o.t >= end) {
                o.action.fadeOut(0.18);
                this.oneShot = null;
                if (o.name === 'Dive' && this.diveState) {
                    // stay where he landed, then get up from there
                    this.pos.x += Math.cos(this.yaw) * this.diveState.slide;
                    this.pos.z -= Math.sin(this.yaw) * this.diveState.slide;
                    this.recover = { t: 0, roll: this.diveState.roll };
                    this.diveState = null;
                }
            } else {
                oneShotW = o.full ? 1 : 0;
            }
        }
        var gkW = 0;
        if (this.gkReady) { gkW = s < 1.2 && !this.oneShot ? 1 : 0; }
        var dampen = Math.max(oneShotW, gkW * 0.85);
        this.phase = (this.phase + cycle * dt * this.stride) % 1;
        for (var j = 0; j < 4; j++) {
            var a = this.loco[j];
            var wgt = weights[j] * (1 - dampen);
            if (j === 0 && s < LOCO_SPEED[1]) { wgt = (1 - f) * (1 - dampen); }
            a.setEffectiveWeight(wgt);
            a.time = j === 0 ? (a.time + dt) % a.getClip().duration : this.phase * a.getClip().duration;
            a.timeScale = 0;
        }
        if (this.gkReady) {
            var cur = this.gkReady.getEffectiveWeight();
            this.gkReady.setEffectiveWeight(cur + ((gkW && !this.oneShot ? 0.85 : 0) - cur) * Math.min(1, dt * 5));
        }
        this.mixer.update(dt);

        // goalkeeper dive: the body rolls to the side around the hips, which spring sideways
        // and up toward the ball, then come down onto the grass
        var roll = 0, lift = 0, slide = 0, hipY = null, os = this.oneShot, h = this.hipHeight;
        var smooth = function (a, b, x) { var t = Math.max(0, Math.min(1, (x - a) / (b - a))); return t * t * (3 - 2 * t); };
        if (os && os.name === 'Dive') {
            var dv = this.dive;
            this.diveT += dt;
            var k = Math.min(1, this.diveT / dv.rise);
            var ease = 1 - Math.pow(1 - k, 3);
            // high balls: a more upright, higher leap; low balls: flat along the ground
            var maxRoll = dv.height > 1.6 ? 1.05 : dv.height > 0.9 ? 1.3 : 1.5;
            roll = this.diveSide * ease * maxRoll;
            slide = this.diveSide * ease * dv.reach;
            var fl = Math.min(1, this.diveT / (dv.rise * 2.2));
            var apex = Math.max(0.12, Math.min(0.95, 0.1 + dv.height * 0.42));
            hipY = h + (0.24 - h) * smooth(0.45, 1, fl) + apex * Math.sin(fl * Math.PI);
            this.diveState = { slide: slide, roll: roll };
        } else if (this.recover) {
            this.recover.t += dt;
            var r = Math.min(1, this.recover.t / 0.7);
            roll = this.recover.roll * (1 - smooth(0, 1, r));
            hipY = 0.24 + (h - 0.24) * smooth(0.15, 1, r);
            if (r >= 1) { this.recover = null; this.yawLock = null; }
        } else if (os && os.name === 'Header') {
            lift = Math.max(0, Math.sin(Math.min(1, os.t / 0.62) * Math.PI)) * 0.42;
        }
        this.group.position.set(this.pos.x, lift, this.pos.z);
        this.group.rotation.set(0, this.yaw, 0);
        this.root.rotation.set(0, 0, 0);
        this.root.position.set(0, 0, 0);
        if (hipY != null) {
            // pivot at the hips: offset the root so the hips sit at (slide, hipY)
            this.root.rotation.z = -roll;
            this.root.position.x = -h * Math.sin(roll) + slide;
            this.root.position.y = hipY - h * Math.cos(roll);
        }
    };

    w.GMPlayers = {
        load: function (url) {
            return new Promise(function (resolve, reject) {
                new T.GLTFLoader().load(url, function (gltf) {
                  try {
                    var proto = gltf.scene;
                    var rig = measureRig(proto);
                    // Procedural clips are authored as offsets from the first frame of Idle_Loop
                    // (arms down, natural stance), not from the T-pose bind.
                    var idle = gltf.animations.filter(function (c) { return c.name === 'Idle_Loop'; })[0];
                    var poseMixer = new T.AnimationMixer(proto);
                    poseMixer.clipAction(idle).play();
                    poseMixer.update(0);
                    proto.updateMatrixWorld(true);
                    var bindLocal = {};
                    Object.keys(rig.bones).forEach(function (n) { bindLocal[n] = rig.bones[n].quaternion.clone(); });
                    poseMixer.stopAllAction();
                    var clips = {};
                    gltf.animations.forEach(function (c) {
                        // root motion would drag the mesh away from the simulated position
                        c.tracks = c.tracks.filter(function (t) { return !/^root\.position/.test(t.name) && !/^DEF-hips\.position/.test(t.name) || /Jump|Slide|Death|Hit|LayToIdle|Roll/.test(c.name); });
                        clips[c.name] = c;
                    });
                    var extra = proceduralClips(rig, bindLocal);
                    Object.keys(extra).forEach(function (k) { clips[k] = extra[k]; });
                    resolve({ proto: proto, rig: rig, clips: clips });
                  } catch (e) { reject(e); }
                }, undefined, reject);
            });
        },
        create: function (lib, opts) {
            var root = T.SkeletonUtils.clone(lib.proto);
            var skin = opts.skin != null ? opts.skin : SKIN[(Math.random() * SKIN.length) | 0];
            var hair = opts.hair != null ? opts.hair : HAIR[(Math.random() * HAIR.length) | 0];
            var numColor = opts.kit.number;
            var mat = kitMaterial(lib.rig, opts.kit, skin, hair, opts.number ? numberTexture(opts.number, numColor) : null);
            root.traverse(function (o) {
                if (o.isMesh) { o.material = mat; o.castShadow = true; o.receiveShadow = true; o.frustumCulled = false; }
            });
            var sc = opts.scale || (0.96 + Math.random() * 0.1);
            root.scale.setScalar(sc * 1.82 / lib.rig.height);
            if (lib.rig.forwardZ < 0) { root.rotation.y = Math.PI; }
            var p = new Player({ id: opts.id, team: opts.team, role: opts.role, number: opts.number, name: opts.name, root: root, clips: lib.clips });
            p.hipHeight = lib.rig.hips * root.scale.y;
            // tactical-camera marker: a team disc with the shirt number, hidden in the other views
            var marker = new T.Mesh(new T.PlaneGeometry(2.6, 2.6), new T.MeshBasicMaterial({ map: markerTexture(opts.kit, opts.number), transparent: true, depthWrite: false }));
            marker.rotation.x = -Math.PI / 2;
            marker.position.y = 0.04;
            marker.renderOrder = 2;
            marker.visible = false;
            // not parented to the body: the disc must not spin with the player's heading
            p.marker = marker;
            // substitutions reuse the body: swap the back number in place
            p.setNumber = function (n) {
                p.number = n;
                mat.userData.u.uNumber.value = numberTexture(n, numColor);
                mat.userData.u.uHasNumber.value = 1;
            };
            return p;
        },
        LOCO_SPEED: LOCO_SPEED
    };
})(window);
