package engine

import (
	"encoding/json"
	"fmt"
	"log"
	"math"
	"time"

	"gold-manager-worker/models"
)

// SIP-0105 / SIP-0215: the CPU's live AI, rebuilt in Go.
//
// It used to live in the PHP tick (`MatchEngine::queueCpuLiveActions`), which was the second
// engine running over official fixtures. Turning that tick off left the CPU frozen for a
// match: this file is what gives it back its bench and its blackboard.
//
// What changed, deliberately: reactivity comes from the HEAD COACH, not from the league tier
// and table position. A good coach changes things during a match; a poor one watches. The old
// four difficulty steps (casual/normal/competitive/hardcore) came from the standings, so the
// same coach behaved differently after a couple of results — the manager was scenery.
//
// Efficiency (real range across the 92 CPU coaches: 24..77) maps CONTINUOUSLY onto reactivity,
// and the old steps survive as special cases of the curve: an efficiency ~30 coach reacts like
// the old `casual`, ~75 like the old `hardcore`. Playing style still picks WHICH tactic.
//
// The CPU issues `match_command` rows exactly like a human manager, and the command loop
// executes them. One decision path, one execution path, for player and CPU alike.

// cpuLiveProfile is a coach's in-match temperament, all of it derived from him.
type cpuLiveProfile struct {
	Style           string
	Efficiency      int
	TacticStartMin  int   // before this minute he leaves the plan alone
	TacticInterval  int   // he reconsiders every N minutes
	LosingAttackMin int   // from this minute, being behind makes him go forward
	WinningDefMin   int   // from this minute, being ahead makes him sit back
	FreshnessAdj    int   // how early he reads tired legs
	SubMinutes      []int // the windows he uses at all
	Marking         string
	OffsideTrap     int
}

// cpuLiveProfileFor maps coach efficiency onto reactivity. Linear between two anchors:
// a 20-efficiency coach (below anything in the data) and an 80-efficiency one (above it),
// so every real coach lands strictly inside the curve rather than on a clamp.
func cpuLiveProfileFor(style string, efficiency int) cpuLiveProfile {
	t := (float64(efficiency) - 20.0) / 60.0
	if t < 0 {
		t = 0
	}
	if t > 1 {
		t = 1
	}

	lerp := func(low, high float64) int { return int(math.Round(low + (high-low)*t)) }

	// A weak coach makes 2 late substitutions; a top one uses all five and starts at the
	// interval. These four schedules are the old difficulty tiers, kept as-is.
	subSchedules := [][]int{
		{60, 75},
		{46, 60, 75},
		{46, 58, 70, 80},
		{46, 55, 65, 75, 85},
	}
	subs := subSchedules[int(math.Round(3*t))]

	marking := "zone"
	offside := 0
	// Man marking and an offside trap ask the defence to think. Coaches who cannot drill it
	// do not call it.
	if efficiency >= 55 {
		marking = "man"
		offside = 1
	}

	return cpuLiveProfile{
		Style:           style,
		Efficiency:      efficiency,
		TacticStartMin:  lerp(40, 22),
		TacticInterval:  lerp(15, 5),
		LosingAttackMin: lerp(78, 56),
		WinningDefMin:   lerp(70, 50),
		FreshnessAdj:    lerp(-4, 8),
		SubMinutes:      subs,
		Marking:         marking,
		OffsideTrap:     offside,
	}
}

// loadCpuLiveProfile returns the coach's profile, and false when the team is human-managed
// (or does not exist). A CPU team without a head coach still plays: it falls back to a poor,
// passive one rather than to nothing.
func (e *MatchEngine) loadCpuLiveProfile(teamID int) (cpuLiveProfile, bool) {
	var row struct {
		IsCPU      int    `db:"is_cpu"`
		Style      string `db:"style"`
		Efficiency int    `db:"efficiency"`
	}
	err := e.DB.Get(&row, `
		SELECT t.is_cpu,
		       COALESCE(s.playing_style, 'balanced') AS style,
		       COALESCE(s.efficiency, 40) AS efficiency
		FROM team t
		LEFT JOIN staff s ON s.team_id = t.id AND s.role = 'head_coach'
		WHERE t.id = ?
		ORDER BY s.efficiency DESC
		LIMIT 1`, teamID)
	if err != nil || row.IsCPU != 1 {
		return cpuLiveProfile{}, false
	}
	return cpuLiveProfileFor(row.Style, row.Efficiency), true
}

// cpuBaseTactic / cpuBaseFocus: the coach's default sermon, before the scoreboard argues.
func cpuBaseTactic(style string) string {
	switch style {
	case "defensive", "counter_attack":
		return "defensive"
	case "offensive", "wing_play":
		return "offensive"
	default:
		return "balanced"
	}
}

func cpuBaseFocus(style string) string {
	switch style {
	case "defensive":
		return "catenaccio"
	case "offensive":
		return "palla_bassa"
	case "wing_play":
		return "ampiezza_fasce"
	case "counter_attack":
		return "contropiede"
	case "pressing_master":
		return "pressing"
	default:
		return "possesso"
	}
}

// #143: the db tags matter. Without them sqlx cannot place offside_trap and trained_tactic,
// the read of the formation in play always failed, and the CPU re-issued an identical order
// on every window (eight in a row in added time, where the minute stays 45 or 90).
type cpuTacticDecision struct {
	Tactic        string `json:"tactic" db:"tactic"`
	Marking       string `json:"marking" db:"marking"`
	OffsideTrap   int    `json:"offside_trap" db:"offside_trap"`
	TrainedTactic string `json:"trained_tactic" db:"trained_tactic"`
}

// cpuDecideTactic reads the scoreboard the way the coach would. Ported from the PHP AI, with
// difficulty replaced by the coach: how EARLY he reacts is his, and so is what he reaches for.
func cpuDecideTactic(p cpuLiveProfile, goalDiff, minute int) cpuTacticDecision {
	d := cpuTacticDecision{
		Tactic:        cpuBaseTactic(p.Style),
		Marking:       p.Marking,
		OffsideTrap:   p.OffsideTrap,
		TrainedTactic: cpuBaseFocus(p.Style),
	}

	maxi := func(a, b int) int {
		if a > b {
			return a
		}
		return b
	}

	switch {
	case goalDiff <= -2 && minute >= maxi(45, p.LosingAttackMin-8):
		// Two down and running out of clock: even a cautious coach empties the bench-press.
		d.Tactic = "ultra_offensive"
		if p.Style == "defensive" {
			d.Tactic = "very_offensive"
		}
		d.Marking = "man"
		d.OffsideTrap = 1
		d.TrainedTactic = "pressing"
		if p.Style == "counter_attack" {
			d.TrainedTactic = "contropiede"
		}
	case goalDiff <= -1 && minute >= p.LosingAttackMin:
		d.Tactic = "very_offensive"
		if p.Style == "defensive" {
			d.Tactic = "offensive"
		}
		d.Marking = "man"
		d.OffsideTrap = 1
		if p.Style == "counter_attack" {
			d.TrainedTactic = "contropiede"
		}
	case goalDiff >= 2 && minute >= maxi(45, p.WinningDefMin-6):
		d.Tactic = "ultra_defensive"
		if p.Style == "offensive" {
			d.Tactic = "defensive"
		}
		d.Marking = "zone"
		d.OffsideTrap = 0
		d.TrainedTactic = "catenaccio"
		if p.Style == "pressing_master" {
			d.OffsideTrap = 1
			d.TrainedTactic = "pressing"
		}
	case goalDiff >= 1 && minute >= p.WinningDefMin:
		d.Tactic = "very_defensive"
		if p.Style == "offensive" {
			d.Tactic = "balanced"
		}
		d.Marking = "zone"
		d.OffsideTrap = 0
	case goalDiff == 0 && minute >= maxi(70, p.WinningDefMin+14):
		d.Marking = "zone"
		d.OffsideTrap = 1
	}

	return d
}

// maybeCpuLiveActions runs once per tick, before the command loop, so a decision taken this
// minute is executed this minute.
func (e *MatchEngine) maybeCpuLiveActions(fixtureID int, state *models.MatchState) {
	minute := state.CurrentMinute
	for _, side := range []string{"home", "away"} {
		teamID, err := e.teamID(fixtureID, side)
		if err != nil || teamID == 0 {
			continue
		}
		profile, isCPU := e.loadCpuLiveProfile(teamID)
		if !isCPU {
			continue
		}

		goalDiff := state.HomeScore - state.AwayScore
		if side == "away" {
			goalDiff = -goalDiff
		}

		e.maybeCpuTacticChange(fixtureID, teamID, side, minute, goalDiff, profile)
		e.maybeCpuSubstitution(fixtureID, teamID, side, minute, profile, state)
	}
}

// cpuHasPendingCommand keeps the CPU from stacking orders it has not seen executed yet.
func (e *MatchEngine) cpuHasPendingCommand(fixtureID, teamID int, commandType string) bool {
	var n int
	_ = e.DB.Get(&n,
		"SELECT COUNT(*) FROM match_command WHERE fixture_id = ? AND team_id = ? AND command_type = ? AND processed = 0",
		fixtureID, teamID, commandType)
	return n > 0
}

func (e *MatchEngine) cpuEnqueueCommand(fixtureID, teamID, minute int, commandType string, payload interface{}) {
	raw, err := json.Marshal(payload)
	if err != nil {
		return
	}
	_, _ = e.DB.Exec(`
		INSERT INTO match_command
			(fixture_id, team_id, command_type, payload, minute_submitted, processed, created_at, request_source)
		VALUES (?, ?, ?, ?, ?, 0, ?, 'cpu_ai')`,
		fixtureID, teamID, commandType, string(raw), minute, time.Now().Unix())
}

func (e *MatchEngine) maybeCpuTacticChange(fixtureID, teamID int, side string, minute, goalDiff int, p cpuLiveProfile) {
	if minute < p.TacticStartMin || p.TacticInterval <= 0 || minute%p.TacticInterval != 0 {
		return
	}
	if e.cpuHasPendingCommand(fixtureID, teamID, "tactic") {
		return
	}

	want := cpuDecideTactic(p, goalDiff, minute)

	// Only speak when it changes something. The PHP AI re-queued its verdict on every
	// window; ticking every 5 seconds instead of every 5 minutes, that would litter the live
	// feed with a dozen identical "tactic change" cards per match.
	current, err := e.cpuCurrentTactic(fixtureID, side)
	if err != nil {
		// Unsure what is in play: stay quiet rather than post a change that may change nothing.
		log.Printf("[MATCH %d] cpu tactic: cannot read the %s formation in play: %v", fixtureID, side, err)
		return
	}
	if current == want {
		return
	}

	e.cpuEnqueueCommand(fixtureID, teamID, minute, "tactic", want)
}

// cpuCurrentTactic reads the tactic of the formation a side is playing with (the kickoff snapshot).
func (e *MatchEngine) cpuCurrentTactic(fixtureID int, side string) (cpuTacticDecision, error) {
	formCol := "home_formation_id"
	if side == "away" {
		formCol = "away_formation_id"
	}
	var current cpuTacticDecision
	err := e.DB.Get(&current, fmt.Sprintf(`
		SELECT f.tactic, f.marking, f.offside_trap, COALESCE(f.trained_tactic, '') AS trained_tactic
		FROM match_state ms JOIN formation f ON f.id = ms.%s
		WHERE ms.fixture_id = ?`, formCol), fixtureID)
	return current, err
}

type cpuSubCandidate struct {
	ID        int `db:"id"`
	Freshness int `db:"freshness"`
}

func (e *MatchEngine) maybeCpuSubstitution(fixtureID, teamID int, side string, minute int, p cpuLiveProfile, state *models.MatchState) {
	if !cpuIsSubWindow(minute, p.SubMinutes) {
		return
	}
	subsUsed := state.HomeSubsUsed
	if side == "away" {
		subsUsed = state.AwaySubsUsed
	}
	if subsUsed >= len(p.SubMinutes) {
		return
	}
	if e.cpuHasPendingCommand(fixtureID, teamID, "substitution") {
		return
	}

	formCol := "home_formation_id"
	if side == "away" {
		formCol = "away_formation_id"
	}
	var formationID int
	if err := e.DB.Get(&formationID, fmt.Sprintf(
		"SELECT COALESCE(%s, 0) FROM match_state WHERE fixture_id = ?", formCol), fixtureID); err != nil || formationID == 0 {
		return
	}

	// Tired legs first, then poor form. A sharper coach pulls them earlier.
	threshold := 52
	switch {
	case minute >= 75:
		threshold = 66
	case minute >= 60:
		threshold = 58
	}
	threshold += p.FreshnessAdj
	if threshold < 40 {
		threshold = 40
	}
	if threshold > 85 {
		threshold = 85
	}

	var out cpuSubCandidate
	err := e.DB.Get(&out, `
		SELECT p.id, p.freshness
		FROM formation_slot fs
		JOIN player p ON p.id = fs.player_id
		WHERE fs.formation_id = ?
		  AND p.injury_weeks = 0
		  AND p.freshness <= ?
		  AND p.id NOT IN (
		      SELECT me.player_id FROM match_event me
		      WHERE me.fixture_id = ? AND me.type = 'red_card' AND me.player_id IS NOT NULL
		  )
		ORDER BY p.freshness ASC, p.form ASC
		LIMIT 1`, formationID, threshold, fixtureID)
	if err != nil {
		return
	}

	// The bench is whoever has no slot in this fixture's snapshot — the same definition the
	// command loop validates against. Anyone already taken off stays off.
	var in struct {
		ID int `db:"id"`
	}
	err = e.DB.Get(&in, `
		SELECT p.id
		FROM player p
		WHERE p.team_id = ?
		  AND p.is_youth = 0
		  AND p.injury_weeks = 0
		  AND p.condition >= 30
		  AND p.suspended_matches = 0
		  AND p.position = (SELECT position FROM player WHERE id = ?)
		  AND p.id NOT IN (SELECT fs.player_id FROM formation_slot fs WHERE fs.formation_id = ?)
		  AND p.id NOT IN (
		      SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(me.detail, '$.out')) AS UNSIGNED)
		      FROM match_event me
		      WHERE me.fixture_id = ? AND me.type = 'substitution'
		        AND JSON_EXTRACT(me.detail, '$.out') IS NOT NULL
		  )
		ORDER BY p.general_skill DESC, p.freshness DESC
		LIMIT 1`, teamID, out.ID, formationID, fixtureID)
	if err != nil {
		return
	}

	e.cpuEnqueueCommand(fixtureID, teamID, minute, "substitution", map[string]int{
		"out": out.ID,
		"in":  in.ID,
	})
}

func cpuIsSubWindow(minute int, windows []int) bool {
	for _, w := range windows {
		if w == minute {
			return true
		}
	}
	return false
}
