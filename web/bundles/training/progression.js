(function () {
  "use strict";

  var cfg = window.GM_TRAINING_PROGRESS_CFG || null;
  if (!cfg || !cfg.enabled) return;
  if (typeof Chart === "undefined") return;

  var playerChart = null;

  // Issue #88: Italian decimal comma, same as FormatHelper::dec() on the server.
  function dec(n, digits) { return Number(n).toFixed(digits).replace(".", ","); }
  var statLabels  = cfg.statLabels || {};
  var allKeys     = Object.keys(statLabels);

  var ATHLETIC_KEYS = ["form", "freshness", "condition_val"];
  var TECH_KEYS     = allKeys.filter(function (k) { return ATHLETIC_KEYS.indexOf(k) === -1; });

  var ROLE_PRESETS = {
    GK: ["skill_po"],
    DF: ["skill_po", "skill_df", "skill_cn"],
    MF: ["skill_pa", "skill_rg", "skill_cn", "skill_tc"],
    WG: ["skill_cr", "skill_tc", "skill_pa", "skill_tr"],
    FW: ["skill_tr", "skill_tc", "skill_cr"],
  };

  var COLORS = {
    skill_po: "#f59e0b", skill_df: "#3b82f6", skill_cn: "#22c55e",
    skill_pa: "#a855f7", skill_rg: "#06b6d4", skill_cr: "#f97316",
    skill_tc: "#84cc16", skill_tr: "#ec4899", skill_cp: "#e879f9",
    form: "#fb7185", freshness: "#4ade80", condition_val: "#38bdf8",
  };

  var currentPosition = "";
  var activeKeys = new Set(allKeys);
  var currentSnapshots = [];

  // ── localStorage helpers ─────────────────────────────────────────────────
  function lsKey(pos) { return "gm_prog_" + (pos || "all"); }

  function saveSelection(pos) {
    try { localStorage.setItem(lsKey(pos), JSON.stringify(Array.from(activeKeys))); } catch (e) {}
  }

  function loadSelection(pos) {
    try {
      var raw = localStorage.getItem(lsKey(pos));
      if (raw) {
        var parsed = JSON.parse(raw);
        if (Array.isArray(parsed)) {
          activeKeys = new Set(parsed.filter(function (k) { return allKeys.indexOf(k) !== -1; }));
          if (activeKeys.size === 0) activeKeys = new Set(allKeys);
          return;
        }
      }
    } catch (e) {}
    applyPreset(pos, false);
  }

  function applyPreset(pos, save) {
    var preset = ROLE_PRESETS[pos];
    activeKeys = preset
      ? new Set(preset.concat(ATHLETIC_KEYS))
      : new Set(allKeys);
    if (save !== false) saveSelection(pos);
  }

  // ── Chart Y range from visible data ──────────────────────────────────────
  function dataRange(snaps) {
    var vals = [];
    snaps.forEach(function (s) {
      activeKeys.forEach(function (k) {
        var v = parseFloat(s[k]);
        if (!isNaN(v)) vals.push(v);
      });
    });
    if (!vals.length) return { min: 0, max: 99 };
    var lo = Math.min.apply(null, vals);
    var hi = Math.max.apply(null, vals);
    var pad = Math.max(3, Math.round((hi - lo) * 0.12));
    return { min: Math.max(0, lo - pad), max: Math.min(99, hi + pad) };
  }

  // ── Render chart from current snapshots + activeKeys ─────────────────────
  function renderChart() {
    var snaps = currentSnapshots;
    if (!snaps.length) return;

    var labels = snaps.map(function (s) { return s.snapshot_date.slice(5); });
    var datasets = allKeys
      .filter(function (k) { return activeKeys.has(k); })
      .map(function (k) {
        var isAthletic = ATHLETIC_KEYS.indexOf(k) !== -1;
        return {
          label: statLabels[k],
          data: snaps.map(function (s) { return parseFloat(s[k]); }),
          borderColor: COLORS[k] || "#94a3b8",
          backgroundColor: "transparent",
          tension: isAthletic ? 0.4 : 0.25,
          pointRadius: isAthletic ? 3.5 : 2.4,
          borderWidth: isAthletic ? 2.5 : 1.8,
          borderDash: isAthletic ? [4, 2] : [],
        };
      });

    var range = dataRange(snaps);
    var chartEl = document.getElementById("playerChart");
    if (!chartEl) return;
    if (playerChart) playerChart.destroy();
    playerChart = new Chart(chartEl.getContext("2d"), {
      type: "line",
      data: { labels: labels, datasets: datasets },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: { duration: 220 },
        plugins: {
          legend: { labels: { color: "#94a3b8", boxWidth: 10, font: { size: 11 } } },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                var v = ctx.parsed.y;
                return " " + ctx.dataset.label + ": " + (Number.isFinite(v) ? dec(v, 1) : "—");
              },
            },
          },
        },
        scales: {
          x: { ticks: { color: "#64748b", font: { size: 10 } } },
          y: { ticks: { color: "#64748b" }, min: range.min, max: range.max },
        },
      },
    });
  }

  // ── Delta badges ─────────────────────────────────────────────────────────
  function renderBadges() {
    var snaps = currentSnapshots;
    var last  = snaps.length ? snaps[snaps.length - 1] : null;
    var deltas = last && last.deltas ? last.deltas : {};

    function badge(k) {
      var d = deltas[k];
      if (d === null || d === undefined) {
        return '<span class="gm-prog-badge text-secondary"><strong>' + statLabels[k] + "</strong> —</span>";
      }
      var val = parseFloat(d);
      var col = val > 0.05 ? "var(--accent-green)" : val < -0.05 ? "var(--accent-red)" : "var(--text-secondary)";
      var sign = val > 0 ? "+" : "";
      var disp = sign + (Math.abs(val) < 0.1 && val !== 0 ? dec(val, 2) : dec(val, 1));
      return '<span class="gm-prog-badge" style="color:' + col + '"><strong>' + statLabels[k] + "</strong> " + disp + "</span>";
    }

    var techNonZero = TECH_KEYS.filter(function(k) { return Math.abs(deltas[k] || 0) >= 0.05; });
    var athNonZero = ATHLETIC_KEYS.filter(function(k) { return Math.abs(deltas[k] || 0) >= 0.05; });

    var el = document.getElementById("delta-badges");
    if (el) {
      if (techNonZero.length === 0 && athNonZero.length === 0) {
        el.innerHTML = '<div class="text-muted-gm small">' + (cfg.labelNoData || '') + '</div>';
      } else {
        var html = '';
        if (techNonZero.length > 0) {
          html += '<div class="gm-prog-group"><span class="gm-prog-label">' + (cfg.labelTechnical || '') + '</span><div class="d-flex flex-wrap gap-1">' + techNonZero.map(badge).join("") + '</div></div>';
        }
        if (athNonZero.length > 0) {
          html += '<div class="gm-prog-group mt-2"><span class="gm-prog-label">' + (cfg.labelAthletic || '') + '</span><div class="d-flex flex-wrap gap-1">' + athNonZero.map(badge).join("") + '</div></div>';
        }
        el.innerHTML = html;
      }
    }
  }

  // ── Toggle button UI ──────────────────────────────────────────────────────
  function renderToggles() {
    var container = document.getElementById("stat-toggles");
    if (!container) return;

    function toggleBtn(k) {
      var on = activeKeys.has(k);
      var col = COLORS[k] || "#94a3b8";
      return '<button type="button" class="gm-stat-toggle ' + (on ? "active" : "") + '" data-key="' + k + '" ' +
        'style="' + (on ? "border-color:" + col + ";color:" + col + ";" : "") + '">' +
        statLabels[k] +
        "</button>";
    }

    var techHtml     = TECH_KEYS.map(toggleBtn).join("");
    var athleticHtml = ATHLETIC_KEYS.map(toggleBtn).join("");

    container.innerHTML =
      '<div class="d-flex flex-wrap align-items-center gap-1 mb-1">' + techHtml +
      '<span style="width:1px;height:18px;background:var(--border);margin:0 4px"></span>' +
      athleticHtml + "</div>";

    container.querySelectorAll(".gm-stat-toggle").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var k = this.getAttribute("data-key");
        if (activeKeys.has(k)) {
          if (activeKeys.size > 1) activeKeys.delete(k);
        } else {
          activeKeys.add(k);
        }
        saveSelection(currentPosition);
        renderToggles();
        renderChart();
      });
    });
  }

  // ── Preset buttons ─────────────────────────────────────────────────────
  function renderPresets(pos) {
    var container = document.getElementById("role-presets");
    if (!container) return;
    var roles = ["GK", "DF", "MF", "WG", "FW"];
    var html = roles.map(function (r) {
      var on = pos === r;
      return '<button type="button" class="gm-preset-btn ' + (on ? "active" : "") + '" data-role="' + r + '">' + r + "</button>";
    }).join("") +
      '<button type="button" class="gm-preset-btn ' + (!pos ? "active" : "") + '" data-role="">' +
      (cfg.labelAll || '') + "</button>";

    container.innerHTML = html;

    container.querySelectorAll(".gm-preset-btn").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var role = this.getAttribute("data-role");
        applyPreset(role, true);
        renderPresets(role);
        renderToggles();
        renderChart();
      });
    });
  }

  // ── Mark active player ────────────────────────────────────────────────────
  function markActive(playerId) {
    document.querySelectorAll(".player-progress-item").forEach(function (btn) {
      var isActive = parseInt(btn.getAttribute("data-player-id") || "0", 10) === playerId;
      btn.classList.toggle("active", isActive);
      btn.style.borderColor = isActive ? "rgba(245,158,11,.55)" : "var(--border)";
      btn.style.background  = isActive ? "rgba(245,158,11,.12)" : "";
    });
  }

  // ── Load player data ──────────────────────────────────────────────────────
  function loadPlayer(playerId) {
    if (!playerId) return;
    fetch(cfg.progressUrl + "?playerId=" + playerId + "&weeks=14", { credentials: "same-origin" })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        var nameEl = document.getElementById("progress-player-name");
        if (nameEl) {
          var pname = data.player && data.player.name ? data.player.name : "—";
          var ppos  = data.player && data.player.position ? " (" + data.player.position + ")" : "";
          nameEl.textContent = pname + ppos;
        }

        var pos = data.player && data.player.position ? data.player.position.toUpperCase() : "";
        if (pos !== currentPosition) {
          currentPosition = pos;
          loadSelection(pos);
          renderPresets(ROLE_PRESETS[pos] ? pos : "");
          renderToggles();
        }

        var snaps = data.snapshots || [];
        if (snaps.length < 2) {
          var deltaEl = document.getElementById("delta-badges");
          if (deltaEl) {
            deltaEl.innerHTML = '<span class="text-muted-gm small">' + (cfg.labelNoData || '') + "</span>";
          }
          if (playerChart) { playerChart.destroy(); playerChart = null; }
          markActive(playerId);
          return;
        }

        currentSnapshots = snaps;
        renderChart();
        renderBadges();
        markActive(playerId);
      })
      .catch(function () {});
  }

  // ── Boot ──────────────────────────────────────────────────────────────────
  document.querySelectorAll(".player-progress-item").forEach(function (btn) {
    btn.addEventListener("click", function () {
      loadPlayer(parseInt(this.getAttribute("data-player-id") || "0", 10));
    });
  });

  // init UI skeletons
  renderPresets("");
  renderToggles();

  window._gmLoadPlayerProgress = loadPlayer;
  if (cfg.firstPlayerId > 0) loadPlayer(cfg.firstPlayerId);
})();
