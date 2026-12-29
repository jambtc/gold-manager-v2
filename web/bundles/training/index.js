// Training page (views/training/index.php): sliders, player selection, presets and the
// seasonal forecast panel. Moved out of the inline registerJs blocks; page values come from
// data-* on .training-view and the GM_TRAINING_* JSON data blocks (JsonGlobalsAsset).
(function () {
    'use strict';
    var root = document.querySelector('.training-view');
    if (!root) return;

    // Issue #88: Italian decimal comma, same as FormatHelper::dec() on the server.
    function dec(n, digits) { return Number(n).toFixed(digits).replace('.', ','); }

    // Seasonal forecast panel (physical tab only).
    (function() {
        var forecastPanel = document.getElementById('training-forecast-panel');
        if (!forecastPanel) return;
        var forecastUrl = forecastPanel.dataset.forecastUrl || '';
        var forecastI18n;
        try { forecastI18n = JSON.parse(forecastPanel.dataset.forecastI18n || '{}'); } catch (e) { forecastI18n = { labels: {} }; }
        var activePeriod = 'full';
        var currentPlayerId = parseInt(forecastPanel.dataset.selectedPlayerId || '0', 10) || 0;

        function deltaColor(d) { return d > 0 ? '#4ade80' : d < 0 ? '#f87171' : 'rgba(255,255,255,.35)'; }

        function renderForecast(data) {
            var body = document.getElementById('forecastBody');
            if (!body) return;
            if (data.error) { body.innerHTML = '<p class="text-muted-gm small mb-0">' + data.error + '</p>'; return; }
            var nameEl = document.getElementById('forecast-player-name');
            if (nameEl && data.player_name) nameEl.textContent = data.player_name;
            var proj = data.projections || {};
            var labels = forecastI18n.labels;
            var html = '';
            if (data.decline_risk) html += '<p style="font-size:.65rem;color:#f87171;margin-bottom:.35rem"><i class="bi bi-exclamation-triangle-fill me-1"></i>' + forecastI18n.veteranDeclineRisk + '</p>';
            html += '<div style="display:grid;grid-template-columns:1fr 1fr;gap:.2rem .6rem">';
            Object.keys(labels).forEach(function(k) {
                var p = proj[k]; if (!p) return;
                var d = p.delta, sign = d > 0 ? '+' : '', col = deltaColor(d);
                html += '<div style="font-size:.7rem;line-height:1.6"><span style="color:rgba(255,255,255,.5);display:inline-block;width:2.2rem">' + labels[k] + '</span><span style="color:rgba(255,255,255,.8)">' + p.current + '</span><span style="color:rgba(255,255,255,.35)"> → </span><span style="color:' + col + ';font-weight:600">' + p.projected + '</span>' + (d !== 0 ? ' <span style="color:' + col + ';font-size:.6rem">(' + sign + d + ')</span>' : '') + '</div>';
            });
            html += '</div>';
            body.innerHTML = html;
        }

        function loadForecast(pid, period) {
            var body = document.getElementById('forecastBody');
            if (body) body.innerHTML = '<p class="text-muted-gm small mb-0">' + forecastI18n.loading + '</p>';
            fetch(forecastUrl + '?playerId=' + pid + '&period=' + period, {credentials:'same-origin'}).then(function(r){return r.json()}).then(renderForecast).catch(function(){
                var b = document.getElementById('forecastBody'); if(b) b.innerHTML='<p class="text-muted-gm small mb-0">' + forecastI18n.error + '</p>';
            });
        }

        document.querySelectorAll('.forecast-pill').forEach(function(btn) {
            btn.addEventListener('click', function() {
                activePeriod = this.dataset.period;
                document.querySelectorAll('.forecast-pill').forEach(function(b){b.classList.remove('btn-gold');b.classList.add('btn-outline-secondary')});
                this.classList.remove('btn-outline-secondary'); this.classList.add('btn-gold');
                loadForecast(currentPlayerId, activePeriod);
            });
        });

        window._gmLoadForecast = function(pid) { currentPlayerId = pid; loadForecast(pid, activePeriod); };
        if (currentPlayerId > 0) loadForecast(currentPlayerId, activePeriod);
    })();

    const MATCH_SOON = root.dataset.matchSoon === '1';
    const CURRENT_TAB = root.dataset.tab || '';
    const GYM_FIELDS = ['alloc_forma', 'alloc_cond'];
    const TECH_FIELDS = ['alloc_po','alloc_df','alloc_cn','alloc_pa','alloc_rg','alloc_cr','alloc_tc','alloc_tr'];
    const TALENT_FIELDS = ['alloc_calci_piazzati','alloc_creativita','alloc_dribbling','alloc_velocita','alloc_visione','alloc_marcatura','alloc_riflessi','alloc_finalizzazione','alloc_freddezza','alloc_colpo_di_testa'];
    const GYM_CAP = 100;
    const TECH_CAP = 100;
    const TACTIC_CAP = 100;
    const FOCUS_TACTIC_FIELDS = ['pressing','contropiede','possesso','palla_bassa','lancio_lungo','catenaccio','ampiezza_fasce','attacco_centrale'];
    const ORGANIZATION_TACTIC_FIELDS = ['marcatura_uomo','marcatura_zona','fuorigioco'];
    const ORGANIZATION_MAINTENANCE_LABEL = root.dataset.organizationMaintenanceLabel || '';
    // Issue #131: translated per-day / per-week units, the same the view prints.
    const UNIT_DAY = '/' + (root.dataset.unitDay || 'd');
    const UNIT_WEEK = '/' + (root.dataset.unitWeek || 'wk');
    window.updateSlider = function(name, val) {
        val = parseInt(val) || 0;
        val = Math.max(0, Math.min(100, val));
        if (CURRENT_TAB === 'fisico' && TALENT_FIELDS.indexOf(name) < 0) {
            var isGym = GYM_FIELDS.indexOf(name) >= 0;
            var group = isGym ? GYM_FIELDS : TECH_FIELDS;
            var cap = isGym ? GYM_CAP : TECH_CAP;
            var others = 0;
            group.forEach(function(f){ if (f !== name) { var s = document.getElementById('sl_' + f); if (s) others += parseInt(s.value)||0; } });
            val = Math.min(val, Math.max(0, cap - others));
        } else if (CURRENT_TAB === 'tattico') {
            var group = FOCUS_TACTIC_FIELDS.indexOf(name) >= 0 ? FOCUS_TACTIC_FIELDS : ORGANIZATION_TACTIC_FIELDS;
            var others = 0;
            group.forEach(function(field) {
                if (field === name) return;
                var input = document.getElementById('sl_' + field);
                if (input) others += parseInt(input.value) || 0;
            });
            val = Math.min(val, Math.max(0, TACTIC_CAP - others));
        }
        var slider = document.getElementById('sl_' + name);
        if (slider) slider.value = val;
        var lbl = document.getElementById('lbl_' + name); if (lbl) lbl.textContent = val;
        window.updateTrainingProjection(name, val);
        window.recalc();
    };
    window.updateTrainingProjection = function(name, val) {
        val = parseInt(val) || 0;
        var proj = document.getElementById('proj_' + name);
        if (proj) {
            if (ORGANIZATION_TACTIC_FIELDS.indexOf(name) >= 0) {
                var organizationInput = document.getElementById('sl_' + name);
                var organizationLevel = organizationInput
                    ? parseInt(organizationInput.getAttribute('data-current-skill') || '0', 10)
                    : 0;
                var maintenance = 15 + Math.max(0, Math.min(100, organizationLevel)) * 0.20;
                var organizationNet = val - maintenance;
                var atUpperLimit = organizationLevel >= 100 && organizationNet >= 0;
                var atLowerLimit = organizationLevel <= 0 && organizationNet <= 0;
                var isStable = atUpperLimit || atLowerLimit || Math.abs(organizationNet) < 0.001;
                proj.textContent = isStable ? '=' : (organizationNet > 0 ? '+' : '-');
                proj.style.color = !isStable && organizationNet > 0
                    ? 'var(--accent-green)'
                    : (!isStable ? 'var(--accent-red)' : 'var(--text-secondary)');
                proj.title = ORGANIZATION_MAINTENANCE_LABEL.replace('{points}', dec(maintenance, 1));
                return;
            }
            var net = val - 5;
            if (name === 'alloc_forma' || name === 'alloc_cond') {
                var gymDelta = net >= 0 ? (net / 95.0) * (19.0 / 9.0) : (net / 5.0);
                var sign = gymDelta >= 0 ? '+' : '';
                proj.textContent = sign + dec(gymDelta, 1) + UNIT_DAY;
                proj.style.color = gymDelta >= 0 ? 'var(--accent-green)' : 'var(--accent-red)';
            } else if (net > 0) {
                var base = net / 95;
                var slEl = document.getElementById('sl_' + name);
                var skillVal = slEl ? parseInt(slEl.getAttribute('data-current-skill')) || 50 : 50;
                var phaseMod = skillVal < 40 ? 1.35 : (skillVal < 80 ? 1.0 : 0.45);
                proj.textContent = '+' + dec(base * phaseMod, 2) + UNIT_WEEK;
                proj.style.color = 'var(--accent-green)';
            } else if (net === 0) {
                proj.textContent = '=';
                proj.style.color = 'var(--text-secondary)';
            } else {
                proj.textContent = '-' + dec(-net / 5 * 0.5, 2) + UNIT_WEEK;
                proj.style.color = 'var(--accent-red)';
            }
        }
    };
    window.setTrainingInjuryState = function(player) {
        var injured = !!(player && player.injured);
        var notice = document.getElementById('training-injury-notice');
        var message = document.getElementById('training-injury-message');
        if (notice) notice.style.display = injured ? 'flex' : 'none';
        if (message) message.textContent = injured ? (player.injuryLabel || '') : '';

        var form = document.getElementById('player-training-form');
        if (!form) return;
        form.querySelectorAll('input[type="range"], button').forEach(function(control) {
            control.disabled = injured;
        });
    };
    window.selectTrainingPlayer = function(playerId) {
        if (!window.GM_TRAINING_PLAYER_CFG || !window.GM_TRAINING_PLAYER_CFG.players) return;
        var cfg = window.GM_TRAINING_PLAYER_CFG;
        var player = cfg.players[playerId];
        if (!player) return;
        var row = player.row || {};
        var current = player.current || {};
        var hidden = document.getElementById('training-player-id');
        if (hidden) hidden.value = playerId;
        var label = document.getElementById('selected-player-label');
        if (label) label.textContent = player.name + ' (' + player.position + ')';
        cfg.fields.forEach(function(field) {
            var value = parseInt(row[field] || 0, 10) || 0;
            var cur = parseInt(current[field] ?? 50, 10) || 0;
            var slider = document.getElementById('sl_' + field);
            if (slider) {
                slider.value = value;
                slider.setAttribute('data-current-skill', cur);
            }
            var lbl = document.getElementById('lbl_' + field);
            if (lbl) lbl.textContent = value;
            // The Lv badge and its bar are rendered server-side for the player loaded with the
            // page: without this they would keep showing that player's skills after a switch.
            var lv = document.getElementById('lv_' + field);
            if (lv) lv.textContent = cur;
            var bar = document.getElementById('bar_' + field);
            if (bar) bar.style.width = cur + '%';
            window.updateTrainingProjection(field, value);
        });
        document.querySelectorAll('.player-train-item').forEach(function(btn) {
            btn.classList.toggle('active', parseInt(btn.dataset.playerId || '0', 10) === parseInt(playerId, 10));
        });
        window.setTrainingInjuryState(player);
        window.recalc();
        if (typeof window._gmLoadPlayerProgress === 'function') {
            window._gmLoadPlayerProgress(playerId);
        }
        if (typeof window._gmLoadForecast === 'function') {
            window._gmLoadForecast(playerId);
        }
    };
    window.applyTrainingPreset = function(mode) {
        if (!window.GM_TRAINING_PLAYER_CFG || !window.GM_TRAINING_PLAYER_CFG.players) return;
        var cfg = window.GM_TRAINING_PLAYER_CFG;
        var playerId = parseInt(document.getElementById('training-player-id')?.value || cfg.selectedPlayerId || 0, 10);
        var player = cfg.players[playerId];
        if (!player) return;
        var current = player.current || {};
        var preset = mode === 'role' ? (cfg.presets[player.position] || cfg.presets['MF']) : cfg.presets['balanced'];
        cfg.fields.forEach(function(field) {
            var value = parseInt(preset[field] || 0, 10) || 0;
            var slider = document.getElementById('sl_' + field);
            if (slider) {
                slider.value = value;
                slider.setAttribute('data-current-skill', parseInt(current[field] ?? 50, 10) || 0);
            }
            var lbl = document.getElementById('lbl_' + field);
            if (lbl) lbl.textContent = value;
            window.updateTrainingProjection(field, value);
        });
        window.recalc();
    };
    window.recalc = function() {
        if (CURRENT_TAB === 'fisico') {
            var gymT = 0, techT = 0;
            GYM_FIELDS.forEach(function(f){ var s = document.getElementById('sl_' + f); if (s) gymT += parseInt(s.value)||0; });
            TECH_FIELDS.forEach(function(f){ var s = document.getElementById('sl_' + f); if (s) techT += parseInt(s.value)||0; });
            var gymSticky = document.getElementById('gym-pts-sticky'); if (gymSticky) { gymSticky.textContent = gymT + '/100'; gymSticky.style.color = gymT > GYM_CAP ? 'var(--accent-red)' : 'var(--accent-green)'; }
            var techSticky = document.getElementById('tech-pts-sticky'); if (techSticky) { techSticky.textContent = techT + '/100'; techSticky.style.color = techT > TECH_CAP ? 'var(--accent-red)' : 'var(--gold)'; }
            var gymBarSticky = document.getElementById('gym-bar-sticky'); if (gymBarSticky) gymBarSticky.style.width = Math.min(100, gymT) + '%';
            var techBarSticky = document.getElementById('tech-bar-sticky'); if (techBarSticky) techBarSticky.style.width = Math.min(100, techT) + '%';

            var load = Math.min(100, gymT);
            var loadLabel = document.getElementById('load-label');
            var frLabel = document.getElementById('freshness-impact');
            var warn = document.getElementById('match-week-warning');
            if (loadLabel) {
                var txt = '';
                var col = 'var(--text-secondary)';
                // Translated labels come from the page (GM_TRAINING_PLAYER_CFG.loadLabels).
                var loadLabels = (window.GM_TRAINING_PLAYER_CFG && window.GM_TRAINING_PLAYER_CFG.loadLabels) || {};
                if (load >= 70) { txt = loadLabels.heavy || 'Heavy'; col = 'var(--accent-red)'; }
                else if (load >= 45) { txt = loadLabels.moderate || 'Moderate'; col = 'var(--gold)'; }
                else if (load >= 20) { txt = loadLabels.light || 'Light'; col = 'var(--accent-green)'; }
                else { txt = loadLabels.rest || 'Rest'; col = 'var(--accent-blue)'; }
                loadLabel.textContent = txt + ' (' + load + ')';
                loadLabel.style.color = col;
            }
            if (frLabel) {
                // Freshness delta = pure linear function of gym allocation (forma+cond).
                // Mirrors PhysicalHelper::dailyFreshnessDelta exactly: gym cap 100, 0→+10, 100→0.
                var phpRound = function(x) { return Math.sign(x) * Math.round(Math.abs(x)); };
                var gymSum = Math.max(0, Math.min(100, gymT));
                var delta = phpRound(10.0 - gymSum / 10.0);
                var sign = delta > 0 ? '+' : '';
                frLabel.textContent = sign + delta;
                frLabel.style.color = delta < 0 ? 'var(--accent-red)' : 'var(--accent-green)';
            }
            if (warn) {
                warn.style.display = (MATCH_SOON && load > 60) ? 'block' : 'none';
            }
            return;
        }
        if (CURRENT_TAB === 'tattico') {
            var sumGroup = function(fields) {
                return fields.reduce(function(total, field) {
                    var input = document.getElementById('sl_' + field);
                    return total + (input ? parseInt(input.value) || 0 : 0);
                }, 0);
            };
            var focus = sumGroup(FOCUS_TACTIC_FIELDS);
            var organization = sumGroup(ORGANIZATION_TACTIC_FIELDS);
            var focusSticky = document.getElementById('focus-pts-sticky'); if (focusSticky) { focusSticky.textContent = focus + '/100'; focusSticky.style.color = focus > TACTIC_CAP ? 'var(--accent-red)' : 'var(--gold)'; }
            var organizationSticky = document.getElementById('organization-pts-sticky'); if (organizationSticky) { organizationSticky.textContent = organization + '/100'; organizationSticky.style.color = organization > TACTIC_CAP ? 'var(--accent-red)' : 'var(--gold)'; }
            var focusBarSticky = document.getElementById('focus-bar-sticky'); if (focusBarSticky) focusBarSticky.style.width = Math.min(100, focus) + '%';
            var organizationBarSticky = document.getElementById('organization-bar-sticky'); if (organizationBarSticky) organizationBarSticky.style.width = Math.min(100, organization) + '%';
        }
    };
    if (CURRENT_TAB === 'fisico' && window.GM_TRAINING_PLAYER_CFG) {
        window.setTrainingInjuryState(
            window.GM_TRAINING_PLAYER_CFG.players[window.GM_TRAINING_PLAYER_CFG.selectedPlayerId] || null
        );
    }
    window.recalc();

    // Former inline handlers.
    document.querySelectorAll('input.trn-slider-input').forEach(function (input) {
        input.addEventListener('input', function () { window.updateSlider(input.name, input.value); });
    });
    document.querySelectorAll('.player-train-item[data-player-id]').forEach(function (btn) {
        btn.addEventListener('click', function () { window.selectTrainingPlayer(parseInt(btn.dataset.playerId, 10)); });
    });
    document.querySelectorAll('[data-training-preset]').forEach(function (btn) {
        btn.addEventListener('click', function () { window.applyTrainingPreset(btn.dataset.trainingPreset); });
    });
}());
