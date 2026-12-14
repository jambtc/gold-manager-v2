(function(w, d) {
    'use strict';
    var gm = w._gm, scene = null, hoverZone = null, generation = 0, release = function() {};
    var container = d.getElementById('formation-scene');
    if (!gm || !container) return;
    var zoneInput = d.getElementById('formation-zone'), detail = d.getElementById('formation-zone-detail');
    var textControls = d.getElementById('formation-text-controls');
    function refresh() {
        var selected = gm.tapSelection ? gm.tapSelection.ref : null;
        var selectedZone = selected && selected.type === 'zone' ? selected.zoneId : null;
        var best = gm.zoneHighlights || {};
        if (scene) scene.highlightZones(selectedZone, hoverZone, best.absolute || [], best.roleSafe || [], gm.staffOverlay);
        d.querySelectorAll('.formation-slot').forEach(function(button) {
            button.setAttribute('aria-pressed', String(Number(button.dataset.zone) === selectedZone));
        });
    }
    function hover(zone) {
        hoverZone = zone;
        var slot = gm.slotByZone[zone];
        if (detail) detail.textContent = zone ? gm.i18n.zone + ' ' + zone + (slot ? ' - ' + slot.name + ' - ' + slot.detail
            + ' - ' + gm.i18n.engine + ' ' + slot.score + (slot.roles.length ? ' - ' + slot.roles.join(', ') : '') : '') : '-';
        if (w.showFormationFit) w.showFormationFit(slot ? slot.player_id : null);
        refresh();
    }
    function clearScene() {
        generation++; release(); release = function() {};
        if (scene) { scene.dispose(); scene = null; }
    }
    function unavailable() {
        clearScene();
        container.hidden = true; d.getElementById('formation-scene-unavailable').hidden = false;
        if (textControls) { textControls.classList.remove('visually-hidden-focusable'); textControls.hidden = false; }
    }
    function build() {
        clearScene();
        container.hidden = true; d.getElementById('formation-scene-unavailable').hidden = true;
        if (textControls) textControls.hidden = true;
        var api = w.GMStaticPitch3D;
        if (!api || !api.available()) { unavailable(); return; }
        var current = ++generation;
        api.load(function() {
            if (current !== generation) return;
            container.hidden = false;
            try {
                scene = api.create(container, gm.slots || [], 64, { editable: true, reverse: true, positionKits: true,
                    quadrants: gm.quadrants, quadrantDelta: gm.quadrantDelta, onUnavailable: unavailable });
                var drag = null, ghost = null;
                function cancelDrag() {
                    drag = null;
                    if (ghost) { ghost.remove(); ghost = null; }
                    scene.canvas.classList.remove('formation-dragging');
                    hover(null);
                }
                scene.canvas.addEventListener('pointerdown', function(event) {
                    if (event.button !== 0 || gm.saving || gm.presetBusy || drag) return;
                    var zone = scene.pickZone(event.clientX, event.clientY);
                    if (!zone) return;
                    var ref = w.formationZoneRef(zone);
                    drag = { ref: ref, x: event.clientX, y: event.clientY, pointerId: event.pointerId, moved: false };
                });
                var finish = function(event) {
                    if (!drag || event.pointerId !== drag.pointerId) return;
                    var origin = drag; cancelDrag();
                    if (gm.activeRole) { w.selectZone(origin.ref.zoneId); refresh(); return; }
                    if (origin.moved || Math.hypot(event.clientX - origin.x, event.clientY - origin.y) > 8) {
                        var targetZone = scene.pickZone(event.clientX, event.clientY);
                        if (targetZone) { w.placePlayer(origin.ref, w.formationZoneRef(targetZone)); }
                        else if (event.target.closest && event.target.closest('#player-list-panel')) w.placePlayer(origin.ref, { type: 'list' });
                    } else {
                        w.tapSelect(origin.ref, null);
                    }
                    refresh();
                };
                var move = function(event) {
                    if (!drag || event.pointerId !== drag.pointerId || gm.activeRole || drag.ref.playerId <= 0) return;
                    if (!drag.moved && Math.hypot(event.clientX - drag.x, event.clientY - drag.y) <= 8) return;
                    drag.moved = true;
                    if (!ghost) {
                        var player = scene.playerPreview(drag.ref.playerId);
                        if (!player) return;
                        ghost = d.createElement('div'); ghost.className = 'formation-drag-preview'; ghost.setAttribute('aria-hidden', 'true');
                        var shirt = d.createElement('img'); shirt.src = player.image; shirt.alt = ''; shirt.draggable = false;
                        var name = d.createElement('span'); name.textContent = player.name;
                        ghost.append(shirt, name); d.body.appendChild(ghost);
                        scene.canvas.classList.add('formation-dragging');
                    }
                    ghost.style.left = event.clientX + 'px';
                    ghost.style.top = event.clientY + 'px';
                    hover(scene.pickZone(event.clientX, event.clientY));
                };
                var cancel = function(event) { if (drag && event.pointerId === drag.pointerId) cancelDrag(); };
                var escape = function(event) { if (event.key === 'Escape') cancelDrag(); };
                d.addEventListener('pointerup', finish);
                d.addEventListener('pointermove', move);
                d.addEventListener('pointercancel', cancel);
                d.addEventListener('keydown', escape);
                release = function() {
                    cancelDrag(); d.removeEventListener('pointerup', finish); d.removeEventListener('pointermove', move);
                    d.removeEventListener('pointercancel', cancel); d.removeEventListener('keydown', escape);
                };
                scene.canvas.addEventListener('pointermove', function(event) {
                    if (event.pointerType === 'mouse') hover(scene.pickZone(event.clientX, event.clientY));
                });
                scene.canvas.addEventListener('pointerleave', function() { hover(null); });
                scene.canvas.addEventListener('dragover', function(event) {
                    var zone = scene.pickZone(event.clientX, event.clientY);
                    if (zone) w.zoneDragOver(event, zone);
                });
                scene.canvas.addEventListener('dragleave', function() { hover(null); });
                scene.canvas.addEventListener('drop', function(event) {
                    var zone = scene.pickZone(event.clientX, event.clientY);
                    if (zone) w.dropOnZone(event, zone);
                });
                d.getElementById('formation-scene-unavailable').hidden = true;
                if (textControls) { textControls.classList.add('visually-hidden-focusable'); textControls.hidden = false; }
                refresh();
            } catch (error) { unavailable(); }
        }, unavailable);
    }
    d.getElementById('formation-zone-select').addEventListener('click', function() {
        var zone = Number(zoneInput.value); hover(zone); w.tapSelect(w.formationZoneRef(zone), null); refresh();
    });
    zoneInput.addEventListener('change', function() { hover(Number(zoneInput.value)); });
    d.querySelectorAll('.formation-slot').forEach(function(button) {
        button.addEventListener('click', function() { w.tapSelect(w.formationZoneRef(button.dataset.zone), button); refresh(); });
    });
    d.querySelectorAll('.gm-bench-player[draggable="true"]').forEach(function(item) {
        item.setAttribute('role', 'button'); item.setAttribute('tabindex', '0');
        item.addEventListener('keydown', function(event) {
            if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); item.click(); }
        });
    });
    w.GMFormationPitch = { refresh: refresh, hover: hover, rebuild: build };
    w.addEventListener('pagehide', clearScene);
    w.addEventListener('pageshow', function(event) { if (event.persisted) build(); });
    build();
}(window, document));
