(function () {
  "use strict";

  var cfg = window.GM_TRAINING_STATS_CFG || null;
  if (!cfg || !cfg.enabled) return;

  var teamTrendChart = null;

  // Issue #88: Italian decimal comma, same as FormatHelper::dec() on the server.
  function dec(n, digits) { return Number(n).toFixed(digits).replace(".", ","); }

  var POS_STYLES = {
    GK: {bg:'rgba(249,115,22,.25)',bc:'rgba(249,115,22,.5)',icon:'pos-gk'},
    DF: {bg:'rgba(59,130,246,.25)',bc:'rgba(59,130,246,.5)',icon:'pos-df'},
    MF: {bg:'rgba(34,197,94,.25)',bc:'rgba(34,197,94,.5)',icon:'pos-mf'},
    WG: {bg:'rgba(217,70,239,.25)',bc:'rgba(217,70,239,.5)',icon:'pos-wg'},
    FW: {bg:'rgba(239,68,68,.25)',bc:'rgba(239,68,68,.5)',icon:'pos-fw'}
  };
  function posBadge(pos) {
    var p = POS_STYLES[pos] || {bg:'rgba(148,163,184,.2)',bc:'rgba(148,163,184,.45)',icon:'pos-unknown'};
    var svg = '<svg width="10" height="10" viewBox="0 0 24 24" style="fill:currentColor;display:inline-block;vertical-align:middle"><use href="/icons/gm-icons.svg#' + p.icon + '"></use></svg>';
    return '<span style="display:inline-flex;align-items:center;gap:.2rem;font-size:.6rem;font-weight:800;letter-spacing:.04em;padding:.12rem .34rem;border-radius:.38rem;color:#fff;background:' + p.bg + ';border:1px solid ' + p.bc + '">' + svg + pos + '</span>';
  }

  function renderPlayerRows(targetId, rows, invert) {
    var target = document.getElementById(targetId);
    if (!target) return;
    var out = "";
    (rows || []).forEach(function (p, i) {
      var d = Number(p.delta || 0);
      if (!Number.isFinite(d)) d = 0;
      var sign = d > 0 ? "+" : "";
      var shown = Math.abs(d) < 10 && !Number.isInteger(d) ? dec(d, 2) : dec(d, 1);
      var col =
        d > 0
          ? "var(--accent-green)"
          : d < 0
            ? "var(--accent-red)"
            : "var(--text-secondary)";
      if (invert && d > 0) col = "var(--text-secondary)";
      var skillTag = "";
      if (p.skill_label) {
        var sd = Number(p.skill_delta || 0);
        var sdSign = sd > 0 ? "+" : "";
        skillTag =
          '<div class="text-muted-gm" style="font-size:.68rem;margin-top:.1rem">' +
          p.skill_label + " " + sdSign + sd +
          "</div>";
      }
      out +=
        '<div style="display:flex;justify-content:space-between;padding:.4rem 0;' +
        (i > 0 ? "border-top:1px solid var(--border)" : "") +
        '">' +
        '<div style="display:flex;align-items:center;gap:.35rem">' + posBadge(p.position) +
        '<div><span class="fw-bold text-white" style="font-size:.82rem">' +
        p.name +
        "</span>" + skillTag +
        '</div></div><span style="color:' +
        col +
        ';font-weight:800;font-size:.85rem">' +
        sign +
        shown +
        "</span></div>";
    });
    target.innerHTML = out || '<p class="text-muted-gm small">' + (cfg.labels.noData || '') + '</p>';
  }

  var _sparkId = 0;
  function miniSparkline(values, color) {
    if (!values || values.length < 2) return '<span class="text-muted-gm" style="font-size:.6rem">—</span>';
    var id = 'gm-spark-' + (++_sparkId);
    var w = 80, h = 24;
    return '<canvas id="' + id + '" width="' + w + '" height="' + h + '" style="display:inline-block;vertical-align:middle" data-vals="' + values.join(',') + '" data-color="' + color + '"></canvas>';
  }
  function drawSparkCanvases() {
    document.querySelectorAll('canvas[id^="gm-spark-"]').forEach(function(c) {
      if (c._drawn) return;
      c._drawn = true;
      var vals = c.dataset.vals.split(',').map(Number);
      var color = c.dataset.color || '#94a3b8';
      var ctx = c.getContext('2d');
      var w = c.width, h = c.height, pad = 3;
      if (vals.length < 2) return;
      var min = Math.min.apply(null, vals), max = Math.max.apply(null, vals);
      var range = (max - min) || 1;
      var isUp = vals[vals.length - 1] >= vals[0];
      var lineCol = isUp ? 'rgba(34,197,94,1)' : 'rgba(239,68,68,1)';
      var fillCol = isUp ? 'rgba(34,197,94,.12)' : 'rgba(239,68,68,.12)';
      if (vals[vals.length - 1] === vals[0]) { lineCol = '#94a3b8'; fillCol = 'rgba(148,163,184,.08)'; }
      // grid
      ctx.strokeStyle = 'rgba(255,255,255,.06)';
      ctx.lineWidth = 0.5;
      for (var g = 0; g < 3; g++) {
        var gy = pad + ((h - 2 * pad) / 2) * g;
        ctx.beginPath(); ctx.moveTo(0, gy); ctx.lineTo(w, gy); ctx.stroke();
      }
      // area fill
      ctx.beginPath();
      vals.forEach(function(v, i) {
        var x = (i / (vals.length - 1)) * w;
        var y = h - pad - ((v - min) / range) * (h - 2 * pad);
        i === 0 ? ctx.moveTo(x, y) : ctx.lineTo(x, y);
      });
      ctx.lineTo(w, h); ctx.lineTo(0, h); ctx.closePath();
      ctx.fillStyle = fillCol; ctx.fill();
      // line
      ctx.beginPath();
      ctx.strokeStyle = lineCol; ctx.lineWidth = 1.5; ctx.lineJoin = 'round';
      vals.forEach(function(v, i) {
        var x = (i / (vals.length - 1)) * w;
        var y = h - pad - ((v - min) / range) * (h - 2 * pad);
        i === 0 ? ctx.moveTo(x, y) : ctx.lineTo(x, y);
      });
      ctx.stroke();
      // dot
      var lastV = vals[vals.length - 1];
      var lx = w, ly = h - pad - ((lastV - min) / range) * (h - 2 * pad);
      ctx.beginPath(); ctx.arc(lx - 1, ly, 2, 0, Math.PI * 2); ctx.fillStyle = lineCol; ctx.fill();
    });
  }

  function metricChip(label, value) {
    return (
      '<div style="display:flex;justify-content:space-between;align-items:center;background:rgba(255,255,255,.03);border:1px solid var(--border);border-radius:.55rem;padding:.45rem .55rem">' +
      '<span class="text-muted-gm" style="font-size:.74rem">' +
      label +
      '</span><span class="text-white fw-bold" style="font-size:.86rem">' +
      value +
      "</span></div>"
    );
  }

  function fmt1(val) {
    var n = Number(val);
    if (!Number.isFinite(n)) return "0,0";
    return dec(n, 1);
  }

  fetch(cfg.statsUrl, { credentials: "same-origin" })
    .then(function (r) {
      return r.json();
    })
    .then(function (data) {
      var trend = data.trend || {};
      var dates = trend.dates || [];
      var formData = trend.form || [];
      var condData = trend.condition || [];
      var freshData = trend.freshness || [];
      var chartEl = document.getElementById("teamTrendChart");
      if (!chartEl || typeof Chart === "undefined") return;

      var ctx = chartEl.getContext("2d");
      if (teamTrendChart) teamTrendChart.destroy();
      teamTrendChart = new Chart(ctx, {
        type: "line",
        data: {
          labels: dates.map(function (d) {
            return String(d).slice(5);
          }),
          datasets: [
            {
              label: cfg.labels.form,
              data: formData,
              borderColor: "#22c55e",
              backgroundColor: "transparent",
              tension: 0.35,
              pointRadius: 2.8,
              pointStyle: "circle",
              borderWidth: 2,
            },
            {
              label: cfg.labels.condition,
              data: condData,
              borderColor: "#f59e0b",
              backgroundColor: "transparent",
              borderDash: [6, 3],
              tension: 0.35,
              pointRadius: 2.8,
              pointStyle: "triangle",
              borderWidth: 2,
            },
            {
              label: cfg.labels.freshness,
              data: freshData,
              borderColor: "#38bdf8",
              backgroundColor: "transparent",
              borderDash: [2, 2],
              tension: 0.35,
              pointRadius: 2.8,
              pointStyle: "rect",
              borderWidth: 2,
            },
          ],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { labels: { color: "#94a3b8" } } },
          scales: {
            x: { ticks: { color: "#64748b" } },
            y: { ticks: { color: "#64748b" }, suggestedMin: 0, suggestedMax: 99 },
          },
        },
      });

      var kpi = data.kpi || {};
      var kpiEl = document.getElementById("kpi-today");
      if (kpiEl) {
        kpiEl.innerHTML =
          metricChip(cfg.labels.avgForm, fmt1(kpi.avg_form)) +
          metricChip(
            cfg.labels.avgCondition,
            fmt1(kpi.avg_condition)
          ) +
          metricChip(
            cfg.labels.avgFreshness,
            fmt1(kpi.avg_freshness)
          );
      }

      renderPlayerRows("top-growth", data.topGrowth || [], false);
      renderPlayerRows("top-drop", data.topDrop || [], true);

      var labels = cfg.tacticLabels || {};
      var t = data.tacticTrend || {};
      var rows = "";
      Object.keys(labels).forEach(function (k) {
        var r = t[k] || { current: 0, delta_7d: 0, alloc: 0, history: [] };
        var d = Number(r.delta_7d || 0);
        if (!Number.isFinite(d)) d = 0;
        var pct = Math.round(d * 100);
        var shown = (pct > 0 ? "+" : "") + pct + "%";
        var col = pct > 0 ? "var(--accent-green)" : pct < 0 ? "var(--accent-red)" : "var(--text-secondary)";
        var spark = miniSparkline(r.history || [], col);
        rows +=
          "<tr><td class=\"text-white\">" + labels[k] +
          "</td><td class=\"text-gold fw-bold\">" + (r.current || 0) + "/100" +
          "</td><td style=\"color:" + col + ";font-weight:700\">" + shown +
          "</td><td>" + spark +
          "</td><td class=\"text-muted-gm\">" + (r.alloc || 0) + "/100</td></tr>";
      });
      var trendEl = document.getElementById("tactic-trend-table");
      if (trendEl) {
        var tableHtml =
          '<table class="table table-dark table-sm align-middle mb-0" style="--bs-table-bg:transparent">' +
          "<thead><tr><th>" +
          cfg.labels.tactic +
          "</th><th>" +
          cfg.labels.level +
          "</th><th>" +
          cfg.labels.delta7d +
          "</th><th>" + cfg.labels.trend + "</th><th>" +
          cfg.labels.allocToday +
          "</th></tr></thead><tbody>" +
          rows +
          "</tbody></table>";
        trendEl.innerHTML = rows ? tableHtml : '<p class="text-muted-gm small">' + (cfg.labels.noTacticData || '') + '</p>';
        drawSparkCanvases();
      }
    })
    .catch(function () {});
})();
