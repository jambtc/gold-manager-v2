(function () {
    'use strict';

    var cfg = window.GM_REPLAY_CONFIG || {};
    var qs = new URLSearchParams(window.location.search || '');
    var fixtureId = String(cfg.fixtureId || qs.get('id') || '');
    var EVENTS = Array.isArray(cfg.events) ? cfg.events : [];
    var FORMATIONS_URL = (typeof cfg.formationsUrl === 'string')
        ? cfg.formationsUrl
        : (fixtureId ? ('/fixture/formations?fixtureId=' + encodeURIComponent(fixtureId)) : '');
    var VIEWER_SIDE = cfg.viewerSide || null;
    var I18N = cfg.labels || {};
    var EVENT_LABELS = cfg.eventLabels || {};
    var EVENT_UI = window.GMFixtureEventUi || null;
    var GOAL_CHANTS = Array.isArray(cfg.goalChants) ? cfg.goalChants : [];
    // Drawn icons (Bootstrap Icons, card marks from site.css), never emoji.
    var ICON_CLASSES = {
        goal: 'bi-record-circle-fill gm-ev-goal', gk_save: 'bi-shield-check', near_miss: 'bi-wind',
        substitution: 'bi-arrow-left-right gm-ev-sub', tactic_change: 'bi-clipboard',
        half_time: 'bi-pause-circle', half_time_analysis: 'bi-bar-chart', full_time: 'bi-flag-fill',
        full_time_analysis: 'bi-clipboard-data', kickoff: 'bi-play-circle', second_half_start: 'bi-play-circle',
        goal_restart: 'bi-play-circle', pre_match: 'bi-info-circle',
        extra_time_interval: 'bi-hourglass-split', extra_time_start: 'bi-stopwatch', extra_time_half_time: 'bi-pause-circle',
        extra_time_second_half_start: 'bi-play-circle', penalty_shootout_wait: 'bi-hourglass-split',
        penalty_shootout_start: 'bi-bullseye', penalty_shootout_taker: 'bi-person', penalty_shootout_goal: 'bi-check-circle',
        penalty_shootout_saved: 'bi-shield-check', penalty_shootout_miss: 'bi-x-circle', penalty_shootout: 'bi-bullseye',
        midfield_duel: 'bi-arrow-left-right', attack_attempt: 'bi-lightning', corner: 'bi-flag',
        freekick: 'bi-bullseye', penalty_awarded: 'bi-exclamation-triangle', penalty_miss: 'bi-x-circle'
    };
    function eventIconHtml(type) {
        if (type === 'yellow_card' || type === 'red_card') {
            return '<span class="gm-ev-card gm-ev-card-' + (type === 'red_card' ? 'red' : 'yellow') + '" aria-hidden="true"></span>';
        }
        return '<i class="bi ' + (ICON_CLASSES[type] || 'bi-dot') + ' gm-ev-icon" aria-hidden="true"></i>';
    }
    function replayView() { return window.GMReplayView || null; }
    var SHOW_TYPES = new Set([
        'pre_match',
        'goal_restart',
        'goal', 'gk_save', 'near_miss', 'substitution', 'tactic_change',
        'half_time', 'half_time_analysis', 'full_time', 'full_time_analysis', 'kickoff', 'second_half_start',
        'extra_time_interval', 'extra_time_start', 'extra_time_half_time', 'extra_time_second_half_start', 'penalty_shootout_wait',
        'penalty_shootout_start', 'penalty_shootout_taker', 'penalty_shootout_goal', 'penalty_shootout_saved', 'penalty_shootout_miss', 'penalty_shootout',
        'yellow_card', 'red_card',
        'midfield_duel', 'attack_attempt', 'corner', 'freekick', 'penalty_awarded', 'penalty_miss'
    ]);
    var phaseLabels = {
        first_half: I18N.phaseFirstHalf, half_time: I18N.phaseHalfTime,
        second_half: I18N.phaseSecondHalf, extra_time_wait: I18N.phaseExtraTime,
        extra_time: I18N.phaseExtraTime, extra_time_half_time: I18N.phaseExtraTime,
        extra_time_second: I18N.phaseExtraTime, shootout_wait: I18N.phaseExtraTime,
        shootout: I18N.phaseShootout,
        finished: I18N.phaseFinished
    };

    var speedMs = 1500;
    var timer = null;
    var currentMin = 0;
    var evIdx = 0;
    var paused = false;
    var homeGoals = 0;
    var awayGoals = 0;
    var saves = 0;
    var nearMiss = 0;
    // Bumped by resetReplay so a goal celebration still on screen cannot restart the clock afterwards.
    var replayRun = 0;

    var clock = window.GMMatchClock;
    var timeline = clock ? clock.timeline(EVENTS) : { at: function (ev) { return Number(ev.minute); }, display: function (tick) { return { minute: tick, added: 0 }; } };
    EVENTS.forEach(function (event) { event._clockTick = timeline.at(event); });
    var maxMinute = Math.max(90, EVENTS.reduce(function (maximum, event) { return Math.max(maximum, event._clockTick); }, 0));
    function clockText(minute, added) { return clock ? clock.format(minute, added) : String(minute); }

    function el(id) { return document.getElementById(id); }
    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }
    function phaseTargetEl() { return el('phase-badge') || el('match-phase'); }
    function setPhaseBadgeHtml(html) {
        var target = phaseTargetEl();
        if (target) { target.innerHTML = html; }
    }
    // SIP-0304 §3: the Play button's accessible name says which action it performs next.
    function setPlayLabel(key) {
        var btn = el('btn-play');
        var span = btn && btn.querySelector('span');
        if (span) { span.textContent = I18N[key] || (key === 'resume' ? 'Resume' : 'Start'); }
    }

    if (window.GMFixtureFormationUi && typeof window.GMFixtureFormationUi.init === 'function') {
        window.GMFixtureFormationUi.init({
            formationsUrl: FORMATIONS_URL,
            withTabSwitcher: false,
            autoLoad: true,
            viewerSide: VIEWER_SIDE
        });
    }

    function setPhase(phase) {
        var label = phaseLabels[phase] || String(phase || '').replace(/_/g, '').toUpperCase();
        var color = phase === 'finished' ? '#6b7280' : (phase === 'half_time' ? '#f59e0b' : '#10b981');
        setPhaseBadgeHtml(
            '<span class="badge-gm px-3 py-1" style="background:' + color + '22;color:' + color +
            ';border:1px solid ' + color + '44;font-size:.72rem;letter-spacing:.06em">' + label + '</span>'
        );
    }

    function triggerReplayGoalCelebration(goalEvent) {
        var wasPlaying = (timer !== null);
        var celebrationRun = replayRun;
        if (wasPlaying) {
            clearInterval(timer);
            timer = null;
            if (el('btn-play')) { el('btn-play').disabled = true; }
            if (el('btn-pause')) { el('btn-pause').disabled = true; }
        }

        var flash = document.createElement('div');
        flash.className = 'goal-flash-overlay';
        document.body.appendChild(flash);
        setTimeout(function () { flash.remove(); }, 1200);

        var banner = document.createElement('div');
        banner.className = 'goal-banner';
        var goalTitle = I18N.goalTitle || EVENT_LABELS.goal || '⚽';
        var goalSubtitle = I18N.goalSubtitle || (goalEvent && goalEvent.detail) || '';
        banner.innerHTML = '<h1 style="color:#f59e0b;font-weight:900;margin:0;font-size:3rem;letter-spacing:0.1em;text-shadow:0 0 10px rgba(0,0,0,0.5)">' + escapeHtml(goalTitle) + '</h1>' +
            (goalSubtitle ? '<p style="margin:0.5rem 0 0 0;font-size:1.2rem;text-transform:uppercase;letter-spacing:0.05em;color:#fff">' + escapeHtml(goalSubtitle) + '</p>' : '');
        document.body.appendChild(banner);

        var duration = 4000;
        var end = Date.now() + duration;
        (function frame() {
            if (typeof confetti === 'function') {
                confetti({ particleCount: 4, angle: 60, spread: 55, origin: { x: 0, y: 0.8 } });
                confetti({ particleCount: 4, angle: 120, spread: 55, origin: { x: 1, y: 0.8 } });
            }
            if (Date.now() < end) {
                requestAnimationFrame(frame);
            }
        }());

        var chants = GOAL_CHANTS;
        var chantInterval = null;
        if (chants.length) {
            chantInterval = setInterval(function () {
                var chant = chants[Math.floor(Math.random() * chants.length)];
                var bubble = document.createElement('div');
                bubble.className = 'chant-bubble';
                bubble.textContent = chant;
                bubble.style.left = (20 + Math.random() * 60) + 'vw';
                bubble.style.top = (30 + Math.random() * 40) + 'vh';
                bubble.style.fontSize = (1.5 + Math.random() * 2) + 'rem';
                document.body.appendChild(bubble);
                setTimeout(function () { bubble.remove(); }, 2000);
            }, 300);
        }

        setTimeout(function () {
            if (chantInterval !== null) { clearInterval(chantInterval); }
            banner.remove();
            if (celebrationRun !== replayRun) { return; }
            if (window.GMCombiPitch && currentMin === goalEvent._clockTick) {
                window.GMCombiPitch.moveBall(50, '', '');
            }
            if (wasPlaying && !paused && currentMin < Math.max(90, maxMinute)) {
                timer = setInterval(tick, speedMs);
                if (el('btn-play')) { el('btn-play').disabled = true; }
                if (el('btn-pause')) { el('btn-pause').disabled = false; }
            } else if (!wasPlaying && !paused && currentMin < Math.max(90, maxMinute)) {
                if (el('btn-play')) { el('btn-play').disabled = false; }
                if (el('btn-pause')) { el('btn-pause').disabled = true; }
            }
        }, 4000);
    }

    // silent: a seek replays the events up to the cursor without celebrations or animations.
    function appendEvent(ev, silent) {
        if (ev.type === 'second_half_start') {
            if (el('match-clock')) { el('match-clock').textContent = "45'"; }
            if (el('match-minute')) { el('match-minute').textContent = '45'; }
            if (el('stat-minute')) { el('stat-minute').textContent = "45'"; }
        }
        var noMsg = el('no-events-msg');
        if (noMsg) { noMsg.remove(); }
        var log = el('event-log');
        if (!log) { return; }
        var item = document.createElement('div');
        item.className = 'event-item';
        item.style.animation = 'fadeIn .3s ease';

        var icon = (EVENT_UI && EVENT_UI.talentIconHtml(ev.type, ev.talent)) || eventIconHtml(ev.type);
        var detail = '';
        var suspenseText = String(ev.suspense_text || '').trim();
        var finalText = String(ev.detail || '').trim();
        if (suspenseText && suspenseText !== finalText) {
            detail += '<span class="event-suspense text-white-50 d-block mt-1 italic-desc" style="font-style:italic;font-size:.88rem;color:#d1d5db !important;">' +
                escapeHtml(suspenseText) + '</span>';
        }
        if (ev.detail) {
            if (ev.detail.length > 20) {
                detail += '<span class="event-description text-white-50 d-block mt-1 italic-desc" style="font-style:italic;font-size:.88rem;color:#a1a1aa !important;">"' + escapeHtml(ev.detail) + '"</span>';
            } else {
                detail += ' <span class="event-description" style="color:var(--text-secondary);font-size:.78rem">' + escapeHtml(ev.detail) + '</span>';
            }
        }

        var takerText = EVENT_UI && EVENT_UI.restartTakerText(ev);
        if (takerText) {
            detail += '<span class="restart-taker small text-white d-block mt-1">' +
                escapeHtml(takerText) + '</span>';
        }
        item.innerHTML =
            '<div class="event-time">' + (ev.type === 'second_half_start' ? '45' : clockText(ev.minute, ev.added_minute)) + '\'</div>' +
            '<div class="report-event-icon">' + icon + '</div>' +
            '<div style="flex:1"><span class="fw-bold text-white small" style="text-transform:uppercase;letter-spacing:.04em;color:var(--gold) !important">' +
            (EVENT_LABELS[ev.type] || String(ev.type || '').replace(/_/g, ' ')) + '</span>' + detail + '</div>';
        log.insertBefore(item, log.firstChild);

        if (ev.type === 'goal') {
            if (ev.team_side === 'home') { homeGoals++; } else { awayGoals++; }
            if (el('home-score')) { el('home-score').textContent = homeGoals; }
            if (el('away-score')) { el('away-score').textContent = awayGoals; }
            if (el('stat-home-goals')) { el('stat-home-goals').textContent = homeGoals; }
            if (el('stat-away-goals')) { el('stat-away-goals').textContent = awayGoals; }
            if (silent) { return finishPhase(ev); }
            if (el('home-score') && el('home-score').parentElement && el('home-score').parentElement.parentElement) {
                el('home-score').parentElement.parentElement.style.textShadow = '0 0 20px var(--gold)';
                setTimeout(function () {
                    if (el('home-score') && el('home-score').parentElement && el('home-score').parentElement.parentElement) {
                        el('home-score').parentElement.parentElement.style.textShadow = '';
                    }
                }, 800);
            }
            triggerReplayGoalCelebration(ev);
        }
        if (ev.type === 'gk_save') {
            saves++;
            if (el('stat-saves')) { el('stat-saves').textContent = saves; }
        }
        if (ev.type === 'near_miss') {
            nearMiss++;
            if (el('stat-near')) { el('stat-near').textContent = nearMiss; }
        }
        finishPhase(ev);
    }

    function finishPhase(ev) {
        if (ev.type === 'half_time') { setPhase('half_time'); }
        if (ev.type === 'second_half_start') { setPhase('second_half'); }
        if (ev.type === 'extra_time_start') { setPhase('extra_time'); }
        if (ev.type === 'extra_time_interval' || ev.type === 'extra_time_half_time' || ev.type === 'penalty_shootout_wait') { setPhase('extra_time'); }
        if (ev.type === 'extra_time_second_half_start') { setPhase('extra_time_second'); }
        if (ev.type === 'full_time') {
            setPhase('finished');
            stopReplay();
        }
    }

    // Fallback ball depth per event type, mirroring the worker's ballDepthForBranch (SIP-0265) —
    // only used for events with no persisted ball_position (SIP-0270, pre-step-1/2 history, or
    // event types the engines never attach spatial data to).
    var BALL_DEPTH = {
        goal_restart: 0.5,
        goal: 1.0, penalty_awarded: 0.97, penalty_miss: 0.97,
        corner: 0.9, freekick: 0.9, gk_save: 0.88, near_miss: 0.85,
        attack_attempt: 0.74, midfield_duel: 0.62, possession_control: 0.58,
        kickoff: 0.5, second_half_start: 0.5
    };
    // SIP-0270 step 3 lane precedence: 1) persisted attack_lane, only when paired with a valid
    // attack_side (an orphaned lane without a side isn't trustworthy); 2) legacy PHP detail.side
    // (L/C/R, lowercased); 3) neutral centre — never Math.random(): a missing lane stays
    // deterministic across resets/re-plays instead of reshuffling itself each time.
    function replayAttackLane(ev) {
        if ((ev.attack_lane === 'l' || ev.attack_lane === 'c' || ev.attack_lane === 'r')
            && (ev.attack_side === 'home' || ev.attack_side === 'away')) {
            return ev.attack_lane;
        }
        var legacy = ev.side ? String(ev.side).toLowerCase() : '';
        if (legacy === 'l' || legacy === 'c' || legacy === 'r') {
            return legacy;
        }
        return 'c';
    }
    function moveReplayBall(ev) {
        if (!ev || !window.GMCombiPitch) { return; }
        var side = (ev.attack_side === 'home' || ev.attack_side === 'away')
            ? ev.attack_side
            : (ev.team_side === 'away' ? 'away' : 'home');
        // Persisted ball_position wins when present (SIP-0270 steps 1-2); otherwise fall back to
        // the per-type depth table, same as before that data existed.
        var bp = parseFloat(ev.ball_position);
        if (ev.ball_position == null || isNaN(bp)) {
            var depth = BALL_DEPTH[ev.type];
            if (depth == null) { return; } // non-ball event: leave the ball where it is
            bp = side === 'away' ? 100 - depth * 100 : depth * 100;
        }
        bp = bp < 0 ? 0 : (bp > 100 ? 100 : bp);
        window.GMCombiPitch.moveBall(bp, replayAttackLane(ev), side, null, ev);
    }

    function endTick() { return Math.max(90, maxMinute); }

    function showClock() {
        var displayClock = timeline.display(currentMin);
        var text = clockText(displayClock.minute, displayClock.added);
        if (el('match-clock')) { el('match-clock').textContent = text + '\''; }
        if (el('match-minute')) { el('match-minute').textContent = text; }
        if (el('stat-minute')) { el('stat-minute').textContent = text + '\''; }
        if (el('match-progress-bar')) {
            el('match-progress-bar').style.width = Math.min(100, (currentMin / endTick() * 100)) + '%';
        }
        if (replayView() && replayView().onTick) { replayView().onTick(currentMin, endTick(), text + '\''); }
    }

    function tick() {
        if (window.GMPitch3D && window.GMPitch3D.isPresentationBusy && window.GMPitch3D.isPresentationBusy()) { return; }
        currentMin++;
        showClock();
        while (evIdx < EVENTS.length && EVENTS[evIdx]._clockTick <= currentMin) {
            // Timeline marker and lineup marks, before the substitution changes who is on the pitch.
            if (replayView()) { replayView().onEvent(EVENTS[evIdx], EVENTS[evIdx]._clockTick / Math.max(90, maxMinute) * 100); }
            if (window.GMPitch3D) { window.GMPitch3D.onEvent(EVENTS[evIdx]); }
            if (EVENTS[evIdx].type === 'substitution_batch_start' || EVENTS[evIdx].type === 'substitution_cancelled') { evIdx++; continue; }
            moveReplayBall(EVENTS[evIdx]);
            // Authoritative lineup changes now; the 3D viewer defers rendering until entry completes.
            if (EVENTS[evIdx].type === 'substitution' && window.GMCombiPitch && EVENTS[evIdx].sub_in) {
                window.GMCombiPitch.applySubstitution(EVENTS[evIdx].team_side, EVENTS[evIdx].sub_out_id, EVENTS[evIdx].sub_in);
            }
            if (SHOW_TYPES.has(EVENTS[evIdx].type) || (EVENT_UI && EVENT_UI.isTalentEvent(EVENTS[evIdx].type))) {
                appendEvent(EVENTS[evIdx]);
            }
            evIdx++;
        }
        if (currentMin >= Math.max(90, maxMinute)) {
            stopReplay();
        }
    }

    window.startReplay = function () {
        if (window.GMPitch3D) { window.GMPitch3D.setPlaybackPaused(false); }
        if (timer) { return; }
        if (currentMin === 0) { setPhase('first_half'); }
        paused = false;
        if (el('btn-play')) { el('btn-play').disabled = true; }
        if (el('btn-pause')) { el('btn-pause').disabled = false; }
        timer = setInterval(tick, speedMs);
    };

    window.pauseReplay = function () {
        if (window.GMPitch3D) { window.GMPitch3D.setPlaybackPaused(true); }
        clearInterval(timer);
        timer = null;
        if (el('btn-play')) { el('btn-play').disabled = false; }
        if (el('btn-pause')) { el('btn-pause').disabled = true; }
        setPlayLabel('resume');
    };

    // Elements marked data-replay-reveal (final result, scorer list) stay hidden until the replay ends.
    function setResultRevealed(revealed) {
        document.querySelectorAll('[data-replay-reveal]').forEach(function (node) {
            node.hidden = !revealed;
        });
    }

    // SIP-0304 §3: jump to a minute. Back to kick-off, then the events up to the cursor are applied
    // in silence (score, stats, phase, substitutions, cards, markers) and the ball goes to the last
    // known spot. The replay stays paused there; no goal celebration or 3D sequence is replayed.
    window.seekReplay = function (target) {
        var to = Math.max(0, Math.min(endTick(), Math.round(Number(target) || 0)));
        window.resetReplay({ keepFormations: true });
        if (to === 0) { return; }
        setPhase('first_half');
        var lastBall = null;
        while (evIdx < EVENTS.length && EVENTS[evIdx]._clockTick <= to) {
            var ev = EVENTS[evIdx];
            evIdx++;
            if (replayView()) { replayView().onEvent(ev, ev._clockTick / endTick() * 100); }
            if (ev.type === 'substitution_batch_start' || ev.type === 'substitution_cancelled') { continue; }
            if (ev.ball_position != null || BALL_DEPTH[ev.type] != null) { lastBall = ev; }
            if (ev.type === 'substitution' && window.GMCombiPitch && ev.sub_in) {
                window.GMCombiPitch.applySubstitution(ev.team_side, ev.sub_out_id, ev.sub_in);
            }
            if (SHOW_TYPES.has(ev.type) || (EVENT_UI && EVENT_UI.isTalentEvent(ev.type))) {
                appendEvent(ev, true);
            }
        }
        currentMin = to;
        showClock();
        if (lastBall) { moveReplayBall(lastBall); }
        if (currentMin >= endTick()) {
            stopReplay();
            return;
        }
        if (window.GMPitch3D && window.GMPitch3D.setPlaybackPaused) { window.GMPitch3D.setPlaybackPaused(true); }
        paused = true;
        setPlayLabel('resume');
    };

    window.resetReplay = function (options) {
        var keepFormations = !!(options && options.keepFormations);
        clearInterval(timer);
        timer = null;
        replayRun++;
        setResultRevealed(false);
        currentMin = 0;
        evIdx = 0;
        homeGoals = 0;
        awayGoals = 0;
        saves = 0;
        nearMiss = 0;
        if (el('home-score')) { el('home-score').textContent = '0'; }
        if (el('away-score')) { el('away-score').textContent = '0'; }
        if (el('match-clock')) { el('match-clock').textContent = '0\''; }
        if (el('match-minute')) { el('match-minute').textContent = '0'; }
        if (el('stat-minute')) { el('stat-minute').textContent = '—'; }
        if (el('stat-home-goals')) { el('stat-home-goals').textContent = '0'; }
        if (el('stat-away-goals')) { el('stat-away-goals').textContent = '0'; }
        if (el('stat-saves')) { el('stat-saves').textContent = '0'; }
        if (el('stat-near')) { el('stat-near').textContent = '0'; }
        if (el('match-progress-bar')) { el('match-progress-bar').style.width = '0%'; }
        if (window.GMCombiPitch) { window.GMCombiPitch.reset(); }
        // Undo any substitution swap applied during the previous playthrough — back to the kickoff XI.
        if (!keepFormations && window._reloadFormationsNow) { window._reloadFormationsNow(); }
        if (el('event-log')) {
            el('event-log').innerHTML = '<div id="no-events-msg" class="gm-replay-empty">' +
                '<i class="bi bi-play-circle" aria-hidden="true"></i>' + escapeHtml(I18N.startReplayPrompt || '') + '</div>';
        }
        if (replayView()) {
            replayView().reset();
            if (replayView().onTick) { replayView().onTick(0, endTick(), '0\''); }
        }
        if (el('btn-play')) { el('btn-play').disabled = false; }
        if (el('btn-pause')) { el('btn-pause').disabled = true; }
        setPlayLabel('start');
        setPhaseBadgeHtml('<span class="badge-gm px-3 py-1" style="background:rgba(245,158,11,.15);color:var(--gold);border:1px solid rgba(245,158,11,.3);font-size:.72rem;letter-spacing:.06em">' + escapeHtml(I18N.ready || '') + '</span>');
    };

    function stopReplay() {
        clearInterval(timer);
        timer = null;
        if (el('btn-play')) { el('btn-play').disabled = true; }
        if (el('btn-pause')) { el('btn-pause').disabled = true; }
        setResultRevealed(true);
        setPlayLabel('start');
    }

    window.setSpeed = function (ms, btn) {
        speedMs = ms;
        document.querySelectorAll('.speed-btn').forEach(function (button) {
            button.className = button.className.replace('btn-gold', 'btn-outline-secondary');
        });
        if (btn) {
            btn.className = btn.className.replace('btn-outline-secondary', 'btn-gold');
        }
        if (timer) {
            clearInterval(timer);
            timer = setInterval(tick, speedMs);
        }
    };

    function bindReplayUiActions() {
        var btnPlay = el('btn-play');
        var btnPause = el('btn-pause');
        var btnReset = el('btn-reset');
        if (btnPlay) {
            btnPlay.addEventListener('click', function () { window.startReplay(); });
        }
        if (btnPause) {
            btnPause.addEventListener('click', function () { window.pauseReplay(); });
        }
        if (btnReset) {
            btnReset.addEventListener('click', function () { window.resetReplay(); });
        }

        document.querySelectorAll('.speed-btn[data-speed-ms]').forEach(function (button) {
            button.addEventListener('click', function () {
                var ms = parseInt(button.getAttribute('data-speed-ms') || '1000', 10);
                window.setSpeed(ms, button);
            });
        });
    }

    bindReplayUiActions();
    // Length of the replay in clock ticks, for the timeline cursor (bundles/fixture/replay-view.js).
    window.GMReplayEnd = endTick();

    if (cfg.autostart) {
        window.startReplay();
    }
}());
