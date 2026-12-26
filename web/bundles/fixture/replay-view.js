/*
 * SIP-0304 §3: layout of the manager replay (views/fixture/replay.php).
 * Timeline markers revealed as the replay reaches them (no spoiler), read-only lineup with the
 * marks earned so far, one-line commentary that opens, right panel tabs and collapse.
 * replay.js drives the clock and calls onEvent/reset; live-replay-common.js calls onLineups.
 */
(function (w, d) {
    'use strict';

    var shell = d.getElementById('replay-shell');
    if (!shell) { return; }

    var cfg = w.GM_REPLAY_CONFIG || {};
    var labels = cfg.labels || {};
    var eventLabels = cfg.eventLabels || {};
    var teamNames = cfg.teams || {};
    var playerUrl = typeof cfg.playerUrl === 'string' ? cfg.playerUrl : '';
    var clock = w.GMMatchClock;
    var ROLE_ORDER = { GK: 0, DF: 1, MF: 2, FW: 3 };
    var MARKER_CLASS = {
        goal: 'is-goal', yellow_card: 'is-yellow', red_card: 'is-red', substitution: 'is-sub',
        half_time: 'is-break', extra_time_start: 'is-break'
    };

    var markersEl = d.getElementById('replay-markers');
    var fieldEl = d.getElementById('replay-lineup-field');
    var outEl = d.getElementById('replay-lineup-out');
    var outTitleEl = d.getElementById('replay-lineup-out-title');

    var teams = { home: { players: [] }, away: { players: [] } };
    var side = cfg.viewerSide === 'away' ? 'away' : 'home';
    var marks = {};
    var outPlayers = { home: [], away: [] };

    function minuteText(ev) {
        var text = clock ? clock.format(ev.minute, ev.added_minute) : String(ev.minute || 0);
        return text + '\'';
    }
    function findPlayer(teamSide, playerId) {
        var list = (teams[teamSide] && teams[teamSide].players) || [];
        for (var i = 0; i < list.length; i++) {
            if (Number(list[i].player_id) === Number(playerId)) { return list[i]; }
        }
        return null;
    }
    function playerName(ev) {
        if (ev.player_name) { return String(ev.player_name); }
        var player = ev.player_id ? findPlayer(ev.team_side, ev.player_id) : null;
        return player ? String(player.name || '') : '';
    }
    function markFor(playerId) {
        var key = String(playerId);
        if (!marks[key]) { marks[key] = { goals: 0, yellow: 0, red: false }; }
        return marks[key];
    }

    function addMarker(ev, percent) {
        var cls = MARKER_CLASS[ev.type];
        if (!cls || !markersEl) { return; }
        var parts = [minuteText(ev), eventLabels[ev.type] || ev.type];
        if (cls !== 'is-break') {
            var team = teamNames[ev.team_side];
            var name = ev.type === 'substitution' && ev.sub_in ? String(ev.sub_in.name || '') : playerName(ev);
            if (name) { parts.push(name); }
            if (team) { parts.push(team); }
        }
        var text = parts.join(' · ');
        var item = d.createElement('li');
        item.className = 'gm-replay-marker ' + cls;
        item.style.left = Math.max(0, Math.min(100, Number(percent) || 0)) + '%';
        item.title = text;
        var hidden = d.createElement('span');
        hidden.className = 'visually-hidden';
        hidden.textContent = text;
        item.appendChild(hidden);
        markersEl.appendChild(item);
    }

    function slotHtmlParts(player, mark) {
        var marksHtml = '';
        if (mark) {
            for (var g = 0; g < mark.goals; g++) {
                marksHtml += '<i class="bi bi-record-circle-fill gm-ev-icon gm-ev-goal" aria-hidden="true"></i>';
            }
            if (mark.red) {
                marksHtml += '<span class="gm-ev-card gm-ev-card-red" aria-hidden="true"></span>';
            } else if (mark.yellow) {
                marksHtml += '<span class="gm-ev-card gm-ev-card-yellow" aria-hidden="true"></span>';
            }
        }
        return marksHtml;
    }

    function buildSlot(player, extraNote) {
        var mark = marks[String(player.player_id)] || null;
        var item = d.createElement('li');
        var id = Number(player.player_id) || 0;
        var slot = d.createElement(id > 0 && playerUrl ? 'a' : 'div');
        slot.className = 'gm-replay-slot' + (mark && mark.red ? ' is-sent-off' : '');
        var role = String(player.position || '');
        var name = String(player.name || '');
        var described = [name, role];
        if (mark && mark.goals) { described.push((labels.goalBy || 'Goal') + (mark.goals > 1 ? ' ×' + mark.goals : '')); }
        if (mark && mark.red) { described.push(labels.redCard || 'Red card'); }
        else if (mark && mark.yellow) { described.push(labels.yellowCard || 'Yellow card'); }
        if (extraNote) { described.push(extraNote); }
        if (slot.tagName === 'A') {
            slot.href = playerUrl.replace('__ID__', String(id));
            slot.setAttribute('aria-label', described.join(', ') + ' — ' + (labels.openPlayer || ''));
        } else {
            slot.setAttribute('aria-label', described.join(', '));
        }
        slot.title = described.join(' · ');

        var roleEl = d.createElement('span');
        roleEl.className = 'gm-replay-slot-role';
        roleEl.textContent = role + (player.number ? ' · ' + player.number : '');
        roleEl.setAttribute('aria-hidden', 'true');
        var nameEl = d.createElement('span');
        nameEl.className = 'gm-replay-slot-name';
        nameEl.textContent = name;
        nameEl.setAttribute('aria-hidden', 'true');
        var marksHtml = slotHtmlParts(player, mark);
        if (marksHtml) {
            var marksEl = d.createElement('span');
            marksEl.className = 'gm-replay-slot-marks';
            marksEl.innerHTML = marksHtml;
            roleEl.appendChild(marksEl);
        }
        slot.appendChild(roleEl);
        slot.appendChild(nameEl);
        item.appendChild(slot);
        return item;
    }

    function sortedPlayers(list) {
        return list.slice().sort(function (a, b) {
            var ra = ROLE_ORDER[a.position] != null ? ROLE_ORDER[a.position] : 9;
            var rb = ROLE_ORDER[b.position] != null ? ROLE_ORDER[b.position] : 9;
            if (ra !== rb) { return ra - rb; }
            return (Number(a.number) || 99) - (Number(b.number) || 99);
        });
    }

    function render() {
        if (!fieldEl) { return; }
        fieldEl.textContent = '';
        var players = (teams[side] && Array.isArray(teams[side].players)) ? teams[side].players : [];
        sortedPlayers(players).forEach(function (player) { fieldEl.appendChild(buildSlot(player)); });
        if (outEl) {
            outEl.textContent = '';
            outPlayers[side].forEach(function (entry) {
                outEl.appendChild(buildSlot(entry.player, (labels.substitutedAt || '') + ' ' + entry.minute));
            });
            var empty = outPlayers[side].length === 0;
            outEl.hidden = empty;
            if (outTitleEl) { outTitleEl.hidden = empty; }
        }
    }

    function onEvent(ev, percent) {
        if (!ev) { return; }
        addMarker(ev, percent);
        if (ev.type === 'goal' && ev.player_id) { markFor(ev.player_id).goals++; }
        if (ev.type === 'yellow_card' && ev.player_id) { markFor(ev.player_id).yellow++; }
        if (ev.type === 'red_card' && ev.player_id) { markFor(ev.player_id).red = true; }
        if (ev.type === 'substitution' && ev.sub_out_id && (ev.team_side === 'home' || ev.team_side === 'away')) {
            var leaving = findPlayer(ev.team_side, ev.sub_out_id);
            if (leaving) {
                outPlayers[ev.team_side].push({ player: Object.assign({}, leaving), minute: minuteText(ev) });
            }
        }
        render();
    }

    function reset() {
        if (markersEl) { markersEl.textContent = ''; }
        marks = {};
        outPlayers = { home: [], away: [] };
        render();
    }

    function onLineups(nextTeams) {
        if (!nextTeams) { return; }
        teams = {
            home: { players: (nextTeams.home && nextTeams.home.players) || [] },
            away: { players: (nextTeams.away && nextTeams.away.players) || [] }
        };
        render();
    }

    // Team switch of the lineup bar.
    d.querySelectorAll('[data-lineup-side]').forEach(function (button) {
        button.addEventListener('click', function () {
            side = button.getAttribute('data-lineup-side') === 'away' ? 'away' : 'home';
            d.querySelectorAll('[data-lineup-side]').forEach(function (other) {
                other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
            });
            render();
        });
    });

    // One-line commentary that opens on the full history.
    var ticker = d.getElementById('replay-ticker');
    var tickerToggle = d.getElementById('replay-ticker-toggle');
    if (ticker && tickerToggle) {
        tickerToggle.addEventListener('click', function () {
            var expanded = !ticker.classList.contains('is-expanded');
            ticker.classList.toggle('is-expanded', expanded);
            tickerToggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            var label = tickerToggle.querySelector('span');
            if (label) {
                label.textContent = tickerToggle.getAttribute(expanded ? 'data-label-less' : 'data-label-more') || '';
            }
            if (!expanded) {
                var log = d.getElementById('event-log');
                if (log) { log.scrollTop = 0; }
            }
        });
    }

    // Right panel: closes to give the pitch the whole width.
    var panel = d.getElementById('replay-panel');
    var panelToggle = d.getElementById('replay-panel-toggle');
    if (panel && panelToggle) {
        panelToggle.addEventListener('click', function () {
            var collapse = !shell.classList.contains('is-panel-collapsed');
            shell.classList.toggle('is-panel-collapsed', collapse);
            panel.hidden = collapse;
            panelToggle.setAttribute('aria-expanded', collapse ? 'false' : 'true');
            var label = panelToggle.getAttribute(collapse ? 'data-label-open' : 'data-label-close') || '';
            panelToggle.setAttribute('aria-label', label);
            panelToggle.title = label;
            w.dispatchEvent(new Event('resize'));
        });
    }

    // Panel tabs, with arrow keys between them.
    var tabs = Array.prototype.slice.call(d.querySelectorAll('.gm-replay-tabs [role="tab"]'));
    function selectTab(tab, focus) {
        tabs.forEach(function (other) {
            var selected = other === tab;
            other.setAttribute('aria-selected', selected ? 'true' : 'false');
            other.tabIndex = selected ? 0 : -1;
            var view = d.getElementById(other.getAttribute('aria-controls'));
            if (view) { view.hidden = !selected; }
        });
        if (focus) { tab.focus(); }
    }
    tabs.forEach(function (tab, index) {
        tab.addEventListener('click', function () { selectTab(tab, false); });
        tab.addEventListener('keydown', function (event) {
            if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') { return; }
            event.preventDefault();
            var step = event.key === 'ArrowRight' ? 1 : -1;
            selectTab(tabs[(index + step + tabs.length) % tabs.length], true);
        });
    });

    // Cursor: the timeline is a slider (click, drag, arrows, Page Up/Down, Home/End).
    var trackWrap = d.getElementById('replay-track-wrap');
    var track = d.getElementById('replay-track');
    var fill = d.getElementById('match-progress-bar');
    var cursor = { now: 0, max: 90 };
    function onTick(now, max, text) {
        cursor.now = Number(now) || 0;
        cursor.max = Math.max(1, Number(max) || 90);
        if (!track) { return; }
        track.setAttribute('aria-valuemax', String(cursor.max));
        track.setAttribute('aria-valuenow', String(cursor.now));
        track.setAttribute('aria-valuetext', text || (cursor.now + '\''));
    }
    function seek(minute) {
        if (typeof w.seekReplay === 'function') { w.seekReplay(minute); }
    }
    function minuteAt(clientX) {
        var rect = track.getBoundingClientRect();
        var ratio = rect.width > 0 ? (clientX - rect.left) / rect.width : 0;
        return Math.round(Math.max(0, Math.min(1, ratio)) * cursor.max);
    }
    if (trackWrap && track) {
        var dragging = false;
        trackWrap.addEventListener('pointerdown', function (event) {
            if (event.button !== 0) { return; }
            dragging = true;
            trackWrap.classList.add('is-dragging');
            trackWrap.setPointerCapture(event.pointerId);
            if (fill) { fill.style.width = (minuteAt(event.clientX) / cursor.max * 100) + '%'; }
        });
        trackWrap.addEventListener('pointermove', function (event) {
            if (dragging && fill) { fill.style.width = (minuteAt(event.clientX) / cursor.max * 100) + '%'; }
        });
        function endDrag(event, apply) {
            if (!dragging) { return; }
            dragging = false;
            trackWrap.classList.remove('is-dragging');
            if (apply) { seek(minuteAt(event.clientX)); track.focus({ preventScroll: true }); }
            else if (fill) { fill.style.width = (cursor.now / cursor.max * 100) + '%'; }
        }
        trackWrap.addEventListener('pointerup', function (event) { endDrag(event, true); });
        trackWrap.addEventListener('pointercancel', function (event) { endDrag(event, false); });
        track.addEventListener('keydown', function (event) {
            var steps = { ArrowRight: 1, ArrowUp: 1, ArrowLeft: -1, ArrowDown: -1, PageUp: 5, PageDown: -5 };
            var target = null;
            if (Object.prototype.hasOwnProperty.call(steps, event.key)) { target = cursor.now + steps[event.key]; }
            else if (event.key === 'Home') { target = 0; }
            else if (event.key === 'End') { target = cursor.max; }
            if (target === null) { return; }
            event.preventDefault();
            seek(Math.max(0, Math.min(cursor.max, target)));
        });
    }

    w.GMReplayView = { onEvent: onEvent, reset: reset, onLineups: onLineups, onTick: onTick };
    onTick(0, w.GMReplayEnd || 90, '0\'');
    if (w.GMCombiPitch && typeof w.GMCombiPitch.lineups === 'function') { onLineups(w.GMCombiPitch.lineups()); }
}(window, document));
