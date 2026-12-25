(function (w) {
    'use strict';

    // Pitch dimensions in meters. Home attacks +x; away is mirrored onto the same axes.
    // Z is the lateral axis; its sign convention is arbitrary (fixed once here, documented in README).
    var PITCH_L = 105;
    var PITCH_W = 68;

    // Depth-per-row table (owned here since the old scene was removed in SIP-0320 phase 3): row 1 is
    // each team's own most advanced outfield row (zone 1-7), row 9 its deepest (zone 57-63).
    var DISPLAY_ROW_DEPTH = [0.74, 0.69, 0.64, 0.55, 0.45, 0.35, 0.27, 0.21, 0.15];
    var GK_FRAME_X = 0.10435; // goalkeeper depth in the engine frame (0..1 along the length)

    // Same per-event-type fallback ball depth (0..1, home-goal-to-away-goal) as
    // web/bundles/fixture/replay.js's BALL_DEPTH, used only when ball_position is missing.
    var BALL_DEPTH_DEFAULT = {
        goal_restart: 0.5,
        goal: 1.0, penalty_awarded: 0.97, penalty_miss: 0.97,
        corner: 0.9, freekick: 0.9, gk_save: 0.88, near_miss: 0.85,
        attack_attempt: 0.74, midfield_duel: 0.62, possession_control: 0.58,
        kickoff: 0.5, second_half_start: 0.5
    };

    // Suggested seconds to "recite" each beat. 0 = skip (no action to animate, e.g. tactical/
    // announcement events) — the event still appears in `beats`, only its duration is 0.
    // Types not listed here (e.g. future event types the engine might add) also default to 0.
    var DURATIONS = {
        goal: 9, penalty_awarded: 9, penalty_miss: 9, penalty_shootout_goal: 9, penalty_shootout_miss: 9,
        gk_save: 6, near_miss: 6, penalty_shootout_saved: 6,
        corner: 7, freekick: 7,
        yellow_card: 4, red_card: 4, midfield_duel: 4, offside_trap_fail: 4,
        attack_attempt: 6,
        substitution: 5,
        possession_control: 3,
        pre_match: 0, kickoff: 0, tactic_change: 0, man_marking_stop: 0, goal_restart: 0,
        half_time: 0, half_time_analysis: 0, second_half_start: 0, full_time: 0, full_time_analysis: 0,
        extra_time_interval: 0, extra_time_start: 0, extra_time_half_time: 0, extra_time_second_half_start: 0,
        penalty_shootout_wait: 0, penalty_shootout_start: 0, penalty_shootout_taker: 0, penalty_shootout: 0,
        substitution_batch_start: 0, substitution_cancelled: 0
    };

    function hexToInt(hex) {
        return parseInt(String(hex || '#FFFFFF').replace('#', ''), 16) || 0xFFFFFF;
    }

    // Relative luminance (sRGB) to pick a legibly contrasting shorts color for a single-color kit.
    function contrastColor(hex) {
        var n = hexToInt(hex);
        var r = (n >> 16) & 0xFF, g = (n >> 8) & 0xFF, b = n & 0xFF;
        var lum = (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255;
        return lum > 0.5 ? '#000000' : '#FFFFFF';
    }

    // The game stores only 2-3 kit colors (shirt/trim + number), not the 5 fields the 3D model
    // needs. Two distinct colors: shirt=primary, socks=primary (common real-kit pattern),
    // shorts=trim. One single color (no real trim): shorts falls back to black/white by contrast.
    function deriveKit(primary, secondary, numberColor) {
        var left = primary || '#FFFFFF';
        var right = secondary || left;
        var sameColor = left.toUpperCase() === right.toUpperCase();
        return {
            shirt: hexToInt(left),
            trim: hexToInt(right),
            shorts: hexToInt(sameColor ? contrastColor(left) : right),
            socks: hexToInt(left),
            number: hexToInt(numberColor || '#FFFFFF')
        };
    }

    // Converts a formation zone (1-63 grid of 7 columns x 9 rows, 64 = goalkeeper) into meters,
    // using the same grid as pitch-3d.js's staticFrameOf/frameWorldOf but remapped onto this
    // adapter's own world axes (home attacks +x; z mirrored for away onto a shared width axis).
    function zoneToXZ(zone, isHome) {
        zone = parseInt(zone, 10);
        var frameX, frameY;
        if (zone === 64) {
            frameX = isHome ? GK_FRAME_X : 1 - GK_FRAME_X;
            frameY = 0.5;
        } else {
            var row = Math.floor((zone - 1) / 7) + 1;
            var col = ((zone - 1) % 7) + 1;
            var localDepth = DISPLAY_ROW_DEPTH[row - 1];
            frameX = isHome ? localDepth : 1 - localDepth;
            frameY = 0.1 + (col - 1) / 6 * 0.8;
        }
        // frameX: 0 = home's own goal line, 1 = away's own goal line -> home attacks +x.
        var x = (frameX - 0.5) * PITCH_L;
        // Lateral axis mirrored for away so both teams share one absolute pitch-width convention,
        // not one relative to each team's own build-up side (same approach as frameWorldOf).
        var ly = isHome ? frameY : 1 - frameY;
        var z = (ly - 0.5) * PITCH_W;
        return { x: x, z: z };
    }

    // The 3D director knows four lines; the game's position codes collapse onto them
    // (zone 64 is always the goalkeeper).
    function roleOf(p) {
        if (parseInt(p.zone, 10) === 64) { return 'GK'; }
        var code = String(p.position || '').toUpperCase();
        if (code.charAt(0) === 'G') { return 'GK'; }
        if (code.charAt(0) === 'D') { return 'DF'; }
        if (code.charAt(0) === 'M') { return 'MF'; }
        return 'FW';
    }

    function buildTeamSide(payload, isHome) {
        var kitSrc = payload.kit || {};
        var kit = deriveKit(kitSrc.kit_left, kitSrc.kit_right, kitSrc.number_color);
        var gkSrc = payload.goalkeeper_kit || {};
        var gk = deriveKit(gkSrc.body, gkSrc.shine, gkSrc.number_color);
        // the starting XI as it kicked off: players flagged subbed_off left later in the match
        var players = (payload.players || []).filter(function (p) { return p && p.zone; }).map(function (p) {
            var pos = zoneToXZ(p.zone, isHome);
            return {
                id: p.player_id, name: p.name, number: p.number, role: roleOf(p), zone: parseInt(p.zone, 10),
                captain: !!p.is_captain, x: pos.x, z: pos.z
            };
        });
        return { name: payload.team_name || '', kit: kit, gk: gk, players: players };
    }

    // Same fallback as replay.js's moveReplayBall: a persisted attack_side wins, otherwise fall
    // back to the team the event belongs to (away team_side -> away, everything else -> home).
    function resolveAttackSide(ev) {
        if (ev.attack_side === 'home' || ev.attack_side === 'away') { return ev.attack_side; }
        return ev.team_side === 'away' ? 'away' : 'home';
    }

    // Same fallback as replay.js's replayAttackLane: a persisted lane only counts when paired
    // with a valid attack_side; otherwise the legacy L/C/R detail.side; otherwise neutral centre.
    function resolveLane(ev) {
        if ((ev.attack_lane === 'l' || ev.attack_lane === 'c' || ev.attack_lane === 'r')
            && (ev.attack_side === 'home' || ev.attack_side === 'away')) {
            return ev.attack_lane;
        }
        var legacy = ev.side ? String(ev.side).toLowerCase() : '';
        if (legacy === 'l' || legacy === 'c' || legacy === 'r') { return legacy; }
        return 'c';
    }

    var LANE_OFFSET_M = PITCH_W / 4; // ~17m, a plausible wing position

    // null means "no ball signal at all for this event": leave the ball where it already is,
    // same behavior as replay.js's moveReplayBall when both ball_position and the type's default
    // depth are missing.
    function ballPositionFor(ev, attackSide) {
        var bp = parseFloat(ev.ball_position);
        if (ev.ball_position === null || ev.ball_position === undefined || isNaN(bp)) {
            var depth = BALL_DEPTH_DEFAULT[ev.type];
            if (depth == null) { return null; }
            bp = attackSide === 'away' ? 100 - depth * 100 : depth * 100;
        }
        bp = bp < 0 ? 0 : (bp > 100 ? 100 : bp);
        var x = (bp / 100 - 0.5) * PITCH_L;

        // Lane is "from the attacker's own point of view", facing the direction they attack.
        // Home faces +x (its own left is z<0); away faces -x, so its left/right mirror onto z.
        var forward = attackSide === 'away' ? -1 : 1;
        var laneZ = resolveLane(ev) === 'l' ? -LANE_OFFSET_M : (resolveLane(ev) === 'r' ? LANE_OFFSET_M : 0);
        var z = laneZ * forward;
        return { x: x, z: z };
    }

    function playerNumberLookup(home, away) {
        var map = {};
        (home.players || []).concat(away.players || []).forEach(function (p) { map[p.id] = p.number; });
        return map;
    }

    function buildBeats(events, home, away) {
        var numberOf = playerNumberLookup(home, away);
        return (events || []).map(function (ev) {
            var attackSide = resolveAttackSide(ev);
            return {
                minute: ev.minute,
                added: ev.added_minute || 0,
                type: ev.type,
                team: attackSide,
                ball: ballPositionFor(ev, attackSide),
                playerId: ev.player_id || null,
                playerName: ev.player_name || (ev.sub_in && ev.sub_in.name) || null,
                playerNumber: ev.player_id ? (numberOf[ev.player_id] || (ev.sub_in && ev.sub_in.number) || null) : null,
                subIn: ev.sub_in || null,
                subOutId: ev.sub_out_id || null,
                text: ev.detail || '',
                duration: DURATIONS.hasOwnProperty(ev.type) ? DURATIONS[ev.type] : 0
            };
        });
    }

    function build(matchJson) {
        var f = (matchJson && matchJson.formations) || {};
        var home = buildTeamSide(f.home || {}, true);
        var away = buildTeamSide(f.away || {}, false);
        return {
            home: home,
            away: away,
            beats: buildBeats((matchJson && matchJson.events) || [], home, away)
        };
    }

    // One event at a time, for a page whose own replay clock hands events over as they happen.
    function beat(ev, script) {
        return buildBeats([ev], script.home, script.away)[0];
    }

    w.GMReplayAdapter = { build: build, beat: beat, zoneToXZ: zoneToXZ, deriveKit: deriveKit };
}(typeof window !== 'undefined' ? window : this));
