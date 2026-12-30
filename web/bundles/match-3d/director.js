/* Synthetic match director: plausible football movement to iterate on the visuals before
 * real engine frames are wired in. Team shape follows the ball, the carrier dribbles and
 * passes (ground or lofted), the nearest opponents press, shots bring keeper dives and
 * goals bring celebrations. Not a match engine. */
(function (w) {
    'use strict';
    var T = w.THREE;
    var L = 105, W = 68, HL = L / 2, HW = W / 2;
    var G = 9.81;

    // 4-3-3 on a normalised own-half grid: x 0 = own goal line, 1 = halfway; z -1..1.
    var SHAPE = [
        ['GK', 0.04, 0], ['DF', 0.30, -0.68], ['DF', 0.24, -0.24], ['DF', 0.24, 0.24], ['DF', 0.30, 0.68],
        ['MF', 0.55, -0.42], ['MF', 0.48, 0], ['MF', 0.55, 0.42], ['FW', 0.86, -0.62], ['FW', 0.92, 0], ['FW', 0.86, 0.62]
    ];
    var NUMBERS = [1, 2, 5, 4, 3, 8, 6, 10, 7, 9, 11];

    function clamp(v, a, b) { return Math.max(a, Math.min(b, v)); }
    function rnd(a, b) { return a + Math.random() * (b - a); }

    function Director(players, ball, hooks) {
        this.players = players;
        this.ball = ball;
        this.hooks = hooks || {};
        this.bp = new T.Vector3(0, 0.11, 0);
        this.bv = new T.Vector3();
        this.spin = new T.Vector3();
        this.carrier = null;
        this.flight = null;
        this.pending = null;      // kick queued until the contact frame of the animation
        this.team = 'home';
        this.timer = 0;
        this.clock = 0;
        this.score = { home: 0, away: 0 };
        this.pause = 0;
        this.kickoff('home');
    }

    Director.prototype.dir = function (team) { return team === 'home' ? 1 : -1; };
    Director.prototype.mates = function (team) { return this.players.filter(function (p) { return p.team === team; }); };
    // Someone of the team to take the ball: an outfield player when there is one. A saved lineup can
    // be short (#138: old fixtures with 4 players left), so never assume an eleventh man.
    // The keeper of a team, or null: a side can play without one (#147).
    Director.prototype.keeperOf = function (team) {
        return this.mates(team).filter(function (p) { return p.role === 'GK'; })[0] || null;
    };

    Director.prototype.anyMate = function (team) {
        var mates = this.mates(team);
        return mates.filter(function (p) { return p.role !== 'GK'; })[0] || mates[0] || null;
    };

    Director.prototype.kickoff = function (team) {
        var self = this;
        this.players.forEach(function (p) {
            var d = self.dir(p.team), s = SHAPE[p.slot];
            var x = -d * (HL * (1 - s[1]) * 0.95);
            x = d > 0 ? Math.min(x, -1.5) : Math.max(x, 1.5);
            p.setPosition(x, s[2] * HW * 0.8);
            p.vel.set(0, 0, 0);
        });
        this.bp.set(0, 0.11, 0); this.bv.set(0, 0, 0);
        var fw = this.mates(team).filter(function (p) { return p.slot === 9; })[0] || this.anyMate(team);
        if (fw) { fw.setPosition(-this.dir(team) * 0.6, 0); }
        this.carrier = fw; this.team = team; this.flight = null; this.pending = null;
        this.timer = rnd(0.8, 1.6);
    };

    // Where each player wants to be: team shape slid toward the ball, compact out of possession.
    Director.prototype.shapeTarget = function (p) {
        var d = this.dir(p.team), s = SHAPE[p.slot];
        var attacking = this.team === p.team;
        var bx = this.bp.x * d, bz = this.bp.z;
        var depth = attacking ? 0.62 : 0.42;
        var x = -HL + s[1] * (HL + bx * 0.5 + 12) * (attacking ? 1.12 : 0.95);
        x += bx * depth;
        var spread = attacking ? 0.95 : 0.7;
        var z = s[2] * HW * spread * 0.85 + bz * (attacking ? 0.25 : 0.45);
        if (p.role === 'GK') {
            var gx = -HL + 1.2 + clamp((bx + HL) * 0.04, 0, 5);
            return new T.Vector3(gx * d, 0, clamp(bz * 0.12, -2.8, 2.8));
        }
        return new T.Vector3(clamp(x, -HL + 3, HL - 3) * d, 0, clamp(z, -HW + 2, HW - 2));
    };

    Director.prototype.steer = function (p, target, maxSpeed, dt) {
        var dx = target.x - p.pos.x, dz = target.z - p.pos.z;
        var dist = Math.hypot(dx, dz);
        var desired = dist < 0.25 ? 0 : Math.min(maxSpeed, dist * 1.4);
        var vx = dist > 0 ? dx / dist * desired : 0, vz = dist > 0 ? dz / dist * desired : 0;
        var acc = 5.5 * dt;
        var ex = vx - p.vel.x, ez = vz - p.vel.z, el = Math.hypot(ex, ez);
        if (el > acc) { ex = ex / el * acc; ez = ez / el * acc; }
        p.vel.x += ex; p.vel.z += ez;
        if (p.busy()) { p.vel.multiplyScalar(0.85); }
        p.pos.x += p.vel.x * dt; p.pos.z += p.vel.z * dt;
    };

    Director.prototype.nearest = function (list, point, except) {
        var best = null, bd = Infinity;
        list.forEach(function (p) {
            if (p === except) { return; }
            var dd = Math.hypot(p.pos.x - point.x, p.pos.z - point.z);
            if (dd < bd) { bd = dd; best = p; }
        });
        return best;
    };

    // Queue a strike: the player turns, plays the clip, the ball leaves at the contact frame.
    Director.prototype.strike = function (p, target, opts) {
        var kind = opts.kind;
        var clip = kind === 'shot' ? 'Kick' : kind === 'header' ? 'Header' : 'Pass';
        var contact = clip === 'Kick' ? 0.34 : clip === 'Header' ? 0.32 : 0.26;
        p.vel.multiplyScalar(0.5);
        p.targetYaw = Math.atan2(target.x - p.pos.x, target.z - p.pos.z);
        p.play(clip, { full: false });
        this.pending = { p: p, target: target.clone(), t: contact, opts: opts };
        this.carrier = null;
    };

    Director.prototype.release = function (k) {
        var from = new T.Vector3(k.p.pos.x + Math.sin(k.p.yaw) * 0.45, 0.11, k.p.pos.z + Math.cos(k.p.yaw) * 0.45);
        var to = k.target, dist = Math.hypot(to.x - from.x, to.z - from.z);
        var o = k.opts;
        var speed = o.speed || (o.lofted ? clamp(dist * 0.55, 14, 24) : clamp(dist * 0.75, 9, 22));
        var tFlight = dist / speed;
        var vy = o.lofted ? G * tFlight / 2 : (o.kind === 'shot' ? rnd(0.5, 3.5) : 0);
        this.bp.copy(from);
        this.bv.set((to.x - from.x) / tFlight, vy, (to.z - from.z) / tFlight);
        this.flight = { receiver: o.receiver || null, kind: o.kind, t: 0, eta: tFlight, target: to.clone(), shooter: k.p.team, lofted: !!o.lofted };
        if (o.kind === 'shot') { this.keeperReact(); }
    };

    // The keeper reads the shot: where it crosses his line, how high and when. He faces the
    // shooter, then dives (in match time) so his hands arrive with the ball: a full stretch
    // for a save, a fingertip short for a goal, no dive for a shot clearly wide or at him.
    Director.prototype.keeperReact = function () {
        var f = this.flight;
        var defTeam = f.shooter === 'home' ? 'away' : 'home';
        var gk = this.keeperOf(defTeam);
        f.keeper = gk;
        if (!gk) { return; }
        var vx = this.bv.x;
        if (Math.abs(vx) < 0.5) { return; }
        var t = (gk.pos.x - this.bp.x) / vx;
        if (t <= 0.05) { return; }
        var zAt = this.bp.z + this.bv.z * t;
        var yAt = Math.max(0.15, 0.11 + this.bv.y * t - 0.5 * G * t * t);
        var yaw = Math.atan2(this.bp.x - gk.pos.x, this.bp.z - gk.pos.z);
        gk.yaw = gk.targetYaw = yaw;
        gk.vel.set(0, 0, 0);
        var sinY = -Math.sin(yaw);
        if (Math.abs(sinY) < 0.3) { return; }
        var dz = clamp(zAt, -3.9, 3.9) - gk.pos.z;
        var outcome = this.forced || null;
        var wide = Math.abs(zAt) > 4.3 || yAt > 2.6;
        if ((Math.abs(dz) < 0.75 && yAt < 1.9) || (wide && outcome !== 'save')) {
            gk.yawLock = null;
            return;
        }
        // hands reach ~1.1 m beyond the hips when stretched
        var need = Math.max(0, Math.abs(dz) - 1.1);
        var reach = outcome === 'goal' ? Math.max(0, need - 0.55) : need;
        var rise = clamp(0.28 + Math.abs(dz) * 0.05, 0.3, 0.48);
        gk.yawLock = yaw;
        this.gkDive = { gk: gk, t: Math.max(0.1, t - rise), side: Math.sign(dz / sinY) || 1, reach: Math.min(reach, 2.4), height: yAt, rise: rise };
    };

    Director.prototype.tickKeeper = function (dt) {
        var d = this.gkDive;
        if (!d) { return; }
        d.t -= dt;
        if (d.t > 0) { return; }
        this.gkDive = null;
        d.gk.play('Dive', { full: true, side: d.side, reach: d.reach, height: d.height, rise: d.rise, hold: 0.7 });
        this.hooks.event && this.hooks.event('dive', d.gk);
    };

    Director.prototype.chooseAction = function (p) {
        var d = this.dir(p.team);
        var goal = new T.Vector3(HL * d, 0, 0);
        var toGoal = Math.hypot(goal.x - p.pos.x, goal.z - p.pos.z);
        if (toGoal < 24 && Math.random() < 0.55) {
            var aim = new T.Vector3(goal.x + d * 0.5, 0, rnd(-3.3, 3.3));
            this.strike(p, aim, { kind: 'shot', speed: rnd(22, 30) });
            return;
        }
        var mates = this.mates(p.team).filter(function (m) { return m !== p && m.role !== 'GK'; });
        var scored = mates.map(function (m) {
            var dx = (m.pos.x - p.pos.x) * d, dist = Math.hypot(m.pos.x - p.pos.x, m.pos.z - p.pos.z);
            return { m: m, s: dx * 0.6 - Math.abs(dist - 18) * 0.4 + rnd(-6, 6), dist: dist };
        }).sort(function (a, b) { return b.s - a.s; });
        var pick = scored[0];
        var lead = pick.m.vel.clone().multiplyScalar(0.8);
        var target = new T.Vector3(pick.m.pos.x + lead.x, 0, pick.m.pos.z + lead.z);
        this.strike(p, target, { kind: 'pass', lofted: pick.dist > 26 && Math.random() < 0.7, receiver: pick.m });
    };

    Director.prototype.update = function (dt) {
        var self = this;
        this.clock += dt;
        this.tickKeeper(dt);
        if (this.pause > 0) {
            this.pause -= dt;
            this.players.forEach(function (p) { self.steer(p, p.pos, 0, dt); });
            if (this.pause <= 0) { this.kickoff(this.restartTeam); }
            this.ballPhysics(dt);
            return;
        }
        if (this.pending) {
            this.pending.t -= dt;
            if (this.pending.t <= 0) { this.release(this.pending); this.pending = null; }
        }
        var att = this.team, def = att === 'home' ? 'away' : 'home';
        var defenders = this.mates(def).filter(function (p) { return p.role !== 'GK'; });
        var pressers = defenders.slice().sort(function (a, b) {
            return a.pos.distanceTo(self.bp) - b.pos.distanceTo(self.bp);
        }).slice(0, 2);

        this.players.forEach(function (p) {
            if (p === self.carrier) {
                self.steer(p, self.dribbleTarget(p), p.role === 'FW' ? 6.4 : 4.6, dt);
                return;
            }
            if (self.flight && p === self.flight.receiver) {
                self.steer(p, self.flight.target, 7.5, dt);
                return;
            }
            if (pressers.indexOf(p) >= 0 && !self.flight) {
                self.steer(p, self.bp, pressers[0] === p ? 7.6 : 5.2, dt);
                return;
            }
            var t = self.shapeTarget(p);
            var far = p.pos.distanceTo(t);
            self.steer(p, t, far > 12 ? 6.5 : far > 4 ? 4.2 : 1.8, dt);
        });

        if (this.carrier) {
            var c = this.carrier;
            this.bp.x += (c.pos.x + Math.sin(c.yaw) * 0.7 - this.bp.x) * Math.min(1, dt * 9);
            this.bp.z += (c.pos.z + Math.cos(c.yaw) * 0.7 - this.bp.z) * Math.min(1, dt * 9);
            this.bp.y = 0.11;
            this.bv.set(c.vel.x, 0, c.vel.z);
            this.timer -= dt;
            var p0 = pressers[0];
            if (p0 && p0.pos.distanceTo(c.pos) < 1.3 && Math.random() < dt * this.tackleRate(c, p0)) {
                if (Math.random() < 0.35) { p0.play('Slide_Start', { full: true, hold: 0.25 }); c.play('Hit_Knockback', { full: true }); }
                this.carrier = p0; this.team = p0.team; this.timer = rnd(0.8, 2.2);
                this.hooks.event && this.hooks.event('tackle', p0);
            } else if (this.timer <= 0) {
                this.chooseAction(c);
            }
        }
        this.ballPhysics(dt);
        if (this.flight) { this.resolveFlight(dt); }
    };

    // Overridable hooks (the replay director scripts them from real match events).
    Director.prototype.dribbleTarget = function (p) {
        var d = this.dir(p.team);
        var weave = Math.sin(this.clock * 1.3 + (p.slot || 0)) * 6;
        return new T.Vector3(p.pos.x + d * 8, 0, clamp(p.pos.z + weave * 0.3, -HW + 4, HW - 4));
    };
    Director.prototype.tackleRate = function () { return 1.6; };
    Director.prototype.shotOutcome = function (onTarget, saved) {
        return onTarget && !saved ? 'goal' : onTarget ? 'save' : 'miss';
    };

    Director.prototype.ballPhysics = function (dt) {
        if (this.carrier) { this.ball.position.copy(this.bp); this.roll(dt); return; }
        this.bv.y -= G * dt;
        this.bp.addScaledVector(this.bv, dt);
        if (this.bp.y < 0.11) {
            this.bp.y = 0.11;
            // energy is lost on a real bounce only; a rolling ball just has grass friction
            if (this.bv.y < -1.5) { this.bv.y = -this.bv.y * 0.55; this.bv.x *= 0.88; this.bv.z *= 0.88; } else { this.bv.y = 0; }
        }
        if (this.bp.y <= 0.111) { this.bv.x *= (1 - 0.35 * dt); this.bv.z *= (1 - 0.35 * dt); }
        this.ball.position.copy(this.bp);
        this.roll(dt);
    };

    Director.prototype.roll = function (dt) {
        var v = this.bv;
        var axis = new T.Vector3(v.z, 0, -v.x);
        var sp = axis.length();
        if (sp > 0.01) { this.ball.rotateOnWorldAxis(axis.normalize(), sp / 0.11 * dt); }
    };

    Director.prototype.resolveFlight = function (dt) {
        var f = this.flight, self = this;
        f.t += dt;
        if (f.kind === 'shot') {
            var d = f.shooter === 'home' ? 1 : -1;
            var crossed = this.bp.x * d > HL;
            if (crossed) {
                var onTarget = Math.abs(this.bp.z) < 3.6 && this.bp.y < 2.4;
                var saved = f.keeper && Math.abs(this.bp.z - f.keeper.pos.z) < 1.6 + (f.keeper.busy() ? 1.2 : 0) && Math.random() < 0.5;
                var outcome = this.shotOutcome(onTarget, saved);
                onTarget = outcome !== 'miss';
                if (outcome === 'goal') {
                    this.score[f.shooter]++;
                    this.bv.multiplyScalar(0.15); this.bv.x = d * 1.2;
                    var scorer = this.lastShooter;
                    this.celebrate(f.shooter);
                    this.hooks.event && this.hooks.event('goal', scorer, f.shooter);
                    this.flight = null; this.restartTeam = f.shooter === 'home' ? 'away' : 'home'; this.pause = 6.5;
                } else {
                    this.hooks.event && this.hooks.event(onTarget ? 'save' : 'miss');
                    this.flight = null;
                    var defTeam = f.shooter === 'home' ? 'away' : 'home';
                    // the ball goes back into play from the keeper, or from a defender without one
                    var gk = this.keeperOf(defTeam) || this.anyMate(defTeam);
                    if (!gk) { this.kickoff(defTeam); return; }
                    gk.setPosition(gk.pos.x, gk.pos.z);
                    this.bp.set(gk.pos.x, 0.11, gk.pos.z);
                    this.bv.set(0, 0, 0);
                    this.carrier = gk; this.team = gk.team; this.timer = rnd(1.5, 2.5);
                    if (onTarget && gk.role === 'GK') { gk.play('OverhandThrow', { full: true }); }
                }
            }
            return;
        }
        if (f.t >= f.eta * 0.85 || this.bp.y < 0.2 && f.t > f.eta * 0.5) {
            var near = this.nearest(this.players, this.bp);
            if (near && near.pos.distanceTo(new T.Vector3(this.bp.x, 0, this.bp.z)) < 1.6) {
                if (this.bp.y > 1.4 && this.bp.y < 2.6 && !near.busy()) {
                    var d2 = this.dir(near.team);
                    this.strike(near, new T.Vector3(near.pos.x + d2 * 15, 0, near.pos.z * 0.6), { kind: 'header', receiver: null });
                    this.flight = null;
                    return;
                }
                if (this.bp.y < 1.2) {
                    this.carrier = near; this.team = near.team; this.flight = null; this.timer = rnd(0.6, 2.4);
                }
            }
        }
        if (f && f.t > f.eta + 2.5) {
            var n2 = this.nearest(this.players, this.bp);
            this.carrier = n2; this.team = n2.team; this.flight = null; this.timer = rnd(0.6, 1.8);
        }
        if (Math.abs(this.bp.x) > HL + 1 || Math.abs(this.bp.z) > HW + 1) {
            this.bp.x = clamp(this.bp.x, -HL + 1, HL - 1); this.bp.z = clamp(this.bp.z, -HW + 1, HW - 1);
            this.bv.set(0, 0, 0);
            var n3 = this.nearest(this.players, this.bp);
            this.carrier = n3; this.team = n3.team; this.flight = null; this.timer = rnd(0.8, 1.6);
        }
    };

    Director.prototype.celebrate = function (team) {
        var self = this;
        this.mates(team).forEach(function (p) {
            if (p.role === 'GK') { return; }
            setTimeout(function () { p.play(Math.random() < 0.5 ? 'Cheer' : 'Cheer2', { full: true, loop: true }); }, rnd(300, 1400));
        });
        this.mates(team === 'home' ? 'away' : 'home').forEach(function (p) { p.vel.set(0, 0, 0); });
        setTimeout(function () { self.players.forEach(function (p) { if (p.oneShot && p.oneShot.loop) { p.oneShot.action.fadeOut(0.3); p.oneShot = null; } }); }, 6000);
    };

    // Track the last shooter for the goal caption.
    var origStrike = Director.prototype.strike;
    Director.prototype.strike = function (p, target, opts) {
        if (opts.kind === 'shot') { this.lastShooter = p; }
        return origStrike.call(this, p, target, opts);
    };

    w.GMDirector = { Director: Director, SHAPE: SHAPE, NUMBERS: NUMBERS };
})(window);
