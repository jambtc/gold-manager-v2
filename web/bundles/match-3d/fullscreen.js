/* Issue #146: full-screen match view, shared by the live and the replay.
 *
 * A button next to the camera switch puts the pitch stage (.gm-replay-stage) in full
 * screen. Over the scene it shows a score bug (top left: team colours, names, score,
 * minute) and the latest commentary lines (bottom), mirrored from the page: the score
 * and the commentary keep coming from live.js / replay.js, this file only copies them.
 * Where the Fullscreen API is missing or refused (iPhone) the stage fills the window
 * instead. Leaving full screen changes nothing else: the match keeps its minute. */
(function (w, d) {
    'use strict';

    var LINES = 3;
    var COLOR = /^#[0-9a-f]{3,8}$/i;

    // Three-letter tag for the compact bug: first word of three or more letters.
    function abbr(name) {
        var clean = String(name || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        var words = clean.split(/[^A-Za-z0-9]+/).filter(Boolean);
        var long = words.filter(function (x) { return x.length >= 3; });
        var pick = (long[0] || words[0] || '').slice(0, 3);
        return pick.toUpperCase();
    }

    function lineups() {
        var pitch = d.getElementById('match-pitch');
        try { return JSON.parse(pitch ? pitch.getAttribute('data-lineups') || '{}' : '{}') || {}; } catch (e) { return {}; }
    }

    function text(id) {
        var n = d.getElementById(id);
        return n ? n.textContent.trim() : '';
    }

    function teamRow(side, team) {
        var row = d.createElement('div');
        row.className = 'gm-fs-team gm-fs-team-' + side;
        var chip = d.createElement('span');
        chip.className = 'gm-fs-kit';
        chip.setAttribute('aria-hidden', 'true');
        var kit = team.kit || {};
        var a = COLOR.test(kit.kit_left || '') ? kit.kit_left : '';
        var b = COLOR.test(kit.kit_right || '') ? kit.kit_right : a;
        if (a) { chip.style.background = 'linear-gradient(90deg,' + a + ' 50%,' + b + ' 50%)'; }
        var full = d.createElement('span');
        full.className = 'gm-fs-name';
        full.textContent = team.team_name || '';
        var short = d.createElement('span');
        short.className = 'gm-fs-abbr';
        short.textContent = abbr(team.team_name);
        short.setAttribute('aria-hidden', 'true');
        var score = d.createElement('span');
        score.className = 'gm-fs-goals';
        score.setAttribute('data-fs-score', side);
        row.appendChild(chip); row.appendChild(full); row.appendChild(short); row.appendChild(score);
        return row;
    }

    // Names from the score band of the page (always there), colours from the lineups.
    function bandName(side) {
        var n = d.querySelector('.gm-replay-team-' + side + ' .gm-replay-team-name');
        return n ? n.textContent.trim() : '';
    }

    function buildBug(stage) {
        var teams = lineups();
        ['home', 'away'].forEach(function (side) {
            teams[side] = teams[side] || {};
            teams[side].team_name = bandName(side) || teams[side].team_name || '';
        });
        var bug = d.createElement('div');
        bug.className = 'gm-fs-bug';
        var rows = d.createElement('div');
        rows.className = 'gm-fs-rows';
        rows.appendChild(teamRow('home', teams.home));
        rows.appendChild(teamRow('away', teams.away));
        var clock = d.createElement('div');
        clock.className = 'gm-fs-clock';
        bug.appendChild(rows);
        bug.appendChild(clock);
        stage.appendChild(bug);
        return bug;
    }

    function buildFeed(stage, label) {
        var feed = d.createElement('div');
        feed.className = 'gm-fs-feed';
        feed.setAttribute('aria-label', label);
        stage.appendChild(feed);
        return feed;
    }

    function syncBug(bug) {
        bug.querySelector('[data-fs-score="home"]').textContent = text('home-score') || '0';
        bug.querySelector('[data-fs-score="away"]').textContent = text('away-score') || '0';
        // the clock is redrawn by live.js / replay.js: read its whole text ("29'", "45+2'")
        var minute = text('match-clock').replace(/\s+/g, '');
        if (minute !== '' && minute.slice(-1) !== '\'') { minute += '\''; }
        bug.querySelector('.gm-fs-clock').textContent = minute;
    }

    // A description longer than its line scrolls left like a TV ticker: it waits so the start
    // can be read, moves slowly, rests at the end, then starts again. Short ones stay still.
    var TICKER = { wait: 2500, speed: 32, rest: 2000 }; // ms, px per second, ms

    function reduceMotion() {
        return !!(w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    function wrapTicker(line) {
        var desc = line.querySelector('.event-description');
        if (!desc) { return; }
        var run = d.createElement('span');
        run.className = 'gm-fs-run';
        while (desc.firstChild) { run.appendChild(desc.firstChild); }
        desc.appendChild(run);
        desc.title = run.textContent.trim();
    }

    function startTickers(feed) {
        feed.querySelectorAll('.gm-fs-run').forEach(function (run) {
            if (run.gmTicker) { run.gmTicker.cancel(); run.gmTicker = null; }
            var box = run.parentNode;
            box.classList.remove('is-long');
            if (reduceMotion() || typeof run.animate !== 'function') { return; }
            box.classList.add('is-long');
            var over = box.scrollWidth - box.clientWidth;
            if (over <= 4) { box.classList.remove('is-long'); return; }
            var move = over / TICKER.speed * 1000, total = TICKER.wait + move + TICKER.rest;
            var end = 'translateX(-' + over + 'px)';
            run.gmTicker = run.animate([
                { transform: 'translateX(0)', offset: 0 },
                { transform: 'translateX(0)', offset: TICKER.wait / total },
                { transform: end, offset: (TICKER.wait + move) / total },
                { transform: end, offset: 1 }
            ], { duration: total, iterations: Infinity, easing: 'linear' });
        });
    }

    // The newest lines sit first in #event-log: copy them, newest at the bottom. The copy is
    // redrawn only when the lines change (a new one, or a description filled in later), so a
    // minute tick never restarts a ticker; a new line restarts them all from the start.
    function syncFeed(feed) {
        var log = d.getElementById('event-log');
        var items = log ? Array.prototype.slice.call(log.querySelectorAll(':scope > .event-item'), 0, LINES) : [];
        // replay lines carry no event id: their text tells them apart
        var sig = items.map(function (it) { return (it.getAttribute('data-event-id') || '') + ':' + it.textContent; }).join('|');
        if (sig === feed.getAttribute('data-sig')) { return; }
        feed.setAttribute('data-sig', sig);
        var newest = items.length ? (items[0].getAttribute('data-event-id') || items[0].textContent) : '';
        var fresh = newest !== '' && newest !== feed.getAttribute('data-newest');
        feed.setAttribute('data-newest', newest);
        feed.textContent = '';
        items.reverse().forEach(function (item, i, all) {
            var copy = item.cloneNode(true);
            copy.removeAttribute('id');
            copy.querySelectorAll('[id]').forEach(function (n) { n.removeAttribute('id'); });
            // live.js flashes a new line with a faint inline background: keep the solid panel
            copy.style.animation = '';
            copy.style.background = '';
            copy.style.transition = '';
            copy.classList.add('gm-fs-line');
            // only a line that just arrived slides in; a minute tick redraws without motion
            if (fresh && i === all.length - 1) { copy.classList.add('is-new'); }
            wrapTicker(copy);
            feed.appendChild(copy);
        });
        feed.hidden = items.length === 0;
        startTickers(feed);
    }

    function nativeElement() {
        return d.fullscreenElement || d.webkitFullscreenElement || null;
    }

    function mount(host) {
        var group = host && host.querySelector('.match3d-cams');
        var stage = host && host.closest('.gm-replay-stage');
        if (!group || !stage || group.querySelector('.match3d-fs')) { return null; }
        var labelOn = host.getAttribute('data-fs-enter') || 'Full screen';
        var labelOff = host.getAttribute('data-fs-exit') || 'Exit full screen';

        var btn = d.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-sm btn-outline-secondary match3d-cam match3d-fs';
        var icon = d.createElement('i');
        icon.setAttribute('aria-hidden', 'true');
        var label = d.createElement('span');
        label.className = 'match3d-fs-label';
        btn.appendChild(icon); btn.appendChild(label);
        group.appendChild(btn);

        var bug = buildBug(stage);
        var feed = buildFeed(stage, host.getAttribute('data-fs-feed') || '');
        var pending = false;

        function isOn() { return stage.classList.contains('is-fullscreen'); }

        function sync() {
            pending = false;
            if (!isOn()) { return; }
            syncBug(bug);
            syncFeed(feed);
        }

        function schedule() {
            if (pending || !isOn()) { return; }
            pending = true;
            (w.requestAnimationFrame || w.setTimeout)(sync);
        }

        function paint(on) {
            stage.classList.toggle('is-fullscreen', on);
            d.documentElement.classList.toggle('gm-match-fs-open', on);
            btn.setAttribute('aria-pressed', String(on));
            icon.className = 'bi ' + (on ? 'bi-fullscreen-exit' : 'bi-fullscreen');
            label.textContent = on ? labelOff : labelOn;
            btn.title = on ? labelOff : labelOn;
            if (on) { sync(); } else { feed.textContent = ''; feed.removeAttribute('data-newest'); feed.removeAttribute('data-sig'); }
        }

        function fallback() {
            stage.classList.add('is-fs-fallback');
            paint(true);
        }

        function enter() {
            var req = stage.requestFullscreen || stage.webkitRequestFullscreen;
            if (!req) { fallback(); return; }
            try {
                var p = req.call(stage);
                if (p && typeof p.catch === 'function') { p.catch(fallback); }
            } catch (e) { fallback(); }
        }

        function leave() {
            if (nativeElement() === stage) {
                var exit = d.exitFullscreen || d.webkitExitFullscreen;
                if (exit) { try { var p = exit.call(d); if (p && p.catch) { p.catch(function () {}); } } catch (e) { /* already out */ } }
                return;
            }
            stage.classList.remove('is-fs-fallback');
            paint(false);
            btn.focus();
        }

        function onChange() {
            if (nativeElement() === stage) { paint(true); return; }
            if (!stage.classList.contains('is-fs-fallback') && isOn()) { paint(false); }
        }

        btn.addEventListener('click', function () { if (isOn()) { leave(); } else { enter(); } });
        d.addEventListener('fullscreenchange', onChange);
        d.addEventListener('webkitfullscreenchange', onChange);
        // a turned phone or a resized window changes the line width: measure the tickers again
        w.addEventListener('resize', function () { if (isOn()) { startTickers(feed); } });
        d.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && stage.classList.contains('is-fs-fallback')) { leave(); }
        });

        if (w.MutationObserver) {
            var obs = new w.MutationObserver(schedule);
            ['score-text', 'match-clock', 'event-log'].forEach(function (id) {
                var n = d.getElementById(id);
                if (n) { obs.observe(n, { childList: true, subtree: true, characterData: true }); }
            });
        }
        paint(false);
        return { enter: enter, leave: leave, isOn: isOn, sync: sync };
    }

    w.GMMatchFullscreen = { mount: mount, abbr: abbr };
})(window, document);
