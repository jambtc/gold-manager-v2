(function () {
    const cfg = window.GM_LIVE_CONFIG || {};
    const qs = new URLSearchParams(window.location.search || '');
    const fixtureId = String(cfg.fixtureId || qs.get('id') || '');
    const POLL_URL    = String(cfg.pollUrl || (fixtureId ? ('/fixture/get-events?fixtureId=' + encodeURIComponent(fixtureId)) : ''));
    const UPDATES_URL = String(cfg.updatesUrl || (fixtureId ? ('/fixture/get-event-updates?fixtureId=' + encodeURIComponent(fixtureId)) : ''));
    const STREAM_URL  = String(cfg.streamUrl || (fixtureId ? ('/stream/' + encodeURIComponent(fixtureId)) : ''));
    const SCORERS_URL = String(cfg.scorersUrl || (fixtureId ? ('/fixture/get-scorers?fixtureId=' + encodeURIComponent(fixtureId)) : ''));
    const FORMATIONS_URL = String(cfg.formationsUrl || (fixtureId ? ('/fixture/formations?fixtureId=' + encodeURIComponent(fixtureId)) : ''));
    const POLL_MS   = 3000;
    const UPDATE_MS = 2000;
    const USER_SIDE = cfg.userSide || null;
    const HOME_NAME = String(cfg.homeName || '');
    const AWAY_NAME = String(cfg.awayName || '');
    const INITIAL_STYLE = String(cfg.initialStyle || 'balanced');
    const INITIAL_MARKING = String(cfg.initialMarking || 'zone');
    const INITIAL_OFFSIDE = Number(cfg.initialOffside || 0);
    const INITIAL_FOCUS = String(cfg.initialFocus || '');
    const TRAINED_LABELS = cfg.trainedLabels || {};
    const I18N = cfg.labels || {};
    const TRANSPORT_LABELS = cfg.transportLabels || {};
    const EVENT_LABELS = cfg.eventLabels || {};
    const EVENT_UI = window.GMFixtureEventUi || null;
    const GOAL_CHANTS = Array.isArray(cfg.goalChants) ? cfg.goalChants : [];
    const LOCALE = String(cfg.locale || document.documentElement.lang || 'en');
    const FIXTURE_STATUS = Number(cfg.fixtureStatus || 0);
    const STATUS_SCHEDULED = 0;
    const STATUS_PLAYING = 1;
    const STATUS_FINISHED = 2;

    const SUSPENSE_ENABLED = !!cfg.suspenseEnabled;
    const COMMENTARY_STREAM_ENABLED = !!cfg.commentaryStreamEnabled;
    const REDUCED_MOTION = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    const SUSPENSE_REVEAL_MS = Number(cfg.suspenseDelayMs || 0);
    const AFTER_REVEAL_PAUSE_MS = 1200;
    const GOAL_CELEBRATION_MS = 5000;

    function appendQueryParam(url, key, value) {
        if (!url) {
            return '';
        }
        const separator = url.indexOf('?') >= 0 ? '&' : '?';
        return url + separator + encodeURIComponent(key) + '=' + encodeURIComponent(String(value));
    }

    const icons = {
        pre_match: '🏟️',
        goal: '⚽',
        gk_save: '🧤',
        near_miss: '💨',
        substitution: '🔄',
        tactic_change: '📋',
        half_time: '🔔',
        half_time_analysis: '📊',
        full_time: '🏁',
        full_time_analysis: '📋',
        kickoff: '🎯',
        goal_restart: '▶️',
        second_half_start: '▶️',
        extra_time_interval: '⏳',
        extra_time_start: '⏱️',
        extra_time_half_time: '🔔',
        extra_time_second_half_start: '▶️',
        penalty_shootout_wait: '⏳',
        penalty_shootout_start: '🥅',
        penalty_shootout_taker: '👤',
        penalty_shootout_goal: '✅',
        penalty_shootout_saved: '🧤',
        penalty_shootout_miss: '❌',
        penalty_shootout: '🥅',
        yellow_card: '🟨',
        red_card: '🟥',
        injury: '🚑',
        corner: '🚩',
        freekick: '🎯',
        penalty_awarded: '⚠️',
        penalty_miss: '❌',
        setpiece_setup: '🧍',
        midfield_duel: '⚙️',
        attack_attempt: '↗',
        counter_attack: '⚡',
        possession_control: '🔁',
        long_shot: '🎯',
        woodwork: '🥅',
        post: '🥅',
        crossbar: '🥅'
    };

    const SHOW_TYPES = new Set([
        'pre_match',
        'goal',
        'gk_save',
        'near_miss',
        'substitution',
        'tactic_change',
        'half_time',
        'half_time_analysis',
        'full_time',
        'full_time_analysis',
        'kickoff',
        'goal_restart',
        'second_half_start',
        'extra_time_interval',
        'extra_time_start',
        'extra_time_half_time',
        'extra_time_second_half_start',
        'penalty_shootout_wait',
        'penalty_shootout_start',
        'penalty_shootout_taker',
        'penalty_shootout_goal',
        'penalty_shootout_saved',
        'penalty_shootout_miss',
        'penalty_shootout',
        'yellow_card',
        'red_card',
        'injury',
        'corner',
        'freekick',
        'penalty_awarded',
        'penalty_miss',
        'setpiece_setup',
        'offside', // SIP-0306 Phase 4
        'midfield_duel',
        'attack_attempt',
        'counter_attack',
        'possession_control',
        'long_shot',
        'woodwork',
        'post',
        'crossbar'
    ]);

    const SUSPENSE_TYPES = new Set([
        'goal',
        'gk_save',
        'near_miss',
        'corner',
        'freekick',
        'penalty_awarded',
        'penalty_miss',
        'woodwork',
        'post',
        'crossbar'
    ]);
    let lastId = Number(cfg.lastEventId || 0);

    /*
     * backendFinished:
     * il backend ha già finito di simulare la partita.
     *
     * frontendFinished:
     * il frontend ha finito di mostrare la partita all'utente.
     *
     * NON sono la stessa cosa.
     */
    let backendFinished = !!cfg.isFinished;
    let frontendFinished = false;

    let pollTimer = null;
    let reconnectTimer = null;
    let updateTimer = null;
    let eventSource = null;

    // SSE stale detection
    let lastSseHeartbeat = 0;
    let sseWatchdogTimer = null;
    let reconnectAttempt = 0;
    const SSE_STALE_MS  = 20000;
    const SSE_WATCH_MS  = 10000;

    // ── SIP-0064: Attack Indicator ──────────────────────────────
    var _aiPos = 50, _aiDecay = null;

    function aiSet(target, surge) {
        target = parseFloat(target);
        _aiPos = Number.isFinite(target) ? Math.max(2, Math.min(98, target)) : 50;
        var dot = document.getElementById('ai-dot');
        var fh  = document.getElementById('ai-fill-home');
        var fa  = document.getElementById('ai-fill-away');
        if (!dot) return;
        dot.classList.toggle('ai-surge', !!surge);
        dot.style.left = _aiPos + '%';
        // Each fill starts at midfield. Width is distance from 50, therefore
        // it must never exceed the 50% available on its side of the track.
        if (fh) fh.style.width = (_aiPos > 50 ? _aiPos - 50 : 0) + '%';
        if (fa) fa.style.width = (_aiPos < 50 ? 50 - _aiPos : 0) + '%';
    }

    function aiUpdate(evType, side) {
        if (_aiDecay) { clearTimeout(_aiDecay); _aiDecay = null; }
        var isHome = side === 'home';
        if (evType === 'goal') {
            aiSet(isHome ? 97 : 3, true);
            setTimeout(function () { aiSet(50, false); }, 1800);
        } else if (evType === 'gk_save' || evType === 'near_miss') {
            var surge   = isHome ? 83 : 17;
            var rebound = isHome ? 61 : 39;
            aiSet(surge, true);
            setTimeout(function () { aiSet(rebound, false); }, 500);
            _aiDecay = setTimeout(function () { aiSet(_aiPos + (50 - _aiPos) * 0.5, false); }, 3500);
        } else if (evType === 'half_time' || evType === 'full_time' || evType === 'kickoff') {
            aiSet(50, false);
        } else if (evType === 'attack') {
            var drift = isHome ? Math.min(76, _aiPos + 14) : Math.max(24, _aiPos - 14);
            aiSet(drift, false);
            _aiDecay = setTimeout(function () { aiSet(_aiPos + (50 - _aiPos) * 0.35, false); }, 2800);
        }
    }
    // ────────────────────────────────────────────────────────────

    // SIP-0137: possession row
    function updatePossessionRow(payload) {
        var homePct = payload.home_possession_pct;
        var awayPct = payload.away_possession_pct;
        if (homePct == null || awayPct == null) return;
        homePct = Math.max(0, Math.min(100, parseInt(homePct, 10)));
        awayPct = 100 - homePct;
        var rowHome = document.getElementById('ai-poss-home');
        var rowAway = document.getElementById('ai-poss-away');
        if (rowHome) rowHome.textContent = homePct + '%';
        if (rowAway) rowAway.textContent = awayPct + '%';
    }

    // SIP-0137: freshness bar (manager side only)
    function updateFreshnessBar(payload) {
        var side = cfg.userSide || null;
        if (!side) return;
        var fresh = side === 'home' ? payload.home_avg_freshness : payload.away_avg_freshness;
        if (fresh == null || fresh < 0) return;
        var pct = Math.max(0, Math.min(100, parseInt(fresh, 10)));
        var wrap = document.getElementById('live-freshness-wrap');
        var bar  = document.getElementById('live-freshness-bar');
        var lbl  = document.getElementById('live-freshness-pct');
        if (!wrap || !bar || !lbl) return;
        wrap.classList.remove('d-none');
        bar.style.width = pct + '%';
        var color = pct >= 70 ? 'var(--accent-green)' : (pct >= 45 ? 'var(--gold)' : 'var(--accent-red)');
        bar.style.background = color;
        lbl.style.color = color;
        lbl.textContent = pct + '%';
    }
    // ────────────────────────────────────────────────────────────

    let currentMin = Number(cfg.initialMinute || 0);
    let currentAdded = Number(cfg.initialAddedMinute || 0);
    let activePhase = normalizePhase(cfg.initialPhase || '');
    let seenEventIds = {};

    // SIP-0137: show freshness bar immediately from server-side initial value
    (function initFreshnessBar() {
        var fresh = cfg.initialAvgFreshness;
        if (fresh == null || fresh < 0) return;
        updateFreshnessBar({ home_avg_freshness: fresh, away_avg_freshness: fresh });
    }());
    let pendingUpdateIds = {};
    let suspenseLock = false;
    let pendingEvents = [];
    let lastEventMinute = 0;
    let pollingFallbackActive = false;
    const DEV_LIVE_UI = !!cfg.isDevLiveUi;
    let debugLive = DEV_LIVE_UI && localStorage.getItem('gm_live_debug') === '1';
    let streamBuffers = {};
    let streamFinalTexts = {};

    function dbg() {
        if (!debugLive) {
            return;
        }
        var args = Array.prototype.slice.call(arguments);
        args.unshift('[GM LIVE]');
        console.log.apply(console, args);
    }

    function setTransportStatus(mode, extra) {
        var el = document.getElementById('live-transport-badge');
        if (!el) {
            return;
        }

        var label = TRANSPORT_LABELS[mode] || mode;
        if (extra) {
            label += ' · ' + extra;
        }

        el.textContent = (I18N.livePrefix || '') + ': ' + label;
        var banner = document.getElementById('half-time-banner');
        if (mode === 'HALF_TIME' && banner) {
            banner.classList.remove('d-none');
            if (countdown) { countdown.textContent = '15'; }
        }
        el.style.borderColor = 'var(--border)';
        el.style.background = 'rgba(255,255,255,.04)';
        el.style.color = 'var(--text-secondary)';

        if (mode === 'SSE') {
            el.style.borderColor = 'rgba(34,197,94,.5)';
            el.style.background = 'rgba(34,197,94,.12)';
            el.style.color = '#86efac';
            return;
        }
        if (mode === 'CONNECTING') {
            el.style.borderColor = 'rgba(96,165,250,.5)';
            el.style.background = 'rgba(96,165,250,.12)';
            el.style.color = '#93c5fd';
            return;
        }
        if (mode === 'WAIT') {
            el.style.borderColor = 'rgba(148,163,184,.5)';
            el.style.background = 'rgba(148,163,184,.12)';
            el.style.color = '#cbd5e1';
            return;
        }
        if (mode === 'POLL') {
            el.style.borderColor = 'rgba(245,158,11,.5)';
            el.style.background = 'rgba(245,158,11,.12)';
            el.style.color = '#fcd34d';
            return;
        }
        if (mode === 'HALF_TIME') {
            el.style.borderColor = 'rgba(59,130,246,.6)';
            el.style.background = 'rgba(59,130,246,.18)';
            el.style.color = '#bfdbfe';
            return;
        }
        if (mode === 'RETRY') {
            el.style.borderColor = 'rgba(239,68,68,.5)';
            el.style.background = 'rgba(239,68,68,.12)';
            el.style.color = '#fca5a5';
        }
    }

    function syncDebugToggleUi() {
        var btn = document.getElementById('live-debug-toggle');
        if (!btn) {
            return;
        }
        btn.textContent = debugLive ? I18N.debugOn : I18N.debugOff;
        btn.classList.toggle('active', debugLive);
    }

    function styleLabel(style) {
        var map = {
            ultra_defensive: I18N.ultra_defensive,
            very_defensive:  I18N.very_defensive,
            defensive:       I18N.defensive,
            balanced:        I18N.balanced,
            offensive:       I18N.offensive,
            very_offensive:  I18N.very_offensive,
            ultra_offensive: I18N.ultra_offensive
        };
        return map[style] || I18N.balanced;
    }

    function updateHalfTimeUi(state) {
        var banner = document.getElementById('half-time-banner');
        var countdown = document.getElementById('half-time-countdown');
        var phase = normalizePhase(state && state.phase);
        if (phase !== 'half_time') {
            if (banner) banner.classList.add('d-none');
            return;
        }
        if (banner) banner.classList.remove('d-none');
        if (countdown) {
            var ticks = Number(state && state.half_time_ticks || 0);
            var remaining = Math.max(0, 15 - ticks);
            countdown.textContent = String(remaining);
        }
    }

    function markingLabel(marking) {
        return marking === 'man' ? I18N.manMarking : I18N.zonalMarking;
    }

    function markingShortLabel(marking) {
        return marking === 'man' ? I18N.manMarkingShort : I18N.zonalMarkingShort;
    }

    function badgeHtml(label, value) {
        return '<span style="color:var(--text-secondary); margin-right: .15rem;">' + escapeHtml(label) + ':</span>' +
               '<span style="color:var(--gold);font-weight:600">' + escapeHtml(value) + '</span>';
    }

    function offsideLabel(offside) {
        return parseInt(offside, 10) > 0 ? I18N.yes : I18N.no;
    }

    function focusLabel(focus) {
        return (TRAINED_LABELS && TRAINED_LABELS[focus]) ? TRAINED_LABELS[focus] : I18N.na;
    }

    var LIVE_STYLE = INITIAL_STYLE || 'balanced';
    var LIVE_MARKING = INITIAL_MARKING || 'zone';
    var LIVE_OFFSIDE = parseInt(INITIAL_OFFSIDE, 10) > 0 ? 1 : 0;
    var LIVE_FOCUS = INITIAL_FOCUS || '';

    var STYLE_VALUES = ['ultra_defensive', 'very_defensive', 'defensive', 'balanced', 'offensive', 'very_offensive', 'ultra_offensive'];

    function styleIndex(style) {
        var idx = STYLE_VALUES.indexOf(style);
        return idx >= 0 ? idx : 3; // default balanced=3
    }

    function setButtonActive(id, isActive) {
        var el = document.getElementById(id);
        if (!el) return;
        el.classList.toggle('is-active', !!isActive);
        el.classList.toggle('btn-gold', !!isActive);
        el.classList.toggle('btn-outline-gold', !isActive);
    }

    function syncLiveButtons(style, marking, offside) {
        var styleSlider = document.getElementById('live-style-slider');
        if (styleSlider) { styleSlider.value = styleIndex(style); }
        var styleLbl = document.getElementById('live-style-label');
        if (styleLbl) { styleLbl.textContent = styleLabel(style); }

        setButtonActive('btn-mark-zone', marking === 'zone');
        setButtonActive('btn-mark-man', marking === 'man');

        var offsideNum = parseInt(offside, 10) > 0 ? 1 : 0;
        setButtonActive('btn-offside-yes', offsideNum === 1);
        setButtonActive('btn-offside-no', offsideNum === 0);
    }

    function setLiveTacticBadge(style, marking, offside, focus) {
        if (style !== undefined && style !== null && style !== '') {
            LIVE_STYLE = style;
        }
        if (marking !== undefined && marking !== null && marking !== '') {
            LIVE_MARKING = marking;
        }
        if (offside !== undefined && offside !== null) {
            LIVE_OFFSIDE = parseInt(offside, 10) > 0 ? 1 : 0;
        }
        if (focus !== undefined && focus !== null) {
            LIVE_FOCUS = focus;
        }

        var bStyle = document.getElementById('live-badge-style');
        var bMark = document.getElementById('live-badge-marking');
        var bOff = document.getElementById('live-badge-offside');
        var bFocus = document.getElementById('live-badge-focus');
        if (bStyle) bStyle.innerHTML = badgeHtml(I18N.stylePrefix, styleLabel(LIVE_STYLE));
        if (bMark) bMark.innerHTML = badgeHtml(I18N.markingPrefix, markingShortLabel(LIVE_MARKING));
        if (bOff) bOff.innerHTML = badgeHtml(I18N.offsidePrefix, offsideLabel(LIVE_OFFSIDE));
        if (bFocus) bFocus.innerHTML = badgeHtml(I18N.tacticPrefix, focusLabel(LIVE_FOCUS));
        syncLiveButtons(LIVE_STYLE, LIVE_MARKING, LIVE_OFFSIDE);
        if (USER_SIDE && window.GMPitch3D) { window.GMPitch3D.setStyle(USER_SIDE, LIVE_STYLE); }
    }

    var liveActionStatusTimer = null;

    function showLiveActionStatus(message) {
        var status = document.getElementById('live-action-status');
        if (!status) {
            return;
        }
        status.style.display = 'block';
        status.textContent = String(message || '');
        if (liveActionStatusTimer) {
            clearTimeout(liveActionStatusTimer);
        }
        liveActionStatusTimer = setTimeout(function () {
            status.style.display = 'none';
        }, 3500);
    }


    window.toggleLiveDebug = function () {
        if (!DEV_LIVE_UI) {
            return;
        }
        debugLive = !debugLive;
        localStorage.setItem('gm_live_debug', debugLive ? '1' : '0');
        syncDebugToggleUi();
        dbg('debug mode enabled');
    };

    function startClock() {
        // SIP-0042: clock is server-driven, no local timer.
    }

    var PHASE_LABELS = {
        not_started: I18N.phaseNotStarted,
        first_half: I18N.phaseFirstHalf,
        half_time: I18N.phaseHalfTime,
        second_half: I18N.phaseSecondHalf,
        extra_time_wait: I18N.phaseExtraTime,
        extra_time: I18N.phaseExtraTime,
        extra_time_half_time: I18N.phaseExtraTime,
        extra_time_second: I18N.phaseExtraTime,
        shootout_wait: I18N.phaseExtraTime,
        shootout: I18N.phaseShootout,
        finished: I18N.phaseFinished
    };

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function setPhaseLabel(phase) {
        var el = document.getElementById('match-phase');
        var banner = document.getElementById('half-time-banner');
        var countdown = document.getElementById('half-time-countdown');
        var normalized = normalizePhase(phase);

        if (!el || !normalized) {
            return;
        }

        activePhase = normalized;

        if (normalized === 'shootout_wait' || normalized === 'shootout' || normalized === 'finished') {
            lockMatchControls();
        }

        el.textContent = PHASE_LABELS[normalized] || String(normalized).replace(/_/g, ' ').toUpperCase();
        if (banner) {
            if (normalized === 'half_time') {
                banner.classList.remove('d-none');
                if (countdown) { countdown.textContent = '15'; }
            } else {
                banner.classList.add('d-none');
            }
        }
    }

    function normalizePhase(phase) {
        if (!phase) {
            return '';
        }

        return String(phase).trim().toLowerCase();
    }

    function updateHalfTimeCountdown(ticks) {
        var countdown = document.getElementById('half-time-countdown');
        if (!countdown) { return; }
        var remaining = Math.max(0, 15 - (Number(ticks) || 0));
        countdown.textContent = String(remaining);
    }

    function pauseTimers() {
        // SIP-0042: keep SSE/poll active, buffer incoming events while suspense is playing.
    }

    function lockMatchControls() {
        var ids = [
            'sub-btn',
            'live-style-slider',
            'btn-mark-zone', 'btn-mark-man',
            'btn-offside-yes', 'btn-offside-no',
            'live-effort-slider'
        ];
        ids.forEach(function (id) {
            var el = document.getElementById(id);
            if (el) { el.disabled = true; }
        });
    }

    function resumeTimers() {
        if (frontendFinished || suspenseLock || pendingEvents.length === 0) {
            return;
        }

        while (!suspenseLock && pendingEvents.length > 0) {
            processEvent(pendingEvents.shift());
        }
    }

    function teamBadge(teamSide) {
        var isOurs = USER_SIDE && teamSide === USER_SIDE;
        var name = teamSide === 'home' ? HOME_NAME : AWAY_NAME;
        var color = isOurs ? 'var(--gold)' : '#f87171';
        var bg = isOurs ? 'rgba(245,158,11,.15)' : 'rgba(248,113,113,.12)';
        var pfx = isOurs ? '🛡️ ' : '⚔️ ';

        return '<span style="font-size:.62rem;font-weight:700;background:' + bg + ';color:' + color +
            ';padding:.08rem .35rem;border-radius:.25rem;white-space:nowrap">' +
            escapeHtml(pfx + name) +
            '</span>';
    }

    function fallbackEventDescription(ev) {
        if (!ev || !ev.type) {
            return '';
        }
        if (ev.type === 'midfield_duel') {
            return I18N.fallbackMidfieldDuel || '';
        }
        if (ev.type === 'attack_attempt') {
            return I18N.fallbackAttackAttempt || '';
        }
        if (ev.type === 'counter_attack') {
            return I18N.fallbackCounterAttack || '';
        }
        if (ev.type === 'possession_control') {
            return I18N.fallbackPossessionControl || '';
        }
        if (ev.type === 'long_shot') {
            return I18N.fallbackLongShot || '';
        }
        return '';
    }

    function renderItem(item, ev, suspenseMode) {
        var isKickoff = ev.type === 'kickoff' || ev.type === 'pre_match';
        var isAnalysis = ev.type === 'half_time_analysis' || ev.type === 'full_time_analysis';
        var minute = ev.type === 'pre_match' ? I18N.pre : (isKickoff ? '0' : ev.type === 'second_half_start' ? '45' : window.GMMatchClock.format(ev.minute, ev.added_minute));
        var talentIcon = EVENT_UI ? EVENT_UI.talentIconHtml(ev.type, ev.talent) : '';
        var icon = suspenseMode ? '⏳' : (talentIcon || icons[ev.type] || '·');

        var labelColor = ev.type === 'goal'
            ? 'var(--gold)'
            : ev.type === 'gk_save'
                ? 'var(--accent-blue)'
                : 'var(--text-primary)';

        var header = (isKickoff || isAnalysis) ? '' : teamBadge(ev.team_side);

        if (suspenseMode) {
            header += '<span style="font-weight:700;font-size:.75rem;letter-spacing:.04em;color:var(--text-secondary)">...</span>';
        } else {
            var label = EVENT_LABELS[ev.type] || String(ev.type || '').replace(/_/g, ' ').toUpperCase();

            // Type label
            header += '<span style="font-weight:700;font-size:.75rem;letter-spacing:.04em;color:' + labelColor + '">' +
                escapeHtml(label) +
                '</span>';

            // Goal: score + scorer
            if (ev.type === 'goal') {
                if (ev.home_score !== null && ev.home_score !== undefined) {
                    header += '<span style="font-weight:700;color:var(--gold);font-size:.75rem">&nbsp;' +
                        escapeHtml(ev.home_score) + '–' + escapeHtml(ev.away_score) +
                        '</span>';
                }
                if (ev.scorer_name) {
                    header += '<span style="font-size:.7rem;color:var(--gold);font-weight:600">&nbsp;⚽ ' +
                        escapeHtml(ev.scorer_name) + '</span>';
                }
            }

            // Substitution: out → in
            if (ev.type === 'substitution' && (ev.out_name || ev.in_name)) {
                header += '<span style="font-size:.7rem;color:var(--text-secondary)">&nbsp;' +
                    escapeHtml(ev.out_name || '?') + ' ↗ ' +
                    escapeHtml(ev.in_name  || '?') + '</span>';
            }

            // Yellow/red card + injury: player name
            if ((ev.type === 'yellow_card' || ev.type === 'red_card' || ev.type === 'injury') && ev.player_name) {
                var playerColor = ev.type === 'yellow_card' ? '#fbbf24'
                    : ev.type === 'red_card' ? '#f87171' : '#fca5a5';
                header += '<span style="font-size:.7rem;color:' + playerColor + ';font-weight:600">&nbsp;' +
                    escapeHtml(ev.player_name) + '</span>';
            }
        }

        var body = '';

        if (suspenseMode) {
            body = '<div class="event-suspense" style="font-size:.8rem;font-style:italic;color:var(--text-secondary);margin-top:.08rem">' +
                escapeHtml(ev.suspense_text || '...') +
                '</div>';
        } else {
            var deferDescription = COMMENTARY_STREAM_ENABLED && !REDUCED_MOTION && !!ev.commentary_stream;
            var desc = deferDescription ? '' : (ev.description || fallbackEventDescription(ev));

            body = desc
                ? '<div class="event-description" style="font-size:.8rem;font-style:italic;color:var(--text-secondary);margin-top:.08rem">"' +
                    escapeHtml(desc) +
                  '"</div>'
                : '';
        }

        var talentBadge = '';
        if (ev.talent) {
            var tLabels = {
                riflessi: I18N.talentReflex || 'Reflexes',
                finalizzazione: I18N.talentFinishing || 'Finishing',
                freddezza: I18N.talentComposure || 'Composure',
                colpo_di_testa: I18N.talentHeading || 'Heading',
                dribbling: I18N.talentDribbling || 'Dribbling',
                marcatura: I18N.talentMarking || 'Marking',
                velocita: I18N.talentSpeed || 'Speed',
                visione: I18N.talentVision || 'Vision',
                creativita: I18N.talentCreativity || 'Creativity',
                calci_piazzati: I18N.talentSetPiece || 'Set Pieces'
            };
            var tl = tLabels[ev.talent] || ev.talent;
            var badgeIcon = EVENT_UI ? EVENT_UI.talentIconHtml('', ev.talent) : '';
            talentBadge = '<span class="gm-talent-event-badge">' + badgeIcon + escapeHtml(tl) + '</span>';
        }

        item.innerHTML =
            '<div class="event-time">' + escapeHtml(minute) + '\'</div>' +
            '<div class="report-event-icon">' + icon + '</div>' +
            '<div style="flex:1;min-width:0" data-event-body="1">' +
                '<div style="display:flex;align-items:center;gap:.2rem;flex-wrap:wrap;margin-bottom:.05rem">' +
                    header + talentBadge +
                '</div>' +
                body +
            '</div>';
    }

    function trackPendingUpdate(ev) {
        if (!ev || !ev.id) {
            return;
        }

        if (ev.description) {
            delete pendingUpdateIds[ev.id];
            return;
        }

        pendingUpdateIds[ev.id] = true;
    }

    function updateEventDescription(ev) {
        if (!ev || !ev.id || !ev.description) {
            return;
        }

        var item = document.querySelector('[data-event-id="' + ev.id + '"]');
        if (!item) {
            return;
        }

        var desc = item.querySelector('.event-description');
        var html = '"' + escapeHtml(ev.description) + '"';

        if (desc) {
            desc.innerHTML = html;
        } else {
            var body = item.querySelector('[data-event-body]');
            if (body) {
                body.insertAdjacentHTML(
                    'beforeend',
                    '<div class="event-description" style="font-size:.8rem;font-style:italic;color:var(--text-secondary);margin-top:.08rem">' + html + '</div>'
                );
            }
        }

        delete pendingUpdateIds[ev.id];
        item.style.transition = 'background .3s';
        item.style.background = 'rgba(59,130,246,.08)';
        setTimeout(function () { item.style.background = ''; }, 600);

        if (ev.weather || ev.field_condition || ev.spectators) {
            updatePreMatchInfo(ev);
        }
    }

    function updatePreMatchInfo(ev) {
        var weatherEl = document.getElementById('info-weather');
        var fieldEl = document.getElementById('info-field');
        var spectatorsEl = document.getElementById('info-spectators');

        // SIP-0315: a label rendered from the stored weather code is already in the viewer's language.
        if (weatherEl && ev.weather && weatherEl.dataset.weatherFixed !== '1') {
            weatherEl.textContent = ev.weather;
        }
        if (fieldEl && ev.field_condition) {
            fieldEl.textContent = ev.field_condition;
        }
        if (spectatorsEl && ev.spectators !== null && ev.spectators !== undefined) {
            var n = parseInt(ev.spectators, 10);
            spectatorsEl.textContent = Number.isNaN(n) ? String(ev.spectators) : n.toLocaleString(LOCALE);
        }
    }

    function ensureEventDescriptionElement(eventId) {
        var item = document.querySelector('[data-event-id="' + eventId + '"]');
        if (!item) {
            return null;
        }

        var desc = item.querySelector('.event-description');
        if (!desc) {
            var body = item.querySelector('[data-event-body]');
            if (!body) {
                return null;
            }
            body.insertAdjacentHTML(
                'beforeend',
                '<div class="event-description" style="font-size:.8rem;font-style:italic;color:var(--text-secondary);margin-top:.08rem"></div>'
            );
            desc = item.querySelector('.event-description');
        }

        return desc;
    }

    function startTypedStream(eventId) {
        if (!eventId) {
            return;
        }
        delete streamFinalTexts[eventId];
        streamBuffers[eventId] = '';
        // Do not clear an already rendered persistent fallback. The first token
        // replaces it; if SSE loses token/done packets, commentary never goes blank.
    }

    function appendTypedToken(eventId, token) {
        if (!eventId || !token) {
            return;
        }
        if (!Object.prototype.hasOwnProperty.call(streamBuffers, eventId)) {
            streamBuffers[eventId] = '';
        }
        streamBuffers[eventId] += token;
        var desc = ensureEventDescriptionElement(eventId);
        if (desc) {
            desc.textContent = '"' + streamBuffers[eventId];
        }
    }

    function finalizeTypedStream(eventId, fullText) {
        if (!eventId) {
            return;
        }
        var finalText = fullText || streamBuffers[eventId] || '';
        if (!finalText) {
            delete streamBuffers[eventId];
            return;
        }
        streamFinalTexts[eventId] = finalText;
        var item = document.querySelector('[data-event-id="' + eventId + '"]');
        if (!item) {
            streamBuffers[eventId] = finalText;
            return;
        }
        delete streamBuffers[eventId];
        updateEventDescription({ id: eventId, description: finalText });
    }

    function applyBufferedStreamToItem(eventId) {
        if (!eventId) {
            return;
        }
        var hasActiveStream = Object.prototype.hasOwnProperty.call(streamBuffers, eventId);
        var text = hasActiveStream ? streamBuffers[eventId] : streamFinalTexts[eventId];
        if (text === undefined) {
            return;
        }
        var desc = ensureEventDescriptionElement(eventId);
        if (desc) {
            desc.textContent = '"' + text + (hasActiveStream ? '' : '"');
        }
    }

    function handleCommentaryPayload(payload) {
        if (!payload || !payload.id) {
            return;
        }
        var phase = String(payload.phase || '').toLowerCase();
        if (REDUCED_MOTION) {
            if (phase === 'done' && payload.description) {
                updateEventDescription({ id: payload.id, description: payload.description });
            }
            return;
        }
        if (phase === 'start') {
            if (COMMENTARY_STREAM_ENABLED) {
                startTypedStream(payload.id);
            }
            return;
        }
        if (phase === 'token') {
            if (COMMENTARY_STREAM_ENABLED) {
                appendTypedToken(payload.id, payload.token || '');
            }
            return;
        }
        if (phase === 'done') {
            var fullText = payload.description || '';
            if (COMMENTARY_STREAM_ENABLED) {
                finalizeTypedStream(payload.id, fullText);
            } else if (fullText) {
                updateEventDescription({ id: payload.id, description: fullText });
            }
        }
    }

    function buildItem(ev, suspenseMode) {
        var item = document.createElement('div');
        item.className = 'event-item';
        if (ev.id) {
            item.setAttribute('data-event-id', ev.id);
        }
        renderItem(item, ev, suspenseMode);
        var takerText = EVENT_UI && EVENT_UI.restartTakerText(ev);
        if (takerText) {
            var takerLabel = document.createElement('div');
            takerLabel.className = 'restart-taker small text-white mt-1';
            takerLabel.textContent = takerText;
            item.lastElementChild.appendChild(takerLabel);
        }
        trackPendingUpdate(ev);
        if (ev.id) {
            applyBufferedStreamToItem(ev.id);
        }
        // The persistent description is already present in the event payload.
        // Keep it as a safety net if an SSE commentary start/done packet is lost.
        if (ev.id && ev.commentary_stream && ev.description) {
            setTimeout(function () {
                var desc = item.querySelector('.event-description');
                var visibleText = desc ? String(desc.textContent || '').replace(/["\s]/g, '') : '';
                if (!visibleText) {
                    updateEventDescription({ id: ev.id, description: ev.description });
                }
            }, 1500);
        }
        return item;
    }

    function revealInPlace(item, ev) {
        var suspenseText = ev.suspense_text || '';
        renderItem(item, ev, false);
        if (suspenseText) {
            var body = item.querySelector('[data-event-body]');
            var header = body ? body.firstElementChild : null;
            if (header) {
                header.insertAdjacentHTML(
                    'afterend',
                    '<div class="event-suspense" style="font-size:.8rem;font-style:italic;color:var(--text-secondary);margin-top:.08rem">' +
                        escapeHtml(suspenseText) +
                    '</div>'
                );
            }
        }
        if (ev.id) {
            applyBufferedStreamToItem(ev.id);
        }
        trackPendingUpdate(ev);

        item.style.transition = 'background .3s';
        item.style.background = 'rgba(245,158,11,.08)';

        setTimeout(function () {
            item.style.background = '';
        }, 600);
    }

    function processEvent(ev) {
        if (window.GMPitch3D) { window.GMPitch3D.onEvent(ev); }
        if (ev && ev.id) { seenEventIds[ev.id] = true; }
        if (ev.type === 'substitution_batch_start') { return false; }
        if (ev.type === 'substitution' || ev.type === 'substitution_cancelled') {
            if (ev.team_side === USER_SIDE && window._refreshSubCounters) { window._refreshSubCounters(); }
        }
        if (ev.type === 'substitution_cancelled') {
            var cancelledMsg = document.getElementById('sub-msg');
            if (cancelledMsg && ev.team_side === USER_SIDE) {
                cancelledMsg.textContent = I18N.substitutionCancelled;
                cancelledMsg.style.color = 'var(--accent-red)'; cancelledMsg.style.display = 'block';
            }
            return false;
        }
        if (ev.type === 'substitution' && Number(ev.sequence_version) === 1 && window.GMCombiPitch && ev.sub_in) {
            window.GMCombiPitch.applySubstitution(ev.team_side, ev.sub_out_id || ev.out, ev.sub_in);
        }
        var noMsg = document.getElementById('no-events-msg');

        if (noMsg) {
            noMsg.remove();
        }

        var log = document.getElementById('event-log');

        if (!log) {
            return false;
        }

        if (ev && ev.minute !== undefined && ev.minute !== null) {
            lastEventMinute = parseInt(ev.minute, 10) || 0;
            updateClock(lastEventMinute, ev.type === 'second_half_start' ? 0 : ev.added_minute);
        }

        if (ev && String(ev.type || '').indexOf('penalty_shootout') === 0) {
            var penaltyHome = ev.home_penalties;
            var penaltyAway = ev.away_penalties;
            if (ev.type === 'penalty_shootout_start') {
                penaltyHome = penaltyHome ?? 0;
                penaltyAway = penaltyAway ?? 0;
            }
            updatePenaltyScore(penaltyHome, penaltyAway);
            if (ev.type !== 'penalty_shootout_wait') {
                setPhaseLabel('shootout');
            }
            if (ev.type === 'penalty_shootout_goal') {
                triggerPenaltyFlash();
            }
        }

        // ── PRE_MATCH: cerimonia prima del fischio d'inizio ──────────────
        if (ev.type === 'pre_match') {
            log.insertBefore(buildItem(ev, false), log.firstChild);
            updatePreMatchInfo(ev);
            return false;
        }

        if (ev.type === 'kickoff') {
            log.insertBefore(buildItem(ev, false), log.firstChild);
            // Pre-match may show the mutable active formation. At kickoff the
            // engine creates the immutable match snapshot, so reload both sides.
            if (window._refreshFormationsOnSub) {
                window._refreshFormationsOnSub();
            }
            // If somehow kickoff arrives without pre_match (CPU match), start clock
            startClock();
            return false;
        }

        var hasSuspense = Boolean(
            SUSPENSE_ENABLED &&
            ev.suspense_text &&
            ev.suspense_text.length > 0 &&
            SUSPENSE_TYPES.has(ev.type)
        );

        if (ev.type === 'goal') {
            suspenseLock = true;
            pauseTimers();

            var goalItem = buildItem(ev, hasSuspense);
            log.insertBefore(goalItem, log.firstChild);

            var revealGoal = function () {
                revealInPlace(goalItem, ev);

                var hs = ev.home_score;
                var as_ = ev.away_score;
                triggerGoalCelebration(function () {
                    if (hs !== null && hs !== undefined) {
                        var homeScore = document.getElementById('home-score');
                        var awayScore = document.getElementById('away-score');
                        if (homeScore) { homeScore.textContent = hs; }
                        if (awayScore) { awayScore.textContent = as_; }
                    }
                    if (window.GMCombiPitch) {
                        window.GMCombiPitch.moveBall(50, '', '');
                    }
                });
                refreshEventsSheet();
                aiUpdate('goal', ev.team_side);
            };

            if (hasSuspense) {
                setTimeout(revealGoal, SUSPENSE_REVEAL_MS);
            } else {
                revealGoal();
            }

            return false;
        }

        if (ev.type === 'half_time') {
            aiUpdate('half_time', ev.team_side);
            pauseTimers();

            log.insertBefore(buildItem(ev, false), log.firstChild);
            setPhaseLabel('half_time');
            updateHalfTimeUi({ phase: 'half_time', half_time_ticks: 0 });

            setTimeout(function () {
                resumeTimers();
            }, 25000);
            return false;
        }

        if (ev.type === 'goal_restart' && window.GMCombiPitch) {
            window.GMCombiPitch.moveBall(50, 'c', ev.team_side, null, ev);
        }
        if (ev.type === 'second_half_start') {
            log.insertBefore(buildItem(ev, false), log.firstChild);
            setPhaseLabel('second_half');
            updateHalfTimeUi({ phase: 'second_half', half_time_ticks: 15 });
            return false;
        }

        if (ev.type === 'extra_time_start') {
            log.insertBefore(buildItem(ev, false), log.firstChild);
            setPhaseLabel('extra_time');
            return false;
        }

        if (ev.type === 'extra_time_interval' || ev.type === 'extra_time_half_time' ||
            ev.type === 'extra_time_second_half_start' || ev.type === 'penalty_shootout_wait') {
            log.insertBefore(buildItem(ev, false), log.firstChild);
            setPhaseLabel(ev.type === 'extra_time_second_half_start' ? 'extra_time_second' : 'extra_time');
            return false;
        }

        if (ev.type === 'full_time') {
            aiUpdate('full_time', ev.team_side);
            log.insertBefore(buildItem(ev, false), log.firstChild);

            backendFinished = true;
            frontendFinished = true;
            lockMatchControls();
            pauseTimers();

            // #12: reveal the match report button at full time.
            var reportCta = document.getElementById('match-report-cta');
            if (reportCta) { reportCta.style.display = 'block'; }

            setTimeout(function () {
                setPhaseLabel('finished');

                var minuteEl = document.getElementById('match-minute');
                var progressEl = document.getElementById('match-progress-bar');

                if (minuteEl) {
                    minuteEl.textContent = window.GMMatchClock.format(Math.max(90, Number(ev.minute) || currentMin), ev.added_minute);
                }

                if (progressEl) {
                    progressEl.style.width = '100%';
                }
            }, 18000);

            return false;
        }

        if (ev.type === 'tactic_change') {
            if (USER_SIDE && ev.team_side === USER_SIDE) {
                var styleVal = ev.tactic || LIVE_STYLE || INITIAL_STYLE || 'balanced';
                var markingVal = ev.marking || LIVE_MARKING || INITIAL_MARKING || 'zone';
                var offsideVal = (ev.offside_trap !== undefined && ev.offside_trap !== null)
                    ? ev.offside_trap
                    : LIVE_OFFSIDE;
                var focusVal = (ev.trained_tactic !== undefined && ev.trained_tactic !== null)
                    ? ev.trained_tactic
                    : LIVE_FOCUS;

                setLiveTacticBadge(styleVal, markingVal, offsideVal, focusVal);
            }
        }

        // Attack indicator for suspense events
        if (ev.type === 'gk_save' || ev.type === 'near_miss') {
            aiUpdate(ev.type, ev.team_side);
        } else if (ev.type === 'attack_attempt' || ev.type === 'midfield_duel') {
            aiUpdate('attack', ev.team_side);
        }

        // Refresh formations on substitution
        if (ev.type === 'substitution' && window._refreshFormationsOnSub) {
            window._refreshFormationsOnSub();
        }

        if (ev.type === 'substitution' || ev.type === 'yellow_card' || ev.type === 'red_card') {
            refreshEventsSheet();
        }

        var evItem = buildItem(ev, hasSuspense);
        log.insertBefore(evItem, log.firstChild);

        if (hasSuspense) {
            suspenseLock = true;
            pauseTimers();

            setTimeout(function () {
                revealInPlace(evItem, ev);

                setTimeout(function () {
                    suspenseLock = false;
                    resumeTimers();
                }, AFTER_REVEAL_PAUSE_MS);
            }, SUSPENSE_REVEAL_MS);
        }

        return false;
    }

    function updateClock(minute, added) {
        if (minute === undefined || minute === null || isNaN(minute)) {
            return;
        }

        var parsed = parseInt(minute, 10);
        if (parsed < 0) {
            parsed = 0;
        }

        if (parsed > currentMin) {
            currentMin = parsed;
            currentAdded = Math.max(0, Number(added) || 0);
        } else if (parsed === currentMin) {
            currentAdded = Math.max(currentAdded, Number(added) || 0);
        }

        var minuteEl = document.getElementById('match-minute');
        if (minuteEl) {
            minuteEl.textContent = window.GMMatchClock.format(currentMin, currentAdded);
        }

        var progressEl = document.getElementById('match-progress-bar');
        if (progressEl) {
            var duration = activePhase === 'extra_time' || currentMin > 90 ? 120 : 90;
            var pct = Math.min(100, currentMin / duration * 100);
            progressEl.style.width = pct + '%';
        }
    }

    function updateScore(homeScore, awayScore) {
        if (homeScore === undefined || awayScore === undefined || homeScore === null || awayScore === null) {
            return;
        }

        var homeEl = document.getElementById('home-score');
        var awayEl = document.getElementById('away-score');
        if (homeEl) {
            homeEl.textContent = homeScore;
        }
        if (awayEl) {
            awayEl.textContent = awayScore;
        }
    }

    function updatePenaltyScore(homePenalties, awayPenalties, show) {
        if (homePenalties === undefined || homePenalties === null ||
            awayPenalties === undefined || awayPenalties === null) {
            return;
        }
        var wrap = document.getElementById('penalty-score-wrap');
        var homeEl = document.getElementById('home-penalties');
        var awayEl = document.getElementById('away-penalties');
        if (homeEl) homeEl.textContent = String(homePenalties);
        if (awayEl) awayEl.textContent = String(awayPenalties);
        if (wrap && show !== false) wrap.classList.remove('d-none');
    }

    function triggerPenaltyFlash() {
        var banner = document.createElement('div');
        banner.className = 'penalty-flash-banner';
        banner.textContent = I18N.penaltyScored || 'PENALTY SCORED';
        document.body.appendChild(banner);
        setTimeout(function () { banner.remove(); }, 950);
    }

    function applyStateTick(payload) {
        if (!payload) {
            return;
        }

        updateClock(payload.minute, payload.added_minute);

        // SIP-0206: ball-position bar reflects the phase depth reached this tick
        // (possession 50-70 → attack 70-80 → shot 80-90 → goal ~100). Falls back
        // to the SIP-0064 attack-side drift if the worker doesn't send ball_position.
        if (payload.ball_position != null) {
            var bp = Math.max(0, Math.min(100, parseFloat(payload.ball_position)));
            var surge = bp >= 85 || bp <= 15; // shot/goal pop
            aiSet(bp, surge);
            // Forward persisted spatial signals to the 3D match pitch.
            // payload.positions (SIP-0259, live matches only) additionally drives the 3D view with
            // real per-player movement instead of an approximation (SIP-0267).
            if (window.GMCombiPitch) {
                window.GMCombiPitch.moveBall(bp, payload.attack_lane, payload.attack_side, payload.positions,
                    { phase: payload.phase, minute: payload.minute, added_minute: payload.added_minute });
            }
        } else if (payload.attack_side) {
            aiUpdate('attack', payload.attack_side);
        }

        // SIP-0137: possession row update
        updatePossessionRow(payload);

        // SIP-0137: freshness bar update
        updateFreshnessBar(payload);

        // Derive phase from minute if Go worker doesn't send it or sends 'not_started'
        var phase = payload.phase;
        var normalized = normalizePhase(phase);
        if ((!normalized || normalized === 'not_started') && payload.minute > 0) {
            if (payload.minute < 45) phase = 'first_half';
            else if (payload.minute === 45) phase = 'half_time';
            else if (payload.minute <= 90) phase = 'second_half';
            else if (payload.minute <= 120) phase = 'extra_time';
            else phase = 'finished';
        }
        setPhaseLabel(phase);
        if (normalizePhase(phase) === 'half_time') {
            updateHalfTimeUi(payload);
        }

        if (payload.phase && normalizePhase(payload.phase) === 'finished') {
            backendFinished = true;
            if (pollTimer) {
                clearInterval(pollTimer);
                pollTimer = null;
            }
            if (!frontendFinished) {
                setPhaseLabel('finished');
                var progressEl = document.getElementById('match-progress-bar');
                if (progressEl) {
                    progressEl.style.width = '100%';
                }
            }
        }

        if (!suspenseLock) {
            updateScore(payload.home_score, payload.away_score);
            updatePenaltyScore(payload.home_penalties, payload.away_penalties);
        }
    }

    function refreshEventsSheet() {
        fetch(SCORERS_URL, {credentials:'same-origin'})
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (!data.success) return;
                var sheet = data.events || {home:[],away:[]};
                var el = document.getElementById('match-events-sheet');
                if (!el) return;

                var home = sheet.home || [];
                var away = sheet.away || [];
                if (!home.length && !away.length) {
                    el.innerHTML = '<div class="text-muted-gm text-center py-2" style="font-size:.78rem">' + escapeHtml(I18N.noEvents || '') + '</div>';
                    return;
                }

                var fmtSide = function(events, side) {
                    if (!events.length) return '';
                    var col = side === 'home' ? (USER_SIDE === 'home' ? 'var(--gold)' : '#94a3b8') : (USER_SIDE === 'away' ? 'var(--gold)' : '#94a3b8');
                    return events.map(function(e) {
                        var icon, text;
                        switch (e.type) {
                            case 'goal':
                                icon = '⚽';
                                text = escapeHtml(e.player_name) + (e.is_penalty ? ' <span style="font-size:.62rem;opacity:.7">(R)</span>' : '');
                                break;
                            case 'substitution':
                                icon = '🔄';
                                text = escapeHtml(e.out_name) + ' ↔ ' + escapeHtml(e.in_name);
                                break;
                            case 'yellow_card':
                                icon = '🟨';
                                text = escapeHtml(e.player_name);
                                break;
                            case 'red_card':
                                icon = '🟥';
                                text = escapeHtml(e.player_name);
                                break;
                            default:
                                return '';
                        }
                        return '<div style="color:' + col + ';font-size:.78rem;padding:.1rem 0">' + icon + ' ' + text + ' <span style="color:var(--text-secondary)">' + window.GMMatchClock.format(e.minute, e.added_minute) + "'" + '</span></div>';
                    }).join('');
                };

                var html = '<div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem">'
                    + '<div style="text-align:left">' + fmtSide(home, 'home') + '</div>'
                    + '<div style="text-align:right">' + fmtSide(away, 'away') + '</div>'
                    + '</div>';
                el.innerHTML = html;
            })
            .catch(function(){});
    }

    function triggerGoalCelebration(onComplete) {
        pauseTimers();

        var flash = document.createElement('div');
        flash.className = 'goal-flash-overlay';
        document.body.appendChild(flash);

        setTimeout(function () {
            flash.remove();
        }, 1200);

        var banner = document.createElement('div');
        banner.className = 'goal-banner';
        banner.innerHTML =
            '<h1 style="color:#f59e0b;font-weight:900;margin:0;font-size:3rem;letter-spacing:0.1em;text-shadow:0 0 10px rgba(0,0,0,0.5)">' + escapeHtml(I18N.goalTitle || '') + '</h1>' +
            '<p style="margin:0.5rem 0 0 0;font-size:1.2rem;text-transform:uppercase;letter-spacing:0.05em;color:#fff">' + escapeHtml(I18N.goalSubtitle || '') + '</p>';

        document.body.appendChild(banner);

        var duration = 4000;
        var end = Date.now() + duration;

        (function frame() {
            if (typeof confetti === 'function') {
                confetti({
                    particleCount: 4,
                    angle: 60,
                    spread: 55,
                    origin: { x: 0, y: 0.8 }
                });

                confetti({
                    particleCount: 4,
                    angle: 120,
                    spread: 55,
                    origin: { x: 1, y: 0.8 }
                });
            }

            if (Date.now() < end) {
                requestAnimationFrame(frame);
            }
        }());

        var chants = GOAL_CHANTS;

        var chantInterval = setInterval(function () {
            var chant = chants.length ? chants[Math.floor(Math.random() * chants.length)] : '';
            var bubble = document.createElement('div');

            bubble.className = 'chant-bubble';
            bubble.textContent = chant;
            bubble.style.left = 20 + Math.random() * 60 + 'vw';
            bubble.style.top = 30 + Math.random() * 40 + 'vh';
            bubble.style.fontSize = 1.5 + Math.random() * 2 + 'rem';

            document.body.appendChild(bubble);

            setTimeout(function () {
                bubble.remove();
            }, 2000);
        }, 300);

        setTimeout(function () {
            clearInterval(chantInterval);
            banner.remove();

            if (typeof onComplete === 'function') { onComplete(); }
            suspenseLock = false;
            resumeTimers();
        }, GOAL_CELEBRATION_MS);
    }

    function enqueueEvent(ev) {
        if (!ev || (!SHOW_TYPES.has(ev.type) && !(EVENT_UI && EVENT_UI.isTalentEvent(ev.type)))) {
            return;
        }

        if (ev.id && seenEventIds[ev.id]) {
            updateEventDescription(ev);
            return;
        }

        if (ev.id > lastId) {
            lastId = ev.id;
        }

        if (suspenseLock) {
            var alreadyBuffered = pendingEvents.some(function (queuedEv) {
                return queuedEv.id === ev.id;
            });
            if (!alreadyBuffered) {
                pendingEvents.push(ev);
                pendingEvents.sort(function (a, b) {
                    if (a.minute === b.minute) {
                        return (a.id || 0) - (b.id || 0);
                    }
                    return (a.minute || 0) - (b.minute || 0);
                });
            }
            return;
        }

        processEvent(ev);
    }

    function refreshPendingUpdates() {
        var ids = Object.keys(pendingUpdateIds);
        if (ids.length === 0) {
            return;
        }

        fetch(appendQueryParam(UPDATES_URL, 'ids', ids.join(',')), {
            credentials: 'same-origin'
        })
            .then(function (r) {
                return r.json();
            })
            .then(function (data) {
                if (!data.success) {
                    return;
                }

                (data.events || []).forEach(function (ev) {
                    updateEventDescription(ev);
                });
            })
            .catch(function () {});
    }

    function normalizeStreamEvent(payload) {
        if (!payload || payload.type !== 'event') {
            return null;
        }

        return {
            id: payload.id || null,
            minute: payload.minute,
            added_minute: Number(payload.added_minute) || 0,
            type: payload.event_type || payload.type,
            team_side: payload.team_side || 'home',
            suspense_text: payload.suspense_text || null,
            description: payload.description || null,
            home_score: payload.home_score ?? null,
            away_score: payload.away_score ?? null,
            home_penalties: payload.home_penalties ?? null,
            away_penalties: payload.away_penalties ?? null,
            tactic: payload.tactic ?? null,
            marking: payload.marking ?? null,
            offside_trap: payload.offside_trap ?? null,
            trained_tactic: payload.trained_tactic ?? null,
            talent: payload.talent ?? null,
            talent_level: payload.talent_level ?? null,
            player_name: payload.player_name ?? null,
            player_id: payload.player_id ?? null,
            scorer_name: payload.scorer_name ?? null,
            weather: payload.weather ?? null,
            field_condition: payload.field_condition ?? null,
            spectators: payload.spectators ?? null,
            commentary_stream: !!payload.commentary_stream,
            origin: payload.origin || null, is_penalty: payload.is_penalty === true,
            attack_side: payload.attack_side || null, attack_lane: payload.attack_lane || null,
            sequence_version: payload.sequence_version,
            batch_id: payload.batch_id, pair_index: payload.pair_index, pairs: payload.pairs,
            out: payload.out, in: payload.in, sub_out_id: payload.sub_out_id || payload.out, sub_in: payload.sub_in
        };
    }

    function startEventStream() {
        if (!window.EventSource || eventSource) {
            if (!window.EventSource) {
                setTransportStatus('POLL', 'no-sse');
                enablePollingFallback();
            }
            return;
        }

        if (FIXTURE_STATUS === STATUS_SCHEDULED) {
            setTransportStatus('WAIT', 'pre-match');
        } else {
            setTransportStatus('CONNECTING');
        }
        eventSource = new EventSource(STREAM_URL);
        dbg('opening SSE', STREAM_URL);

        eventSource.onopen = function () {
            pollingFallbackActive = false;
            reconnectAttempt = 0;
            if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
            if (reconnectTimer) { clearTimeout(reconnectTimer); reconnectTimer = null; }
            lastSseHeartbeat = Date.now();
            setTransportStatus('SSE');
            dbg('SSE connected');
            // SIP-0306 Phase 3: a (re)connect must never interpolate across the gap between
            // whatever was buffered before and the first snapshot after -- the next real "state"
            // tick still carries the authoritative frame regardless, this only drops stale samples.
            if (window.GMPitch3D && window.GMPitch3D.resetPositionBuffer) {
                window.GMPitch3D.resetPositionBuffer();
            }
            startSseWatchdog();
        };

        eventSource.onmessage = function (message) {
            lastSseHeartbeat = Date.now(); // reset stale timer on any message
            try {
                var payload = JSON.parse(message.data);

                if (payload.type === 'event_update') {
                    updateEventDescription(payload);
                    return;
                }
                if (payload.type === 'commentary_event') {
                    handleCommentaryPayload(payload);
                    return;
                }
                if (payload.type === 'llm_stream_start') {
                    handleCommentaryPayload({ type: 'commentary_event', phase: 'start', id: payload.id, source: 'llm' });
                    return;
                }
                if (payload.type === 'llm_stream_token') {
                    handleCommentaryPayload({ type: 'commentary_event', phase: 'token', id: payload.id, token: payload.token || '', source: 'llm' });
                    return;
                }
                if (payload.type === 'llm_stream_done') {
                    handleCommentaryPayload({ type: 'commentary_event', phase: 'done', id: payload.id, description: payload.description || '', source: 'llm' });
                    return;
                }
                if (payload.type === 'commentary_stream_start') {
                    handleCommentaryPayload({ type: 'commentary_event', phase: 'start', id: payload.id, source: 'template' });
                    return;
                }
                if (payload.type === 'commentary_stream_token') {
                    handleCommentaryPayload({ type: 'commentary_event', phase: 'token', id: payload.id, token: payload.token || '', source: 'template' });
                    return;
                }
                if (payload.type === 'commentary_stream_done') {
                    handleCommentaryPayload({ type: 'commentary_event', phase: 'done', id: payload.id, description: payload.description || '', source: 'template' });
                    return;
                }
                if (payload.type === 'event_reveal') {
                    updateEventDescription({ id: payload.id, description: payload.description || '' });
                    return;
                }

                if (payload.type === 'state') {
                    applyStateTick(payload);
                    return;
                }

                // SIP-0306 Phase 3: 4 Hz spatial snapshot (Phase 2) -- buffered client-side for
                // smooth playback, nothing else in this payload (no minute/score/possession, those
                // still come only from "state" above). Safe no-op before Phase 3 existed: unknown
                // types already fell through normalizeStreamEvent -> null further below.
                if (payload.type === 'positions') {
                    if (window.GMPitch3D && window.GMPitch3D.feedPositions) {
                        window.GMPitch3D.feedPositions(payload.positions);
                    }
                    return;
                }

                var ev = normalizeStreamEvent(payload);
                if (ev) {
                    enqueueEvent(ev);
                }
            } catch (e) {
                dbg('SSE parse error', e);
                return;
            }
        };

        eventSource.onerror = function (reason) {
            dbg('SSE error', reason);
            closeSse();
            enablePollingFallback('sse-error');
        };
    }

    function closeSse() {
        stopSseWatchdog();
        if (eventSource) {
            eventSource.close();
            eventSource = null;
        }
    }

    function startSseWatchdog() {
        stopSseWatchdog();
        sseWatchdogTimer = setInterval(function () {
            if (!eventSource) { stopSseWatchdog(); return; }
            var age = Date.now() - lastSseHeartbeat;
            if (age > SSE_STALE_MS) {
                dbg('SSE stale (' + Math.round(age / 1000) + 's) → fallback');
                closeSse();
                enablePollingFallback('stale');
            }
        }, SSE_WATCH_MS);
    }

    function stopSseWatchdog() {
        if (sseWatchdogTimer) {
            clearInterval(sseWatchdogTimer);
            sseWatchdogTimer = null;
        }
    }

    function enablePollingFallback(reason) {
        if (pollingFallbackActive) {
            return;
        }

        pollingFallbackActive = true;
        // Only show RETRY in debug; regular users see nothing
        setTransportStatus('RETRY', reason || 'fallback');
        dbg('poll fallback active, reason:', reason);
        poll(true);
        pollTimer = setInterval(function () {
            poll(false);
        }, POLL_MS);

        // Exponential backoff: 8s, 16s, 32s, max 60s
        if (!reconnectTimer) {
            reconnectAttempt++;
            var delay = Math.min(8000 * Math.pow(2, reconnectAttempt - 1), 60000);
            dbg('SSE reconnect in', delay / 1000 + 's (attempt ' + reconnectAttempt + ')');
            setTransportStatus('RETRY', 'retry ' + Math.round(delay / 1000) + 's');
            reconnectTimer = setTimeout(function () {
                reconnectTimer = null;
                if (pollingFallbackActive) {
                    pollingFallbackActive = false;
                    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
                }
                startEventStream();
            }, delay);
        }
    }

    function poll(force) {
        if (backendFinished && !force) {
            return;
        }

        fetch(appendQueryParam(POLL_URL, 'lastEventId', lastId), {
            credentials: 'same-origin'
        })
            .then(function (r) {
                return r.json();
            })
            .then(function (data) {
                if (!data.success) {
                    return;
                }
                dbg('poll events', (data.events || []).length, 'lastId', lastId);

                (data.events || []).forEach(function (ev) {
                    enqueueEvent(ev);
                });

                if (data.state) {
                    applyStateTick(data.state);
                }
            })
            .catch(function () {
                /*
                 * Errore silenzioso: riproverà al prossimo polling.
                 */
                dbg('poll error');
            });
    }

    window.sendTactic = function (tactic, options) {
        var status = document.getElementById('live-action-status');
        var opts = options || {};
        var styleVal = tactic || LIVE_STYLE || 'balanced';
        var markingVal = opts.marking || LIVE_MARKING || 'zone';
        var offsideVal = (opts.offside_trap !== undefined) ? String(opts.offside_trap) : String(LIVE_OFFSIDE);
        var focusVal = (opts.trained_tactic !== undefined) ? opts.trained_tactic : (LIVE_FOCUS || '');
        var prevStyle = LIVE_STYLE;
        var prevMarking = LIVE_MARKING;
        var prevOffside = LIVE_OFFSIDE;
        var prevFocus = LIVE_FOCUS;

        if (!status) {
            return;
        }

        status.style.display = 'block';
        status.textContent = I18N.updatingLiveSetup;
        setLiveTacticBadge(styleVal, markingVal, offsideVal, focusVal);

        fetch(String(cfg.tacticUrl || ''), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body: encodeURIComponent(String(cfg.csrfParam || '_csrf')) + '=' + encodeURIComponent(String(cfg.csrfToken || ''))
                + '&tactic=' + encodeURIComponent(styleVal)
                + '&marking=' + encodeURIComponent(markingVal)
                + '&offside_trap=' + encodeURIComponent(offsideVal)
                + '&trained_tactic=' + encodeURIComponent(focusVal),
            credentials: 'same-origin'
        })
            .then(function (r) {
                return r.json();
            })
            .then(function (data) {
                status.textContent = data.message || (data.success ? I18N.sent : I18N.error);
                if (data.success) {
                    setLiveTacticBadge(styleVal, markingVal, offsideVal, focusVal);
                } else {
                    setLiveTacticBadge(prevStyle, prevMarking, prevOffside, prevFocus);
                }

                setTimeout(function () {
                    status.style.display = 'none';
                }, 3000);
            })
            .catch(function () {
                setLiveTacticBadge(prevStyle, prevMarking, prevOffside, prevFocus);
                status.textContent = I18N.commandError;

                setTimeout(function () {
                    status.style.display = 'none';
                }, 3000);
            });
    };

    window.sendLiveMarking = function (marking) {
        window.sendTactic(LIVE_STYLE || 'balanced', {
            marking: marking,
            offside_trap: LIVE_OFFSIDE,
            trained_tactic: LIVE_FOCUS || ''
        });
    };

    window.sendLiveOffside = function (offside) {
        window.sendTactic(LIVE_STYLE || 'balanced', {
            marking: LIVE_MARKING || 'zone',
            offside_trap: parseInt(offside, 10) > 0 ? 1 : 0,
            trained_tactic: LIVE_FOCUS || ''
        });
    };

    // SIP-0083: send effort level to server
    window.sendEffortLevel = function (level) {
        if (!cfg.effortUrl) return; // not in live view context
        var validLevels = [0, 25, 50, 75, 100];
        if (validLevels.indexOf(level) === -1) return;
        var body = new URLSearchParams();
        body.append(cfg.csrfParam, cfg.csrfToken);
        body.append('effort_level', level);
        fetch(cfg.effortUrl, { method: 'POST', body: body })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.message) showLiveActionStatus(data.message);
            })
            .catch(function () {});
    };

    function bindLiveUiActions() {
        const root = document.querySelector('.fixture-live');
        const header = document.querySelector('.navbar.fixed-top');
        const updateNavigationOffset = function () {
            if (root) root.style.setProperty('--live-navigation-offset',
                ((header ? header.getBoundingClientRect().height : 0) + 12) + 'px');
        };
        updateNavigationOffset();
        window.addEventListener('resize', updateNavigationOffset);
        document.querySelectorAll('.live-bench-jump').forEach(function (link) {
            link.addEventListener('click', updateNavigationOffset);
        });
        var styleSlider = document.getElementById('live-style-slider');
        if (styleSlider) {
            var styleLblEl = document.getElementById('live-style-label');
            styleSlider.addEventListener('input', function () {
                var idx = parseInt(styleSlider.value, 10);
                var style = STYLE_VALUES[idx] || 'balanced';
                if (styleLblEl) { styleLblEl.textContent = styleLabel(style); }
                if (USER_SIDE && window.GMPitch3D) { window.GMPitch3D.setStyle(USER_SIDE, style); }
            });
            styleSlider.addEventListener('change', function () {
                var idx = parseInt(styleSlider.value, 10);
                var style = STYLE_VALUES[idx] || 'balanced';
                window.sendTactic(style);
            });
        }
        document.querySelectorAll('button[data-marking]').forEach(function (button) {
            button.addEventListener('click', function () {
                var marking = button.getAttribute('data-marking') || 'zone';
                window.sendLiveMarking(marking);
            });
        });
        document.querySelectorAll('button[data-offside]').forEach(function (button) {
            button.addEventListener('click', function () {
                var offside = parseInt(button.getAttribute('data-offside') || '0', 10);
                window.sendLiveOffside(offside);
            });
        });

        // SIP-0083: effort slider
        var effortSlider = document.getElementById('live-effort-slider');
        if (effortSlider) {
            var effortLabel = document.getElementById('live-effort-label');
            effortSlider.addEventListener('input', function () {
                var snapped = Math.round(parseInt(effortSlider.value, 10) / 25) * 25;
                effortSlider.value = snapped;
                if (effortLabel) effortLabel.textContent = snapped + '%';
            });
            effortSlider.addEventListener('change', function () {
                var level = Math.round(parseInt(effortSlider.value, 10) / 25) * 25;
                if (level === 0) {
                    window.gmConfirm(I18N.effortZeroConfirm).then(function (ok) {
                        if (ok) {
                            window.sendEffortLevel(0);
                        } else {
                            effortSlider.value = 25;
                            if (effortLabel) effortLabel.textContent = '25%';
                        }
                    });
                } else {
                    window.sendEffortLevel(level);
                }
            });
        }

        var debugToggle = document.getElementById('live-debug-toggle');
        if (debugToggle && typeof window.toggleLiveDebug === 'function') {
            debugToggle.addEventListener('click', function () {
                window.toggleLiveDebug();
            });
        }

        var adminSimForm = document.getElementById('admin-simulate-form');
        if (adminSimForm) {
            adminSimForm.addEventListener('submit', function () {
                var submitBtn = adminSimForm.querySelector('button[type="submit"]');
                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.textContent = I18N.simulating;
                }
            });
        }
    }

    /*
     * Avvio live.
     */
    document.querySelectorAll('[data-event-id]').forEach(function (item) {
        seenEventIds[item.getAttribute('data-event-id')] = true;
        if (!item.querySelector('.event-description')) {
            pendingUpdateIds[item.getAttribute('data-event-id')] = true;
        }
    });
    if (DEV_LIVE_UI) {
        syncDebugToggleUi();
    }
    bindLiveUiActions();
    setLiveTacticBadge(INITIAL_STYLE, INITIAL_MARKING, INITIAL_OFFSIDE, INITIAL_FOCUS);
    setTransportStatus('INIT');

    if (backendFinished) { lockMatchControls(); }
    poll(true); // backlog sync once at load/reload
    startEventStream();
    updateTimer = setInterval(refreshPendingUpdates, UPDATE_MS);
    refreshPendingUpdates();
    refreshEventsSheet();
    aiSet(50, false);
    if (window.GMFixtureFormationUi && typeof window.GMFixtureFormationUi.init === 'function') {
        window.GMFixtureFormationUi.init({
            formationsUrl: FORMATIONS_URL,
            withTabSwitcher: false,
            autoLoad: true,
            viewerSide: USER_SIDE
        });
    }
}());

(function () {
    'use strict';

    // Local escapeHtml — this IIFE is separate from the main one (SIP-0209 fix:
    // openSubModal referenced escapeHtml from the other scope → ReferenceError).
    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    var cfg = window.GM_LIVE_CONFIG || {};
    var I18N = cfg.labels || {};
    var rosterUrl = String(cfg.rosterUrl || '');
    var subUrl = String(cfg.subUrl || '');
    var csrf = String(cfg.csrfToken || '');
    var csrfName = String(cfg.csrfParam || '_csrf');

    var selectedOut = null;
    var subPairs = [], subRoster = null, subSending = false, subRequestId = null, subLoadVersion = 0;

    function playerCard(p, side) {
        var freshColor = p.freshness >= 80 ? 'var(--accent-green)' : (p.freshness >= 55 ? 'var(--gold)' : 'var(--accent-red)');
        var condition = p.condition != null && Number.isFinite(Number(p.condition)) ? Math.max(0, Math.min(100, Number(p.condition))) : null;
        var conditionColor = condition === null ? 'var(--text-secondary)' : (condition >= 80 ? 'var(--accent-green)' : (condition >= 30 ? 'var(--gold)' : 'var(--accent-red)'));
        var posColors = { GK: '#ea580c', DF: '#2563eb', MF: '#16a34a', FW: '#b91c1c' };
        var posColor = posColors[p.position] || '#94a3b8';
        var formVal = (p.form !== undefined && p.form !== null) ? p.form : '—';
        var injured = !!p.injured;
        var yellowCarded = !!p.yellow_carded;
        var redCarded = !!p.red_carded;
        var injuryLabel = I18N.injured || 'Injured';
        var yellowLabel = I18N.yellowCard || 'Yellow card';
        var redLabel = I18N.redCard || 'Red card';
        var stateClass = redCarded ? ' is-red-carded' : (injured ? ' is-injured' : (yellowCarded ? ' is-yellow-carded' : ''));
        return '<button type="button" class="sub-player-card' + stateClass + '" data-id="' + Number(p.id) + '" data-side="' + side + '" data-name="' + escapeHtml(p.name) + '" data-disabled="' + (redCarded || p.pending ? '1' : '0') + '" aria-pressed="false">'
            + '<div class="sub-player-row">'
            + '<span class="text-gold small">' + escapeHtml(p.number || '') + '</span>'
            + '<span class="sub-pos-pill" style="background:' + posColor + '22;color:' + posColor + '">' + escapeHtml(p.position) + '</span>'
            + '<span class="sub-player-name">' + escapeHtml(p.name) + '</span>'
            + (injured ? '<span class="sub-player-injury" title="' + escapeHtml(injuryLabel) + '">🚑</span>' : '')
            + (yellowCarded && !redCarded ? '<span class="sub-player-booking" title="' + escapeHtml(yellowLabel) + '">🟨</span>' : '')
            + (redCarded ? '<span class="sub-player-booking" title="' + escapeHtml(redLabel) + '">🟥</span>' : '')
            + '<span class="sub-pair-number"></span><span class="sub-player-skill">' + escapeHtml(p.natural_overall || '—') + '</span>'
            + '</div>'
            + '<div class="sub-player-meta">'
            + '<span class="sub-player-fresh" style="color:' + freshColor + '">' + escapeHtml(I18N.freshnessShort) + ' ' + escapeHtml(p.freshness) + '%</span>'
            + '<span class="sub-player-condition" style="color:' + conditionColor + '" title="' + escapeHtml(I18N.conditionLabel || 'Condition') + '">' + escapeHtml(I18N.conditionShort || 'Cond.') + ' ' + (condition === null ? '—' : condition + '%') + '</span>'
            + '<span class="sub-player-form">' + escapeHtml(I18N.formShort) + ' ' + escapeHtml(formVal) + '</span>'
            + (injured ? '<span class="sub-player-injury-label">' + escapeHtml(injuryLabel) + '</span>' : '')
            + (yellowCarded && !redCarded ? '<span class="sub-player-booking-label is-yellow">' + escapeHtml(yellowLabel) + '</span>' : '')
            + (redCarded ? '<span class="sub-player-booking-label is-red">' + escapeHtml(redLabel) + '</span>' : '')
            + '</div>'
            + '</button>';
    }

    function subMessage(message, error) {
        var node = document.getElementById('sub-modal-message');
        node.textContent = message || '';
        node.classList.toggle('text-danger', !!error);
    }

    function subPairRow(pair, index, pending) {
        var label = String(I18N.removeSubPair || '').replace('{out}', pair.out.name).replace('{in}', pair.in.name);
        return '<div class="sub-pair-row" data-pair-index="' + index + '">'
            + '<span class="sub-pair-name">' + escapeHtml(pair.out.name) + '</span>'
            + '<span class="sub-pair-connector"><i class="bi bi-arrow-left" aria-hidden="true"></i>'
            + (pending ? '<i class="bi bi-clock" aria-hidden="true" title="' + escapeHtml(I18N.queuedSubs) + '"></i>'
                : '<button type="button" class="btn btn-outline-secondary sub-remove-pair" data-pair-index="' + index
                    + '" title="' + escapeHtml(label) + '" aria-label="' + escapeHtml(label) + '"' + (subSending ? ' disabled' : '')
                    + '><i class="bi bi-x-lg" aria-hidden="true"></i></button>')
            + '<i class="bi bi-arrow-right" aria-hidden="true"></i></span>'
            + '<span class="sub-pair-name">' + escapeHtml(pair.in.name) + '</span></div>';
    }

    function renderSubDraft() {
        var available = subRoster ? Number(subRoster.subs_remaining) : 0;
        document.getElementById('sub-modal-counter').textContent = subRoster ?
            String(I18N.substitutionsStatus || '').replace('{used}', subRoster.subs_used).replace('{max}', subRoster.max_subs)
                .replace('{pending}', subRoster.subs_pending).replace('{prepared}', subPairs.length) : '';
        document.getElementById('sub-selection-info').textContent = selectedOut ? I18N.selectIncoming : '';
        document.getElementById('sub-pairs').innerHTML = subPairs.map(function (pair, index) { return subPairRow(pair, index, false); }).join('');
        var pending = subRoster ? subRoster.pending_substitutions || [] : [];
        document.getElementById('sub-pending-pairs').innerHTML = pending.map(function (pair, index) {
            return subPairRow({ out: { name: pair.out_name }, in: { name: pair.in_name } }, index, true);
        }).join('');
        var phaseAllowed = subRoster && ['first_half', 'half_time', 'second_half', 'extra_time_wait',
            'extra_time', 'extra_time_half_time', 'extra_time_second'].indexOf(subRoster.phase) !== -1;
        document.querySelectorAll('#starters-list .sub-player-card, #bench-list .sub-player-card').forEach(function (card) {
            var id = Number(card.getAttribute('data-id')), side = card.getAttribute('data-side');
            var paired = subPairs.findIndex(function (pair) { return pair.out.id === id || pair.in.id === id; });
            card.disabled = subSending || !phaseAllowed || card.getAttribute('data-disabled') === '1' || paired >= 0 ||
                subPairs.length >= available || (side === 'in' && !selectedOut);
            var selected = !!selectedOut && side === 'out' && selectedOut.id === id;
            card.setAttribute('aria-pressed', selected ? 'true' : 'false');
            card.classList.toggle('is-selected', selected);
            card.classList.toggle('is-paired', paired >= 0);
            var badge = card.querySelector('.sub-pair-number');
            if (badge) { badge.textContent = paired >= 0 ? String(paired + 1) : ''; }
        });
        var confirm = document.getElementById('sub-confirm-btn');
        confirm.disabled = subSending || !phaseAllowed || !subPairs.length || !!selectedOut || subPairs.length > available;
        confirm.textContent = subSending ? I18N.sending : String(I18N.confirmSubstitutions || '').replace('{count}', subPairs.length);
        document.querySelectorAll('#subModal [data-bs-dismiss="modal"]').forEach(function (button) { button.disabled = subSending; });
    }

    window.openSubModal = function () {
        if (subSending) { return; }
        selectedOut = null; subPairs = []; subRoster = null; subRequestId = null;
        var version = ++subLoadVersion;
        document.getElementById('starters-list').innerHTML = '<div class="text-muted-gm text-center py-3">' + escapeHtml(I18N.loading) + '</div>';
        document.getElementById('bench-list').innerHTML = '';
        subMessage('', false); renderSubDraft();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('subModal')).show();
        fetch(rosterUrl, { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) { throw new Error('Roster unavailable'); } return r.json(); })
            .then(function (data) {
                if (version !== subLoadVersion) { return; }
                if (!Array.isArray(data.starters) || !Array.isArray(data.bench)) { throw new Error('Invalid roster'); }
                subRoster = data;
                document.getElementById('starters-list').innerHTML = data.starters.map(function (p) { return playerCard(p, 'out'); }).join('') ||
                    '<div class="text-muted-gm">' + escapeHtml(I18N.noStarters) + '</div>';
                document.getElementById('bench-list').innerHTML = data.bench.map(function (p) { return playerCard(p, 'in'); }).join('') ||
                    '<div class="text-muted-gm">' + escapeHtml(I18N.noAvailablePlayers) + '</div>';
                renderSubDraft();
            }).catch(function () {
                if (version === subLoadVersion) { subMessage(I18N.rosterLoadError, true); }
            });
    };

    window.selectSubPlayer = function (card) {
        if (subSending || !subRoster || card.disabled || card.getAttribute('data-disabled') === '1') { return; }
        var side = card.getAttribute('data-side'), id = Number(card.getAttribute('data-id'));
        var player = { id: id, name: card.getAttribute('data-name') };
        if (side === 'out') { selectedOut = selectedOut && selectedOut.id === id ? null : player; }
        else if (side === 'in' && selectedOut) {
            subPairs.push({ out: selectedOut, in: player }); selectedOut = null;
        } else { return; }
        subRequestId = null; subMessage('', false); renderSubDraft();
    };

    window.removeSubPair = function (index) {
        if (subSending || !Number.isInteger(index) || index < 0 || index >= subPairs.length) { return; }
        subPairs.splice(index, 1); subRequestId = null; subMessage('', false); renderSubDraft();
    };

    window.confirmSub = function () {
        if (subSending || !subRoster || selectedOut || !subPairs.length || subPairs.length > Number(subRoster.subs_remaining)) { return; }
        if (!subRequestId) {
            var bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
            subRequestId = Array.from(bytes).map(function (value) { return value.toString(16).padStart(2, '0'); }).join('');
        }
        var pairs = subPairs.map(function (pair) { return { out_id: pair.out.id, in_id: pair.in.id }; });
        subSending = true; subMessage('', false); renderSubDraft();
        var body = encodeURIComponent(csrfName) + '=' + encodeURIComponent(csrf)
            + '&request_id=' + encodeURIComponent(subRequestId) + '&substitutions=' + encodeURIComponent(JSON.stringify(pairs));
        fetch(subUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                subSending = false;
                if (!data.success) { subMessage(data.message || I18N.error, true); renderSubDraft(); return; }
                var msg = document.getElementById('sub-msg');
                msg.textContent = data.message || I18N.substitutionScheduled;
                msg.style.display = 'block'; msg.style.color = 'var(--accent-green)';
                document.getElementById('subs-counter').textContent = data.subs_used + '/' + data.max_subs;
                document.getElementById('sub-btn').disabled = Number(data.subs_remaining) <= 0;
                bootstrap.Modal.getInstance(document.getElementById('subModal')).hide();
            }).catch(function () {
                subSending = false; subMessage(I18N.substitutionRetry, true); renderSubDraft();
            });
    };

    window._refreshSubCounters = function () {
        fetch(rosterUrl, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (data) {
            var counter = document.getElementById('subs-counter'), button = document.getElementById('sub-btn');
            if (counter && data.subs_used != null && data.max_subs != null) { counter.textContent = data.subs_used + '/' + data.max_subs; }
            if (button && data.subs_remaining != null) { button.disabled = Number(data.subs_remaining) <= 0; }
        }).catch(function () {});
    };
    function bindSubstitutionUiActions() {
        var modal = document.getElementById('subModal');
        if (modal) {
            modal.addEventListener('hide.bs.modal', function (event) { if (subSending) { event.preventDefault(); } });
            modal.addEventListener('hidden.bs.modal', function () {
                selectedOut = null; subPairs = []; subRoster = null; subRequestId = null; subLoadVersion++;
            });
        }
        var pairs = document.getElementById('sub-pairs');
        if (pairs) {
            pairs.addEventListener('click', function (event) {
                var button = event.target.closest('.sub-remove-pair');
                if (button) { window.removeSubPair(Number(button.getAttribute('data-pair-index'))); }
            });
        }
        var subBtn = document.getElementById('sub-btn');
        if (subBtn) {
            subBtn.addEventListener('click', function () { window.openSubModal(); });
        }

        var confirmBtn = document.getElementById('sub-confirm-btn');
        if (confirmBtn) {
            confirmBtn.addEventListener('click', function () { window.confirmSub(); });
        }

        ['starters-list', 'bench-list'].forEach(function (id) {
            var container = document.getElementById(id);
            if (!container) {
                return;
            }
            container.addEventListener('click', function (event) {
                var target = event.target;
                var card = target && target.closest ? target.closest('.sub-player-card') : null;
                if (!card) {
                    return;
                }
                if (card.getAttribute('data-disabled') === '1') {
                    return;
                }
                window.selectSubPlayer(card);
            });
        });
    }

    bindSubstitutionUiActions();
}());

/* SIP-0209 #9 + #10 — keep the screen awake and portrait-locked during a live match.
   Purely a viewing aid: does not touch the engine or the polling loop. */
(function () {
    const cfg = window.GM_LIVE_CONFIG || {};
    const STATUS_FINISHED = 2;
    let wakeLock = null;
    let released = false;

    function matchFinished() {
        return Number(cfg.fixtureStatus || 0) === STATUS_FINISHED;
    }

    async function acquire() {
        if (released || matchFinished()) { return; }
        if (!('wakeLock' in navigator)) { return; }
        if (document.visibilityState !== 'visible') { return; }
        try {
            wakeLock = await navigator.wakeLock.request('screen');
            wakeLock.addEventListener('release', function () { wakeLock = null; });
        } catch (e) { /* denied, low battery, or unsupported — silently ignore */ }
    }

    function releaseLock() {
        released = true;
        if (wakeLock) {
            try { wakeLock.release(); } catch (e) { /* noop */ }
            wakeLock = null;
        }
    }

    /* #10 — best-effort portrait lock. Only succeeds in an installed PWA or
       fullscreen; the manifest already declares portrait-primary for installs. */
    function lockOrientation() {
        try {
            if (screen.orientation && typeof screen.orientation.lock === 'function') {
                const p = screen.orientation.lock('portrait');
                if (p && typeof p.catch === 'function') { p.catch(function () {}); }
            }
        } catch (e) { /* not allowed outside fullscreen — ignore */ }
    }

    /* The wake lock is auto-dropped when the tab is hidden; re-acquire on return. */
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible' && !wakeLock) { acquire(); }
    });

    /* Release once the match ends (report CTA is switched to display:block at
       full time) so the screen is free to sleep again. */
    function watchFinish() {
        const cta = document.getElementById('match-report-cta');
        if (!cta) { return; }
        if (cta.style.display === 'block') { releaseLock(); return; }
        try {
            const mo = new MutationObserver(function () {
                if (cta.style.display === 'block') {
                    releaseLock();
                    mo.disconnect();
                }
            });
            mo.observe(cta, { attributes: true, attributeFilter: ['style'] });
        } catch (e) { /* no MutationObserver — lock simply persists until unload */ }
    }

    acquire();
    lockOrientation();
    watchFinish();
    window.addEventListener('pagehide', releaseLock);
}());
