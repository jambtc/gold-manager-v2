(function () {
    if (!window.gmStatsUrl) return;
    function fmt(n) { return Number(n).toLocaleString('it-IT'); }
    fetch(window.gmStatsUrl)
        .then(function (r) { return r.json(); })
        .then(function (d) {
            var ids = {
                'stat-managers':      fmt(d.managers),
                'stat-today-matches': fmt(d.matches_today),
                'stat-today-goals':   fmt(d.goals_today),
                'stat-live-num':      d.live_now,
            };
            Object.keys(ids).forEach(function (id) {
                var el = document.getElementById(id);
                if (el) el.textContent = ids[id];
            });
        })
        .catch(function () {});
})();

