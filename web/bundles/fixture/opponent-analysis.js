/**
 * SIP-0307 lot 12: "Apply" on a recommended lineup (POST /formation/apply-from-opponent).
 * Errors are shown next to the list instead of a browser alert.
 */
(function (w, d) {
    'use strict';

    function wire() {
        var box = d.getElementById('lineup-recs');
        if (!box) { return; }
        var status = d.getElementById('lineup-apply-status');
        var busy = false;

        function say(text) { if (status) { status.textContent = text || ''; } }

        box.querySelectorAll('[data-apply-module]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (busy || btn.disabled) { return; }
                busy = true;
                say('');
                var label = btn.textContent;
                var buttons = Array.from(box.querySelectorAll('[data-apply-module]'));
                var previous = buttons.map(function (b) { return b.disabled; });
                buttons.forEach(function (b) { b.disabled = true; });
                btn.textContent = box.dataset.busyLabel || label;

                var body = new URLSearchParams();
                body.set(box.dataset.csrfParam, box.dataset.csrfToken);
                body.set('fixture_id', box.dataset.fixtureId);
                body.set('module', btn.dataset.applyModule);
                body.set('tactic', btn.dataset.applyTactic || '');

                function restore(message) {
                    busy = false;
                    btn.textContent = label;
                    buttons.forEach(function (b, i) { b.disabled = previous[i]; });
                    say(message);
                }

                w.fetch(box.dataset.applyUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                    body: body.toString()
                })
                    .then(function (r) { if (!r.ok) { throw new Error(); } return r.json(); })
                    .then(function (data) {
                        if (data && data.success && data.redirect) { w.location.href = data.redirect; return; }
                        restore((data && data.message) || box.dataset.errorLabel);
                    })
                    .catch(function () { restore(box.dataset.networkLabel); });
            });
        });
    }

    if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', wire); } else { wire(); }
}(window, document));
