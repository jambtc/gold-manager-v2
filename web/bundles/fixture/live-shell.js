/* SIP-0304 §3: live match on the approved live/replay layout (views/fixture/live.php).
 * Panel tabs and collapse, the commentary history toggle, the −/+ steppers that drive the
 * style and effort ranges read by live.js, and the timeline markers. */
(function () {
    'use strict';

    var shell = document.getElementById('live-shell');
    var MARKER_CLASS = { goal: 'is-goal', yellow_card: 'is-yellow', red_card: 'is-red', substitution: 'is-sub', half_time: 'is-break' };
    var markerList = document.getElementById('live-markers');
    var duration = markerList && markerList.getAttribute('data-duration') === '120' ? 120 : 90;

    function markerLeft(minute) {
        return Math.max(0, Math.min(100, minute / duration * 100));
    }

    function addMarker(ev) {
        var list = document.getElementById('live-markers');
        var cls = ev && MARKER_CLASS[ev.type];
        if (!list || !cls) { return; }
        var minute = Number(ev.type === 'half_time' ? 45 : ev.minute);
        if (!Number.isFinite(minute)) { return; }
        var id = ev.id ? String(ev.id) : '';
        if (id && list.querySelector('[data-event-id="' + id.replace(/[^0-9]/g, '') + '"]')) { return; }
        var item = document.createElement('li');
        item.className = 'gm-replay-marker ' + cls;
        item.setAttribute('data-minute', String(minute));
        if (id) { item.setAttribute('data-event-id', id.replace(/[^0-9]/g, '')); }
        item.style.left = markerLeft(minute) + '%';
        list.appendChild(item);
    }

    // Extra time stretches the track to 120': markers keep their minute.
    function setDuration(next) {
        next = Number(next) === 120 ? 120 : 90;
        if (next === duration) { return; }
        duration = next;
        document.querySelectorAll('#live-markers [data-minute]').forEach(function (item) {
            item.style.left = markerLeft(Number(item.getAttribute('data-minute'))) + '%';
        });
    }

    function bindTabs() {
        var tabs = Array.prototype.slice.call(document.querySelectorAll('#live-panel [role="tab"]'));
        function select(tab, focus) {
            tabs.forEach(function (t) {
                var on = t === tab;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
                var panel = document.getElementById(t.getAttribute('aria-controls'));
                if (panel) { panel.hidden = !on; }
            });
            if (focus) { tab.focus(); }
        }
        tabs.forEach(function (tab, index) {
            tab.addEventListener('click', function () { select(tab, false); });
            tab.addEventListener('keydown', function (event) {
                var next = null;
                if (event.key === 'ArrowRight') { next = tabs[(index + 1) % tabs.length]; }
                else if (event.key === 'ArrowLeft') { next = tabs[(index - 1 + tabs.length) % tabs.length]; }
                else if (event.key === 'Home') { next = tabs[0]; }
                else if (event.key === 'End') { next = tabs[tabs.length - 1]; }
                if (next) { event.preventDefault(); select(next, true); }
            });
        });
    }

    function bindPanelToggle() {
        var toggle = document.getElementById('live-panel-toggle');
        var panel = document.getElementById('live-panel');
        if (!toggle || !panel) { return; }
        toggle.addEventListener('click', function () {
            var open = toggle.getAttribute('aria-expanded') !== 'true';
            panel.hidden = !open;
            shell.classList.toggle('is-panel-collapsed', !open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            var label = toggle.getAttribute(open ? 'data-label-close' : 'data-label-open') || '';
            toggle.setAttribute('aria-label', label);
            toggle.setAttribute('title', label);
            // The 3D canvas follows its box: let it measure the new width.
            window.dispatchEvent(new Event('resize'));
        });
    }

    function bindTickerToggle() {
        var ticker = document.getElementById('tab-cronaca-panel');
        var toggle = document.getElementById('live-ticker-toggle');
        if (!ticker || !toggle) { return; }
        toggle.addEventListener('click', function () {
            var open = !ticker.classList.contains('is-expanded');
            ticker.classList.toggle('is-expanded', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            var text = toggle.querySelector('span');
            if (text) { text.textContent = toggle.getAttribute(open ? 'data-label-less' : 'data-label-more') || ''; }
        });
    }

    // Each stepper moves its hidden range by one notch and fires the same input/change events a
    // slider drag would, so live.js keeps sending the tactic and effort exactly as before.
    function bindSteppers() {
        document.querySelectorAll('[data-step-target]').forEach(function (button) {
            button.addEventListener('click', function () {
                var range = document.getElementById(button.getAttribute('data-step-target'));
                if (!range || range.disabled) { return; }
                var min = Number(range.min), max = Number(range.max);
                var next = Math.max(min, Math.min(max, Number(range.value) + Number(button.getAttribute('data-step'))));
                if (next === Number(range.value)) { return; }
                range.value = String(next);
                range.dispatchEvent(new Event('input', { bubbles: true }));
                range.dispatchEvent(new Event('change', { bubbles: true }));
            });
        });
        syncStepperLimits();
        document.querySelectorAll('#live-style-slider, #live-effort-slider').forEach(function (range) {
            range.addEventListener('input', syncStepperLimits);
        });
    }

    function syncStepperLimits() {
        document.querySelectorAll('[data-step-target]').forEach(function (button) {
            var range = document.getElementById(button.getAttribute('data-step-target'));
            if (!range) { return; }
            var step = Number(button.getAttribute('data-step'));
            var atEnd = step < 0 ? Number(range.value) <= Number(range.min) : Number(range.value) >= Number(range.max);
            button.disabled = range.disabled || atEnd;
        });
    }

    window.GMLiveShell = { addMarker: addMarker, setDuration: setDuration, syncSteppers: syncStepperLimits };
    if (!shell) { return; }
    bindTabs();
    bindPanelToggle();
    bindTickerToggle();
    bindSteppers();
}());
