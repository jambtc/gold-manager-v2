(function () {
    var box = document.getElementById('landing-stats');
    var statsUrl = box ? box.dataset.statsUrl : '';
    if (!statsUrl) return;
    function fmt(n) { return Number(n).toLocaleString('it-IT'); }
    fetch(statsUrl)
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

