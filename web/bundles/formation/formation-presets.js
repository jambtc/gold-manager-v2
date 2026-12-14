(function bind() {
    'use strict';
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', bind, { once: true }); return; }
    var gm = window._gm, list = document.getElementById('formation-preset-list');
    if (!gm || !list || !window.bootstrap) return;
    var root = document.getElementById('formation-preset-modal'), modal = bootstrap.Modal.getOrCreateInstance(root);
    var form = document.getElementById('formation-preset-form'), input = document.getElementById('formation-preset-name');
    var submit = document.getElementById('formation-preset-submit'), error = document.getElementById('formation-preset-error');
    var preview = document.getElementById('formation-preset-preview'), current = null, sending = false, ready = false, visible = false, controls = [];
    function url(action) { return new URL(gm.presetUrls[action], location.href).href; }
    function text(tag, value, className) { var el = document.createElement(tag); el.textContent = value; if (className) el.className = className; return el; }
    function settings() {
        function value(id) { return document.getElementById(id).value; }
        return { tactic: value('auto-tactic'), marking: value('marking-type'), offside_trap: Number(value('offside-trap')),
            trained_tactic: value('trained-tactic') || null, effort_level: Number(value('effort-level-input')) };
    }
    function lock(enabled) {
        gm.presetBusy = enabled;
        if (enabled) {
            controls = Array.from(document.querySelectorAll('button,input,select')).filter(function(el) { return !root.contains(el) && !el.disabled; });
            controls.forEach(function(el) { el.disabled = true; });
        } else { controls.forEach(function(el) { el.disabled = false; }); controls = []; }
    }
    function render() {
        list.replaceChildren();
        gm.presetSlots.forEach(function(slot) {
            var row = text('div', '', 'd-flex align-items-center gap-1 py-2 border-bottom'); row.dataset.presetSlot = slot.slot;
            row.append(text('span', String(slot.slot), 'text-gold me-1'));
            var label = text('span', slot.name || gm.i18n.presetEmpty, 'small flex-grow-1 text-break'); label.style.minWidth = '0'; row.append(label);
            [['save', 'bi-save', 'presetSave'], ['load', 'bi-box-arrow-in-down', 'presetLoad'], ['rename', 'bi-pencil', 'presetRename'], ['clear', 'bi-trash', 'presetClear']].forEach(function(item) {
                var btn = text('button', '', 'btn btn-outline-secondary btn-sm flex-shrink-0'); btn.type = 'button';
                btn.dataset.presetAction = item[0]; btn.title = gm.i18n[item[2]]; btn.setAttribute('aria-label', btn.title);
                btn.append(text('i', '', 'bi ' + item[1])); btn.disabled = item[0] !== 'save' && !slot.occupied;
                btn.addEventListener('click', function() { open(slot, item[0]); }); row.append(btn);
            }); list.append(row);
        });
    }
    function showPreview(data) {
        preview.replaceChildren();
        var summary = text('div', '', 'small mb-2');
        Object.keys(data.settings).forEach(function(key) {
            var value = data.settings[key];
            if (key === 'tactic') value = gm.tacticFull[value] || value;
            if (key === 'marking') value = value === 'man' ? gm.i18n.presetMan : gm.i18n.presetZone;
            if (key === 'offside_trap') value = value ? gm.i18n.presetYes : gm.i18n.presetNo;
            if (key === 'trained_tactic') value = gm.presetFocusLabels[value] || '-';
            if (key === 'effort_level') value += '%';
            summary.append(text('div', gm.presetSettingLabels[key] + ': ' + value));
        });
        preview.append(summary);
        var table = text('table', '', 'table table-dark table-sm small'), body = document.createElement('tbody');
        data.players.forEach(function(player) {
            var row = document.createElement('tr');
            row.append(text('td', player.number === null ? '-' : String(player.number)));
            var role = document.createElement('td'), badge = document.createElement('template');
            // Markup is generated server-side for a fixed role allowlist, never from player text.
            badge.innerHTML = gm.positionBadges[player.position] || '';
            role.append(badge.content.cloneNode(true)); row.append(role);
            row.append(text('td', player.name), text('td', String(player.zone)), text('td', player.problem || '', 'text-danger')); body.append(row);
        }); table.append(body); preview.append(table);
        var names = {}; data.players.forEach(function(player) { names[player.player_id] = player.name; });
        Object.keys(data.roles).forEach(function(key) { preview.append(text('div', gm.presetRoleLabels[key] + ': ' + (data.roles[key] === null ? gm.i18n.presetAuto : names[data.roles[key]]), 'small')); });
        ready = data.valid; submit.disabled = !ready || !visible;
    }
    async function open(slot, action) {
        if (sending || gm.saving || gm.presetBusy) return;
        lock(true); current = { slot: slot, action: action }; ready = false; visible = false; error.textContent = ''; preview.replaceChildren();
        var operation = current;
        input.value = slot.name || ''; input.hidden = action === 'clear' || action === 'load'; input.required = !input.hidden;
        document.getElementById('formation-preset-name-label').hidden = input.hidden;
        document.getElementById('formation-preset-title').textContent = gm.i18n.presetTitle + ' · ' + slot.slot;
        document.getElementById('formation-preset-confirm').textContent = action === 'clear' ? gm.i18n.presetClearConfirm : (action === 'save' && slot.occupied ? gm.i18n.presetOverwrite : '');
        submit.textContent = action === 'load' ? gm.i18n.presetLoad : (action === 'clear' ? gm.i18n.presetClear : gm.i18n.moduleSave);
        submit.disabled = true; modal.show();
        try {
            if (gm.settingsPromise && !(await gm.settingsPromise)) throw new Error(gm.i18n.presetError);
            if (current !== operation) return;
            if (action === 'load') {
                var u = new URL(url('preview')); u.searchParams.set('slot', slot.slot);
                var response = await fetch(u, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }), data = await gm.readResponse(response);
                if (!response.ok || !data.success) throw new Error(data.message || gm.i18n.presetError);
                if (current !== operation) return;
                if (data.preview.version !== slot.version) throw new Error(gm.i18n.presetError);
                showPreview(data.preview);
            } else {
                ready = true; submit.disabled = !visible;
            }
        } catch (e) { if (current !== operation) return; ready = false; error.textContent = e.message || gm.i18n.presetError; submit.disabled = true; }
    }
    root.addEventListener('hide.bs.modal', function(e) { if (sending) e.preventDefault(); });
    root.addEventListener('shown.bs.modal', function() { visible = true; submit.disabled = !ready; });
    root.addEventListener('hidden.bs.modal', function() { current = null; visible = false; ready = false; lock(false); });
    form.addEventListener('submit', async function(e) {
        e.preventDefault(); if (!current || sending || gm.saving || submit.disabled) return;
        sending = true; input.readOnly = true; submit.disabled = true; error.textContent = '';
        var operation = current, body = new URLSearchParams(); body.set(gm.csrfName, gm.csrfToken);
        body.set('slot', operation.slot.slot); body.set('version', operation.slot.version); body.set('name', input.value.trim());
        try {
            if (gm.settingsPromise && !(await gm.settingsPromise)) throw new Error(gm.i18n.presetError);
            if (operation.action === 'save') body.set('settings', JSON.stringify(settings()));
            var response = await fetch(url(operation.action), { method: 'POST', body: body, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }), data = await gm.readResponse(response);
            if (!response.ok || !data.success) {
                if (data.preview) showPreview(data.preview);
                throw new Error(data.message || gm.i18n.presetError);
            }
            if (operation.action === 'load') { location.reload(); return; }
            gm.presetSlots = data.slots;
            if (data.strength) window.applyStrength(data.strength);
            sending = false; modal.hide();
        } catch (err) { error.textContent = err.message || gm.i18n.presetError; }
        finally { sending = false; input.readOnly = false; if (!current || current.action !== 'load') submit.disabled = false; }
    });
    root.addEventListener('hidden.bs.modal', render);
    render();
})();
