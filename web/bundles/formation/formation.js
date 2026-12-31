// SIP-0242: extracted from the inline registerJs of views/formation/view.php.
// Data is provided by the view via window.GM_FORMATION (JSON data block read by JsonGlobalsAsset).
window._gm = Object.assign({ tapSelection: null, drag: null, activeRole: null }, window.GM_FORMATION || {});
window._gm.slotByZone = {};
window._gm.readResponse = async function(response) {
    var gm = window._gm;
    if (response.redirected || response.status === 401 || response.status === 403) {
        throw new Error(gm.i18n.sessionError);
    }
    var fallback = gm.i18n.responseError + ' (HTTP ' + response.status + ')';
    if (response.status >= 500 || !(response.headers.get('Content-Type') || '').includes('application/json')) {
        throw new Error(fallback);
    }
    var data;
    try { data = await response.json(); } catch (e) { throw new Error(fallback); }
    if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error(fallback);
    return data;
};
(function () {
    function bind() {
        var gm = window._gm, select = document.getElementById('auto-module'), modal = document.getElementById('personal-module-modal');
        if (!select || !modal) { return; }
        var mode = 'create', record = null, sending = false;
        var input = document.getElementById('personal-module-name'), error = document.getElementById('personal-module-error');
        var form = document.getElementById('personal-module-form'), confirm = document.getElementById('personal-module-confirm');
        function current() { return (gm.personalModules || []).find(function (m) { return 'custom:' + m.id === select.value; }); }
        function controls() {
            document.querySelectorAll('[data-module-action]').forEach(function (button) {
                button.disabled = sending || (button.dataset.moduleAction !== 'save' && !current());
            });
            var auto = document.getElementById('auto-lineup-btn');
            if (auto) { auto.disabled = sending || select.value === 'current'; }
        }
        function refresh(module, deleted) {
            var chosen = select.value, modules = gm.personalModules || [];
            if (deleted) { modules = modules.filter(function (m) { return Number(m.id) !== Number(record.id); }); }
            else { modules = modules.filter(function (m) { return Number(m.id) !== Number(module.id); }); modules.push(module); }
            modules.sort(function (a, b) { return a.name.localeCompare(b.name); }); gm.personalModules = modules;
            var group = document.getElementById('personal-module-options'); group.replaceChildren();
            modules.forEach(function (m) { var option = document.createElement('option'); option.value = 'custom:' + m.id; option.textContent = m.name; group.appendChild(option); });
            if (deleted && chosen === 'custom:' + record.id) {
                var option = select.querySelector('[value="current"]');
                if (!option) { option = document.createElement('option'); option.value = 'current'; option.textContent = gm.i18n.currentLayout; select.prepend(option); }
                select.value = 'current';
            } else { select.value = mode === 'create' ? 'custom:' + module.id : chosen; }
            controls();
        }
        document.querySelectorAll('[data-module-action]').forEach(function (button) {
            button.addEventListener('click', function () {
                if (sending || gm.saving) { return; }
                mode = button.dataset.moduleAction === 'save' ? 'create' : button.dataset.moduleAction;
                record = current(); if (mode !== 'create' && !record) { return; }
                input.value = mode === 'create' ? '' : record.name;
                input.disabled = mode === 'delete'; input.parentElement.querySelector('label').hidden = mode === 'delete'; input.hidden = mode === 'delete';
                confirm.textContent = mode === 'delete' ? gm.i18n.moduleDelete : (mode === 'replace' ? gm.i18n.moduleReplace : '');
                error.textContent = ''; bootstrap.Modal.getOrCreateInstance(modal).show();
            });
        });
        modal.addEventListener('shown.bs.modal', function () { if (!input.disabled) { input.focus(); } });
        modal.addEventListener('hide.bs.modal', function (event) { if (sending) { event.preventDefault(); } });
        select.addEventListener('change', controls); controls();
        form.addEventListener('submit', function (event) {
            event.preventDefault(); if (sending || gm.saving) { return; }
            var body = new URLSearchParams(); body.set(gm.csrfName, gm.csrfToken); body.set('mode', mode);
            body.set('name', input.value.trim()); body.set('formation_id', gm.formationId);
            if (record && mode !== 'create') { body.set('id', record.id); body.set('version', record.version); }
            sending = true; controls(); error.textContent = ''; document.getElementById('personal-module-submit').disabled = true;
            fetch(mode === 'delete' ? gm.moduleDeleteUrl : gm.moduleSaveUrl, { method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: body.toString() })
                .then(gm.readResponse).then(function (data) {
                    if (!data.success) { throw new Error(data.message || gm.i18n.moduleError); }
                    sending = false; refresh(data.module, mode === 'delete'); bootstrap.Modal.getInstance(modal).hide();
                }).catch(function (e) { error.textContent = e.message || gm.i18n.moduleError; })
                .finally(function () { sending = false; document.getElementById('personal-module-submit').disabled = false; controls(); });
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', bind); } else { bind(); }
})();
(window._gm.slots || []).forEach(function(slot) { window._gm.slotByZone[slot.zone] = slot; });
window.formationZoneRef = function(zoneId) {
    var slot = window._gm.slotByZone[zoneId];
    return { type: 'zone', zoneId: Number(zoneId), playerId: slot ? Number(slot.player_id) : 0 };
};



/* ── Core save ───────────────────────────────────────────────── */
window.saveSlot = function(zoneId, playerId, cb) {
    var gm   = window._gm;
    if (gm.saving || gm.presetBusy) return;
    gm.saving = true;
    var body = gm.csrfName + '=' + encodeURIComponent(gm.csrfToken)
             + '&formation_id=' + gm.formationId
             + '&zone=' + zoneId
             + '&player_id=' + (playerId || '');
    fetch(gm.saveUrl, {
        method  : 'POST',
        headers : { 'Content-Type': 'application/x-www-form-urlencoded' },
        body    : body
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        gm.saving = false;
        if (data.success) {
            if (cb) cb(data); else window.location.reload();
        } else {
            showBestLineupError(data.message || gm.i18n.saveError);
        }
    })
    .catch(function() { gm.saving = false; showBestLineupError(gm.i18n.networkError); });
};

/* ── Modalità assegnazione ruolo ─────────────────────────────── */
window.activateRoleMode = function(role) {
    var gm = window._gm;
    var roleLabels = { captain:'Capitano', penalty:'Rigorista', freekick:'Punizioni', corner:'Angoli' };
    var roleIcons  = { captain:'🛡', penalty:'⚽', freekick:'🎯', corner:'🚩' };

    if (gm.activeRole === role) {
        // second click on same role = cancel
        gm.activeRole = null;
        document.querySelectorAll('[id^="role-row-"]').forEach(function(el) {
            el.style.background = '';
            el.style.borderRadius = '';
        });
        var hint = document.getElementById('role-hint');
        if (hint) hint.style.display = 'none';
        return;
    }

    gm.activeRole = role;
    // highlight active role row
    document.querySelectorAll('[id^="role-row-"]').forEach(function(el) { el.style.background = ''; });
    var row = document.getElementById('role-row-' + role);
    if (row) { row.style.background = 'rgba(245,158,11,.12)'; row.style.borderRadius = '.4rem'; }

    var hint = document.getElementById('role-hint');
    if (hint) {
        hint.textContent = roleIcons[role] + ' Clicca un giocatore in campo per assegnarlo come ' + roleLabels[role];
        hint.style.display = 'block';
    }
};

/* ── Click sul campo in modalità assegnazione ruolo ──────────── */
window.selectZone = function(zoneId) {
    var gm = window._gm;
    if (!gm.activeRole) return;

    var playerId = window.formationZoneRef(zoneId).playerId;
    if (playerId > 0) {
        window.setRole(gm.activeRole, playerId);
    } else {
        var hint = document.getElementById('role-hint');
        if (hint) hint.textContent = '⚠️ Nessun giocatore in quella zona';
    }
};

/* ── Tap-to-select / tap-to-place (mobile) ───────────────────── */
window.tapSelect = function(ref, el) {
    var gm = window._gm;

    if (gm.activeRole) {
        if (ref.type === 'zone') window.selectZone(ref.zoneId);
        return;
    }

    var sel = gm.tapSelection;
    if (sel) {
        var sameElement = sel.ref.type === ref.type
            && sel.ref.zoneId === ref.zoneId
            && sel.ref.playerId === ref.playerId;
        if (sameElement) {
            window.clearTapSelection();
            return;
        }
        if (sel.ref.type === 'list' && ref.type === 'list') {
            window.setTapSelection(ref, el);
            return;
        }
        var placement = window.resolvePlacement(sel.ref, ref);
        window.clearTapSelection();
        if (placement) window.placePlayer(placement.source, placement.target);
        return;
    }

    window.setTapSelection(ref, el);
};

/* ── Decide source/target for a tap-to-place pair ────────────── */
window.resolvePlacement = function(refA, refB) {
    if (refA.type === 'list' && refB.type === 'zone') return { source: refA, target: refB };
    if (refA.type === 'zone' && refB.type === 'list') return { source: refB, target: refA };
    if (refA.type === 'zone' && refB.type === 'zone') {
        if (refA.playerId > 0 && refB.playerId === 0) return { source: refA, target: refB };
        if (refB.playerId > 0 && refA.playerId === 0) return { source: refB, target: refA };
        return { source: refA, target: refB };
    }
    return null;
};

/* ── Selection state + visual feedback ───────────────────────── */
window.setTapSelection = function(ref, el) {
    window.clearTapSelection();
    window._gm.tapSelection = { ref: ref, el: el };
    if (el) { el.classList.add('selected'); el.setAttribute('aria-pressed', 'true'); }
    window.updateSelectionStatus();
};

window.clearTapSelection = function() {
    var sel = window._gm.tapSelection;
    if (sel && sel.el) { sel.el.classList.remove('selected'); sel.el.setAttribute('aria-pressed', 'false'); }
    window._gm.tapSelection = null;
    window.updateSelectionStatus();
};

window.updateSelectionStatus = function() {
    if (window.GMFormationPitch) window.GMFormationPitch.refresh();
    var el = document.getElementById('selection-status');
    if (!el) return;
    var i18n = window._gm.i18n;
    if (window._gm.tapSelection) {
        el.innerHTML = '<div style="padding:.4rem .8rem;background:rgba(245,158,11,.1);border:1px solid var(--gold);border-radius:.5rem;font-size:.75rem;color:var(--gold)">'
            + '<i class="bi bi-check-circle"></i> ' + i18n.selected + ' - ' + i18n.tapHint + '</div>';
    } else {
        el.innerHTML = '<div style="padding:.4rem .8rem;background:rgba(255,255,255,.04);border:1px solid var(--border);border-radius:.5rem;font-size:.75rem;color:var(--text-secondary)">'
            + '<i class="bi bi-hand-index"></i> ' + i18n.tapHint + '</div>';
    }
};

/* ── Remove the selected pitch player back to the bench ──────── */
window.tapRemoveSelected = function() {
    var sel = window._gm.tapSelection;
    if (!sel || sel.ref.type !== 'zone' || sel.ref.playerId <= 0) return;
    window.saveSlot(sel.ref.zoneId, '');
};

/* ── Shared placement logic (drag&drop + tap-to-place) ───────── */
window.placePlayer = function(source, target) {
    if (!source || !target) return;

    if (source.type === 'zone' && target.type === 'list') {
        if (source.playerId > 0) window.saveSlot(source.zoneId, '');
        return;
    }

    if (source.type === 'list' && target.type === 'zone') {
        window.saveSlot(target.zoneId, source.playerId);
        return;
    }

    if (source.type === 'zone' && target.type === 'zone') {
        if (source.playerId <= 0) return;
        if (source.zoneId !== target.zoneId && target.playerId > 0) {
            window.saveSlot(source.zoneId, target.playerId, function() {
                window.saveSlot(target.zoneId, source.playerId);
            });
            return;
        }
        window.saveSlot(target.zoneId, source.playerId);
    }
};

/* ── Drag from list ──────────────────────────────────────────── */
window.dragFromList = function(e, playerId) {
    window._gm.drag = { type: 'list', playerId: playerId, fromZone: null };
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', String(playerId));
    e.target.style.opacity = '0.4';
    setTimeout(function() { e.target.style.opacity = ''; }, 0);
};

/* ── Drag from zone (player already on pitch) ────────────────── */
window.dragFromZone = function(e, fromZone, playerId) {
    window._gm.drag = { type: 'zone', playerId: playerId, fromZone: fromZone };
    e.dataTransfer.effectAllowed = 'move';
    e.stopPropagation();
};

/* ── Drag over / leave zone ──────────────────────────────────── */
window.zoneDragOver = function(e, zoneId) {
    if (!window._gm.drag) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    if (window.GMFormationPitch) window.GMFormationPitch.hover(zoneId);
};

window.zoneDragLeave = function(e, zoneId) {
    if (window.GMFormationPitch) window.GMFormationPitch.hover(null);
};

/* ── Drop on zone ────────────────────────────────────────────── */
window.dropOnZone = function(e, zoneId) {
    e.preventDefault();
    e.stopPropagation();
    if (window.GMFormationPitch) window.GMFormationPitch.hover(null);
    var drag = window._gm.drag;
    if (!drag) return;
    window._gm.drag = null;

    var target = window.formationZoneRef(zoneId);
    var source = (drag.type === 'zone')
        ? { type: 'zone', zoneId: drag.fromZone, playerId: drag.playerId }
        : { type: 'list', playerId: drag.playerId };

    window.placePlayer(source, target);
};

/* ── Drop on list = rimuovi dal campo ───────────────────────── */
window.dropOnList = function(e) {
    e.preventDefault();
    var drag = window._gm.drag;
    if (!drag) { window._gm.drag = null; return; }
    window._gm.drag = null;
    if (drag.type !== 'zone') return;
    window.placePlayer({ type: 'zone', zoneId: drag.fromZone, playerId: drag.playerId }, { type: 'list' });
};

window.autoAssignFormation = function() {
    var gm = window._gm;
    var moduleEl = document.getElementById('auto-module');
    var tacticEl = document.getElementById('auto-tactic');
    var markingEl = document.getElementById('marking-type');
    var offsideEl = document.getElementById('offside-trap');
    var trainedEl = document.getElementById('trained-tactic');
    var moduleVal = moduleEl ? moduleEl.value : '4-4-2';
    if (moduleVal === 'current' || gm.saving || gm.presetBusy) { return; }
    gm.saving = true;
    var tacticVal = tacticEl ? tacticEl.value : 'balanced';
    var markingVal = markingEl ? markingEl.value : 'zone';
    var offsideVal = offsideEl ? offsideEl.value : '1';
    var trainedVal = trainedEl ? trainedEl.value : '';

    var body = gm.csrfName + '=' + encodeURIComponent(gm.csrfToken)
        + '&formation_id=' + gm.formationId
        + '&module=' + encodeURIComponent(moduleVal)
        + '&tactic=' + encodeURIComponent(tacticVal)
        + '&marking=' + encodeURIComponent(markingVal)
        + '&offside_trap=' + encodeURIComponent(offsideVal)
        + '&trained_tactic=' + encodeURIComponent(trainedVal);

    fetch(gm.autoUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        if (!data.success) {
            showBestLineupError(data.message || gm.i18n.autoError);
            gm.saving = false;
            return;
        }
        window.location.reload();
    })
    .catch(function() {
        gm.saving = false;
        showBestLineupError(gm.i18n.networkError);
    });
};

window.autoBestFormation = function() {
    var gm = window._gm;
    var button = document.getElementById('best-lineup-btn');
    var buttonIcon = button ? button.querySelector('i') : null;
    var body = gm.csrfName + '=' + encodeURIComponent(gm.csrfToken)
        + '&formation_id=' + gm.formationId;

    if (button) button.disabled = true;
    if (buttonIcon) {
        buttonIcon.classList.remove('bi-stars');
        buttonIcon.classList.add('bi-arrow-repeat', 'best-lineup-loading');
    }

    fetch(gm.autoBestUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        if (!data.success) {
            showBestLineupError(data.message || gm.i18n.bestError);
            return;
        }
        var rows = data.ranking || [];
        var tbody = document.getElementById('best-lineup-rows');
        var score = document.getElementById('best-lineup-score');
        var count = document.getElementById('best-lineup-count');
        var modal = document.getElementById('best-lineup-modal');
        if (!tbody || !score || !count || !modal) return;

        tbody.replaceChildren();
        score.textContent = String(data.score || 0);
        count.textContent = (gm.i18n.bestCount || '{count} equivalent lineups').replace('{count}', String(rows.length));

        rows.forEach(function(row) {
            var tr = document.createElement('tr');
            var moduleKey = String(row.module || '');
            var module = String(row.module_name || moduleKey);
            var values = [
                !moduleKey.startsWith('custom:') && module.endsWith('w') ? module.slice(0, -1) + ' WG' : module,
                gm.tacticFull[row.tactic] || row.tactic,
                row.goalkeeper,
                row.defence,
                row.midfield,
                row.attack
            ];
            values.forEach(function(value, index) {
                var cell = document.createElement('td');
                cell.textContent = String(value == null ? '' : value);
                if (index >= 2) cell.className = 'text-center best-lineup-department';
                tr.appendChild(cell);
            });
            tbody.appendChild(tr);
        });

        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    })
    .catch(function() { showBestLineupError(gm.i18n.bestError); })
    .finally(function() {
        if (button) button.disabled = false;
        if (buttonIcon) {
            buttonIcon.classList.remove('bi-arrow-repeat', 'best-lineup-loading');
            buttonIcon.classList.add('bi-stars');
        }
    });
};

function showBestLineupError(message) {
    if (!window.Swal) return;
    window.Swal.fire({
        icon: 'error',
        text: message,
        background: '#111827',
        color: '#e5e7eb',
        confirmButtonColor: '#f59e0b'
    });
}

// SIP-0193: staff overlay toggle
(function() {
    var toggle = document.getElementById('staff-overlay-toggle');
    if (!toggle) return;

    // The badge is deliberately not touched here. It used to be rewritten with the
    // page-load value: a no-op back then, but now that the style updates the badge it would
    // undo it — pick ultra-defensive (badge drops), toggle the overlay, old number back.
    // The overlay's job is the per-quadrant staff delta; the badge belongs to the profile.
    toggle.addEventListener('change', function() {
        window._gm.staffOverlay = toggle.checked;
        if (window.GMFormationPitch) window.GMFormationPitch.refresh();
    });
})();

// SIP-0083: effort slider
(function() {
    var slider = document.getElementById('effort-level-input');
    var label  = document.getElementById('effort-level-label');
    if (!slider) return;
    slider.addEventListener('input', function() {
        // snap to nearest valid step (0/25/50/75/100)
        var snapped = Math.round(parseInt(slider.value, 10) / 25) * 25;
        slider.value = snapped;
        if (label) label.textContent = snapped + '%';
    });
    slider.addEventListener('change', function() {
        if (typeof window.saveFormationSettings === 'function') {
            window.saveFormationSettings(false);
        }
    });
})();

// Tactic range slider
(function() {
    var tacticKeys = window._gm.tacticKeys;
    var tacticLabels = window._gm.tacticLabels;
    var slider = document.getElementById('tactic-style-slider');
    var input  = document.getElementById('auto-tactic');
    var label  = document.getElementById('tactic-style-label');
    if (!slider || !input) return;
    slider.addEventListener('input', function() {
        var idx = parseInt(slider.value, 10);
        input.value = tacticKeys[idx];
        if (label) label.textContent = tacticLabels[idx];
    });
    slider.addEventListener('change', function() {
        if (typeof window.saveFormationSettings === 'function') {
            window.saveFormationSettings(false);
        }
    });
})();

// Marking mode buttons: man marking enables the configuration screen, zonal marking hides it.
(function() {
    var markingInput = document.getElementById('marking-type');
    if (!markingInput) return;

    var manButton = document.getElementById('marking-btn-man');
    var zoneButton = document.getElementById('marking-btn-zone');
    var badge = document.getElementById('marking-current-badge');
    var details = document.getElementById('marking-details');
    var configureButton = document.getElementById('configure-markings-btn');
    var levels = {
        man: badge ? parseInt(badge.getAttribute('data-man-level') || '0', 10) : 0,
        zone: badge ? parseInt(badge.getAttribute('data-zone-level') || '0', 10) : 0
    };

    function levelColor(level) {
        if (level >= 75) return '#4ade80';
        if (level >= 50) return '#f59e0b';
        if (level >= 25) return '#fb923c';
        return '#f87171';
    }

    function setButtonState(button, active) {
        if (!button) return;
        button.classList.toggle('btn-gold', active);
        button.classList.toggle('btn-outline-gold', !active);
    }

    function setMarking(marking) {
        marking = marking === 'man' ? 'man' : 'zone';
        markingInput.value = marking;
        setButtonState(manButton, marking === 'man');
        setButtonState(zoneButton, marking === 'zone');
        if (badge) {
            badge.textContent = 'Lv ' + levels[marking];
            badge.style.color = levelColor(levels[marking]);
        }
        if (details) details.style.display = marking === 'man' ? 'flex' : 'none';
        if (configureButton) configureButton.style.display = marking === 'man' ? '' : 'none';
    }

    document.querySelectorAll('[data-marking-choice]').forEach(function(button) {
        button.addEventListener('click', function() {
            setMarking(button.getAttribute('data-marking-choice'));
            if (typeof window.saveFormationSettings === 'function') {
                window.saveFormationSettings(false);
            }
        });
    });

    setMarking(markingInput.value);
})();

// Offside trap buttons: yes/no toggle
(function() {
    var input   = document.getElementById('offside-trap');
    var btnYes  = document.getElementById('offside-btn-yes');
    var btnNo   = document.getElementById('offside-btn-no');
    var warning = document.getElementById('offside-warning');
    if (!input) return;

    function setButtonState(button, active) {
        if (!button) return;
        button.classList.toggle('btn-gold', active);
        button.classList.toggle('btn-outline-gold', !active);
    }

    function setOffside(val) {
        val = val === '1' || val === 1 ? '1' : '0';
        input.value = val;
        setButtonState(btnYes, val === '1');
        setButtonState(btnNo,  val === '0');
        if (warning) warning.style.display = val === '1' ? 'flex' : 'none';
    }

    document.querySelectorAll('[data-offside-choice]').forEach(function(btn) {
        btn.addEventListener('click', function() {
            setOffside(btn.getAttribute('data-offside-choice'));
            if (typeof window.saveFormationSettings === 'function') {
                window.saveFormationSettings(false);
            }
        });
    });

    setOffside(input.value);
})();

window.saveFormationSettings = function(reload) {
    if (reload === undefined) reload = true;
    var gm = window._gm;
    if (gm.presetBusy) return Promise.resolve(false);
    var moduleEl = document.getElementById('auto-module');
    var tacticEl = document.getElementById('auto-tactic');
    var markingEl = document.getElementById('marking-type');
    var offsideEl = document.getElementById('offside-trap');
    var trainedEl = document.getElementById('trained-tactic');
    var effortEl  = document.getElementById('effort-level-input');
    var moduleVal = moduleEl ? moduleEl.value : '4-4-2';
    var tacticVal = tacticEl ? tacticEl.value : 'balanced';
    var markingVal = markingEl ? markingEl.value : 'zone';
    var offsideVal = offsideEl ? offsideEl.value : '1';
    var trainedVal = trainedEl ? trainedEl.value : '';
    var effortVal  = effortEl  ? effortEl.value : '50';

    var body = gm.csrfName + '=' + encodeURIComponent(gm.csrfToken)
        + '&formation_id=' + gm.formationId
        + '&module=' + encodeURIComponent(moduleVal)
        + '&tactic=' + encodeURIComponent(tacticVal)
        + '&marking=' + encodeURIComponent(markingVal)
        + '&offside_trap=' + encodeURIComponent(offsideVal)
        + '&trained_tactic=' + encodeURIComponent(trainedVal)
        + '&effort_level=' + encodeURIComponent(effortVal);

    gm.settingsPromise = (gm.settingsPromise || Promise.resolve(true)).then(function() { return fetch(gm.saveSettingsUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body
    }); })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        if (!data.success) {
            showBestLineupError(data.message || gm.i18n.settingsError);
            return false;
        }
        // SIP-0215: the match style trades one department for another inside the profile,
        // so the card must follow the dropdown. The numbers come from the server, recomputed
        // after the save: showing a client-side guess is what this whole SIP set out to kill.
        if (data.strength) window.applyStrength(data.strength);
        if (reload) window.location.reload();
        return true;
    })
    .catch(function() {
        showBestLineupError(gm.i18n.networkError);
        return false;
    });
    return gm.settingsPromise;
};

window.applyStrength = function(st) {
    var gm = window._gm;
    var badge = document.getElementById('team-strength-badge');
    if (badge && st.overall !== undefined) badge.textContent = st.overall > 0 ? st.overall : '—';
    // Issue #74: a lineup completed/broken after a save must flip the notice without a reload.
    if (st.starters !== undefined) {
        var warn = document.getElementById('lineup-warn');
        var warnText = document.getElementById('lineup-warn-text');
        if (warn) {
            if (st.starters < 11) {
                if (warnText) warnText.textContent = (gm.i18n.incompleteLineup || 'Incomplete lineup: {n}/11 selected').replace('{n}', String(st.starters));
                warn.hidden = false;
            } else {
                warn.hidden = true;
            }
        }
    }
    // Issue #151: no keeper in goal is a notice, not a block; it follows the lineup live.
    if (st.keeper !== undefined) {
        var keeperWarn = document.getElementById('no-keeper-warn');
        if (keeperWarn) keeperWarn.hidden = !!st.keeper || st.starters === 0;
    }
    ['GK', 'DF', 'MF', 'FW'].forEach(function(dept) {
        var value = st.dept ? st.dept[dept] : undefined;
        if (value === undefined) return;
        var bar = document.getElementById('dept-bar-' + dept);
        if (bar) bar.style.width = Math.max(0, Math.min(100, value)) + '%';
        var val = document.getElementById('dept-val-' + dept);
        if (val) {
            val.textContent = value > 0 ? value : '—';
            val.style.color = value > 0 ? (val.dataset.color || 'var(--gold)') : 'var(--text-secondary)';
        }
    });
    // Effective strength on each shirt: same source, so the pitch cannot disagree with the card.
    if (st.players) {
        Object.keys(st.players).forEach(function(playerId) {
            var value = st.players[playerId];
            var score = typeof value === 'object' ? value.score : value;
            (window._gm.slots || []).forEach(function(slot) { if (String(slot.player_id) === playerId) slot.score = score; });
            if (window._gm.bestZoneInfo[playerId]) window._gm.bestZoneInfo[playerId].engScore = score;
        });
        if (window.GMFormationPitch) window.GMFormationPitch.rebuild();
    }
};

// No DOMContentLoaded wrapper: registerJs() defaults to POS_READY, so this whole block
// already runs on document ready — the event has fired by then and a listener for it would
// never be called.
(function() {
    // Auto-save for the trained tactic. The style slider, the marking buttons and the
    // offside buttons already write through on change; the other controls are hidden inputs
    // they drive, so listening on those would never fire. This select was the one left out.
    var focusSelect = document.getElementById('trained-tactic');
    if (focusSelect) {
        focusSelect.addEventListener('change', function() {
            if (typeof window.saveFormationSettings === 'function') {
                window.saveFormationSettings(false);
            }
        });
    }

    // Staff overlay: remember the choice instead of asking for it on every page load.
    var staffToggle = document.getElementById('staff-overlay-toggle');
    if (!staffToggle) return;
    try {
        if (localStorage.getItem('gm.staffOverlay') === '1') {
            staffToggle.checked = true;
            staffToggle.dispatchEvent(new Event('change'));
        }
    } catch (e) { /* storage disabled: fall back to the default off */ }
    staffToggle.addEventListener('change', function() {
        try {
            localStorage.setItem('gm.staffOverlay', staffToggle.checked ? '1' : '0');
        } catch (e) { /* nothing to do: the toggle still works for this page */ }
    });
})();

window.setRole = function(role, playerId) {
    if (window._gm.presetBusy || window._gm.saving) return;
    var gm = window._gm;
    gm.saving = true;
    var current = gm.roleCurrentIds[role] || 0;
    var nextPlayerId = parseInt(current, 10) === parseInt(playerId, 10) ? '' : playerId;
    // Exit role-assign mode
    gm.activeRole = null;
    document.querySelectorAll('[id^="role-row-"]').forEach(function(el) { el.style.background = ''; });
    var hint = document.getElementById('role-hint');
    if (hint) hint.style.display = 'none';
    var body = gm.csrfName + '=' + encodeURIComponent(gm.csrfToken)
        + '&formation_id=' + gm.formationId
        + '&role=' + encodeURIComponent(role)
        + '&player_id=' + encodeURIComponent(nextPlayerId);

    fetch(gm.setRoleUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        if (!data.success) {
            showBestLineupError(data.message || gm.i18n.roleError);
            gm.saving = false;
            return;
        }
        window.location.reload();
    })
    .catch(function() {
        gm.saving = false;
        showBestLineupError(gm.i18n.networkError);
    });
};

(function() {
    var _bestMap = window._gm.bestZone;
    var _roleBestMap = window._gm.roleBestZone;
    var _infoMap = window._gm.bestZoneInfo;
    var _labels = window._gm.bestZoneLabels;
    var _pinnedPlayerId = null;

    // Issue #88: Italian decimal comma, same as FormatHelper::dec() on the server.
    function dec(n, digits) { return Number(n).toFixed(digits).replace('.', ','); }

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function clearZoneHighlights() {
        window._gm.zoneHighlights = { absolute: [], roleSafe: [] };
        if (window.GMFormationPitch) window.GMFormationPitch.refresh();
    }

    function addZoneClass(zones, className) {
        if (!zones) return;
        window._gm.zoneHighlights[className] = zones;
        if (window.GMFormationPitch) window.GMFormationPitch.refresh();
    }

    function showFitHint(playerId) {
        var hint = document.getElementById('player-fit-hint');
        var info = _infoMap[playerId];
        if (!hint || !info) return;
        // SIP-0215 phase 6: the old absolute/role-safe/current rows are gone. "Current cell"
        // in particular came from getOverallForPosition(), a different formula from the
        // engine's — it landed on a near-identical number, which made it worse than useless.
        // The candidate cells are now scored on the pitch itself; the note stays because it
        // is the legend of the yellow/blue pitch highlight.
        hint.innerHTML =
            '<div class="fit-title">'
            + '<span>' + escapeHtml(info.name) + '</span>'
            + '<span>' + escapeHtml(info.position) + ' · ' + escapeHtml(_labels.ovr) + ' ' + escapeHtml(info.ovr) + ' · ' + escapeHtml(_labels.foot) + ' ' + escapeHtml(info.foot) + '</span>'
            + '</div>'
            + engineBlock(info)
            + '<div style="margin-top:.4rem;color:rgba(148,163,184,.9)">' + escapeHtml(_labels.note) + '</div>';
    }

    // SIP-0215 phase 6: the rows above are RELATIVE fit (raw zone overall). These are the
    // numbers the match engine scores with, so the two must never be read as the same thing.
    function engineBlock(info) {
        // No cell, no engine score: roleFit, laneFit and experience are all properties of
        // the cell, so an off-pitch player has no effective strength to show.
        if (info.engScore === undefined) {
            return '<div style="margin-top:.4rem;padding-top:.35rem;border-top:1px solid rgba(148,163,184,.25)">'
                + '<div class="fit-title" style="margin-bottom:.2rem"><span>' + escapeHtml(_labels.engTitle) + '</span></div>'
                + '<div class="fit-muted">' + escapeHtml(_labels.engBench) + '</div></div>';
        }
        var laneName = { L: _labels.laneL, C: _labels.laneC, R: _labels.laneR }[info.engLane] || info.engLane;
        var lanePenalty = info.engLaneFit < 1;
        var laneText = laneName + ' ×' + dec(info.engLaneFit, 2);
        var rows =
            '<div class="fit-row"><span>' + escapeHtml(_labels.engCell) + '</span><span><strong>' + escapeHtml(String(info.engCell)) + '</strong></span></div>'
            + '<div class="fit-row"><span>' + escapeHtml(_labels.engLane) + '</span><span style="color:' + (lanePenalty ? '#f87171' : 'inherit') + '">' + escapeHtml(laneText) + '</span></div>';
        // Always rendered, even at +0.0 / x1.00: hiding them made the card change height
        // from player to player, which reads as flicker when sweeping across the squad.
        rows += '<div class="fit-row"><span>' + escapeHtml(_labels.engExperience) + '</span><span style="color:' + (info.engExperience > 0 ? '#4ade80' : 'inherit') + '">+' + escapeHtml(dec(info.engExperience, 1)) + '</span></div>';
        rows += '<div class="fit-row"><span>' + escapeHtml(_labels.engStaff) + '</span><span style="color:' + (info.engStaff > 1 ? '#4ade80' : 'inherit') + '">×' + escapeHtml(dec(info.engStaff, 2)) + '</span></div>';
        rows += '<div class="fit-row"><span>' + escapeHtml(_labels.engReadiness) + '</span><span style="color:' + (info.engReadiness < 1 ? '#f87171' : 'inherit') + '">×' + escapeHtml(dec(info.engReadiness, 2)) + '</span></div>'
            + '<div class="fit-row" style="border-top:1px solid rgba(148,163,184,.25);padding-top:.2rem"><span><strong>' + escapeHtml(_labels.engScore) + '</strong></span><span><strong style="color:var(--gold)">' + escapeHtml(String(info.engScore)) + '</strong></span></div>';

        return '<div style="margin-top:.4rem;padding-top:.35rem;border-top:1px solid rgba(148,163,184,.25)">'
            + '<div class="fit-title" style="margin-bottom:.2rem"><span>' + escapeHtml(_labels.engTitle) + '</span></div>'
            + rows + '</div>';
    }

    function hideFitHint() {
        var hint = document.getElementById('player-fit-hint');
        if (!hint) return;
        hint.innerHTML =
            '<div class="fit-title">'
            + '<span>' + escapeHtml(_labels.guide) + '</span>'
            + '<span class="fit-muted">' + escapeHtml(_labels.none) + '</span>'
            + '</div>'
            + '<div class="fit-muted" style="margin-top:.25rem">' + escapeHtml(_labels.defaultNote) + '</div>';
    }

    function showBestZone(playerId, pinned) {
        playerId = String(playerId || '');
        clearZoneHighlights();
        if (!_bestMap[playerId] && !_roleBestMap[playerId]) return;
        addZoneClass(_bestMap[playerId], 'absolute');
        addZoneClass(_roleBestMap[playerId], 'roleSafe');
        showFitHint(playerId);
        if (pinned) _pinnedPlayerId = playerId;
    }

    function hideBestZone(force) {
        if (_pinnedPlayerId && !force) {
            showBestZone(_pinnedPlayerId, false);
            return;
        }
        clearZoneHighlights();
        hideFitHint();
        if (force) _pinnedPlayerId = null;
    }

    window.showFormationFit = function(playerId) { if (playerId) showBestZone(playerId); else hideBestZone(false); };

    // Hook: drag from player list
    var _origDragList = window.dragFromList;
    window.dragFromList = function(e, playerId) {
        if (_origDragList) _origDragList(e, playerId);
        showBestZone(playerId);
    };

    // Hook: drag from pitch zone
    var _origDragZone = window.dragFromZone;
    window.dragFromZone = function(e, fromZone, playerId) {
        if (_origDragZone) _origDragZone(e, fromZone, playerId);
        showBestZone(playerId);
    };

    // Hook: tap/click selection keeps the hint visible.
    var _origTapSelect = window.tapSelect;
    window.tapSelect = function(ref, el) {
        var result = _origTapSelect ? _origTapSelect(ref, el) : undefined;
        var selected = window._gm && window._gm.tapSelection ? window._gm.tapSelection.ref : null;
        if (selected && selected.playerId && Number(selected.playerId) > 0) {
            showBestZone(selected.playerId, true);
        } else {
            hideBestZone(true);
        }
        return result;
    };

    // Hook: drop (clear after placement)
    var _origDrop = window.dropOnZone;
    window.dropOnZone = function(e, zoneId) {
        if (_origDrop) _origDrop(e, zoneId);
        hideBestZone(true);
    };
    var _origDropList = window.dropOnList;
    window.dropOnList = function(e) {
        if (_origDropList) _origDropList(e);
        hideBestZone(true);
    };

    // Clear on drag cancel
    document.addEventListener('dragend', function() { hideBestZone(true); });

    // Hover on player list items
    document.querySelectorAll('[data-player-id]').forEach(function(el) {
        var pid = el.getAttribute('data-player-id');
        if (!pid || Number(pid) <= 0 || (!_bestMap[pid] && !_roleBestMap[pid])) return;
        el.addEventListener('mouseenter', function() { showBestZone(pid); });
        el.addEventListener('mouseleave', function() { hideBestZone(false); });
    });
})();
