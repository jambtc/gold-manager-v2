/* Replay director: plays a real Gold Manager match from the beats built by GMReplayAdapter.
 * The game stores events, not player positions, so movement is synthesised: each beat says
 * which side has the ball, where the ball should go and how the action ends (goal, save,
 * miss, card, substitution). The base director supplies the football movement, the replay
 * director steers it toward each beat and forces the real outcome. */
(function (w) {
    'use strict';
    var T = w.THREE;
    var D = w.GMDirector.Director;
    var L = 105, W = 68, HL = L / 2, HW = W / 2;

    // How each beat ends in front of goal.
    var SHOT = { goal: 'goal', gk_save: 'save', attack_attempt: 'miss', near_miss: 'miss', freekick: 'save', penalty: 'goal' };
    // Stoppages: the play halts while the caption is on screen.
    var HOLD = { yellow_card: 1, red_card: 1, substitution: 1, substitution_batch_start: 1, half_time: 1, full_time: 1, half_time_analysis: 1, full_time_analysis: 1, injury: 1 };
    // The adapter leaves some framing beats at 0 s; the stage needs a moment for them.
    var MIN_DURATION = { half_time: 4, full_time: 6, second_half_start: 0.1, kickoff: 0.1 };

    function clamp(v, a, b) { return Math.max(a, Math.min(b, v)); }
    function rnd(a, b) { return a + Math.random() * (b - a); }

    function ReplayDirector(players, ball, hooks, script) {
        this.script = script;
        this.bi = -1;
        this.beatT = 1.2;
        this.hold = 0;
        this.plan = null;
        this.forced = null;
        this.minute = 0;
        this.finished = false;
        D.call(this, players, ball, hooks);
    }
    ReplayDirector.prototype = Object.create(D.prototype);
    ReplayDirector.prototype.constructor = ReplayDirector;

    // Kick-off: each side in its own half, lines kept from the real formation.
    ReplayDirector.prototype.kickoff = function (team) {
        var self = this;
        this.players.forEach(function (p) {
            var d = self.dir(p.team);
            var xn = -50 + (p.base.x * d + HL) / 72.5 * 49;
            p.setPosition(Math.min(xn, -1.2) * d, p.base.z * 0.85);
            p.vel.set(0, 0, 0);
        });
        this.bp.set(0, 0.11, 0); this.bv.set(0, 0, 0);
        var kicker = this.mates(team).filter(function (p) { return p.role === 'FW'; })
            .sort(function (a, b) { return Math.abs(a.base.z) - Math.abs(b.base.z); })[0] || this.anyMate(team);
        if (kicker) { kicker.setPosition(-this.dir(team) * 0.6, 0); }
        this.carrier = kicker; this.team = team; this.flight = null; this.pending = null;
        this.timer = rnd(0.8, 1.4);
    };

    // The block slides with the ball and keeps its line spacing; compact when defending.
    ReplayDirector.prototype.shapeTarget = function (p) {
        var d = this.dir(p.team);
        var bn = this.bp.x * d, bz = this.bp.z;
        var attacking = this.team === p.team;
        if (p.role === 'GK') {
            var gx = -HL + 1.2 + clamp((bn + HL) * 0.04, 0, 5);
            return new T.Vector3(gx * d, 0, clamp(bz * 0.12, -2.8, 2.8));
        }
        var baseN = p.base.x * d;
        var x = baseN * (attacking ? 0.75 : 0.6) + bn * (attacking ? 0.6 : 0.5) + (attacking ? 4 : -8);
        var z = p.base.z * (attacking ? 1 : 0.72) + bz * (attacking ? 0.2 : 0.4);
        z += Math.sin(this.clock * 0.35 + p.seed) * 1.6;
        var tgt = new T.Vector3(clamp(x, -HL + 4, HL - 4) * d, 0, z);
        // keep a working distance from team-mates: no clusters, no holes
        this.players.forEach(function (m) {
            if (m === p || m.team !== p.team || m.role === 'GK') { return; }
            var dx = tgt.x - m.pos.x, dz = tgt.z - m.pos.z, dd = Math.hypot(dx, dz);
            if (dd < 9 && dd > 0.01) { var push = (9 - dd) * 0.55; tgt.x += dx / dd * push; tgt.z += dz / dd * push; }
        });
        tgt.x = clamp(tgt.x, -HL + 3, HL - 3);
        tgt.z = clamp(tgt.z, -HW + 2, HW - 2);
        return tgt;
    };

    // Goal celebration in match time (no wall-clock timers): the scorer peels away toward
    // the corner flag, team-mates chase him and join in, the other side trudges back.
    ReplayDirector.prototype.celebrate = function (team) {
        var scorer = this.lastShooter && this.lastShooter.team === team ? this.lastShooter :
            (this.mates(team).filter(function (p) { return p.role === 'FW'; })[0] || this.anyMate(team));
        if (!scorer) { return; }
        var d = this.dir(team);
        this.cele = { team: team, scorer: scorer, t: 0, corner: new T.Vector3(d * (HL - 4), 0, (scorer.pos.z >= 0 ? 1 : -1) * (HW - 6)) };
    };

    ReplayDirector.prototype.celebrationStep = function (dt) {
        var c = this.cele, self = this;
        // a real goal stoppage lasts longer than the base director's: time to celebrate
        if (c.t === 0) { this.pause = Math.max(this.pause, 9); }
        c.t += dt;
        if (Math.abs(this.bp.x) > HL + 1.6) { this.bv.set(0, this.bv.y, 0); }
        this.players.forEach(function (p) {
            if (p.role === 'GK') { self.steer(p, p.pos, 0, dt); return; }
            if (p.team !== c.team) { self.steer(p, self.shapeTarget(p), 1.3, dt); return; }
            if (p === c.scorer) {
                if (c.t < 2.2) { self.steer(p, c.corner, 7.5, dt); return; }
                self.steer(p, p.pos, 0, dt);
                if (!p.oneShot) { p.play('Cheer2', { full: true, loop: true }); }
                return;
            }
            var to = c.scorer.pos, dd = p.pos.distanceTo(to);
            if (dd > 2.4) { self.steer(p, to, dd > 12 ? 8 : 5.5, dt); return; }
            self.steer(p, p.pos, 0, dt);
            if (!p.oneShot && c.t > 1.2) { p.play(Math.random() < 0.6 ? 'Cheer' : 'Cheer2', { full: true, loop: true }); }
        });
        this.ballPhysics(dt);
    };

    // What the camera follows: the scorer while he celebrates, otherwise the ball.
    ReplayDirector.prototype.focusPoint = function () {
        if (this.cele && this.cele.t > 0.9) {
            this.focus = this.focus || new T.Vector3();
            return this.focus.set(this.cele.scorer.pos.x, 0.11, this.cele.scorer.pos.z);
        }
        return this.bp;
    };

    ReplayDirector.prototype.endCelebration = function () {
        this.players.forEach(function (p) { if (p.oneShot && p.oneShot.loop) { p.oneShot.action.fadeOut(0.3); p.oneShot = null; } });
        this.cele = null;
    };

    ReplayDirector.prototype.dribbleTarget = function (p) {
        var plan = this.plan;
        if (!plan || !plan.target || p.team !== plan.team) { return D.prototype.dribbleTarget.call(this, p); }
        var dx = plan.target.x - p.pos.x, dz = plan.target.z - p.pos.z, dist = Math.hypot(dx, dz) || 1;
        var step = Math.min(8, dist);
        var weave = Math.sin(this.clock * 1.3 + p.seed) * 1.8;
        return new T.Vector3(p.pos.x + dx / dist * step - dz / dist * weave, 0, clamp(p.pos.z + dz / dist * step + dx / dist * weave, -HW + 2, HW - 2));
    };

    // Possession changes when the beat says so, not at random.
    ReplayDirector.prototype.tackleRate = function (carrier) {
        if (!this.plan) { return 0.3; }
        return carrier.team === this.plan.team ? 0.1 : 7;
    };

    ReplayDirector.prototype.shotOutcome = function (onTarget, saved) {
        if (this.forced) { var f = this.forced; this.forced = null; return f; }
        return D.prototype.shotOutcome.call(this, onTarget, saved);
    };

    ReplayDirector.prototype.shoot = function (c, kind) {
        var d = this.dir(c.team);
        var gk = this.keeperOf(c.team === 'home' ? 'away' : 'home');
        var side = Math.random() < 0.5 ? -1 : 1, z;
        if (kind === 'goal') { z = side * rnd(2.0, 3.2); }
        else if (kind === 'save') { z = clamp((gk ? gk.pos.z : 0) + side * rnd(1.4, 2.4), -3.2, 3.2); }
        else { z = side * rnd(4.4, 7.5); }
        this.forced = kind;
        if (this.hooks.event) { this.hooks.event('shot', c, { kind: kind, dist: Math.hypot(d * HL - c.pos.x, c.pos.z) }); }
        var dist = Math.hypot(d * HL - c.pos.x, c.pos.z);
        this.strike(c, new T.Vector3(d * (HL + 0.5), 0, z), { kind: 'shot', speed: clamp(dist * 0.8, 21, 33) });
    };

    ReplayDirector.prototype.chooseAction = function (c) {
        var plan = this.plan, self = this;
        if (!plan || !plan.target) { return D.prototype.chooseAction.call(this, c); }
        var mates = this.mates(c.team).filter(function (m) { return m !== c && m.role !== 'GK'; });
        if (c.team !== plan.team) {
            // the side losing the ball plays a loose pass that the other side picks off
            var thief = this.nearest(this.mates(plan.team), c.pos);
            this.strike(c, thief.pos.clone(), { kind: 'pass', receiver: thief });
            return;
        }
        var d = this.dir(c.team), t = plan.target;
        var dist = Math.hypot(t.x - c.pos.x, t.z - c.pos.z);
        var goalDist = Math.hypot(d * HL - c.pos.x, c.pos.z);
        if (plan.shot && !plan.shotDone) {
            if (goalDist < 27 && (!plan.shooter || plan.shooter === c || plan.fedShooter)) {
                plan.shotDone = true; this.shoot(c, plan.shot); return;
            }
            if (!plan.fedShooter) {
                // final ball: played into the space in front of the scorer (or the most advanced
                // attacker), who runs onto it at the edge of the box
                var sh = plan.shooter && plan.shooter.team === c.team && plan.shooter !== c ? plan.shooter :
                    mates.slice().sort(function (a, b) { return b.pos.x * d - a.pos.x * d; })[0];
                plan.fedShooter = true;
                if (sh && sh !== c) {
                    // a few metres ahead of the runner, toward goal: he meets it on the run
                    var gx = d * HL - sh.pos.x, gz = -sh.pos.z, gl = Math.hypot(gx, gz) || 1;
                    var lead = new T.Vector3(sh.pos.x + gx / gl * 6, 0, sh.pos.z + gz / gl * 6);
                    var far = c.pos.distanceTo(lead);
                    this.strike(c, lead, { kind: 'pass', lofted: far > 30, speed: far > 30 ? clamp(far * 0.6, 18, 26) : clamp(far * 0.9, 12, 24), receiver: sh });
                    return;
                }
            }
            this.timer = 0.4;
            return;
        }
        // carry the ball toward the beat: long ball when far, short passes around it when close
        var best = mates.map(function (m) {
            var md = Math.hypot(t.x - m.pos.x, t.z - m.pos.z), dd = c.pos.distanceTo(m.pos);
            return { m: m, s: md + Math.abs(dd - 16) * 0.35 + rnd(-3, 3), dd: dd, md: md };
        }).sort(function (a, b) { return a.s - b.s; })[0];
        if (dist > 20 && best && best.md < dist - 6) {
            this.strike(c, best.m.pos.clone().add(best.m.vel.clone().multiplyScalar(0.8)), { kind: 'pass', lofted: best.dd > 28, receiver: best.m });
            return;
        }
        if (dist > 7 && Math.random() < 0.55) { this.timer = rnd(0.5, 1.1); return; }
        var near = mates.filter(function (m) { var dd = c.pos.distanceTo(m.pos); return dd > 7 && dd < 24; })
            .sort(function () { return Math.random() - 0.5; })[0] || best.m;
        this.strike(c, near.pos.clone().add(near.vel.clone().multiplyScalar(0.8)), { kind: 'pass', receiver: near });
        void self;
    };

    // A forced save stops the ball at the keeper: parried back into play, picked up by whoever is nearest.
    ReplayDirector.prototype.resolveFlight = function (dt) {
        var f = this.flight;
        if (f && f.kind === 'shot' && f.t > 3.2) {
            // a shot that dies before the line: the keeper gathers it
            // (a teammate stands in when the side plays without a keeper, #147)
            var defTeam = f.shooter === 'home' ? 'away' : 'home';
            var keeper = this.keeperOf(defTeam) || this.anyMate(defTeam);
            this.forced = null;
            this.flight = null;
            this.hooks.event && this.hooks.event('miss');
            if (!keeper) { this.kickoff(defTeam); return; }
            this.bp.set(keeper.pos.x, 0.11, keeper.pos.z); this.bv.set(0, 0, 0);
            this.carrier = keeper; this.team = keeper.team; this.timer = rnd(1.2, 2);
            return;
        }
        if (f && f.kind === 'shot' && this.forced === 'save') {
            var d = f.shooter === 'home' ? 1 : -1;
            if (this.bp.x * d > HL - 1.6) {
                this.forced = null;
                this.hooks.event && this.hooks.event('save', f.keeper);
                this.bp.x = d * (HL - 1.6);
                this.bv.set(-d * rnd(4, 8), rnd(1.5, 3.5), rnd(-5, 5));
                this.flight = { receiver: null, kind: 'pass', t: 0, eta: 0.9, target: new T.Vector3(this.bp.x - d * 6, 0, this.bp.z), shooter: f.shooter, lofted: true };
                return;
            }
        }
        D.prototype.resolveFlight.call(this, dt);
    };

    ReplayDirector.prototype.findPlayer = function (team, id, number) {
        return this.players.filter(function (p) { return p.id === id; })[0] ||
            this.players.filter(function (p) { return p.team === team && number != null && p.number === number; })[0] || null;
    };

    ReplayDirector.prototype.beatTarget = function (b, team) {
        var d = this.dir(team);
        if (!b.ball) { return null; }
        var x = b.ball.x, z = b.ball.z;
        if (SHOT[b.type]) {
            // the event marks the goal; the move builds up to the edge of the box
            x = d * (HL - 18); z = z * 0.45;
        }
        return new T.Vector3(clamp(x, -HL + 3, HL - 3), 0, clamp(z, -HW + 4, HW - 4));
    };

    function stageDuration(b) { return Math.max(b.duration || 0, MIN_DURATION[b.type] || 0); }

    // The scoreboard always ends up on the real result, even if the shot went astray.
    ReplayDirector.prototype.settleBeat = function () {
        var plan = this.plan;
        if (plan && plan.type === 'goal' && this.score[plan.team] < plan.expect) {
            this.score[plan.team] = plan.expect;
            this.kickoff(plan.team === 'home' ? 'away' : 'home');
        }
    };

    // Scripted mode: the director walks the whole match on its own clock.
    ReplayDirector.prototype.nextBeat = function () {
        this.settleBeat();
        var beats = this.script.beats, b = null;
        while (++this.bi < beats.length) {
            var cand = beats[this.bi];
            var dur = stageDuration(cand);
            if (dur > 0) { b = cand; b.stageDuration = dur; break; }
        }
        if (!b) { this.finished = true; this.plan = null; this.hooks.event && this.hooks.event('end'); return; }
        this.startBeat(b);
    };

    // Pushed mode: the page's replay clock hands over each event as it happens. A beat that
    // only moves play along is replaced at once; an attack in progress (shot not yet struck or
    // still in flight, goal celebration) finishes first and the next beat waits its turn.
    ReplayDirector.prototype.push = function (b) {
        var dur = stageDuration(b);
        if (dur <= 0 || this.finished) { return; }
        b.stageDuration = dur;
        this.pushed = true;
        this.started = true;
        this.queue = this.queue || [];
        this.queue.push(b);
        if (!this.isBusy() && this.hold <= 0) { this.settleBeat(); this.startBeat(this.queue.shift()); }
    };

    // True while the scene is playing out an attack the page should not talk over.
    ReplayDirector.prototype.isBusy = function () {
        var p = this.plan;
        var shotLive = (this.flight && this.flight.kind === 'shot') || (this.pending && this.pending.opts.kind === 'shot');
        return !!(this.pause > 0 || shotLive || (p && p.shot && !p.shotDone && this.beatT > -4));
    };

    ReplayDirector.prototype.startBeat = function (b) {
        this.beatT = b.stageDuration;
        this.currentBeat = b;
        this.minute = b.minute + (b.added || 0);
        var team = b.team || this.team;
        this.hooks.event && this.hooks.event('beat', b);
        if (b.type === 'kickoff' || b.type === 'second_half_start') {
            this.plan = null; this.hold = 0;
            this.kickoff(team);
            return;
        }
        if (HOLD[b.type]) {
            this.plan = null;
            this.hold = b.stageDuration;
            if (b.type === 'substitution') { this.substitute(b); }
            if (b.type === 'full_time') { this.endAfterHold = true; }
            return;
        }
        this.plan = { type: b.type, team: team, target: this.beatTarget(b, team), shot: SHOT[b.type] || null };
        if (b.type === 'goal') {
            this.plan.shooter = this.findPlayer(team, b.playerId, b.playerNumber);
            this.plan.expect = this.score[team] + 1;
        }
        if (b.type === 'freekick' && this.plan.target) {
            // dead ball: the taker stands over it, the rest set up, then the delivery
            var taker = this.nearest(this.mates(team).filter(function (p) { return p.role !== 'GK'; }), this.plan.target);
            var spot = new T.Vector3(b.ball ? b.ball.x : this.plan.target.x, 0, b.ball ? b.ball.z : this.plan.target.z);
            taker.setPosition(spot.x - this.dir(team) * 0.6, spot.z);
            this.flight = null; this.pending = null;
            this.bp.set(spot.x, 0.11, spot.z); this.bv.set(0, 0, 0);
            this.carrier = taker; this.team = team; this.timer = 1.6;
            this.hold = 1.2;
        }
        if (this.plan.shot && this.carrier && this.carrier.team !== team && !this.flight) {
            // the attacking side wins the ball straight away: the beat is about the attack
            var winner = this.nearest(this.mates(team).filter(function (p) { return p.role !== 'GK'; }), this.bp);
            winner.play('Slide_Start', { full: true, hold: 0.2 });
            this.carrier = winner; this.team = team; this.timer = 0.5;
        }
        if (this.carrier && this.carrier.team === team) { this.timer = Math.min(this.timer, 0.6); }
    };

    // The substitute takes over the body of the player going off: the event names him by id
    // (sub_out_id); older exports only name him in the commentary.
    ReplayDirector.prototype.substitute = function (b) {
        if (!b.subIn) { return; }
        var text = b.text || '';
        var off = (b.subOutId ? this.players.filter(function (p) { return Number(p.id) === Number(b.subOutId); })[0] : null) ||
            this.players.filter(function (p) {
                return p.team === b.team && p.name && p.name !== b.subIn.name && text.indexOf(p.name) >= 0;
            })[0];
        if (!off) { return; }
        off.id = b.subIn.player_id;
        off.name = b.subIn.name;
        if (off.setNumber && b.subIn.number) { off.setNumber(b.subIn.number); }
    };

    ReplayDirector.prototype.update = function (dt) {
        var self = this;
        this.clock += dt;
        if (this.finished) {
            this.players.forEach(function (p) { self.steer(p, p.pos, 0, dt); });
            this.ballPhysics(dt);
            return;
        }
        if (this.pause > 0 && this.cele) {
            this.pause -= dt;
            this.celebrationStep(dt);
            if (this.pause <= 0) { this.endCelebration(); this.kickoff(this.restartTeam); }
            return;
        }
        // pushed mode: the page is ahead, so a stoppage caption or a beat that only moves play
        // along gives way to the next event (the page shows the text itself)
        if (this.pushed && this.queue && this.queue.length && !this.isBusy()) {
            if (this.hold > 0.5) { this.hold = 0.5; }
            if (this.hold <= 0) { this.settleBeat(); this.startBeat(this.queue.shift()); }
        }
        if (this.pause <= 0) {
            this.beatT -= dt;
            var p0 = this.plan;
            // an attacking beat may run a little long so the move ends with its shot, and a
            // shot already struck is always seen to the end
            var shotLive = (this.flight && this.flight.kind === 'shot') || (this.pending && this.pending.opts.kind === 'shot');
            var waiting = p0 && p0.shot && !p0.shotDone && this.beatT > -4;
            if (this.beatT <= 0 && this.hold <= 0 && !shotLive && !waiting) {
                if (!this.pushed) { this.nextBeat(); }
                else if (this.queue && this.queue.length) { this.settleBeat(); this.startBeat(this.queue.shift()); }
            }
        }
        if (this.hold > 0) {
            this.hold -= dt;
            // stoppage: everyone eases back toward shape at walking pace, the ball stays put
            this.players.forEach(function (p) {
                if (p === self.carrier) { self.steer(p, p.pos, 0, dt); return; }
                self.steer(p, self.shapeTarget(p), 1.4, dt);
            });
            if (this.carrier) { this.bv.set(0, 0, 0); }
            this.ballPhysics(dt);
            if (this.hold <= 0 && this.endAfterHold) { this.finished = true; this.hooks.event && this.hooks.event('end'); }
            return;
        }
        var before = this.carrier;
        D.prototype.update.call(this, dt);
        var plan = this.plan, c = this.carrier;
        if (plan && plan.shot && !plan.shotDone && c && c.team === plan.team) {
            // a receiver in an attacking beat does not dwell on the ball
            if (c !== before) { this.timer = Math.min(this.timer, 0.35); }
            // deadline: the shot comes before the beat runs out
            var goalDist = Math.hypot(this.dir(c.team) * HL - c.pos.x, c.pos.z);
            var left = this.currentBeat ? this.beatT / this.currentBeat.stageDuration : 0;
            if (!this.pending && !this.flight) {
                if (left < 0.6 && !plan.fedShooter && goalDist >= 27) { this.chooseAction(c); }
                // shoot from a believable range; only a move that ran well over time shoots from distance
                else if ((left < 0.45 && goalDist < 30) || (this.beatT < -2.5 && goalDist < 45)) { plan.shotDone = true; this.shoot(c, plan.shot); }
            }
        }
    };

    w.GMReplayDirector = ReplayDirector;
})(window);
