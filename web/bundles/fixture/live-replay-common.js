(function (w) {
    'use strict';

    w.GMMatchClock = {
        format: function (minute, added) {
            return String(Math.max(0, Number(minute) || 0)) + (Number(added) > 0 ? '+' + Number(added) : '');
        },
        timeline: function (events) {
            var ends = [45, 90, 105, 120];
            var recovery = {};
            events.forEach(function (event) {
                if (ends.indexOf(Number(event.minute)) !== -1) {
                    recovery[event.minute] = Math.max(recovery[event.minute] || 0, Number(event.added_minute) || 0);
                }
            });
            function at(event) {
                var minute = Number(event.minute) || 0;
                return minute + ends.reduce(function (total, end) {
                    return total + (end < minute ? recovery[end] || 0 : 0);
                }, 0) + (Number(event.added_minute) || 0);
            }
            return {
                at: at,
                display: function (tick) {
                    var elapsed = 0;
                    for (var i = 0; i < ends.length; i++) {
                        var end = ends[i];
                        if (tick <= end + elapsed) { return { minute: tick - elapsed, added: 0 }; }
                        if (tick <= end + elapsed + (recovery[end] || 0)) {
                            return { minute: end, added: tick - end - elapsed };
                        }
                        elapsed += recovery[end] || 0;
                    }
                    return { minute: tick - elapsed, added: 0 };
                }
            };
        }
    };

    function safeEl(id) {
        return id ? document.getElementById(id) : null;
    }

    // Shared lineup state for renderer and non-graphical fallback; no hidden pitch DOM.
    var teams = { home: { players: [] }, away: { players: [] } };
    var kickoffTeams = null;
    var host = safeEl('match-pitch');
    if (host) {
        try { teams = JSON.parse(host.getAttribute('data-lineups')) || teams; } catch (e) { /* empty fallback */ }
    }

    function renderLineupList(side) {
        var team = teams[side] || {};
        var name = safeEl('pitch-' + side + '-name');
        if (name) { name.textContent = (team.team_name || '') + (team.module ? ' (' + team.module + ')' : ''); }
        var list = safeEl('pitch-' + side + '-players');
        if (!list) { return; }
        list.textContent = '';
        (Array.isArray(team.players) ? team.players : []).forEach(function (player) {
            var item = document.createElement('li');
            item.textContent = (player.number || '') + ' ' + (player.position || '') + ' - ' + (player.name || '');
            list.appendChild(item);
        });
    }

    // The replay lineup bar (bundles/fixture/replay-view.js) follows the same shared state.
    function notifyLineups() {
        if (w.GMReplayView && typeof w.GMReplayView.onLineups === 'function') { w.GMReplayView.onLineups(teams); }
    }

    function renderCombined(homeTeam, awayTeam) {
        teams = {
            home: Object.assign({}, homeTeam, { players: Array.isArray(homeTeam.players) ? homeTeam.players.slice() : [] }),
            away: Object.assign({}, awayTeam, { players: Array.isArray(awayTeam.players) ? awayTeam.players.slice() : [] })
        };
        if (!kickoffTeams && (teams.home.players.length || teams.away.players.length)) {
            kickoffTeams = JSON.parse(JSON.stringify(teams));
        }
        renderLineupList('home'); renderLineupList('away');
        notifyLineups();
        ['home','away'].forEach(function (side) {
            ['left','right'].forEach(function (panel) {
                var color = teams[side].kit && teams[side].kit['crest_' + panel];
                if (typeof color !== 'string' || !/^#[0-9a-f]{6}$/i.test(color)) { return; }
                document.querySelectorAll('[data-match-crest="' + side + '"] [data-crest-panel="' + panel + '"]').forEach(function (path) {
                    path.setAttribute('fill', color);
                });
            });
        });
        if (w.GMPitch3D) { w.GMPitch3D.onLineups(); }
    }

    function applySubstitution(side, outId, inPlayer) {
        if ((side !== 'home' && side !== 'away') || !inPlayer || !inPlayer.player_id) { return; }
        var players = teams[side].players || [];
        var index = players.findIndex(function (player) { return Number(player.player_id) === Number(outId); });
        if (index < 0) { return; }
        players[index] = Object.assign({}, inPlayer, { zone: players[index].zone, subbed_off: false });
        renderLineupList(side);
        notifyLineups();
        if (w.GMPitch3D) { w.GMPitch3D.onLineups(); }
    }

    function setTactic(side, style) {
        if ((side === 'home' || side === 'away') && typeof style === 'string') { teams[side].tactic = style; }
    }

    function moveCombiBall(ballPosition, lane, attackSide, positions, event) {
        var bp = parseFloat(ballPosition);
        if (!Number.isFinite(bp)) { return; }
        if (w.GMPitch3D) { w.GMPitch3D.onTick(Math.max(0, Math.min(100, bp)), lane, attackSide, positions, event); }
    }

    function resetPitch() {
        if (kickoffTeams) {
            var initial = JSON.parse(JSON.stringify(kickoffTeams));
            renderCombined(initial.home, initial.away);
        }
        if (w.GMPitch3D) { w.GMPitch3D.reset(); }
    }

    function setTabState(isForm, cfg) {
        var cronaca = safeEl(cfg.tabCronacaPanelId);
        var form = safeEl(cfg.tabFormazioniPanelId);
        var btnCronaca = safeEl(cfg.tabBtnCronacaId);
        var btnForm = safeEl(cfg.tabBtnFormazioniId);
        if (cronaca) {
            cronaca.style.display = isForm ? 'none' : '';
        }
        if (form) {
            form.style.display = isForm ? '' : 'none';
        }
        if (btnCronaca) {
            btnCronaca.className = isForm ? 'btn btn-sm btn-outline-secondary' : 'btn btn-sm btn-gold';
        }
        if (btnForm) {
            btnForm.className = isForm ? 'btn btn-sm btn-gold' : 'btn btn-sm btn-outline-secondary';
        }
    }

    function init(config) {
        var cfg = Object.assign({
            formationsUrl: '',
            loadingId: 'formations-loading',
            contentId: 'formations-content',
            tabCronacaPanelId: 'tab-cronaca-panel',
            tabFormazioniPanelId: 'tab-formazioni-panel',
            tabBtnCronacaId: 'tab-btn-cronaca',
            tabBtnFormazioniId: 'tab-btn-formazioni',
            autoLoad: true,
            withTabSwitcher: false,
            viewerSide: null
        }, config || {});
        if (cfg.viewerSide !== 'home' && cfg.viewerSide !== 'away') {
            cfg.viewerSide = null;
        }

        var formationsLoaded = false;

        function loadFormations() {
            if (!cfg.formationsUrl) {
                return;
            }
            fetch(cfg.formationsUrl, { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data || !data.success) {
                        return;
                    }
                    var loading = safeEl(cfg.loadingId);
                    var content = safeEl(cfg.contentId);
                    if (loading) {
                        loading.style.display = 'none';
                    }
                    if (content) {
                        content.style.display = '';
                    }
                    var homeTeam = data.home || data.home_team || {};
                    var awayTeam = data.away || data.away_team || {};
                    renderCombined(homeTeam, awayTeam);
                    formationsLoaded = true;
                })
                .catch(function () {});
        }

        w._refreshFormationsOnSub = function () {
            formationsLoaded = false;
            var panel = safeEl(cfg.tabFormazioniPanelId);
            if (!panel || panel.style.display !== 'none') {
                loadFormations();
            }
        };

        // Unconditional reload (ignores tab visibility) — replay.js's resetReplay() uses this to put
        // the pitch back on the kickoff XI when scrubbing back to minute 0, undoing any in-place
        // substitution swap applySubstitution() made during the previous playthrough.
        w._reloadFormationsNow = loadFormations;

        if (cfg.withTabSwitcher) {
            w.switchLiveTab = function (tab) {
                var isForm = tab === 'formazioni';
                setTabState(isForm, cfg);
                if (isForm && !formationsLoaded) {
                    loadFormations();
                }
            };
        }

        if (cfg.autoLoad) {
            loadFormations();
        }
    }

    var TALENT_EVENT_CODES = {
        talent_dribbling_success: 'dribbling',
        talent_marking_stop: 'marcatura',
        talent_speed_break: 'velocita',
        talent_heading_open_play: 'colpo_di_testa',
        talent_heading_goal: 'colpo_di_testa',
        talent_vision: 'visione',
        talent_creativity: 'creativita',
        talent_finishing: 'finalizzazione',
        talent_reflex_save: 'riflessi',
        talent_composure: 'freddezza',
        talent_set_piece: 'calci_piazzati'
    };
    function talentCode(type, explicitTalent) {
        return String(explicitTalent || TALENT_EVENT_CODES[type] || '');
    }

    function talentIconHtml(type, explicitTalent) {
        var code = talentCode(type, explicitTalent);
        // Reuse UiIconHelper/gm-icons naming convention instead of maintaining a
        // second talent -> SVG map in JavaScript.
        if (!/^[a-z0-9_]+$/.test(code)) { return ''; }
        var symbol = 'tal-' + code.replace(/_/g, '-');
        return '<svg class="gm-talent-event-icon" viewBox="0 0 24 24" aria-hidden="true">'
            + '<use href="/icons/gm-icons.svg#' + symbol + '"></use></svg>';
    }

    function isTalentEvent(type) {
        return Object.prototype.hasOwnProperty.call(TALENT_EVENT_CODES, String(type || ''));
    }

    // Drawn icons for the commentary rows, shared by the live match and the replay (SIP-0304 §3:
    // no emoji standing in for icons).
    var EVENT_ICON_CLASSES = {
        goal: 'bi-record-circle-fill gm-ev-goal', gk_save: 'bi-shield-check', near_miss: 'bi-wind',
        substitution: 'bi-arrow-left-right gm-ev-sub', tactic_change: 'bi-clipboard',
        half_time: 'bi-pause-circle', half_time_analysis: 'bi-bar-chart', full_time: 'bi-flag-fill',
        full_time_analysis: 'bi-clipboard-data', kickoff: 'bi-play-circle', second_half_start: 'bi-play-circle',
        goal_restart: 'bi-play-circle', pre_match: 'bi-info-circle',
        extra_time_interval: 'bi-hourglass-split', extra_time_start: 'bi-stopwatch', extra_time_half_time: 'bi-pause-circle',
        extra_time_second_half_start: 'bi-play-circle', penalty_shootout_wait: 'bi-hourglass-split',
        penalty_shootout_start: 'bi-bullseye', penalty_shootout_taker: 'bi-person', penalty_shootout_goal: 'bi-check-circle',
        penalty_shootout_saved: 'bi-shield-check', penalty_shootout_miss: 'bi-x-circle', penalty_shootout: 'bi-bullseye',
        midfield_duel: 'bi-arrow-left-right', attack_attempt: 'bi-lightning', counter_attack: 'bi-lightning-charge',
        possession_control: 'bi-arrow-repeat', long_shot: 'bi-bullseye', corner: 'bi-flag', freekick: 'bi-bullseye',
        penalty_awarded: 'bi-exclamation-triangle', penalty_miss: 'bi-x-circle', setpiece_setup: 'bi-people',
        offside: 'bi-flag', offside_trap_success: 'bi-flag', offside_trap_fail: 'bi-flag',
        woodwork: 'bi-slash-square', post: 'bi-slash-square', crossbar: 'bi-slash-square', injury: 'bi-bandaid',
        suspense: 'bi-hourglass-split'
    };
    function eventIconHtml(type) {
        if (type === 'yellow_card' || type === 'red_card') {
            return '<span class="gm-ev-card gm-ev-card-' + (type === 'red_card' ? 'red' : 'yellow') + '" aria-hidden="true"></span>';
        }
        return '<i class="bi ' + (EVENT_ICON_CLASSES[type] || 'bi-dot') + ' gm-ev-icon" aria-hidden="true"></i>';
    }

    w.GMFixtureFormationUi = { init: init };
    w.GMCombiPitch = {
        moveBall: moveCombiBall, applySubstitution: applySubstitution,
        lineups: function () { return teams; }, reset: resetPitch, setTactic: setTactic
    };
    if (host) { renderCombined(teams.home || {}, teams.away || {}); }
    w.GMFixtureEventUi = {
        restartTakerText: function (event) {
            var name = w.GMPitch3D && w.GMPitch3D.restartTakerName(event);
            if (!name) { return ''; }
            var parts = name.trim().split(/\s+/);
            if (parts.length > 1) { name = parts[0].charAt(0) + '. ' + parts.slice(1).join(' '); }
            var italian = String(document.documentElement.lang || '').toLowerCase().indexOf('it') === 0;
            var phrases = italian ? ['{player} batte il calcio di inizio.', 'Si riprende con {player} alla battuta.',
                'Il gioco riprende da {player}.'] : ['{player} takes the kick-off.', 'Play resumes with {player} taking the kick-off.',
                'Play restarts through {player}.'];
            var index = (Number(event.id) || Number(event.minute) || 0) % phrases.length;
            return phrases[Math.abs(index)].replace('{player}', name);
        },
        talentCode: talentCode,
        talentIconHtml: talentIconHtml,
        eventIconHtml: eventIconHtml,
        isTalentEvent: isTalentEvent
    };
}(window));
