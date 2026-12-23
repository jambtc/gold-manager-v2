/* SIP-0307 lotto 2: keep "Advanced settings" open across the reloads formation.js does after
   saving a special role or an auto lineup, so assigning several roles needs one click, not one per role.
   Session-scoped, UI state only. */
(function () {
    'use strict';
    var KEY = 'gm.formation.advancedOpen';
    var el = document.getElementById('formation-advanced-settings');
    if (!el) return;
    try {
        if (window.sessionStorage.getItem(KEY) === '1') el.open = true;
        el.addEventListener('toggle', function () {
            window.sessionStorage.setItem(KEY, el.open ? '1' : '0');
        });
    } catch (e) {
        /* storage unavailable: default closed state is fine */
    }
})();
