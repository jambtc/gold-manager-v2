/* SIP-0223 — Share a match result.
 *
 * On click the button copies the public result link to the clipboard. The manager then
 * pastes it wherever they want (Instagram, TikTok, Facebook, WhatsApp, …). No per-platform
 * buttons and no native share sheet: a single, predictable "copy link" action.
 */
(function () {
    'use strict';

    function toast(msg) {
        if (window.Swal) {
            Swal.fire({ toast: true, position: 'top-end', icon: 'success', text: msg, timer: 2500, showConfirmButton: false });
        }
    }

    function copy(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            try {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.focus();
                ta.select();
                var ok = document.execCommand('copy');
                document.body.removeChild(ta);
                ok ? resolve() : reject();
            } catch (e) {
                reject(e);
            }
        });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-gm-share]') : null;
        if (!btn) { return; }

        e.preventDefault();
        var url = btn.getAttribute('data-url');
        if (!url) { return; }

        copy(url).then(function () {
            toast(btn.getAttribute('data-copied-label') || 'Link copied');
        }).catch(function () {});
    });
})();
