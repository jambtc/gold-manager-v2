(function (w, d) {
    'use strict';

    function wire() {
        var source = d.getElementById('marking-config');
        if (!source) { return; }
        var config = JSON.parse(source.textContent), selected = null, selectedTarget = null, pending = false;
        var ownScene = null, opponentScene = null, generation = 0;
        var releaseDrag = function () {};
        var page = d.getElementById('marking-page'), status = d.getElementById('marking-status');
        var assignedOwn = config.markings.map(function (m) { return m.markerId; });
        var assignedOpponent = config.markings.map(function (m) { return m.targetId; });
        function message(text) { status.textContent = text || ''; }
        function showPitches(on) {
            page.querySelectorAll('.marking-pitch').forEach(function (pitch) { pitch.hidden = !on; });
        }
        // SIP-0307 lot 12: the next free slot says who is about to mark.
        function hintNextSlot() {
            var slot = d.getElementById('marking-next-slot');
            if (!slot) { return; }
            var marker = selected ? config.ownSlots.filter(function (p) { return p.player_id === selected; })[0] : null;
            slot.textContent = marker
                ? String(config.messages.chooseTarget || '').replace('{name}', marker.name)
                : (config.messages.freeSlot || '');
            if (slot.classList) { slot.classList.toggle('next', !!marker); }
        }
        function update() {
            hintNextSlot();
            if (ownScene) { ownScene.highlight(selected, assignedOwn); }
            if (opponentScene) { opponentScene.highlight(selectedTarget, assignedOpponent); }
            page.querySelectorAll('.marking-player').forEach(function (button) {
                var own = button.dataset.side === 'own', id = Number(button.dataset.playerId);
                button.setAttribute('aria-pressed', String(own ? selected === id : selectedTarget === id));
                button.dataset.assigned = String((own ? assignedOwn : assignedOpponent).indexOf(id) !== -1);
            });
        }
        function select(id) {
            if (!config.canEdit || pending || config.markerIds.indexOf(id) === -1) { return; }
            selected = selected === id ? null : id;
            message(''); update();
        }
        function request(url, values) {
            if (pending || !config.canEdit) { return; }
            pending = true; message('');
            var controls = Array.from(page.querySelectorAll('button'));
            var previous = controls.map(function (control) { return control.disabled; });
            controls.forEach(function (control) { control.disabled = true; });
            page.setAttribute('aria-busy', 'true');
            var body = new URLSearchParams(values);
            body.set(config.csrfParam, config.csrfToken);
            w.fetch(url, { method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' }, body: body.toString() })
                .then(function (response) { if (!response.ok) { throw new Error(); } return response.json(); })
                .then(function (result) {
                    if (result.success) { w.location.reload(); }
                    else { message(result.message || config.messages.error); }
                })
                .catch(function () { message(config.messages.network); })
                .finally(function () {
                    pending = false; page.removeAttribute('aria-busy');
                    controls.forEach(function (control, index) { control.disabled = previous[index]; });
                });
        }
        function assign(targetId) {
            if (!config.canEdit || pending || config.targetIds.indexOf(targetId) === -1) { return; }
            if (!selected) { message(config.messages.selectMarker); return; }
            var remaining = config.markings.filter(function (m) { return m.markerId !== selected && m.targetId !== targetId; });
            if (remaining.length >= 3) { message(config.messages.limit); return; }
            selectedTarget = targetId;
            update();
            request(config.assignUrl, { fixture_id: config.fixtureId, marker_id: selected, marked_id: targetId });
        }
        page.querySelectorAll('.marking-player').forEach(function (button) {
            button.addEventListener('click', function () {
                var id = Number(button.dataset.playerId);
                if (button.dataset.side === 'own') { select(id); } else { assign(id); }
            });
        });
        page.querySelectorAll('.marking-remove').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault(); var id = Number(form.dataset.markingId);
                if (!config.markings.some(function (m) { return m.id === id; })) { return; }
                var url = new URL(config.removeUrl, w.location.href); url.searchParams.set('id', id);
                request(url.toString(), { id: id });
            });
        });
        function unavailable() {
            generation++;
            releaseDrag(); releaseDrag = function () {};
            if (ownScene) { ownScene.dispose(); ownScene = null; }
            if (opponentScene) { opponentScene.dispose(); opponentScene = null; }
            showPitches(false);
            d.getElementById('marking-unavailable').hidden = false;
        }
        function activate() {
            var renderer = w.GMStaticPitch3D;
            if (!renderer || !renderer.available()) { unavailable(); return; }
            var current = ++generation;
            renderer.load(function () {
                if (current !== generation) { return; }
                showPitches(true);
                try {
                    ownScene = renderer.create(d.getElementById('marking-own-canvas'), config.ownSlots, config.gkZone,
                        { side: config.ownSide, reverse: true, onUnavailable: unavailable });
                    opponentScene = renderer.create(d.getElementById('marking-opponent-canvas'), config.opponentSlots, config.gkZone,
                        { side: config.ownSide === 'home' ? 'away' : 'home', onUnavailable: unavailable });
                    var down = null;
                    ownScene.canvas.addEventListener('pointerdown', function (event) {
                        if (event.button !== 0 || pending || !config.canEdit) { return; }
                        var id = ownScene.pick(event.clientX, event.clientY);
                        if (config.markerIds.indexOf(id) === -1) { return; }
                        select(id); down = { id: id, x: event.clientX, y: event.clientY };
                        ownScene.canvas.setPointerCapture(event.pointerId);
                    });
                    // Release may occur on the other canvas even when pointer capture is lost.
                    var finishDrag = function (event) {
                        if (!down) { return; }
                        var moved = Math.hypot(event.clientX - down.x, event.clientY - down.y) > 8;
                        if (moved) {
                            selected = down.id;
                            assign(opponentScene.pick(event.clientX, event.clientY));
                        }
                        down = null;
                    };
                    d.addEventListener('pointerup', finishDrag);
                    releaseDrag = function () { down = null; d.removeEventListener('pointerup', finishDrag); };
                    ownScene.canvas.addEventListener('pointercancel', function () { down = null; });
                    opponentScene.canvas.addEventListener('click', function (event) { assign(opponentScene.pick(event.clientX, event.clientY)); });
                    d.getElementById('marking-unavailable').hidden = true;
                    update();
                } catch (error) { unavailable(); }
            }, unavailable);
        }
        w.addEventListener('pagehide', unavailable);
        w.addEventListener('pageshow', function (event) { if (event.persisted) { activate(); } });
        update(); activate();
    }
    if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', wire); } else { wire(); }
}(window, document));
