// Seasonal forecast panel on the player card (config from data-* on .js-player-forecast).
(function () {
    'use strict';
    document.querySelectorAll('.js-player-forecast[data-player-id]').forEach(function (collapseEl) {
        var playerId = parseInt(collapseEl.dataset.playerId || '0', 10);
        var forecastUrl = collapseEl.dataset.forecastUrl || '';
        var forecastI18n;
        try { forecastI18n = JSON.parse(collapseEl.dataset.forecastI18n || '{}'); } catch (e) { forecastI18n = {}; }
        forecastI18n.labels = forecastI18n.labels || {};
        var activePeriod = 'full';

        function deltaColor(d) {
            if (d > 0) return '#4ade80';
            if (d < 0) return '#f87171';
            return 'rgba(255,255,255,.35)';
        }

        function renderForecast(data) {
            var body = document.getElementById('forecastBody_' + playerId);
            if (!body) return;
            if (data.error) { body.innerHTML = '<p class="text-muted-gm small mb-0">' + data.error + '</p>'; return; }
            var proj = data.projections || {};
            var labels = forecastI18n.labels;
            var html = '';
            if (data.decline_risk) {
                html += '<p style="font-size:.65rem;color:#f87171;margin-bottom:.35rem">'
                      + '<i class="bi bi-exclamation-triangle-fill me-1"></i>' + forecastI18n.veteranDeclineRisk + '</p>';
            }
            html += '<div style="display:grid;grid-template-columns:1fr 1fr;gap:.25rem .75rem">';
            Object.keys(labels).forEach(function (k) {
                var p = proj[k];
                if (!p) return;
                var d = p.delta;
                var sign = d > 0 ? '+' : '';
                var col = deltaColor(d);
                html += '<div style="font-size:.7rem;line-height:1.6">'
                      + '<span style="color:rgba(255,255,255,.5);display:inline-block;width:2.2rem">' + labels[k] + '</span>'
                      + '<span style="color:rgba(255,255,255,.8)">' + p.current + '</span>'
                      + '<span style="color:rgba(255,255,255,.35)"> → </span>'
                      + '<span style="color:' + col + ';font-weight:600">' + p.projected + '</span>'
                      + (d !== 0 ? ' <span style="color:' + col + ';font-size:.65rem">(' + sign + d + ')</span>' : '')
                      + '</div>';
            });
            html += '</div>';
            body.innerHTML = html;
        }

        function loadForecast(period) {
            var body = document.getElementById('forecastBody_' + playerId);
            if (body) {
                var loading = document.createElement('p');
                loading.className = 'text-muted-gm small mb-0';
                loading.textContent = forecastI18n.loading || '';
                body.replaceChildren(loading);
            }
            fetch(forecastUrl + '?playerId=' + playerId + '&period=' + period, {credentials: 'same-origin'})
                .then(function (r) { return r.json(); })
                .then(renderForecast)
                .catch(function () {
                    var b = document.getElementById('forecastBody_' + playerId);
                    if (b) b.innerHTML = '<p class="text-muted-gm small mb-0">' + forecastI18n.loadError + '</p>';
                });
        }

        // Pills
        document.querySelectorAll('.forecast-pill[data-player="' + playerId + '"]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                activePeriod = this.dataset.period;
                document.querySelectorAll('.forecast-pill[data-player="' + playerId + '"]').forEach(function (b) {
                    b.className = b.className.replace('btn-gold', 'btn-outline-secondary');
                });
                this.className = this.className.replace('btn-outline-secondary', 'btn-gold');
                loadForecast(activePeriod);
            });
        });

        // Load on first collapse open (data-bs-toggle="collapse" itself is handled
        // globally by web/js/bootstrap-shim.js, which dispatches these same events).
        var chevron = document.getElementById('forecastChevron_' + playerId);
        var loaded = false;
        collapseEl.addEventListener('shown.bs.collapse', function () {
            if (chevron) chevron.className = chevron.className.replace('bi-chevron-down', 'bi-chevron-up');
            if (!loaded) { loaded = true; loadForecast(activePeriod); }
        });
        collapseEl.addEventListener('hidden.bs.collapse', function () {
            if (chevron) chevron.className = chevron.className.replace('bi-chevron-up', 'bi-chevron-down');
        });
    });
}());
