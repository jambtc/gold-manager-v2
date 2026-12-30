/* Live director (SIP-0320 phase 2): the Go engine streams player and ball positions (about
 * 4 per second, canonical coordinates: x=0 home goal line, y across the pitch, away y mirrored).
 * Positions stay the engine's; this layer only buffers them for smooth playback and adds the
 * football on top: running speed from the movement, a pass or a shot when the ball leaves a
 * player's feet, the keeper's dive on a save, the goal celebration. */
(function (w) {
    'use strict';
    var T = w.THREE;
    var R = w.GMReplayDirector;
    var L = 105, W = 68, HL = L / 2, HW = W / 2;
    var DELAY_MS = 350;          // render slightly in the past so interpolation never runs dry
    var MAX_EXTRA_MS = 250;      // never extrapolate further than this past the newest sample
    var MAX_SAMPLES = 12;
    var GONE_MS = 1500;          // a player missing from the stream this long has left the pitch
    var STREAM_FRESH_MS = 1500;  // positions SSE this recent: the state tick's frame is not a sample
    // Set pieces: the engine sends one staged frame and then the resolution, nothing in
    // between, so the scene stages the kick itself from the events.
    // Engine timeline (5 s ticks): the award, then setpiece_setup with the static staged frame,
    // then the outcome; about 10 s in all.
    var SET_PIECE = { penalty_awarded: 1, freekick: 1, corner: 1 };
    var OUTCOME = { goal: 'goal', penalty_goal: 'goal', gk_save: 'save', penalty_saved: 'save', near_miss: 'miss', attack_attempt: 'miss', penalty_miss: 'miss' };
    var SET_PIECE_WAIT = 16;     // seconds a staged kick waits for its outcome before play resumes
    // Open-play shot (#125): a goal, save or near miss arrives as the move starts; the stream then
    // brings the ball to the shooter, who has it about 4.5 s later (the engine's hand-off). The
    // shot goes at the kick-off restart (goals) or once the shown frame is there, whichever first.
    var SHOT_AT = 4.6 + DELAY_MS / 1000;
    var OPEN_SHOT = { goal: 'goal', gk_save: 'save', near_miss: 'miss' };
    // Penalty shoot-out: the engine streams no positions at all, so the scene scripts it:
    // both teams in line on the halfway line, every kick at the same goal (+x).
    var SHOOTOUT_OUTCOME = { penalty_shootout_goal: 'goal', penalty_shootout_saved: 'save', penalty_shootout_miss: 'miss' };

    function clamp(v, a, b) { return Math.max(a, Math.min(b, v)); }
    function lerp(a, b, t) { return a + (b - a) * t; }

    function toWorld(fx, fy, side) {
        var ly = side === 'away' ? 1 - fy : fy;
        return { x: clamp((fx - 0.5) * L, -HL - 3, HL + 3), z: clamp((ly - 0.5) * W, -HW - 3, HW + 3) };
    }

    function LiveDirector(players, ball, hooks) {
        R.call(this, players, ball, hooks, { beats: [] });
        this.live = true;
        this.started = true;
        this.pushed = true;
        this.buf = [];
        this.endsSwapped = false;
        this.snap = false;
        this.ballFast = false;
        this.seen = {};
        this.prevBall = new T.Vector3().copy(this.bp);
    }
    LiveDirector.prototype = Object.create(R.prototype);
    LiveDirector.prototype.constructor = LiveDirector;

    // One frame of the positions SSE (about 4 per second).
    LiveDirector.prototype.pushFrame = function (frame, now) {
        if (!this.addSample(frame, now)) { return; }
        this.lastStreamAt = now;
    };

    // The frame carried by a state tick (every 5 s) is where the tick ENDS, which the positions
    // stream then walks to: mixed into the same buffer it threw players up to most of the pitch
    // ahead for a quarter of a second, and past 15 m that is a cut there and back (#125). It only
    // counts while the stream is silent (an older worker), or when it is a kick-off restart, which
    // is a cut by design.
    LiveDirector.prototype.pushTickFrame = function (frame, now) {
        var streaming = this.lastStreamAt !== undefined && now - this.lastStreamAt < STREAM_FRESH_MS;
        if (streaming && !(frame && frame.centre_restart === true)) { return; }
        this.addSample(frame, now);
    };

    LiveDirector.prototype.addSample = function (frame, now) {
        if (!frame || !Array.isArray(frame.players)) { return false; }
        this.endsSwapped = frame.ends_swapped === true;
        if (frame.centre_restart === true) {
            this.buf = []; this.snapBall = true;
            // the kick-off must not cut a goal that is still being shown
            if (this.openShot) { this.openShot.restart = true; }
        }
        this.buf.push({ t: now, frame: frame });
        if (this.buf.length > MAX_SAMPLES) { this.buf.splice(0, this.buf.length - MAX_SAMPLES); }
        return true;
    };

    // A reconnect must never interpolate across the gap: drop what was buffered before it.
    LiveDirector.prototype.resetBuffer = function () { this.buf = []; };

    function mix(a, b, t) {
        var out = { ball_x: lerp(a.ball_x, b.ball_x, t), ball_y: lerp(a.ball_y, b.ball_y, t), players: [] };
        var byKey = {};
        b.players.forEach(function (p) { byKey[p.id + '_' + p.side] = p; });
        a.players.forEach(function (pa) {
            var pb = byKey[pa.id + '_' + pa.side];
            out.players.push(pb ? { id: pa.id, side: pa.side, gk: pa.gk, x: lerp(pa.x, pb.x, t), y: lerp(pa.y, pb.y, t) } : pa);
        });
        return out;
    }

    // The frame at renderTime: interpolated between the two samples around it, held at the
    // ends, extrapolated a little past the newest one.
    LiveDirector.prototype.frameAt = function (renderTime) {
        var buf = this.buf, len = buf.length;
        if (!len) { return null; }
        if (renderTime <= buf[0].t) { return buf[0].frame; }
        var last = buf[len - 1];
        if (renderTime >= last.t) {
            var ahead = renderTime - last.t, prev = buf[len - 2];
            if (len < 2 || ahead > MAX_EXTRA_MS || last.t <= prev.t) { return last.frame; }
            return mix(prev.frame, last.frame, 1 + ahead / (last.t - prev.t));
        }
        for (var i = 0; i < len - 1; i++) {
            if (renderTime >= buf[i].t && renderTime <= buf[i + 1].t) {
                var span = buf[i + 1].t - buf[i].t;
                return mix(buf[i].frame, buf[i + 1].frame, span > 0 ? (renderTime - buf[i].t) / span : 0);
            }
        }
        return last.frame;
    };

    // Chase the engine's position: quick to start, capped at a sprint; a jump of more than
    // 15 m (restart, reconnect) is a cut, not a run.
    LiveDirector.prototype.follow = function (p, target, dt) {
        var dx = target.x - p.pos.x, dz = target.z - p.pos.z, dist = Math.hypot(dx, dz);
        if (dist > 15) { p.setPosition(target.x, target.z); p.vel.set(0, 0, 0); return; }
        var desired = dist < 0.15 ? 0 : Math.min(9.5, dist * 2.4);
        var vx = dist > 0 ? dx / dist * desired : 0, vz = dist > 0 ? dz / dist * desired : 0;
        var acc = 14 * dt, ex = vx - p.vel.x, ez = vz - p.vel.z, el = Math.hypot(ex, ez);
        if (el > acc) { ex = ex / el * acc; ez = ez / el * acc; }
        p.vel.x += ex; p.vel.z += ez;
        if (p.busy()) { p.vel.multiplyScalar(0.85); }
        p.pos.x += p.vel.x * dt; p.pos.z += p.vel.z * dt;
    };

    LiveDirector.prototype.update = function (dt, now) {
        var self = this;
        now = now || Date.now();
        this.clock += dt;
        this.tickKeeper(dt);
        // the shoot-out has no stream: stale frames must not move anyone
        var f = this.shootout ? null : this.frameAt(now - DELAY_MS);
        var targets = this.shootout ? this.shootoutTargets() : {};
        if (f) {
            f.players.forEach(function (fp) {
                targets[fp.id + '_' + fp.side] = toWorld(fp.x, fp.y, fp.side);
                self.seen[fp.id + '_' + fp.side] = now;
            });
        }
        var sp = this.setPiece;
        if (sp) {
            sp.t += dt;
            if (!sp.flight && !sp.shootout && sp.t > SET_PIECE_WAIT) { this.setPiece = sp = null; }
        }
        var os = this.openShot;
        if (os && !os.struck) {
            os.t += dt;
            if (os.restart || os.t >= SHOT_AT) { this.shootOpenPlay(os); sp = this.setPiece; }
        } else if (os && !(sp && sp.flight) && !this.cele) {
            // the shot is over, or was cut short (shoot-out start): never block the next one
            this.openShot = os = null;
        }
        // after the kick-off restart the stream already shows the teams back at the centre:
        // everyone holds until the shot is in and the celebration starts
        var holding = !!(os && os.restart);
        if (sp && sp.pickTaker && f && sp.t >= sp.pickAt) {
            // once the staged frame is on screen, the taker is the attacker nearest the ball
            var ball = toWorld(f.ball_x, f.ball_y, 'home');
            var pick = this.nearest(this.mates(sp.side).filter(function (p) { return p.role !== 'GK' && p.group.visible; }), ball);
            if (pick) { sp.taker = pick; }
            sp.pickTaker = false;
        }
        if (this.cele) {
            this.pause -= dt;
            this.celebrationStep(dt);
            if (this.pause <= 0) { this.endCelebration(); }
        } else {
            this.players.forEach(function (p) {
                var key = p.id + '_' + p.team, t = targets[key];
                if (f && !t && now - (self.seen[key] || 0) > GONE_MS) { p.group.visible = false; return; }
                if (!t || holding) { self.steer(p, p.pos, 0, dt); return; }
                p.group.visible = true;
                if (p.oneShot && p.oneShot.name === 'Dive') { return; }
                // the taker stands over the ball until he strikes it
                if (sp && p === sp.taker && !sp.struck) {
                    var d = sp.goalDir || self.dir(p.team);
                    t = { x: self.bp.x - d * 1.3, z: self.bp.z };
                    p.targetYaw = Math.atan2(d, 0);
                }
                self.follow(p, t, dt);
            });
        }
        // during a celebration the ball stays where the goal put it, in the net
        if (sp && sp.flight) { this.flySetPiece(sp, dt); } else if (f && !this.cele) { this.moveBall(f, dt); }
        // the set piece that waited for the shot to land (none after a goal: stageSetPiece skips it)
        var ps = this.pendingSetPiece;
        if (ps && !this.setPiece) { this.pendingSetPiece = null; this.stageSetPiece(ps.ev, ps.side); }
    };

    // The open-play shot: same flight as a staged kick, from wherever the ball is now. The live
    // event carries no player, so the shooter is the attacker with the ball at that moment.
    LiveDirector.prototype.shootOpenPlay = function (os) {
        os.struck = true;
        var bp = this.bp;
        var shooter = this.nearest(this.mates(os.side).filter(function (p) { return p.role !== 'GK' && p.group.visible; }), bp);
        if (os.scorer && os.scorer.group.visible && os.scorer.pos.distanceTo(bp) < 3) { shooter = os.scorer; }
        if (!shooter) {
            if (os.outcome === 'save') { this.liveSave(os.side === 'home' ? 'away' : 'home'); }
            return;
        }
        this.setPiece = { type: 'open_play', side: os.side, taker: shooter, t: 0, struck: false, flight: null };
        this.strikeSetPiece(os.outcome, os.ev, os.outcome === 'goal' ? shooter : null);
    };

    // The staged kick: taker, ball and keeper act it out; the outcome is the engine's.
    LiveDirector.prototype.stageSetPiece = function (ev, side) {
        if (this.cele) { return; }
        var taker = this.nearest(this.mates(side).filter(function (p) { return p.role !== 'GK' && p.group.visible; }), this.bp);
        if (!taker) { return; }
        this.setPiece = { type: ev.type, side: side, taker: taker, t: 0, struck: false, flight: null };
    };

    // Shoot-out stage: two lines on the halfway line, the waiting keeper by the centre circle,
    // the defending keeper on the goal line.
    LiveDirector.prototype.shootoutTargets = function () {
        var so = this.shootout, out = {}, n = { home: 0, away: 0 };
        this.players.forEach(function (p) {
            if (!p.group.visible) { return; }
            var key = p.id + '_' + p.team, s = p.team === 'home' ? -1 : 1;
            if (p.role === 'GK') {
                out[key] = p.team === so.keeperTeam ? { x: HL - 0.4, z: 0 } : { x: 6 * s, z: 10 };
                return;
            }
            out[key] = { x: 1.6 * s, z: -9 + 1.8 * n[p.team]++ };
        });
        return out;
    };

    LiveDirector.prototype.shootoutEvent = function (ev, side, player) {
        if (ev.type === 'penalty_shootout_start') {
            if (this.cele) { this.endCelebration(); }
            this.shootout = { keeperTeam: side === 'home' ? 'away' : 'home' };
            this.setPiece = null;
            this.pendingSetPiece = null;
            this.bp.set(HL - 11, 0.11, 0);
            return true;
        }
        if (!this.shootout) { return false; }
        if (ev.type === 'penalty_shootout_taker') {
            var taker = player && player.team === side ? player :
                this.mates(side).filter(function (p) { return p.role !== 'GK' && p.group.visible; })[0];
            this.shootout.keeperTeam = side === 'home' ? 'away' : 'home';
            this.bp.set(HL - 11, 0.11, 0);
            this.setPiece = taker ? { type: 'penalty_awarded', side: side, taker: taker, t: 0, struck: false, flight: null, goalDir: 1, shootout: true } : null;
            return true;
        }
        if (SHOOTOUT_OUTCOME[ev.type]) {
            var sp = this.setPiece;
            if (sp && sp.shootout && !sp.struck) { this.strikeSetPiece(SHOOTOUT_OUTCOME[ev.type], ev, sp.taker); }
            return true;
        }
        return ev.type === 'penalty_shootout';
    };

    LiveDirector.prototype.strikeSetPiece = function (outcome, ev, scorer) {
        var sp = this.setPiece, d = sp.goalDir || this.dir(sp.side);
        var from = this.bp.clone();
        var goalX = d * (HL + (outcome === 'goal' ? 0.8 : 0));
        var side = Math.random() < 0.5 ? -1 : 1;
        var gk = this.mates(sp.side === 'home' ? 'away' : 'home').filter(function (p) { return p.role === 'GK' && p.group.visible; })[0];
        var z = outcome === 'goal' ? side * (2.2 + Math.random() * 1.2) :
            outcome === 'save' ? (gk ? gk.pos.z : 0) + side * (1.4 + Math.random() * 0.9) : side * (4.6 + Math.random() * 2.5);
        var to = new T.Vector3(outcome === 'miss' ? d * (HL + 3) : goalX, 0.11, z);
        if (outcome === 'miss') {
            // z is where a miss crosses the goal line, outside the posts: aiming it 3 m past the
            // line let a shot from the middle pass between the posts (#125, replayed matches)
            var toLine = d * HL - from.x;
            if (Math.abs(toLine) > 0.5) { to.z = from.z + (z - from.z) * (to.x - from.x) / toLine; }
        }
        var dist = Math.hypot(to.x - from.x, to.z - from.z);
        var dur = clamp(dist / (sp.type === 'penalty_awarded' ? 26 : 22), 0.35, 2.2);
        var apex = sp.type === 'penalty_awarded' ? 0.4 + Math.random() * 0.6 : (sp.type === 'corner' ? 3.2 : 1.6 + Math.random() * 0.8);
        sp.struck = true;
        sp.taker.targetYaw = Math.atan2(to.x - from.x, to.z - from.z);
        sp.taker.play('Kick', { full: false });
        // a short run-up, then the contact (as in the Kick clip)
        sp.flight = { from: from, to: to, dur: dur, apex: apex, t: -0.34, outcome: outcome, scorer: scorer, ev: ev };
        if (outcome === 'save' && gk) { this.liveSave(gk.team, z, Math.max(0.05, dur - 0.05), -d); }
    };

    LiveDirector.prototype.flySetPiece = function (sp, dt) {
        var fl = sp.flight;
        fl.t += dt;
        if (fl.t < 0) { return; }
        var u = Math.min(1, fl.t / fl.dur);
        var prev = this.bp.clone();
        this.bp.set(lerp(fl.from.x, fl.to.x, u), 0.11 + fl.apex * 4 * u * (1 - u), lerp(fl.from.z, fl.to.z, u));
        var moved = Math.hypot(this.bp.x - prev.x, this.bp.z - prev.z);
        if (moved > 0.001) {
            this.ball.rotateOnWorldAxis(new T.Vector3(this.bp.z - prev.z, 0, -(this.bp.x - prev.x)).normalize(), moved / 0.11);
        }
        if (u < 1) { return; }
        // arrived: the frames take the ball back from here
        this.setPiece = null;
        this.rawBall = null;
        this.ballSpeed = 0;
        if (fl.outcome === 'goal' && fl.scorer) {
            // a shoot-out kick is not a match goal: a short cheer, the next taker follows
            if (sp.shootout) { fl.scorer.play('Cheer', { full: true }); return; }
            this.openShot = null;
            this.lastShooter = fl.scorer; this.celebrate(fl.scorer.team); this.pause = 7;
        }
    };

    // Ball: the engine's position, on a player's boot when he has it, lifted when it travels
    // fast (a long pass or a shot), spinning as it rolls.
    LiveDirector.prototype.moveBall = function (f, dt) {
        var b = toWorld(f.ball_x, f.ball_y, 'home');
        var carrier = this.nearest(this.players.filter(function (p) { return p.group.visible; }), b);
        var near = carrier && Math.hypot(carrier.pos.x - b.x, carrier.pos.z - b.z) < 1.1;
        var from = this.prevBall.copy(this.bp);
        if (this.snapBall) { this.bp.set(b.x, 0.11, b.z); this.snapBall = false; this.rawBall = null; }
        // speed of the engine's ball itself (not of our smoothing toward it)
        var raw = this.rawBall;
        var speed = raw && dt > 0 ? Math.hypot(b.x - raw.x, b.z - raw.z) / dt : 0;
        this.rawBall = { x: b.x, z: b.z };
        this.ballSpeed = (this.ballSpeed || 0) + (speed - (this.ballSpeed || 0)) * Math.min(1, dt * 8);
        if (near && this.ballSpeed < 9) {
            b.x = carrier.pos.x + Math.sin(carrier.yaw) * 0.45;
            b.z = carrier.pos.z + Math.cos(carrier.yaw) * 0.45;
        }
        var k = 1 - Math.exp(-dt * 18);
        this.bp.x += (b.x - this.bp.x) * k;
        this.bp.z += (b.z - this.bp.z) * k;
        var lift = this.ballSpeed > 13 ? Math.min(2.6, (this.ballSpeed - 13) * 0.16) : 0;
        this.bp.y += (0.11 + lift - this.bp.y) * Math.min(1, dt * 5);
        // the ball leaves someone's feet: he plays it
        if (!this.ballFast && this.ballSpeed > 11) {
            var kicker = this.nearest(this.players.filter(function (p) { return p.group.visible; }), from);
            if (kicker && kicker.pos.distanceTo(from) < 3 && !kicker.busy()) {
                var d = this.dir(kicker.team);
                var toGoal = (b.x - from.x) * d > 0 && Math.abs(d * HL - from.x) < 32 && this.ballSpeed > 20;
                kicker.targetYaw = Math.atan2(b.x - from.x, b.z - from.z);
                kicker.play(toGoal ? 'Kick' : 'Pass', { full: false });
            }
        }
        this.ballFast = this.ballSpeed > 9;
        var moved = Math.hypot(this.bp.x - from.x, this.bp.z - from.z);
        if (moved > 0.001) {
            var axis = new T.Vector3(this.bp.z - from.z, 0, -(this.bp.x - from.x)).normalize();
            this.ball.rotateOnWorldAxis(axis, moved / 0.11);
        }
    };

    // A live goal stoppage is shorter than the replay's: the engine restarts play sooner.
    LiveDirector.prototype.celebrationStep = function (dt) {
        var first = this.cele.t === 0;
        R.prototype.celebrationStep.call(this, dt);
        if (first) { this.pause = 6.5; }
    };

    function sideOf(ev) {
        if (ev.attack_side === 'home' || ev.attack_side === 'away') { return ev.attack_side; }
        return ev.team_side === 'away' ? 'away' : 'home';
    }

    // Match events on top of the positions: celebration, the keeper's save, the striker's shot.
    LiveDirector.prototype.liveEvent = function (ev, byId) {
        if (!ev || !ev.type) { return; }
        var side = sideOf(ev);
        var player = ev.player_id ? byId(ev.player_id) : null;
        if (this.shootoutEvent(ev, side, player)) { return; }
        if (SET_PIECE[ev.type]) {
            // the next tick's set piece comes after the open-play shot: a free kick awarded at
            // 5.1 s cut a near miss in flight (#125, replayed match). The shot goes now if it has
            // not yet (a slow device), and the set piece waits until the ball has landed.
            if (this.openShot && !this.openShot.struck) { this.shootOpenPlay(this.openShot); }
            var cur = this.setPiece;
            if (cur && cur.type === 'open_play' && cur.flight) { this.pendingSetPiece = { ev: ev, side: side }; return; }
            this.stageSetPiece(ev, side);
            return;
        }
        var sp = this.setPiece;
        // the static staged frame arrives with setpiece_setup: the taker is whoever is at the
        // ball now (a reconnect may also start here)
        if (ev.type === 'setpiece_setup') {
            if (!sp) { this.stageSetPiece({ type: 'freekick' }, side); return; }
            // the frame shown lags the stream by DELAY_MS: pick once it is on screen
            if (!sp.struck) { sp.pickTaker = true; sp.pickAt = sp.t + DELAY_MS / 1000 + 0.25; }
            return;
        }
        var staged = sp && !sp.struck && OUTCOME[ev.type] && sp.side === side;
        if (ev.type === 'goal' || ev.type === 'penalty_goal') {
            var scorer = player && player.team === side ? player :
                this.nearest(this.mates(side).filter(function (p) { return p.role !== 'GK'; }), this.bp);
            if (ev.home_score != null && ev.away_score != null) {
                this.score.home = +ev.home_score; this.score.away = +ev.away_score;
            } else {
                this.score[side]++;
            }
            // a staged kick celebrates when the ball reaches the net
            if (staged) { this.strikeSetPiece('goal', ev, scorer || sp.taker); return; }
            // open play: celebrating now froze the scene on the build-up and the goal was never
            // seen (#125); the scorer shoots once the stream has brought him the ball
            this.queueOpenShot(ev, side, player && player.team === side ? player : null);
            return;
        }
        if (staged) { this.strikeSetPiece(OUTCOME[ev.type], ev, null); return; }
        // a save or a near miss in open play: same wait, so the dive meets the real shot (#125)
        if (OPEN_SHOT[ev.type] && this.queueOpenShot(ev, side, null)) { return; }
        if (ev.type === 'gk_save' || ev.type === 'penalty_saved' || ev.type === 'penalty_shootout_saved') {
            this.liveSave(side === 'home' ? 'away' : 'home');
            return;
        }
        if ((ev.type === 'near_miss' || ev.type === 'attack_attempt') && player && !player.busy()) {
            player.play('Kick', { full: false });
        }
    };

    LiveDirector.prototype.queueOpenShot = function (ev, side, scorer) {
        if (this.cele || this.openShot || this.shootout) { return false; }
        this.openShot = { outcome: OPEN_SHOT[ev.type], side: side, scorer: scorer, ev: ev, t: 0, restart: false, struck: false };
        return true;
    };

    // The keeper of the defending side dives toward the ball. In open play the stream has no
    // shot path, so the ball's side of the goal decides; a staged kick passes where it goes
    // (zAt) and when it arrives (delay).
    LiveDirector.prototype.liveSave = function (defTeam, zAt, delay, faceDir) {
        var gk = this.mates(defTeam).filter(function (p) { return p.role === 'GK' && p.group.visible; })[0];
        if (!gk || gk.busy()) { return; }
        var d = faceDir || this.dir(defTeam);
        var yaw = Math.atan2(d, 0);
        var z = zAt != null ? zAt : this.bp.z;
        var dz = clamp(z, -3.9, 3.9) - gk.pos.z;
        if (Math.abs(dz) < 0.75) { dz = (z >= gk.pos.z ? 1 : -1) * 1.4; }
        var sinY = -Math.sin(yaw);
        gk.vel.set(0, 0, 0);
        gk.yaw = gk.targetYaw = yaw;
        gk.yawLock = yaw;
        var rise = 0.3;
        this.gkDive = { gk: gk, t: Math.max(0.05, (delay || 0) - rise), side: Math.sign(dz / sinY) || 1, reach: Math.min(Math.max(0, Math.abs(dz) - 1.1), 2.4), height: 0.7, rise: rise };
    };

    w.GMLiveDirector = LiveDirector;
})(window);
