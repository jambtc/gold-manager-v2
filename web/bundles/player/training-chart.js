// Player training history chart (data from the canvas data-chart attribute).
(function () {
    'use strict';
    document.querySelectorAll('canvas.js-player-train-chart[data-chart]').forEach(function (canvas) {
        var d;
        try { d = JSON.parse(canvas.dataset.chart || ''); } catch (e) { return; }
        var load = function () {
            if (typeof Chart === 'undefined') {
                setTimeout(load, 80);
                return;
            }
            new Chart(canvas, {
                type: 'line',
                data: d,
                options: {
                    responsive: true,
                    animation: false,
                    plugins: {
                        legend: {
                            display: true,
                            position: 'top',
                            labels: {
                                color: 'rgba(255,255,255,.55)',
                                font: { size: 9 },
                                boxWidth: 10,
                                padding: 6
                            }
                        },
                        tooltip: { mode: 'index', intersect: false }
                    },
                    scales: {
                        x: {
                            ticks: { color: 'rgba(255,255,255,.35)', font: { size: 8 }, maxRotation: 0 },
                            grid: { color: 'rgba(255,255,255,.05)' }
                        },
                        y: {
                            ticks: { color: 'rgba(255,255,255,.35)', font: { size: 8 } },
                            grid: { color: 'rgba(255,255,255,.05)' }
                        }
                    }
                }
            });
        };
        load();
    });

    // Season selector: same URL as before (base URL + &season=N).
    document.querySelectorAll('select.js-player-season-select[data-season-url]').forEach(function (select) {
        select.addEventListener('change', function () {
            location.href = select.dataset.seasonUrl + '&season=' + select.value;
        });
    });
}());
