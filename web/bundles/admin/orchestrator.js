// SIP-0307 lot 13: each job is edited inside its own row (was a Bootstrap modal fed by JSON).
(function () {
    'use strict';

    function updateType(form) {
        var select = form.querySelector('[data-orch-type]');
        var type = select ? select.value : 'interval';
        form.querySelectorAll('[data-orch-show]').forEach(function (field) {
            field.hidden = field.getAttribute('data-orch-show').split(/\s+/).indexOf(type) === -1;
        });
    }

    document.querySelectorAll('form[data-orch-form]').forEach(function (form) {
        updateType(form);
        var select = form.querySelector('[data-orch-type]');
        if (select) {
            select.addEventListener('change', function () { updateType(form); });
        }
    });

    document.addEventListener('click', function (e) {
        var button = e.target.closest('[data-orchestrator-edit]');
        if (!button) return;
        var row = document.getElementById(button.getAttribute('data-orchestrator-edit'));
        if (!row) return;
        row.hidden = !row.hidden;
        document.querySelectorAll('[data-orchestrator-edit="' + row.id + '"][aria-expanded]').forEach(function (b) {
            b.setAttribute('aria-expanded', row.hidden ? 'false' : 'true');
        });
        if (!row.hidden) {
            var first = row.querySelector('input[type="checkbox"], select, input:not([type="hidden"])');
            if (first) first.focus();
        }
    });
}());
