/* Bankruptcy page: enable the delete button only after the irreversibility checkbox is ticked. */
(function () {
    'use strict';
    var check = document.getElementById('confirmDeleteCheck');
    var btn = document.getElementById('deleteBtn');
    if (!check || !btn) {
        return;
    }
    check.addEventListener('change', function () {
        btn.disabled = !this.checked;
    });
})();
