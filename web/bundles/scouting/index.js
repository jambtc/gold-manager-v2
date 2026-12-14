(function () {
    'use strict';

    const nodes = Array.from(document.querySelectorAll('.scouting-countdown'));
    if (nodes.length === 0) return;

    function formatRemaining(seconds) {
        const days = Math.floor(seconds / 86400);
        const hours = Math.floor((seconds % 86400) / 3600);
        const minutes = Math.floor((seconds % 3600) / 60);
        const secs = seconds % 60;
        return (days > 0 ? days + 'd ' : '')
            + String(hours).padStart(2, '0') + ':'
            + String(minutes).padStart(2, '0') + ':'
            + String(secs).padStart(2, '0');
    }

    function update() {
        const now = Math.floor(Date.now() / 1000);
        nodes.forEach(function (node) {
            const expiresAt = Number(node.dataset.expiresAt || 0);
            const remaining = expiresAt - now;
            if (remaining <= 0) {
                node.textContent = node.dataset.expiredLabel || '';
                node.classList.add('is-expired');
                return;
            }
            node.textContent = formatRemaining(remaining);
            node.classList.remove('is-expired');
        });
    }

    update();
    window.setInterval(update, 1000);
})();
