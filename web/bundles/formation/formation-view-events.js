// Formation view controls wired here instead of inline on*= attributes in views/formation/view.php.
// The window.* functions are looked up at event time: formation.js wraps some of them later.
(function (w, d) {
    'use strict';

    var toastClose = d.querySelector('#opponent-applied-toast [data-formation-toast-close]');
    if (toastClose) {
        toastClose.addEventListener('click', function () {
            var toast = d.getElementById('opponent-applied-toast');
            if (toast) toast.remove();
        });
    }

    var dropZone = d.getElementById('list-drop-zone');
    if (dropZone) {
        dropZone.addEventListener('dragover', function (event) {
            event.preventDefault();
            dropZone.classList.add('list-dz-active');
        });
        dropZone.addEventListener('dragleave', function () {
            dropZone.classList.remove('list-dz-active');
        });
        dropZone.addEventListener('drop', function (event) {
            w.dropOnList(event);
            dropZone.classList.remove('list-dz-active');
        });
    }

    // Available players only (unavailable ones are rendered with draggable="false").
    d.querySelectorAll('.gm-bench-player[draggable="true"][data-player-id]').forEach(function (item) {
        var playerId = parseInt(item.dataset.playerId || '0', 10);
        item.addEventListener('click', function () {
            w.tapSelect({ type: 'list', playerId: playerId }, item);
        });
        item.addEventListener('dragstart', function (event) {
            w.dragFromList(event, playerId);
        });
    });

    var actions = {
        'remove-selected': function () { w.tapRemoveSelected(); },
        'auto-assign': function () { w.autoAssignFormation(); },
        'auto-best': function () { w.autoBestFormation(); }
    };
    d.querySelectorAll('[data-formation-action]').forEach(function (button) {
        var action = actions[button.dataset.formationAction];
        if (action) button.addEventListener('click', action);
    });

    d.querySelectorAll('[data-role-mode]').forEach(function (row) {
        row.addEventListener('click', function () {
            w.activateRoleMode(row.dataset.roleMode);
        });
    });
}(window, document));
