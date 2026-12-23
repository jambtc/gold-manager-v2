/* Commercial office (views/sponsor/index.php): live countdown on the sponsor proposals. */
(function () {
    function init() {
        function pad(n) { return String(n).padStart(2, '0'); }
        function tick() {
            document.querySelectorAll('.js-sponsor-countdown').forEach(function (el) {
                var endsAt = parseInt(el.getAttribute('data-ends-at') || '0', 10);
                if (!endsAt) return;
                var remaining = Math.max(0, endsAt - Math.floor(Date.now() / 1000));
                var h = Math.floor(remaining / 3600);
                var m = Math.floor((remaining % 3600) / 60);
                var s = remaining % 60;
                el.innerHTML = '<i class="bi bi-clock"></i> ' + h + 'h ' + pad(m) + 'm ' + pad(s) + 's';
            });
        }
        tick();
        setInterval(tick, 1000);
    }

    // Same timing as the former inline registerJs (jQuery ready).
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
