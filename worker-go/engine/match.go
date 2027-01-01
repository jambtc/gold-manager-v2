package engine

import (
	"bytes"
	"database/sql"
	"encoding/json"
	"fmt"
	"log"
	"math"
	"math/rand"
	"net/http"
	"os"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/jmoiron/sqlx"
	"gold-manager-worker/models"
	"gold-manager-worker/stream"
)

type MatchEngine struct {
	DB                *sqlx.DB
	Hub               *stream.Hub
	clocks            sync.Map
	spatial           sync.Map // SIP-0306 Phase 2: fixtureID -> *SpatialState, the animation layer's state
	optionalTasks     accessoryTaskLimiter
	notificationTasks accessoryTaskLimiter
}

type streamPayload map[string]interface{}

type PreMatchPayload struct {
	HomeName           string
	AwayName           string
	Competition        string
	CompetitionSubtype string
	Stadium            string
	Spectators         int
	Weather            string
	FieldCondition     string
	HomeStanding       string
	AwayStanding       string
	Fallback           string
	Prompt             string
}

type commentaryTemplateRow struct {
	ID        int    `db:"id"`
	Text      string `db:"text"`
	Weight    int    `db:"weight"`
	Subtype   string `db:"subtype"`
	GameState string `db:"game_state"`
}

type commentaryMeta struct {
	EventType string
	Minute    int
	TeamSide  string
	Source    string
}

type matchDiagnostic struct {
	Minute            int     `json:"minute"`
	Chance            float64 `json:"chance"`
	BaseGoalThreshold float64 `json:"baseGoalThreshold"`
	HomeGoalWindow    float64 `json:"homeGoalWindow"`
	HomeGoalThreshold float64 `json:"homeGoalThreshold"`
	AwayGoalWindow    float64 `json:"awayGoalWindow"`
	AwayGoalThreshold float64 `json:"awayGoalThreshold"`
	HomeChanceEnd     float64 `json:"homeChanceEnd"`
	AwayChanceEnd     float64 `json:"awayChanceEnd"`
	MidfieldEnd       float64 `json:"midfieldEnd"`
	AttackEnd         float64 `json:"attackEnd"`
	Branch            string  `json:"branch"`
	HomeGoalMod       float64 `json:"homeGoalMod"`
	AwayGoalMod       float64 `json:"awayGoalMod"`
	HomeSetPieceMod   float64 `json:"homeSetPieceMod"`
	AwaySetPieceMod   float64 `json:"awaySetPieceMod"`
	HomeBonus         float64 `json:"homeBonus"`
	AwayBonus         float64 `json:"awayBonus"`
	HomePressureMod   float64 `json:"homePressureMod"`
	AwayPressureMod   float64 `json:"awayPressureMod"`
	HomeGkHeightMod   float64 `json:"homeGkHeightMod"`
	AwayGkHeightMod   float64 `json:"awayGkHeightMod"`
	HomeEffortLevel   int     `json:"homeEffortLevel"`
	AwayEffortLevel   int     `json:"awayEffortLevel"`
	EffortGoalModHome float64 `json:"effortGoalModHome"`
	EffortGoalModAway float64 `json:"effortGoalModAway"`
	EventType         string  `json:"eventType"`
	// SIP-0199
	HomeStrength        float64 `json:"homeStrength"`
	AwayStrength        float64 `json:"awayStrength"`
	HomeStrengthMod     float64 `json:"homeStrengthMod"`
	AwayStrengthMod     float64 `json:"awayStrengthMod"`
	HomeAvgFreshness    int     `json:"homeAvgFreshness"`
	AwayAvgFreshness    int     `json:"awayAvgFreshness"`
	HomeFreshnessMod    float64 `json:"homeFreshnessMod"`
	AwayFreshnessMod    float64 `json:"awayFreshnessMod"`
	HomeEffectiveEffort int     `json:"homeEffectiveEffort"`
	AwayEffectiveEffort int     `json:"awayEffectiveEffort"`
	HomeTacticalConserv bool    `json:"homeTacticalConservationActive"`
	AwayTacticalConserv bool    `json:"awayTacticalConservationActive"`
	PressureCapHome     float64 `json:"pressureCapHome"`
	PressureCapAway     float64 `json:"pressureCapAway"`
	// SIP-0200
	HomeCounterWindow  float64 `json:"homeCounterWindow"`
	AwayCounterWindow  float64 `json:"awayCounterWindow"`
	PossessionWindow   float64 `json:"possessionWindow"`
	HomeLongShotWindow float64 `json:"homeLongShotWindow"`
	AwayLongShotWindow float64 `json:"awayLongShotWindow"`
	// SIP-0315 phase 2
	Weather               string  `json:"weather"`
	HomeHeatedPitch       bool    `json:"homeHeatedPitch"`
	HomeWeatherTacticMult float64 `json:"homeWeatherTacticMult"`
	AwayWeatherTacticMult float64 `json:"awayWeatherTacticMult"`
	HomeWeatherTrapMult   float64 `json:"homeWeatherTrapMult"`
	AwayWeatherTrapMult   float64 `json:"awayWeatherTrapMult"`
	WeatherLongShotMult   float64 `json:"weatherLongShotMult"`
	// SIP-0206
	PhaseActionWindow  float64                `json:"phaseActionWindow"`
	PhaseMidWinner     string                 `json:"phaseMidWinner"`
	PhaseAttackSide    string                 `json:"phaseAttackSide"`
	PhaseAttackSuccess bool                   `json:"phaseAttackSuccess"`
	PhaseShotSuccess   bool                   `json:"phaseShotSuccess"`
	PhaseOffside       string                 `json:"phaseOffside"`
	HomeStrengthV2     *strengthProfileV2     `json:"homeStrengthV2,omitempty"`
	AwayStrengthV2     *strengthProfileV2     `json:"awayStrengthV2,omitempty"`
	HomeStrengthV2Err  string                 `json:"homeStrengthV2Error,omitempty"`
	AwayStrengthV2Err  string                 `json:"awayStrengthV2Error,omitempty"`
	HomeLaneMatchupV2  *strengthV2LaneMatchup `json:"homeLaneMatchupV2,omitempty"`
	AwayLaneMatchupV2  *strengthV2LaneMatchup `json:"awayLaneMatchupV2,omitempty"`
}

type matchStrengthSnapshot struct {
	HomeOverall float64
	AwayOverall float64
	HomeMod     float64
	AwayMod     float64
	HomeMid     float64 // SIP-0206: midfield dept score for ambient possession lean
	AwayMid     float64
	HomeStaff   strengthV2StaffProfile
	AwayStaff   strengthV2StaffProfile
}

var (
	// matchStrengthCache caches formation strength per fixtureID to avoid per-tick DB queries.
	matchStrengthCache   = map[int]matchStrengthSnapshot{}
	matchStrengthCacheMu sync.RWMutex
)

func clearMatchStrengthCache(fixtureID int) {
	matchStrengthCacheMu.Lock()
	delete(matchStrengthCache, fixtureID)
	matchStrengthCacheMu.Unlock()
	clearLineupCache(fixtureID)  // SIP-0259: drop the cached XI used by the position frame
	clearMarkingCache(fixtureID) // SIP-0306 Phase 4 part 3: drop the cached marker->marked pairs too
}

var (
	// fixtureRNG isolates the random source used by outcome-deciding gameplay
	// (duels, offside, shots, long balls, cards, injuries, set-piece kind/taker,
	// scorer/assist attribution) per fixture, so concurrent matches never share
	// draws. Cosmetic/commentary randomness (phrase/branch/ambient selection)
	// keeps using the global math/rand source: it never affects match state.
	// Relies on the scheduler's existing per-fixture tick serialization — the
	// same invariant match_commands_atomic.go depends on — so the returned
	// *rand.Rand is never read concurrently for one fixture.
	fixtureRNG   = map[int]*rand.Rand{}
	fixtureRNGMu sync.Mutex
)

// fixtureRand returns the per-fixture RNG, creating it on first use. Not seeded
// for cross-run determinism: see SIP-0286 "isolamento RNG" (gameplay-critical
// scope only, RNG draws already happen ahead of commit for planned effects).
func fixtureRand(fixtureID int) *rand.Rand {
	fixtureRNGMu.Lock()
	defer fixtureRNGMu.Unlock()
	r, ok := fixtureRNG[fixtureID]
	if !ok {
		r = rand.New(rand.NewSource(time.Now().UnixNano() ^ int64(fixtureID)))
		fixtureRNG[fixtureID] = r
	}
	return r
}

func clearFixtureRand(fixtureID int) {
	fixtureRNGMu.Lock()
	delete(fixtureRNG, fixtureID)
	fixtureRNGMu.Unlock()
}

func halfTimePauseTicks() int {
	return pauseTicksFromEnv("GM_HALF_TIME_TICKS", 15)
}

func extraTimePauseTicks() int {
	return pauseTicksFromEnv("GM_EXTRA_TIME_PAUSE_TICKS", 3)
}

func shootoutPauseTicks() int {
	return pauseTicksFromEnv("GM_SHOOTOUT_PAUSE_TICKS", 3)
}

func pauseTicksFromEnv(name string, fallback int) int {
	raw := strings.TrimSpace(os.Getenv(name))
	if raw == "" {
		return fallback
	}
	parsed, err := strconv.Atoi(raw)
	if err != nil {
		return fallback
	}
	if parsed < 1 {
		return 1
	}
	if parsed > 120 {
		return 120
	}
	return parsed
}

const (
	phaseExtraTimeWait   = "EXTRA_TIME_WAIT"
	phaseExtraTimeFirst  = "EXTRA_TIME"
	phaseExtraTimeBreak  = "EXTRA_TIME_HALF_TIME"
	phaseExtraTimeSecond = "EXTRA_TIME_SECOND"
	phaseShootoutWait    = "SHOOTOUT_WAIT"
	phaseShootout        = "SHOOTOUT"
)

func isExtraTimePlayingPhase(phase string) bool {
	return phase == phaseExtraTimeFirst || phase == phaseExtraTimeSecond
}

func shouldEnterExtraTimeBreak(phase string, minute int) bool {
	return phase == phaseExtraTimeFirst && minute >= 105
}

func matchMinuteLimit(phase string) int {
	if isExtraTimePlayingPhase(phase) || phase == phaseExtraTimeBreak || phase == phaseShootoutWait || phase == phaseShootout {
		return 120
	}
	return 90
}

func kickoffSideForFixture(fixtureID int) string {
	if fixtureID%2 == 0 {
		return "away"
	}
	return "home"
}

func oppositeSide(side string) string {
	if side == "away" {
		return "home"
	}
	return "away"
}

// SIP-0306 Phase 4: trapPushSideForTick returns which side's back line should visibly step up
// this tick -- the side that actually sprang its offside trap (phase.OffsideState "success" or
// "backfire"), i.e. the side NOT currently attacking. Cosmetic staging only, derived from a
// decision already made elsewhere; "" when no trap was sprung this tick or attackSide is neither
// "home" nor "away" (e.g. an ambient tick with no real attacking side).
func trapPushSideForTick(attackSide, offsideState string) string {
	if offsideState != "success" && offsideState != "backfire" {
		return ""
	}
	switch attackSide {
	case "home":
		return "away"
	case "away":
		return "home"
	default:
		return ""
	}
}

// SIP-0306 Phase 4: isRealOffsideBlock distinguishes the real resolveOffsideGate block (always
// phase.OffsideState=="success") from the ambient/ambientRoll path that can also produce
// branch=="attack_attempt" with phase.OffsideState=="" -- only the former should be narrated as
// an offside call.
func isRealOffsideBlock(offsideState string) bool { return offsideState == "success" }

// SIP-0306 Phase 4: isOffsideTrapFailNarratable reports whether this tick's event is a genuine
// trap backfire (phase.OffsideState=="backfire", i.e. this exact tick's resolveOffsideGate roll,
// not a decoupled re-roll against static training) that actually resulted in a goal or near miss
// worth narrating as "the trap failed".
func isOffsideTrapFailNarratable(offsideState, eventType string) bool {
	return offsideState == "backfire" && (eventType == "goal" || eventType == "near_miss")
}

func (e *MatchEngine) matchDiagnosticsEnabled() bool {
	return envBool("GM_MATCH_DIAGNOSTICS", false)
}

func (e *MatchEngine) logMatchDiagnostics(fixtureID int, diag matchDiagnostic) {
	if !e.matchDiagnosticsEnabled() {
		return
	}
	raw, err := json.Marshal(diag)
	if err != nil {
		return
	}
	log.Printf("[MATCH %d][DIAG] %s", fixtureID, raw)
}

func (e *MatchEngine) broadcast(fixtureID int, payload streamPayload) {
	if isInstantFixture(fixtureID) {
		return // SIP-0319: instant fixtures have no live viewers
	}
	if clock, ok := e.clocks.Load(fixtureID); ok && clock.(matchClock).Version > 0 {
		c := clock.(matchClock)
		if _, present := payload["added_minute"]; !present {
			payload["added_minute"] = c.Added
		}
		if payload["type"] == "state" {
			payload["phase"] = c.Phase
		}
	}
	if e.Hub == nil {
		return
	}
	raw, err := json.Marshal(payload)
	if err != nil {
		return
	}
	e.Hub.Broadcast(fixtureID, string(raw))
}

func (e *MatchEngine) broadcastEvent(fixtureID int, eventID int64, minute int, eventType, teamSide, description string, homeScore, awayScore int, suspenseText string, extras ...streamPayload) {
	streamCommentary := envBool("GM_COMMENTARY_STREAM_ENABLED", true) && strings.TrimSpace(description) != ""
	payload := streamPayload{
		"type":              "event",
		"id":                eventID,
		"minute":            minute,
		"event_type":        eventType,
		"team_side":         teamSide,
		"description":       description,
		"home_score":        homeScore,
		"away_score":        awayScore,
		"commentary_stream": streamCommentary,
	}
	if strings.TrimSpace(suspenseText) != "" {
		payload["suspense_text"] = suspenseText
	}
	for _, extra := range extras {
		for key, value := range extra {
			payload[key] = value
		}
	}
	e.broadcast(fixtureID, payload)
	if streamCommentary {
		delay := 0
		if strings.TrimSpace(suspenseText) != "" {
			delay = suspenseDelayMs()
		}
		e.streamTemplateEventAsync(fixtureID, eventID, eventType, minute, teamSide, description, delay)
	}
}

func harmonizeSuspenseDescription(suspense, description string) string {
	if !strings.Contains(strings.ToLower(suspense), "colpo di testa") {
		return description
	}

	return strings.ReplaceAll(description, "calcia", "tira")
}

func (e *MatchEngine) streamTemplateEventAfter(fixtureID int, eventID int64, eventType string, minute int, teamSide, description string, delayMs int) {
	if delayMs > 0 {
		time.Sleep(time.Duration(delayMs) * time.Millisecond)
	}
	e.streamTemplateText(fixtureID, eventID, description, commentaryMeta{
		EventType: eventType,
		Minute:    minute,
		TeamSide:  teamSide,
		Source:    "template",
	})
}

func (e *MatchEngine) broadcastTacticChange(
	fixtureID int,
	eventID int64,
	minute int,
	teamSide string,
	description string,
	tactic string,
	marking string,
	offsideTrap int,
	trainedTactic string,
) {
	streamCommentary := envBool("GM_COMMENTARY_STREAM_ENABLED", true) && strings.TrimSpace(description) != ""
	e.broadcast(fixtureID, streamPayload{
		"type":              "event",
		"id":                eventID,
		"minute":            minute,
		"event_type":        "tactic_change",
		"team_side":         teamSide,
		"description":       description,
		"tactic":            tactic,
		"marking":           marking,
		"offside_trap":      offsideTrap,
		"trained_tactic":    trainedTactic,
		"commentary_stream": streamCommentary,
	})
	if streamCommentary {
		e.streamTemplateEventAsync(fixtureID, eventID, "tactic_change", minute, teamSide, description, 0)
	}
}

func (e *MatchEngine) BroadcastPreMatchEvent(fixtureID int, eventID int64, payload PreMatchPayload, willEnrich bool) {
	streamCommentary := envBool("GM_COMMENTARY_STREAM_ENABLED", true) && strings.TrimSpace(payload.Fallback) != ""
	e.broadcast(fixtureID, streamPayload{
		"type":              "event",
		"id":                eventID,
		"minute":            0,
		"event_type":        "pre_match",
		"team_side":         "home",
		"description":       payload.Fallback,
		"weather":           payload.Weather,
		"field_condition":   payload.FieldCondition,
		"spectators":        payload.Spectators,
		"commentary_stream": streamCommentary,
	})
	if streamCommentary && !willEnrich {
		e.streamTemplateEventAsync(fixtureID, eventID, "pre_match", 0, "home", payload.Fallback, 0)
	}
}

func (e *MatchEngine) emitCommentaryEvent(fixtureID int, eventID int64, phase, token, description string, meta commentaryMeta) {
	source := meta.Source
	if source == "" {
		source = "template"
	}
	e.broadcast(fixtureID, streamPayload{
		"type":        "commentary_event",
		"phase":       phase,
		"id":          eventID,
		"token":       token,
		"description": description,
		"source":      source,
		"event_type":  meta.EventType,
		"minute":      meta.Minute,
		"team_side":   meta.TeamSide,
	})
}

// BuildPreMatchPayload builds the pre-match commentary payload, including a
// random spectators estimate. If overrideSpectators > 0, that value is used
// instead of drawing a new random number (SIP fix: keeps "pre-partita" and
// "inizio partita" telecronaca consistent when a pre_match event already
// exists, e.g. created by FixtureViewHelper::ensurePreMatchEvent on the PHP side).
func (e *MatchEngine) BuildPreMatchPayload(fixtureID int, overrideSpectators int) (PreMatchPayload, error) {
	var base struct {
		CompetitionID   int    `db:"competition_id"`
		Competition     string `db:"competition_name"`
		CompetitionType string `db:"competition_type"`
		CountryCode     string `db:"country_code"`
		HomeName        string `db:"home_name"`
		AwayName        string `db:"away_name"`
		Stadium         string `db:"stadium_name"`
		Capacity        int    `db:"capacity"`
		HomeTeamID      int    `db:"home_team_id"`
		AwayTeamID      int    `db:"away_team_id"`
		MatchDate       int64  `db:"match_date"`
	}

	if err := e.DB.Get(&base, `
		SELECT f.competition_id, f.home_team_id, f.away_team_id, f.match_date,
		       c.name AS competition_name,
		       c.type AS competition_type,
		       COALESCE(c.country_code, '') AS country_code,
		       ht.name AS home_name,
		       at.name AS away_name,
		       COALESCE(s.name, 'Stadio Comunale') AS stadium_name,
		       COALESCE(s.capacity, 20000) AS capacity
		FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		JOIN team ht ON ht.id = f.home_team_id
		JOIN team at ON at.id = f.away_team_id
		LEFT JOIN stadium s ON s.team_id = f.home_team_id
		WHERE f.id = ?
	`, fixtureID); err != nil {
		return PreMatchPayload{}, err
	}

	lang := e.fixtureLang(fixtureID)
	weather, field := weatherLabelField(lang, e.fixtureWeatherCode(fixtureID))
	capacity := base.Capacity
	if capacity < 8000 {
		capacity = 8000
	}
	var spectators int
	// SIP-0264 audit (2026-09-23): the narrated "spectators" used to be an unrelated random number
	// (62-97% of a padded capacity) while the real match-revenue crediting used capacity x a
	// standings/round-progress-based attendance factor -- the story didn't match the wallet. For
	// competitive fixtures, narrate the SAME attendance the revenue will actually be credited on
	// (base.Capacity, unpadded, matching Stadium::calculateMatchRevenue exactly); friendlies keep
	// the previous random-flavor behavior (their revenue isn't driven by this factor at all).
	if base.CompetitionType != "friendly" && overrideSpectators <= 0 {
		// SIP-0289 DEP-10: match the operative capacity creditMatchRevenueTx will
		// actually credit on, same as base.Capacity already matched it before damage
		// incidents existed (see the comment above this block).
		narratedCapacity, capErr := operativeStadiumCapacityCore(e.DB, base.HomeTeamID, base.Capacity)
		if capErr != nil {
			narratedCapacity = base.Capacity
		}
		if attendance, err := competitiveAttendanceCore(e.DB, base.CompetitionID, base.HomeTeamID, base.AwayTeamID, base.MatchDate); err == nil {
			spectators = int(float64(narratedCapacity) * attendance)
		}
	}
	if spectators <= 0 {
		minSpectators := int(float64(capacity) * 0.62)
		maxSpectators := int(float64(capacity) * 0.97)
		if maxSpectators <= minSpectators {
			maxSpectators = minSpectators + 500
		}
		spectators = resolveSpectators(minSpectators, maxSpectators, overrideSpectators)
	}

	loc := getLocale(lang)
	homeStanding, awayStanding := e.getStandingContext(base.CompetitionID, fixtureID)
	if homeStanding == "" {
		homeStanding = loc.StandingNA
	}
	if awayStanding == "" {
		awayStanding = loc.StandingNA
	}

	var fallback string
	if lang == "en-US" {
		fallback = fmt.Sprintf(
			"Pre-match at %s: %s vs %s in %s. Around %d spectators, weather: %s, %s. "+
				"Standings: %s; %s. Teams warming up on the pitch.",
			base.Stadium, base.HomeName, base.AwayName, base.Competition, spectators, weather, field, homeStanding, awayStanding,
		)
	} else {
		fallback = fmt.Sprintf(
			"Pre-partita allo %s: %s contro %s in %s. Spalti con circa %d spettatori, meteo %s, %s. "+
				"Classifica: %s; %s. Squadre in campo per il riscaldamento.",
			base.Stadium, base.HomeName, base.AwayName, base.Competition, spectators, weather, field, homeStanding, awayStanding,
		)
	}
	competitionSubtype := commentaryCompetitionSubtype(base.CompetitionType, base.CountryCode)
	if tpl, ok := e.pickTemplate("pre_match", competitionSubtype, "general", 0, fixtureID, map[string]string{
		"home_team":       base.HomeName,
		"away_team":       base.AwayName,
		"stadium":         base.Stadium,
		"competition":     base.Competition,
		"spectators":      fmt.Sprintf("%d", spectators),
		"weather":         weather,
		"field_condition": field,
		"home_rank":       homeStanding,
		"away_rank":       awayStanding,
	}); ok {
		fallback = tpl
	}
	var prompt string
	if lang == "en-US" {
		prompt = fmt.Sprintf(
			"Pre-match report. The match has not started: use present or future tense only, never describe it as already played and never invent a result. Competition: %s. Stadium: %s. Teams: %s vs %s. "+
				"Estimated attendance: %d. Weather: %s. Pitch: %s. Home standing: %s. Away standing: %s.",
			base.Competition, base.Stadium, base.HomeName, base.AwayName, spectators, weather, field, homeStanding, awayStanding,
		)
	} else {
		prompt = fmt.Sprintf(
			"Pre-partita reale. La gara non è iniziata: usa solo presente o futuro, non descriverla come già giocata e non inventare risultati. Competizione: %s. Stadio: %s. Squadre: %s vs %s. "+
				"Spettatori stimati: %d. Meteo: %s. Campo: %s. Classifica casa: %s. Classifica ospite: %s.",
			base.Competition, base.Stadium, base.HomeName, base.AwayName, spectators, weather, field, homeStanding, awayStanding,
		)
	}

	return PreMatchPayload{
		HomeName:           base.HomeName,
		AwayName:           base.AwayName,
		Competition:        base.Competition,
		CompetitionSubtype: competitionSubtype,
		Stadium:            base.Stadium,
		Spectators:         spectators,
		Weather:            weather,
		FieldCondition:     field,
		HomeStanding:       homeStanding,
		AwayStanding:       awayStanding,
		Fallback:           fallback,
		Prompt:             prompt,
	}, nil
}

func preMatchMilestoneText(payload PreMatchPayload, minutes int, lang string) string {
	if minutes >= 15 {
		return payload.Fallback
	}
	if lang == "en-US" {
		if minutes >= 10 {
			return fmt.Sprintf("Ten minutes to kick-off at %s. The stands continue to fill: around %d spectators are taking their seats while %s and %s complete their warm-up.", payload.Stadium, payload.Spectators, payload.HomeName, payload.AwayName)
		}
		return fmt.Sprintf("Five minutes to kick-off. %s and %s leave the dressing rooms and gather in the tunnel; the crowd is ready for the teams' entrance.", payload.HomeName, payload.AwayName)
	}
	if minutes >= 10 {
		return fmt.Sprintf("Mancano dieci minuti al calcio d'inizio allo %s. Gli spalti continuano a riempirsi: circa %d spettatori prendono posto mentre %s e %s completano il riscaldamento.", payload.Stadium, payload.Spectators, payload.HomeName, payload.AwayName)
	}
	return fmt.Sprintf("Cinque minuti al calcio d'inizio. %s e %s lasciano gli spogliatoi e si raccolgono nel tunnel: il pubblico attende l'ingresso delle squadre.", payload.HomeName, payload.AwayName)
}

func (e *MatchEngine) PreMatchMilestonePayload(fixtureID int, payload PreMatchPayload, minutes int) PreMatchPayload {
	lang := e.fixtureLang(fixtureID)
	stage := preMatchMilestoneStage(minutes)
	if tpl, ok := e.pickTemplate("pre_match", payload.CompetitionSubtype, stage, 0, fixtureID, map[string]string{
		"home_team":       payload.HomeName,
		"away_team":       payload.AwayName,
		"stadium":         payload.Stadium,
		"competition":     payload.Competition,
		"spectators":      fmt.Sprintf("%d", payload.Spectators),
		"weather":         payload.Weather,
		"field_condition": payload.FieldCondition,
		"home_rank":       payload.HomeStanding,
		"away_rank":       payload.AwayStanding,
	}); ok {
		payload.Fallback = tpl
	} else {
		payload.Fallback = preMatchMilestoneText(payload, minutes, lang)
	}
	if minutes < 15 {
		payload.Prompt = ""
	}
	return payload
}

func preMatchMilestoneStage(minutes int) string {
	if minutes >= 15 {
		return "minus_15"
	}
	if minutes >= 10 {
		return "minus_10"
	}
	return "minus_5"
}

// resolveSpectators returns overrideSpectators if positive (SIP fix: reuse a
// spectators count already announced in an existing pre_match event),
// otherwise draws a random value in [minSpectators, maxSpectators].
func resolveSpectators(minSpectators, maxSpectators, overrideSpectators int) int {
	if overrideSpectators > 0 {
		return overrideSpectators
	}
	return rand.Intn(maxSpectators-minSpectators+1) + minSpectators
}

func (e *MatchEngine) getStandingContext(competitionID int, fixtureID int) (string, string) {
	var homeID, awayID int
	if err := e.DB.QueryRow("SELECT home_team_id, away_team_id FROM fixture WHERE id = ?", fixtureID).Scan(&homeID, &awayID); err != nil {
		return "", ""
	}

	type row struct {
		TeamID int `db:"team_id"`
		Pos    int `db:"pos"`
		Points int `db:"points"`
	}
	var rows []row
	err := e.DB.Select(&rows, `
		SELECT t.team_id, t.pos, t.points
		FROM (
		    SELECT team_id,
		           points,
		           ROW_NUMBER() OVER (
		               ORDER BY points DESC, (goals_for - goals_against) DESC, goals_for DESC, team_id ASC
		           ) AS pos
		    FROM standing
		    WHERE competition_id = ?
		) t
		WHERE t.team_id IN (?, ?)
	`, competitionID, homeID, awayID)
	if err != nil || len(rows) == 0 {
		return "", ""
	}

	var total int
	_ = e.DB.Get(&total, "SELECT COUNT(*) FROM standing WHERE competition_id = ?", competitionID)
	if total <= 0 {
		total = 0
	}

	lang := e.fixtureLang(fixtureID)
	loc := getLocale(lang)
	homeTxt := ""
	awayTxt := ""
	for _, r := range rows {
		var txt string
		if total > 0 {
			txt = fmt.Sprintf(loc.StandingPosFull, r.Pos, total, r.Points)
		} else {
			txt = fmt.Sprintf(loc.StandingPos, r.Pos, r.Points)
		}
		if r.TeamID == homeID {
			homeTxt = txt
		}
		if r.TeamID == awayID {
			awayTxt = txt
		}
	}

	return homeTxt, awayTxt
}

func (e *MatchEngine) RunTick(fixtureID int) error {
	return e.withMatchTickLock(fixtureID, func() error {
		return e.runTick(fixtureID)
	})
}

// Caller must hold the shared fixture lock, including while initializing state.
func (e *MatchEngine) runTick(fixtureID int) error {
	var state models.MatchState
	err := e.DB.Get(&state, "SELECT * FROM match_state WHERE fixture_id = ?", fixtureID)
	if err != nil {
		if err == sql.ErrNoRows {
			log.Printf("[MATCH %d] match_state missing — creating", fixtureID)
			var homeFormID, awayFormID *int
			cond := e.formationSelectionCondition(fixtureID)
			_ = e.DB.Get(&homeFormID, "SELECT f.id FROM formation f JOIN fixture fix ON fix.home_team_id = f.team_id WHERE fix.id = ? AND "+cond+" ORDER BY f.updated_at DESC, f.id DESC LIMIT 1", fixtureID)
			_ = e.DB.Get(&awayFormID, "SELECT f.id FROM formation f JOIN fixture fix ON fix.away_team_id = f.team_id WHERE fix.id = ? AND "+cond+" ORDER BY f.updated_at DESC, f.id DESC LIMIT 1", fixtureID)
			_, err = e.DB.Exec("INSERT INTO match_state (fixture_id, current_minute, phase, home_score, away_score, home_formation_id, away_formation_id, pending_home_actions, pending_away_actions, home_subs_used, away_subs_used, half_time_ticks) VALUES (?, 0, 'NOT_STARTED', 0, 0, ?, ?, '[]', '[]', 0, 0, 0)", fixtureID, homeFormID, awayFormID)
			if err != nil {
				return err
			}
			err = e.DB.Get(&state, "SELECT * FROM match_state WHERE fixture_id = ?", fixtureID)
			if err != nil {
				return err
			}
		} else {
			return err
		}
	}

	if state.PendingTickEffects != nil {
		if err := e.resumeTickEffects(&state, false); err != nil {
			return err
		}
		// Effects may change red-card state and cached lineup strength.
		return e.runTick(fixtureID)
	}
	if strings.EqualFold(state.Phase, "FINISHED") {
		return e.endMatch(fixtureID)
	}
	for _, frozen := range []*string{state.HomeStrengthProfile, state.AwayStrengthProfile} {
		if frozen == nil {
			continue
		}
		if _, _, _, err := strengthDepthForKickoffProfile(*frozen); err != nil {
			return fmt.Errorf("fixture %d kickoff strength contract: %w", fixtureID, err)
		}
	}

	if state.Phase == "NOT_STARTED" {
		homeFormID, awayFormID, ferr := e.currentActiveFormationIDs(fixtureID)
		if ferr != nil {
			log.Printf("[MATCH %d] warning: cannot refresh formation snapshot before kickoff: %v", fixtureID, ferr)
		} else {
			// SIP-0215: freeze the XI by copying each formation into an immutable
			// per-fixture snapshot. Without this, a later autoAssign() on the live
			// formation (CPU refresh) rewrites the lineup of a match in progress.
			if snap, serr := e.snapshotFormationForFixture(fixtureID, homeFormID); serr != nil {
				log.Printf("[MATCH %d] warning: cannot snapshot home formation: %v", fixtureID, serr)
			} else if snap != nil {
				homeFormID = snap
			}
			if snap, serr := e.snapshotFormationForFixture(fixtureID, awayFormID); serr != nil {
				log.Printf("[MATCH %d] warning: cannot snapshot away formation: %v", fixtureID, serr)
			} else if snap != nil {
				awayFormID = snap
			}
			state.HomeFormationID = homeFormID
			state.AwayFormationID = awayFormID
			_, _ = e.DB.Exec(
				"UPDATE match_state SET home_formation_id = ?, away_formation_id = ? WHERE fixture_id = ?",
				homeFormID,
				awayFormID,
				fixtureID,
			)
		}
		// SIP-0083: snapshot effort_level from active formations
		homeEffort, awayEffort := 50, 50
		if homeFormID != nil {
			_ = e.DB.Get(&homeEffort, "SELECT COALESCE(effort_level, 50) FROM formation WHERE id = ?", *homeFormID)
		}
		if awayFormID != nil {
			_ = e.DB.Get(&awayEffort, "SELECT COALESCE(effort_level, 50) FROM formation WHERE id = ?", *awayFormID)
		}
		_, _ = e.DB.Exec("UPDATE match_state SET home_effort_level = ?, away_effort_level = ? WHERE fixture_id = ?",
			homeEffort, awayEffort, fixtureID)
		state.HomeEffortLevel = homeEffort
		state.AwayEffortLevel = awayEffort

		if err := e.persistKickoffStrengthProfiles(fixtureID, state); err != nil {
			return fmt.Errorf("freeze kickoff strength profiles: %w", err)
		}
		if err := e.freezeKitSnapshot(fixtureID); err != nil {
			return fmt.Errorf("freeze match kits: %w", err)
		}
	}

	lang := e.fixtureLang(fixtureID)
	loc := getLocale(lang)

	if state.Phase == "NOT_STARTED" {
		e.cacheClock(state)
		kickoffSide := kickoffSideForFixture(fixtureID)
		kickoffTeam := e.teamName(fixtureID, kickoffSide)
		otherSide := oppositeSide(kickoffSide)
		otherTeam := e.teamName(fixtureID, otherSide)

		state.Phase = "FIRST_HALF"
		fallback := fmt.Sprintf(loc.KickoffFallback, kickoffTeam, otherTeam)
		detail := fmt.Sprintf(`{"description":%q,"kickoff_team":%q}`, fallback, kickoffTeam)
		eventID, err := e.commitKickoff(fixtureID, kickoffSide, detail)
		if err != nil {
			return err
		}
		e.broadcastEvent(fixtureID, eventID, 0, "kickoff", kickoffSide, fallback, state.HomeScore, state.AwayScore, "")

		// SIP-0080: kickoff notification for both managers
		koHome := e.teamName(fixtureID, "home")
		koAway := e.teamName(fixtureID, "away")
		koTitle := fmt.Sprintf(loc.KickoffNotif, koHome, koAway)
		koTg := fmt.Sprintf(loc.KickoffNotifTg, koHome, koAway)
		scope := e.telegramMatchScope(fixtureID)
		e.notifyMatchAsync(fixtureID, e.teamUserID(fixtureID, "home"), "match", "🏁", koTitle, "", koTg, telegramMatchCategory(scope, "start"))
		e.notifyMatchAsync(fixtureID, e.teamUserID(fixtureID, "away"), "match", "🏁", koTitle, "", koTg, telegramMatchCategory(scope, "start"))

		return nil
	}

	if state.ClockVersion > 0 {
		if err = e.syncClock(&state); err != nil {
			return err
		}
		e.cacheClock(state)
		if handled, subErr := e.runSubstitutionTick(&state); subErr != nil {
			return subErr
		} else if handled {
			return nil
		}
		if state.RestartGoalID != nil {
			return e.runGoalRestart(&state)
		}
		if playingPeriodEnd(state.Phase) != 0 && state.CurrentMinute >= playingPeriodEnd(state.Phase) {
			handled, resolveErr := e.resolvePendingSetPiece(fixtureID, &state)
			if resolveErr != nil {
				return resolveErr
			}
			if handled {
				return nil
			}
		}
	}
	// Half-time
	if state.Phase == "HALF_TIME" {
		// Commands submitted during the interval belong to minute 45 and must be
		// applied before second-half kickoff. Waiting for the normal command loop
		// would move them to minute 47 (46 is prepared by the transition tick).
		e.processMatchCommands(fixtureID, 45)
		pauseTicks := halfTimePauseTicks()
		state.HalfTimeTicks++
		if state.HalfTimeTicks < pauseTicks {
			return e.persistPauseTick(&state)
		}
		state.Phase = "SECOND_HALF"
		state.CurrentMinute = 46
		if state.ClockVersion > 0 {
			state.CurrentMinute = 45
		}

		// SIP-0137: half-time freshness recovery based on fitness coach
		htHomeID, _ := e.teamID(fixtureID, "home")
		htAwayID, _ := e.teamID(fixtureID, "away")
		homeRecovery := e.halfTimeFreshnessRecoveryHundredths(htHomeID)
		awayRecovery := e.halfTimeFreshnessRecoveryHundredths(htAwayID)
		state.HomeFreshnessSpent = max(0, state.HomeFreshnessSpent-homeRecovery)
		state.AwayFreshnessSpent = max(0, state.AwayFreshnessSpent-awayRecovery)
		log.Printf("[MATCH %d] half-time recovery: home -%d, away -%d (hundredths)", fixtureID, homeRecovery, awayRecovery)

		tx, err := e.DB.Begin()
		if err != nil {
			return err
		}
		secondHalfSQL := "UPDATE match_state SET phase = 'SECOND_HALF', current_minute = 46, half_time_ticks = ?, home_freshness_spent = ?, away_freshness_spent = ? WHERE fixture_id = ?"
		if state.ClockVersion > 0 {
			secondHalfSQL = strings.Replace(secondHalfSQL, "current_minute = 46", "current_minute = 45", 1)
			secondHalfSQL = strings.Replace(secondHalfSQL, "half_time_ticks = ?", "added_minute = 0, clock_period_end = 90, stoppage_seconds = 0, half_time_ticks = ?", 1)
		}
		if _, err = tx.Exec(secondHalfSQL,
			state.HalfTimeTicks, state.HomeFreshnessSpent, state.AwayFreshnessSpent, fixtureID); err != nil {
			tx.Rollback()
			return err
		}
		firstKickoffSide := kickoffSideForFixture(fixtureID)
		if state.ClockVersion > 0 {
			nextClock := state
			nextClock.Phase, nextClock.CurrentMinute, nextClock.AddedMinute = "SECOND_HALF", 45, 0
			e.cacheClock(nextClock)
		}
		secondKickoffSide := oppositeSide(firstKickoffSide)
		secondKickoffTeam := e.teamName(fixtureID, secondKickoffSide)
		fallback := fmt.Sprintf(loc.SecondHalfFallback, secondKickoffTeam)
		res, err2 := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 45, 'second_half_start', ?, ?)",
			fixtureID, secondKickoffSide, fmt.Sprintf(`{"description":%q,"kickoff_team":%q}`, fallback, secondKickoffTeam))
		if err2 != nil {
			tx.Rollback()
			return err2
		}
		if err = e.commitTimelineTick(tx, &state); err != nil {
			return err
		}
		eventID, _ := res.LastInsertId()
		e.broadcastEvent(fixtureID, eventID, 45, "second_half_start", secondKickoffSide, fallback, state.HomeScore, state.AwayScore, "")
		return nil
	}

	if state.Phase == phaseExtraTimeWait {
		state.HalfTimeTicks++
		if state.HalfTimeTicks < extraTimePauseTicks() {
			return e.persistPauseTick(&state)
		}

		state.Phase = phaseExtraTimeFirst
		state.CurrentMinute = 90
		tx, txErr := e.DB.Begin()
		if txErr != nil {
			return txErr
		}
		if _, txErr = tx.Exec("UPDATE match_state SET phase = ?, current_minute = 90, half_time_ticks = ? WHERE fixture_id = ?", phaseExtraTimeFirst, state.HalfTimeTicks, fixtureID); txErr != nil {
			tx.Rollback()
			return txErr
		}
		res, insertErr := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 90, 'extra_time_start', 'home', ?)", fixtureID, fmt.Sprintf(`{"description":%q}`, loc.ExtraTimeStart))
		if insertErr != nil {
			tx.Rollback()
			return insertErr
		}
		if txErr = e.commitTimelineTick(tx, &state); txErr != nil {
			return txErr
		}
		eventID, _ := res.LastInsertId()
		e.broadcastEvent(fixtureID, eventID, 90, "extra_time_start", "home", loc.ExtraTimeStart, state.HomeScore, state.AwayScore, "")
		return nil
	}

	if state.Phase == phaseShootoutWait {
		state.HalfTimeTicks++
		if state.HalfTimeTicks < shootoutPauseTicks() {
			return e.persistPauseTick(&state)
		}
		if err = e.startShootout(fixtureID, &state); err != nil {
			return err
		}
		return nil
	}

	if state.Phase == phaseShootout {
		finished, advanceErr := e.advanceShootoutTick(fixtureID, &state)
		if advanceErr != nil {
			return advanceErr
		}
		if finished {
			return e.endMatch(fixtureID)
		}
		return nil
	}

	// Extra time consists of two 15-minute periods. Commands submitted during
	// the short interval are recorded at 105', before the final period starts.
	if state.Phase == phaseExtraTimeBreak {
		e.processMatchCommands(fixtureID, 105)
		state.HalfTimeTicks++
		if state.HalfTimeTicks < extraTimePauseTicks() {
			return e.persistPauseTick(&state)
		}

		state.Phase = phaseExtraTimeSecond
		state.CurrentMinute = 105
		tx, txErr := e.DB.Begin()
		if txErr != nil {
			return txErr
		}
		if _, txErr = tx.Exec("UPDATE match_state SET phase = ?, current_minute = 105, half_time_ticks = ? WHERE fixture_id = ?", phaseExtraTimeSecond, state.HalfTimeTicks, fixtureID); txErr != nil {
			tx.Rollback()
			return txErr
		}
		res, insertErr := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 105, 'extra_time_second_half_start', 'home', ?)", fixtureID, fmt.Sprintf(`{"description":%q}`, loc.ExtraTimeSecondHalf))
		if insertErr != nil {
			tx.Rollback()
			return insertErr
		}
		if txErr = e.commitTimelineTick(tx, &state); txErr != nil {
			return txErr
		}
		eventID, _ := res.LastInsertId()
		e.broadcastEvent(fixtureID, eventID, 105, "extra_time_second_half_start", "home", loc.ExtraTimeSecondHalf, state.HomeScore, state.AwayScore, "")
		return nil
	}

	// Resolve minute 105 completely, including an awarded set piece, then pause.
	if shouldEnterExtraTimeBreak(state.Phase, state.CurrentMinute) && clockReady(state) {
		if _, err = e.resolvePendingSetPiece(fixtureID, &state); err != nil {
			return err
		}
		state.Phase = phaseExtraTimeBreak
		state.HalfTimeTicks = 0
		tx, txErr := e.DB.Begin()
		if txErr != nil {
			return txErr
		}
		if _, txErr = tx.Exec("UPDATE match_state SET phase = ?, current_minute = 105, half_time_ticks = 0 WHERE fixture_id = ?", phaseExtraTimeBreak, fixtureID); txErr != nil {
			tx.Rollback()
			return txErr
		}
		res, insertErr := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 105, 'extra_time_half_time', 'home', ?)", fixtureID, fmt.Sprintf(`{"description":%q}`, loc.ExtraTimeHalfTime))
		if insertErr != nil {
			tx.Rollback()
			return insertErr
		}
		if txErr = e.commitTimelineTick(tx, &state); txErr != nil {
			return txErr
		}
		eventID, _ := res.LastInsertId()
		e.broadcastEvent(fixtureID, eventID, 105, "extra_time_half_time", "home", loc.ExtraTimeHalfTime, state.HomeScore, state.AwayScore, "")
		return nil
	}

	if state.CurrentMinute == 45 && state.Phase == "FIRST_HALF" && clockReady(state) {
		state.Phase = "HALF_TIME"
		state.HalfTimeTicks = 0
		log.Printf("[MATCH %d] --- HALF TIME ---", fixtureID)
		tx, err := e.DB.Begin()
		if err != nil {
			return err
		}
		if _, err = tx.Exec("UPDATE match_state SET phase = 'HALF_TIME', current_minute = 45, half_time_ticks = 0 WHERE fixture_id = ?", fixtureID); err != nil {
			tx.Rollback()
			return err
		}
		fallback := e.buildHalfTimeFallback(fixtureID, state.HomeScore, state.AwayScore)
		detail := fmt.Sprintf(`{"home":%d,"away":%d,"description":%q}`, state.HomeScore, state.AwayScore, fallback)
		res, err2 := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 45, 'half_time', 'home', ?)", fixtureID, detail)
		if err2 != nil {
			tx.Rollback()
			return err2
		}
		if err = e.commitTimelineTick(tx, &state); err != nil {
			return err
		}
		eventID, _ := res.LastInsertId()
		e.broadcastEvent(fixtureID, eventID, 45, "half_time", "home", fallback, state.HomeScore, state.AwayScore, "")

		// SIP-0080: halftime in-app notification for both managers
		htHome := e.teamName(fixtureID, "home")
		htAway := e.teamName(fixtureID, "away")
		htTitle := fmt.Sprintf(loc.HalfTimeNotif, htHome, state.HomeScore, state.AwayScore, htAway)
		htTg := fmt.Sprintf(loc.HalfTimeNotifTg, htHome, state.HomeScore, state.AwayScore, htAway)
		scope := e.telegramMatchScope(fixtureID)
		e.notifyMatchAsync(fixtureID, e.teamUserID(fixtureID, "home"), "match", "🔔", htTitle, "", htTg, telegramMatchCategory(scope, "results"))
		e.notifyMatchAsync(fixtureID, e.teamUserID(fixtureID, "away"), "match", "🔔", htTitle, "", htTg, telegramMatchCategory(scope, "results"))

		analysisFallback := e.buildMatchAnalysisFallback(fixtureID, "half_time_analysis", state.HomeScore, state.AwayScore)
		analysisID, analysisErr := e.insertMatchAnalysisEvent(fixtureID, 45, "half_time_analysis", state.HomeScore, state.AwayScore, analysisFallback)
		if analysisErr != nil {
			log.Printf("[MATCH %d] half-time analysis insert failed: %v", fixtureID, analysisErr)
			return nil
		}
		e.broadcastAnalysisEvent(fixtureID, analysisID, 45, "half_time_analysis", analysisFallback, state.HomeScore, state.AwayScore)

		var prompt string
		if lang == "en-US" {
			situation := "The first half was balanced."
			if state.HomeScore != state.AwayScore {
				effective := e.teamName(fixtureID, "home")
				if state.AwayScore > state.HomeScore {
					effective = e.teamName(fixtureID, "away")
				}
				situation = fmt.Sprintf("%s were more effective in the decisive phases.", effective)
			}
			prompt = fmt.Sprintf("Technical half-time analysis of %s vs %s. %s Comment only on tactics, pressure, transitions and finishing. Do not mention or repeat the score.",
				e.teamName(fixtureID, "home"), e.teamName(fixtureID, "away"), situation)
		} else {
			situation := "Il primo tempo e stato equilibrato."
			if state.HomeScore != state.AwayScore {
				effective := e.teamName(fixtureID, "home")
				if state.AwayScore > state.HomeScore {
					effective = e.teamName(fixtureID, "away")
				}
				situation = fmt.Sprintf("%s e stata piu efficace nelle fasi decisive.", effective)
			}
			prompt = fmt.Sprintf("Analisi tecnica del primo tempo di %s contro %s. %s Commenta solo tattica, pressione, transizioni e finalizzazione. Non citare ne ripetere il punteggio.",
				e.teamName(fixtureID, "home"), e.teamName(fixtureID, "away"), situation)
		}
		e.enrichOrStreamAnalysisAsync(fixtureID, analysisID, "half_time_analysis", 45, "home", prompt, analysisFallback)
		return nil
	}

	if state.ClockVersion > 0 && state.CurrentMinute >= playingPeriodEnd(state.Phase) && clockReady(state) {
		return e.finishOrExtendKnockout(fixtureID, &state)
	}
	advanceClock(&state)
	e.cacheClock(state)
	matchLimit := matchMinuteLimit(state.Phase)
	if state.CurrentMinute > matchLimit {
		// Resolve any set piece awarded on the final minute before closing a phase.
		if _, err2 := e.resolvePendingSetPiece(fixtureID, &state); err2 != nil {
			return err2
		}
		state.CurrentMinute = matchLimit
		return e.finishOrExtendKnockout(fixtureID, &state)
	}

	log.Printf("[MATCH %d] Simulating Minute %d", fixtureID, state.CurrentMinute)

	diag := matchDiagnostic{
		Minute:          state.CurrentMinute,
		HomeEffortLevel: state.HomeEffortLevel,
		AwayEffortLevel: state.AwayEffortLevel,
	}

	// SIP-0037: team trait bonus (average of active XI traits)
	homeLosing := state.HomeScore < state.AwayScore
	awayLosing := state.AwayScore < state.HomeScore
	homeTraits := e.teamTraitsProfile(fixtureID, "home", homeLosing, true)
	awayTraits := e.teamTraitsProfile(fixtureID, "away", awayLosing, false)
	homeBonus := homeTraits.Bonus
	awayBonus := awayTraits.Bonus

	// SIP-0024: half-time morale boost — trailing team +5% in second half.
	if state.Phase == "SECOND_HALF" {
		if homeLosing {
			homeBonus = clampFloat(homeBonus*1.05, 0.80, 1.40)
		}
		if awayLosing {
			awayBonus = clampFloat(awayBonus*1.05, 0.80, 1.40)
		}
	}

	// SIP-0038: tactical modifiers (parity with PHP MatchEngine::resolveTick)
	homeTeamID, _ := e.teamID(fixtureID, "home")
	awayTeamID, _ := e.teamID(fixtureID, "away")
	strengthSnapshot := e.strengthGoalModPair(fixtureID)
	homeOffside, homeManMarking, homeTrainedTactic := e.loadFormationTactics(fixtureID, "home")
	awayOffside, awayManMarking, awayTrainedTactic := e.loadFormationTactics(fixtureID, "away")
	homeTactics := e.loadTeamTactics(homeTeamID, homeTrainedTactic)
	homeTactics.Staff = strengthSnapshot.HomeStaff
	homeTactics.OffsideTrapActive = homeOffside
	homeTactics.ManMarking = homeManMarking
	awayTactics := e.loadTeamTactics(awayTeamID, awayTrainedTactic)
	awayTactics.Staff = strengthSnapshot.AwayStaff
	awayTactics.OffsideTrapActive = awayOffside
	awayTactics.ManMarking = awayManMarking
	// SIP-0315 phase 2: the pitch condition scales each side's trained tactic before any
	// gate reads it. Only the home side can play on its own heated pitch.
	weatherCode := e.fixtureWeatherCode(fixtureID)
	homeHeatedPitch := e.homeHasHeatedPitch(fixtureID)
	diag.Weather = weatherCode
	diag.HomeHeatedPitch = homeHeatedPitch
	diag.HomeWeatherTacticMult, diag.HomeWeatherTrapMult = applyWeatherToTactics(&homeTactics, weatherCode, homeHeatedPitch)
	diag.AwayWeatherTacticMult, diag.AwayWeatherTrapMult = applyWeatherToTactics(&awayTactics, weatherCode, false)
	diag.WeatherLongShotMult = weatherLongShotMultiplier(weatherCode)
	// SIP-0206: tactical effects are applied inside the three phase gates.
	// Keep neutral legacy fields only for diagnostics payload compatibility.
	homeGoalMod := 1.0
	awayGoalMod := 1.0
	// SIP-0075: set piece skill modifier
	homeSetPieceMod := e.teamSetPieceMod(homeTeamID, fixtureID)
	awaySetPieceMod := e.teamSetPieceMod(awayTeamID, fixtureID)
	homePressureMod := e.pressureGoalMod(fixtureID, "home", state.CurrentMinute, state.HomeScore, state.AwayScore)
	awayPressureMod := e.pressureGoalMod(fixtureID, "away", state.CurrentMinute, state.HomeScore, state.AwayScore)
	// SIP-0073: short opposing GK raises the attacking team's goal threshold
	// Fine-tune parity with PHP engine:
	// - slightly higher base conversion
	// - keep tactical/trait multipliers
	baseGoalThreshold := goalThresholdFromEnv()

	// SIP-0199: freshness — computed first so SIP-0201 decay can use live values
	homeAvgFresh := e.avgFreshnessForSide(fixtureID, "home", state.HomeFreshnessSpent)
	awayAvgFresh := e.avgFreshnessForSide(fixtureID, "away", state.AwayFreshnessSpent)
	if homeAvgFresh < 0 {
		homeAvgFresh = 80
	}
	if awayAvgFresh < 0 {
		awayAvgFresh = 80
	}
	homeFreshMod := freshnessGoalMod(homeAvgFresh)
	awayFreshMod := freshnessGoalMod(awayAvgFresh)

	// SIP-0199: effectiveEffort — gestione tattica cap when winning by 3+
	homeLead := state.HomeScore - state.AwayScore
	awayLead := state.AwayScore - state.HomeScore

	homeEffective := effectiveEffort(state.HomeEffortLevel, homeLead)
	awayEffective := effectiveEffort(state.AwayEffortLevel, awayLead)
	homeTacticalConserv := homeEffective != state.HomeEffortLevel
	awayTacticalConserv := awayEffective != state.AwayEffortLevel

	// SIP-0201: time decay after minute 60 — applied after gestione tattica cap
	homeEffective = applyEffortDecay(homeEffective, state.CurrentMinute, homeAvgFresh)
	awayEffective = applyEffortDecay(awayEffective, state.CurrentMinute, awayAvgFresh)

	homeEffortGoalMod := effortGoalMod(homeEffective)
	awayEffortGoalMod := effortGoalMod(awayEffective)

	// SIP-0199: strength modifier
	homeStrengthMod := strengthSnapshot.HomeMod
	awayStrengthMod := strengthSnapshot.AwayMod

	// SIP-0199: eventPaceMod reduces chance windows for conserving team
	homeEventPaceMod := eventPaceMod(homeEffective)
	awayEventPaceMod := eventPaceMod(awayEffective)

	homeGoalWindow := 0.0
	awayGoalWindow := 0.0
	homeGoalThreshold := homeGoalWindow
	awayGoalThreshold := homeGoalWindow + awayGoalWindow
	homeChanceEnd := awayGoalThreshold + 4.5*homeEventPaceMod
	awayChanceEnd := homeChanceEnd + 4.5*awayEventPaceMod

	// SIP-0200: counter_attack windows — activated when opponent pressure > 1.20
	homeCounterWindow := 0.0
	if awayPressureMod > 1.20 {
		homeCounterWindow = (awayPressureMod - 1.20) * 3.0
	}
	awayCounterWindow := 0.0
	if homePressureMod > 1.20 {
		awayCounterWindow = (homePressureMod - 1.20) * 3.0
	}

	// SIP-0200: possession_control window — activated when any team has Gestione Tattica active
	possessionWindow := 0.0
	if homeEffective < state.HomeEffortLevel || awayEffective < state.AwayEffortLevel {
		possessionWindow = 3.0
	}

	// SIP-0200: long_shot windows — activated when team is at strength disadvantage
	homeLongShotWindow := 0.0
	if homeStrengthMod < 0.95 {
		homeLongShotWindow = (0.95 - homeStrengthMod) * 10.0
	}
	awayLongShotWindow := 0.0
	if awayStrengthMod < 0.95 {
		awayLongShotWindow = (0.95 - awayStrengthMod) * 10.0
	}
	// SIP-0315 phase 2: same weather factor for both sides.
	homeLongShotWindow *= diag.WeatherLongShotMult
	awayLongShotWindow *= diag.WeatherLongShotMult

	homeCounterEnd := awayChanceEnd + homeCounterWindow
	awayCounterEnd := homeCounterEnd + awayCounterWindow
	possessionEnd := awayCounterEnd + possessionWindow
	homeLongShotEnd := possessionEnd + homeLongShotWindow
	awayLongShotEnd := homeLongShotEnd + awayLongShotWindow
	midfieldEnd := awayLongShotEnd + 15.0
	attackEnd := midfieldEnd + 10.0
	branch := ""

	chance := fixtureRand(fixtureID).Float64() * 100.0
	diag.Chance = chance
	diag.BaseGoalThreshold = baseGoalThreshold
	diag.HomeGoalWindow = homeGoalWindow
	diag.HomeGoalThreshold = homeGoalThreshold
	diag.AwayGoalWindow = awayGoalWindow
	diag.AwayGoalThreshold = awayGoalThreshold
	diag.HomeChanceEnd = homeChanceEnd
	diag.AwayChanceEnd = awayChanceEnd
	diag.MidfieldEnd = midfieldEnd
	diag.AttackEnd = attackEnd
	// SIP-0200 diag fields
	diag.HomeCounterWindow = homeCounterWindow
	diag.AwayCounterWindow = awayCounterWindow
	diag.PossessionWindow = possessionWindow
	diag.HomeLongShotWindow = homeLongShotWindow
	diag.AwayLongShotWindow = awayLongShotWindow
	diag.HomeGoalMod = homeGoalMod
	diag.AwayGoalMod = awayGoalMod
	diag.HomeSetPieceMod = homeSetPieceMod
	diag.AwaySetPieceMod = awaySetPieceMod
	diag.HomeBonus = homeBonus
	diag.AwayBonus = awayBonus
	diag.HomePressureMod = homePressureMod
	diag.AwayPressureMod = awayPressureMod
	diag.HomeGkHeightMod = homeTraits.GkHeightMod
	diag.AwayGkHeightMod = awayTraits.GkHeightMod
	diag.EffortGoalModHome = homeEffortGoalMod
	diag.EffortGoalModAway = awayEffortGoalMod
	// SIP-0199 diag fields
	diag.HomeStrength = strengthSnapshot.HomeOverall
	diag.AwayStrength = strengthSnapshot.AwayOverall
	diag.HomeStrengthMod = homeStrengthMod
	diag.AwayStrengthMod = awayStrengthMod
	diag.HomeAvgFreshness = homeAvgFresh
	diag.AwayAvgFreshness = awayAvgFresh
	diag.HomeFreshnessMod = homeFreshMod
	diag.AwayFreshnessMod = awayFreshMod
	diag.HomeEffectiveEffort = homeEffective
	diag.AwayEffectiveEffort = awayEffective
	diag.HomeTacticalConserv = homeTacticalConserv
	diag.AwayTacticalConserv = awayTacticalConserv
	diag.PressureCapHome = pressureAsymmetricCap(state.HomeScore, state.AwayScore)
	diag.PressureCapAway = pressureAsymmetricCap(state.AwayScore, state.HomeScore)
	if e.matchDiagnosticsEnabled() {
		e.populateStrengthV2Diagnostics(
			fixtureID,
			state.HomeFreshnessSpent,
			state.AwayFreshnessSpent,
			&diag,
		)
	}

	if handled, err := e.resolvePendingSetPiece(fixtureID, &state); handled || err != nil {
		diag.EventType = "set_piece_resolution"
		diag.Branch = "set_piece_resolution"
		e.logMatchDiagnostics(fixtureID, diag)
		return err
	}

	// attack_side for indicator bar: on non-action ticks the possession bar leans
	// by midfield strength (SIP-0206) instead of a flat 50/50, so the bar reflects
	// who controls the midfield continuously. Action ticks override this below with
	// the actual midfield-duel winner (phase.AttackSide).
	possLean := midfieldPossessionLean(strengthSnapshot.HomeMid, strengthSnapshot.AwayMid, homeTactics, awayTactics)
	attackSide := "away"
	if fixtureRand(fixtureID).Float64() < possLean {
		attackSide = "home"
	}

	phase := e.resolveThreePhaseTick(fixtureID, state, chance, baseGoalThreshold,
		homeTactics, awayTactics, homeBonus, awayBonus, homePressureMod, awayPressureMod,
		homeEffective, awayEffective, awayTraits.GkHeightMod, homeTraits.GkHeightMod)
	branch = phase.Branch
	// SIP-0208: talent that decided the action, injected into goal/save event detail.
	talentDetail := ""
	if phase.TalentCredit != "" {
		talentDetail = fmt.Sprintf(`,"talent":%q,"talent_player_id":%d,"talent_player_name":%q,"talent_level":%d`,
			phase.TalentCredit, phase.TalentPlayerID, phase.TalentPlayerName, phase.TalentLevel)
	}
	diag.PhaseActionWindow = phase.ActionWindow
	diag.PhaseMidWinner = phase.MidWinner
	diag.PhaseAttackSide = phase.AttackSide
	diag.PhaseAttackSuccess = phase.AttackSuccess
	diag.PhaseShotSuccess = phase.ShotSuccess
	diag.PhaseOffside = phase.OffsideState

	if branch == "" {
		ambientRoll := rand.Float64() * 100.0
		switch {
		case ambientRoll < possessionWindow:
			branch = "possession_control"
		case ambientRoll < possessionWindow+15.0:
			branch = "midfield_duel"
		case ambientRoll < possessionWindow+25.0:
			branch = "attack_attempt"
		default:
			branch = "none"
		}
	}
	if phase.AttackSide != "" {
		attackSide = phase.AttackSide
	}

	// SIP-0266: no dead minutes. A quiet "none" tick is narrated as a light build-up action so the
	// live feed and 2D ball always have something happening. Cosmetic: no score/state change.
	branch = fillQuietBranch(branch, rand.Float64())

	// SIP-0137: possession ticks weighted by possesso/palla_bassa tactic
	applyPossessionTick(fixtureRand(fixtureID), &state, attackSide, homeTactics, awayTactics)
	// SIP-0137: freshness drain per tick (stored in hundredths, broadcast live).
	applyFreshnessTick(&state, homeEffective, awayEffective)

	// Suspense phrases (shown before reveal)
	homeSuspense := loc.GoalHomeSuspense
	awaySuspense := loc.GoalAwaySuspense
	pickSuspense := func(list []string) string { return list[rand.Intn(len(list))] }

	var eventType, teamSide, detail, fallback, suspenseText string
	var eventPlayerID *int
	// shotPlayerID: the player who actually struck the ball, for the position frame below --
	// distinct from eventPlayerID on a gk_save, where eventPlayerID is the goalkeeper instead.
	var shotPlayerID *int
	// shotAssisterID: set only for a goal with a real, different assister -- drives the two-leg
	// pass hand-off below (ball to the assister, then to the shooter), not just a single anchor.
	var shotAssisterID int
	var goalNotifications []func()
	queueGoalNotification := func(fixtureID, userID int, category, icon, title, body, telegramText, telegramCategory string) {
		if !instantNotificationAllowed(fixtureID, telegramCategory) {
			return // SIP-0319: no goal notifications for instant fixtures
		}
		goalNotifications = append(goalNotifications, func() {
			e.insertMatchNotification(fixtureID, userID, category, icon, title, body, telegramText, telegramCategory)
		})
	}

	switch branch {
	// Home goal threshold
	case "goal_home":
		state.HomeScore++
		eventType, teamSide = "goal", "home"
		attackSide = "home"
		scorerID, scorer := e.weightedScorerIDName(fixtureID, "home", 0)
		if phase.TalentSide == "home" && (phase.TalentCredit == "finalizzazione" || phase.TalentCredit == "freddezza") {
			scorerID, scorer = phase.TalentPlayerID, phase.TalentPlayerName
		}
		if scorer == "" {
			scorer = e.randomPlayerName(fixtureID, "home", "FW")
		}
		if scorerID > 0 {
			eventPlayerID = &scorerID
			shotPlayerID = &scorerID
		}
		suspense := pickSuspense(homeSuspense)
		suspenseText = suspense

		// Assist: pick a MF from the same side, different player (before building fallback)
		assisterID, assisterName := e.randomPlayerIDName(fixtureID, "home", "MF")
		if assisterID == scorerID {
			assisterID, assisterName = 0, ""
		}
		shotAssisterID = assisterID

		// Build fallback with assister when available
		if assisterName != "" {
			fallback = fmt.Sprintf(loc.GoalWithAssist,
				scorer, assisterName, state.CurrentMinute,
				e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away"))
		} else {
			fallback = fmt.Sprintf(loc.GoalNoAssist,
				scorer, e.teamName(fixtureID, "home"), state.CurrentMinute, state.HomeScore, state.AwayScore)
		}

		// SIP-0080: in-app goal notifications
		homeName := e.teamName(fixtureID, "home")
		awayName := e.teamName(fixtureID, "away")
		scope := e.telegramMatchScope(fixtureID)
		queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "home"), "match", "⚽",
			fmt.Sprintf(loc.GoalNotifScorer, scorer, state.CurrentMinute, state.HomeScore, state.AwayScore),
			"", fmt.Sprintf(loc.GoalNotifScorerTg, scorer, state.CurrentMinute, homeName, state.HomeScore, state.AwayScore, awayName), telegramMatchCategory(scope, "goals"))
		queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "away"), "match", "😰",
			fmt.Sprintf(loc.GoalNotifConceded, state.CurrentMinute, homeName, state.HomeScore, state.AwayScore, awayName),
			"", fmt.Sprintf(loc.GoalNotifConcededTg, state.CurrentMinute, homeName, state.HomeScore, state.AwayScore, awayName), telegramMatchCategory(scope, "goals"))
		gameState := deriveGameState(state.HomeScore, state.AwayScore, "home", state.CurrentMinute)
		if tpl, ok := e.pickTemplate("goal", "home", gameState, state.CurrentMinute, fixtureID, map[string]string{
			"home_team":       e.teamName(fixtureID, "home"),
			"away_team":       e.teamName(fixtureID, "away"),
			"player_attacker": scorer,
			"player_assist":   assisterName,
			"score_home":      fmt.Sprintf("%d", state.HomeScore),
			"score_away":      fmt.Sprintf("%d", state.AwayScore),
			"minute":          fmt.Sprintf("%d", state.CurrentMinute),
		}); ok {
			fallback = tpl
		}

		if assisterID > 0 {
			detail = fmt.Sprintf(`{"home_score":%d,"away_score":%d,"scorer_name":%q,"assister_id":%d,"assister_name":%q,"description":%q,"suspense_text":%q}`,
				state.HomeScore, state.AwayScore, scorer, assisterID, assisterName, fallback, suspense)
		} else {
			detail = fmt.Sprintf(`{"home_score":%d,"away_score":%d,"scorer_name":%q,"description":%q,"suspense_text":%q}`, state.HomeScore, state.AwayScore, scorer, fallback, suspense)
		}

		// Away goal threshold
	case "goal_away":
		state.AwayScore++
		eventType, teamSide = "goal", "away"
		attackSide = "away"
		scorerID, scorer := e.weightedScorerIDName(fixtureID, "away", 0)
		if phase.TalentSide == "away" && (phase.TalentCredit == "finalizzazione" || phase.TalentCredit == "freddezza") {
			scorerID, scorer = phase.TalentPlayerID, phase.TalentPlayerName
		}
		if scorer == "" {
			scorer = e.randomPlayerName(fixtureID, "away", "FW")
		}
		if scorerID > 0 {
			eventPlayerID = &scorerID
			shotPlayerID = &scorerID
		}
		suspense := pickSuspense(awaySuspense)
		suspenseText = suspense

		// Assist for away goal (before fallback)
		assisterIDa, assisterNamea := e.randomPlayerIDName(fixtureID, "away", "MF")
		if assisterIDa == scorerID {
			assisterIDa, assisterNamea = 0, ""
		}
		shotAssisterID = assisterIDa

		if assisterNamea != "" {
			fallback = fmt.Sprintf(loc.GoalWithAssist,
				scorer, assisterNamea, state.CurrentMinute,
				e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away"))
		} else {
			fallback = fmt.Sprintf(loc.GoalNoAssist,
				scorer, e.teamName(fixtureID, "away"), state.CurrentMinute, state.HomeScore, state.AwayScore)
		}

		// SIP-0080: in-app goal notifications
		homeName2 := e.teamName(fixtureID, "home")
		awayName2 := e.teamName(fixtureID, "away")
		scope := e.telegramMatchScope(fixtureID)
		queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "away"), "match", "⚽",
			fmt.Sprintf(loc.GoalNotifScorer, scorer, state.CurrentMinute, state.HomeScore, state.AwayScore),
			"", fmt.Sprintf(loc.GoalNotifScorerTg, scorer, state.CurrentMinute, homeName2, state.HomeScore, state.AwayScore, awayName2), telegramMatchCategory(scope, "goals"))
		queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "home"), "match", "😰",
			fmt.Sprintf(loc.GoalNotifConceded, state.CurrentMinute, homeName2, state.HomeScore, state.AwayScore, awayName2),
			"", fmt.Sprintf(loc.GoalNotifConcededTg, state.CurrentMinute, homeName2, state.HomeScore, state.AwayScore, awayName2), telegramMatchCategory(scope, "goals"))
		gameState := deriveGameState(state.HomeScore, state.AwayScore, "away", state.CurrentMinute)
		if tpl, ok := e.pickTemplate("goal", "away", gameState, state.CurrentMinute, fixtureID, map[string]string{
			"home_team":       e.teamName(fixtureID, "home"),
			"away_team":       e.teamName(fixtureID, "away"),
			"player_attacker": scorer,
			"player_assist":   assisterNamea,
			"score_home":      fmt.Sprintf("%d", state.HomeScore),
			"score_away":      fmt.Sprintf("%d", state.AwayScore),
			"minute":          fmt.Sprintf("%d", state.CurrentMinute),
		}); ok {
			fallback = tpl
		}

		if assisterIDa > 0 {
			detail = fmt.Sprintf(`{"home_score":%d,"away_score":%d,"scorer_name":%q,"assister_id":%d,"assister_name":%q,"description":%q,"suspense_text":%q}`,
				state.HomeScore, state.AwayScore, scorer, assisterIDa, assisterNamea, fallback, suspense)
		} else {
			detail = fmt.Sprintf(`{"home_score":%d,"away_score":%d,"scorer_name":%q,"description":%q,"suspense_text":%q}`, state.HomeScore, state.AwayScore, scorer, fallback, suspense)
		}

		// Home near_miss or gk_save window
	case "home_critical_save_or_miss":
		attackSide = "home"
		shooterID, shooter := e.weightedScorerIDName(fixtureID, "home", 0)
		if shooterID > 0 {
			shotPlayerID = &shooterID
		}
		gkID, gk := e.randomPlayerIDName(fixtureID, "away", "GK")
		if phase.TalentCredit == "riflessi" && phase.TalentSide == "away" {
			gkID, gk = phase.TalentPlayerID, phase.TalentPlayerName
		}
		suspense := pickSuspense(homeSuspense)
		suspenseText = suspense
		forceNearMiss := strings.Contains(phase.OffsideState, ":near_miss")
		forceGKSave := strings.Contains(phase.OffsideState, ":gk_save")
		if forceNearMiss || (!forceGKSave && rand.Intn(2) == 0) {
			eventType, teamSide = "near_miss", "home"
			if shooterID > 0 {
				eventPlayerID = &shooterID
			}
			fallback = fmt.Sprintf(loc.NearMissHome[rand.Intn(len(loc.NearMissHome))], shooter)
			gameState := deriveGameState(state.HomeScore, state.AwayScore, "home", state.CurrentMinute)
			if tpl, ok := e.pickTemplate("near_miss", "", gameState, state.CurrentMinute, fixtureID, map[string]string{
				"home_team":       e.teamName(fixtureID, "home"),
				"away_team":       e.teamName(fixtureID, "away"),
				"player_attacker": shooter,
				"score_home":      fmt.Sprintf("%d", state.HomeScore),
				"score_away":      fmt.Sprintf("%d", state.AwayScore),
				"minute":          fmt.Sprintf("%d", state.CurrentMinute),
			}); ok {
				fallback = tpl
			}
			detail = fmt.Sprintf(`{"description":%q,"suspense_text":%q,"shooter_name":%q}`, fallback, suspense, shooter)
		} else {
			eventType, teamSide = "gk_save", "home"
			if gkID > 0 {
				eventPlayerID = &gkID
			}
			fallback = fmt.Sprintf(loc.GkSaveHome[rand.Intn(len(loc.GkSaveHome))], gk, shooter)
			gameState := deriveGameState(state.HomeScore, state.AwayScore, "home", state.CurrentMinute)
			if tpl, ok := e.pickTemplate("gk_save", "", gameState, state.CurrentMinute, fixtureID, map[string]string{
				"home_team":       e.teamName(fixtureID, "home"),
				"away_team":       e.teamName(fixtureID, "away"),
				"player_attacker": shooter,
				"player_gk":       gk,
				"score_home":      fmt.Sprintf("%d", state.HomeScore),
				"score_away":      fmt.Sprintf("%d", state.AwayScore),
				"minute":          fmt.Sprintf("%d", state.CurrentMinute),
			}); ok {
				fallback = tpl
			}
			detail = fmt.Sprintf(`{"description":%q,"suspense_text":%q,"shooter_name":%q,"gk_name":%q}`, fallback, suspense, shooter, gk)
		}

	// Away near_miss or gk_save ~4.5%
	case "away_critical_save_or_miss":
		attackSide = "away"
		shooterID, shooter := e.weightedScorerIDName(fixtureID, "away", 0)
		if shooterID > 0 {
			shotPlayerID = &shooterID
		}
		gkID, gk := e.randomPlayerIDName(fixtureID, "home", "GK")
		if phase.TalentCredit == "riflessi" && phase.TalentSide == "home" {
			gkID, gk = phase.TalentPlayerID, phase.TalentPlayerName
		}
		suspense := pickSuspense(awaySuspense)
		suspenseText = suspense
		forceNearMiss := strings.Contains(phase.OffsideState, ":near_miss")
		forceGKSave := strings.Contains(phase.OffsideState, ":gk_save")
		if forceNearMiss || (!forceGKSave && rand.Intn(2) == 0) {
			eventType, teamSide = "near_miss", "away"
			if shooterID > 0 {
				eventPlayerID = &shooterID
			}
			fallback = fmt.Sprintf(loc.NearMissAway[rand.Intn(len(loc.NearMissAway))], shooter)
			gameState := deriveGameState(state.HomeScore, state.AwayScore, "away", state.CurrentMinute)
			if tpl, ok := e.pickTemplate("near_miss", "", gameState, state.CurrentMinute, fixtureID, map[string]string{
				"home_team":       e.teamName(fixtureID, "home"),
				"away_team":       e.teamName(fixtureID, "away"),
				"player_attacker": shooter,
				"score_home":      fmt.Sprintf("%d", state.HomeScore),
				"score_away":      fmt.Sprintf("%d", state.AwayScore),
				"minute":          fmt.Sprintf("%d", state.CurrentMinute),
			}); ok {
				fallback = tpl
			}
			detail = fmt.Sprintf(`{"description":%q,"suspense_text":%q,"shooter_name":%q}`, fallback, suspense, shooter)
		} else {
			eventType, teamSide = "gk_save", "away"
			if gkID > 0 {
				eventPlayerID = &gkID
			}
			fallback = fmt.Sprintf(loc.GkSaveAway[rand.Intn(len(loc.GkSaveAway))], gk, shooter)
			gameState := deriveGameState(state.HomeScore, state.AwayScore, "away", state.CurrentMinute)
			if tpl, ok := e.pickTemplate("gk_save", "", gameState, state.CurrentMinute, fixtureID, map[string]string{
				"home_team":       e.teamName(fixtureID, "home"),
				"away_team":       e.teamName(fixtureID, "away"),
				"player_attacker": shooter,
				"player_gk":       gk,
				"score_home":      fmt.Sprintf("%d", state.HomeScore),
				"score_away":      fmt.Sprintf("%d", state.AwayScore),
				"minute":          fmt.Sprintf("%d", state.CurrentMinute),
			}); ok {
				fallback = tpl
			}
			detail = fmt.Sprintf(`{"description":%q,"suspense_text":%q,"shooter_name":%q,"gk_name":%q}`, fallback, suspense, shooter, gk)
		}

	// Midfield duel ~15%
	case "midfield_duel":
		teamSide = attackSide
		mfID, mf := e.randomPlayerIDName(fixtureID, teamSide, "MF")
		if mfID > 0 {
			eventPlayerID = &mfID
		} else {
			mf = "un giocatore"
		}
		eventType = "midfield_duel"
		fallback = fmt.Sprintf(loc.MidfieldPhrases[rand.Intn(len(loc.MidfieldPhrases))], mf)
		gameState := deriveGameState(state.HomeScore, state.AwayScore, teamSide, state.CurrentMinute)
		if tpl, ok := e.pickTemplate("midfield_duel", "", gameState, state.CurrentMinute, fixtureID, map[string]string{
			"home_team":       e.teamName(fixtureID, "home"),
			"away_team":       e.teamName(fixtureID, "away"),
			"attacking_team":  e.teamName(fixtureID, teamSide),
			"player_attacker": mf,
			"minute":          fmt.Sprintf("%d", state.CurrentMinute),
		}); ok {
			fallback = tpl
		}
		detail = fmt.Sprintf(`{"description":%q,"attacker_name":%q}`, fallback, mf)

	// Attack attempt ~10%
	case "attack_attempt":
		teamSide = attackSide
		_, att := e.weightedScorerIDName(fixtureID, teamSide, 0)
		if isRealOffsideBlock(phase.OffsideState) {
			// SIP-0306 Phase 4: resolveOffsideGate actually blocked THIS tick's attack. Narrate it
			// for real instead of folding it into a generic attack phrase -- loc.OffsideTrapSuccess
			// already has the right wording (SIP-0208); this is its first use tied to the real
			// per-tick decision rather than the decoupled flavor roll removed below.
			eventType = "offside"
			fallback = fmt.Sprintf(loc.OffsideTrapSuccess[rand.Intn(len(loc.OffsideTrapSuccess))], att)
			detail = fmt.Sprintf(`{"description":%q,"attacker_name":%q}`, fallback, att)
		} else {
			eventType = "attack_attempt"
			fallback = fmt.Sprintf(loc.AttackPhrases[rand.Intn(len(loc.AttackPhrases))], att)
			gameState := deriveGameState(state.HomeScore, state.AwayScore, teamSide, state.CurrentMinute)
			if tpl, ok := e.pickTemplate("attack_attempt", "", gameState, state.CurrentMinute, fixtureID, map[string]string{
				"home_team":       e.teamName(fixtureID, "home"),
				"away_team":       e.teamName(fixtureID, "away"),
				"attacking_team":  e.teamName(fixtureID, teamSide),
				"player_attacker": att,
				"minute":          fmt.Sprintf("%d", state.CurrentMinute),
			}); ok {
				fallback = tpl
			}
			detail = fmt.Sprintf(`{"description":%q,"attacker_name":%q}`, fallback, att)
		}

	// SIP-0200: counter_attack HOME
	case "counter_attack_home":
		attackSide = "home"
		teamSide = "home"
		_, counterAttacker := e.weightedScorerIDName(fixtureID, "home", 0)
		roll := rand.Float64()
		if roll < 0.25 {
			state.HomeScore++
			eventType = "goal"
			fallback = fmt.Sprintf("%s segna in contropiede al %d'! %d-%d", counterAttacker, state.CurrentMinute, state.HomeScore, state.AwayScore)
			queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "home"), "match", "⚽",
				fmt.Sprintf(loc.GoalNotifScorer, counterAttacker, state.CurrentMinute, state.HomeScore, state.AwayScore),
				"", fmt.Sprintf(loc.GoalNotifScorerTg, counterAttacker, state.CurrentMinute, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away")), telegramMatchCategory(e.telegramMatchScope(fixtureID), "goals"))
			queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "away"), "match", "😰",
				fmt.Sprintf(loc.GoalNotifConceded, state.CurrentMinute, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away")),
				"", fmt.Sprintf(loc.GoalNotifConcededTg, state.CurrentMinute, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away")), telegramMatchCategory(e.telegramMatchScope(fixtureID), "goals"))
			detail = fmt.Sprintf(`{"home_score":%d,"away_score":%d,"scorer_name":%q,"description":%q,"origin":"counter_attack"}`,
				state.HomeScore, state.AwayScore, counterAttacker, fallback)
		} else if roll < 0.60 {
			eventType = "near_miss"
			teamSide = "home"
			fallback = fmt.Sprintf("%s in contropiede al %d', tiro fuori!", counterAttacker, state.CurrentMinute)
			detail = fmt.Sprintf(`{"description":%q,"attacker_name":%q,"origin":"counter_attack"}`, fallback, counterAttacker)
		} else {
			eventType = "counter_attack"
			teamSide = "home"
			fallback = fmt.Sprintf("Contropiede dell'%s fermato al %d'.", e.teamName(fixtureID, "home"), state.CurrentMinute)
			detail = fmt.Sprintf(`{"description":%q,"attacker_name":%q,"blocked":true}`, fallback, counterAttacker)
		}

	// SIP-0200: counter_attack AWAY
	case "counter_attack_away":
		attackSide = "away"
		teamSide = "away"
		_, counterAttacker := e.weightedScorerIDName(fixtureID, "away", 0)
		roll := rand.Float64()
		if roll < 0.25 {
			state.AwayScore++
			eventType = "goal"
			fallback = fmt.Sprintf("%s segna in contropiede al %d'! %d-%d", counterAttacker, state.CurrentMinute, state.HomeScore, state.AwayScore)
			queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "away"), "match", "⚽",
				fmt.Sprintf(loc.GoalNotifScorer, counterAttacker, state.CurrentMinute, state.HomeScore, state.AwayScore),
				"", fmt.Sprintf(loc.GoalNotifScorerTg, counterAttacker, state.CurrentMinute, e.teamName(fixtureID, "away"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "home")), telegramMatchCategory(e.telegramMatchScope(fixtureID), "goals"))
			queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "home"), "match", "😰",
				fmt.Sprintf(loc.GoalNotifConceded, state.CurrentMinute, e.teamName(fixtureID, "away"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "home")),
				"", fmt.Sprintf(loc.GoalNotifConcededTg, state.CurrentMinute, e.teamName(fixtureID, "away"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "home")), telegramMatchCategory(e.telegramMatchScope(fixtureID), "goals"))
			detail = fmt.Sprintf(`{"home_score":%d,"away_score":%d,"scorer_name":%q,"description":%q,"origin":"counter_attack"}`,
				state.HomeScore, state.AwayScore, counterAttacker, fallback)
		} else if roll < 0.60 {
			eventType = "near_miss"
			teamSide = "away"
			fallback = fmt.Sprintf("%s in contropiede al %d', tiro fuori!", counterAttacker, state.CurrentMinute)
			detail = fmt.Sprintf(`{"description":%q,"attacker_name":%q,"origin":"counter_attack"}`, fallback, counterAttacker)
		} else {
			eventType = "counter_attack"
			teamSide = "away"
			fallback = fmt.Sprintf("Contropiede del %s fermato al %d'.", e.teamName(fixtureID, "away"), state.CurrentMinute)
			detail = fmt.Sprintf(`{"description":%q,"attacker_name":%q,"blocked":true}`, fallback, counterAttacker)
		}

	// SIP-0200: possession_control — neutral tick, team manages the ball
	case "possession_control":
		if homeEffective < state.HomeEffortLevel {
			teamSide = "home"
			attackSide = "home"
		} else {
			teamSide = "away"
			attackSide = "away"
		}
		mfID, mf := e.randomPlayerIDName(fixtureID, teamSide, "MF")
		if mfID > 0 {
			eventPlayerID = &mfID
		} else {
			mf = "un giocatore"
		}
		eventType = "possession_control"
		possPhrases := []string{
			"%s gestisce palla al %d', nessun pericolo.",
			"%s fa viaggiare il pallone al %d'.",
			"Possesso paziente, %s smista al %d'.",
			"%s abbassa i ritmi e controlla al %d'.",
			"Giro palla, %s cerca il varco al %d'.",
		}
		fallback = fmt.Sprintf(possPhrases[rand.Intn(len(possPhrases))], mf, state.CurrentMinute)
		detail = fmt.Sprintf(`{"description":%q,"player_name":%q}`, fallback, mf)

	// SIP-0200: long_shot HOME
	case "long_shot_home":
		attackSide = "home"
		teamSide = "home"
		shooter := e.randomPlayerName(fixtureID, "home", "MF")
		gkName := e.randomPlayerName(fixtureID, "away", "GK")
		roll := rand.Float64()
		if roll < 0.10 {
			state.HomeScore++
			eventType = "goal"
			fallback = fmt.Sprintf("%s segna con un tiro dalla distanza al %d'! %d-%d", shooter, state.CurrentMinute, state.HomeScore, state.AwayScore)
			queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "home"), "match", "⚽",
				fmt.Sprintf(loc.GoalNotifScorer, shooter, state.CurrentMinute, state.HomeScore, state.AwayScore),
				"", fmt.Sprintf(loc.GoalNotifScorerTg, shooter, state.CurrentMinute, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away")), telegramMatchCategory(e.telegramMatchScope(fixtureID), "goals"))
			queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "away"), "match", "😰",
				fmt.Sprintf(loc.GoalNotifConceded, state.CurrentMinute, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away")),
				"", fmt.Sprintf(loc.GoalNotifConcededTg, state.CurrentMinute, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away")), telegramMatchCategory(e.telegramMatchScope(fixtureID), "goals"))
			detail = fmt.Sprintf(`{"home_score":%d,"away_score":%d,"scorer_name":%q,"description":%q,"origin":"long_shot"}`,
				state.HomeScore, state.AwayScore, shooter, fallback)
		} else if roll < 0.40 {
			eventType = "gk_save"
			teamSide = "home"
			fallback = fmt.Sprintf("%s para il tiro dalla distanza di %s al %d'.", gkName, shooter, state.CurrentMinute)
			detail = fmt.Sprintf(`{"description":%q,"shooter_name":%q,"gk_name":%q,"origin":"long_shot"}`, fallback, shooter, gkName)
		} else {
			eventType = "long_shot"
			teamSide = "home"
			fallback = fmt.Sprintf("%s tenta dalla distanza al %d', palla lontana.", shooter, state.CurrentMinute)
			detail = fmt.Sprintf(`{"description":%q,"shooter_name":%q,"origin":"long_shot"}`, fallback, shooter)
		}

	// SIP-0200: long_shot AWAY
	case "long_shot_away":
		attackSide = "away"
		teamSide = "away"
		shooter := e.randomPlayerName(fixtureID, "away", "MF")
		gkName := e.randomPlayerName(fixtureID, "home", "GK")
		roll := rand.Float64()
		if roll < 0.10 {
			state.AwayScore++
			eventType = "goal"
			fallback = fmt.Sprintf("%s segna con un tiro dalla distanza al %d'! %d-%d", shooter, state.CurrentMinute, state.HomeScore, state.AwayScore)
			queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "away"), "match", "⚽",
				fmt.Sprintf(loc.GoalNotifScorer, shooter, state.CurrentMinute, state.HomeScore, state.AwayScore),
				"", fmt.Sprintf(loc.GoalNotifScorerTg, shooter, state.CurrentMinute, e.teamName(fixtureID, "away"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "home")), telegramMatchCategory(e.telegramMatchScope(fixtureID), "goals"))
			queueGoalNotification(fixtureID, e.teamUserID(fixtureID, "home"), "match", "😰",
				fmt.Sprintf(loc.GoalNotifConceded, state.CurrentMinute, e.teamName(fixtureID, "away"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "home")),
				"", fmt.Sprintf(loc.GoalNotifConcededTg, state.CurrentMinute, e.teamName(fixtureID, "away"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "home")), telegramMatchCategory(e.telegramMatchScope(fixtureID), "goals"))
			detail = fmt.Sprintf(`{"home_score":%d,"away_score":%d,"scorer_name":%q,"description":%q,"origin":"long_shot"}`,
				state.HomeScore, state.AwayScore, shooter, fallback)
		} else if roll < 0.40 {
			eventType = "gk_save"
			teamSide = "away"
			fallback = fmt.Sprintf("%s para il tiro dalla distanza di %s al %d'.", gkName, shooter, state.CurrentMinute)
			detail = fmt.Sprintf(`{"description":%q,"shooter_name":%q,"gk_name":%q,"origin":"long_shot"}`, fallback, shooter, gkName)
		} else {
			eventType = "long_shot"
			teamSide = "away"
			fallback = fmt.Sprintf("%s tenta dalla distanza al %d', palla lontana.", shooter, state.CurrentMinute)
			detail = fmt.Sprintf(`{"description":%q,"shooter_name":%q,"origin":"long_shot"}`, fallback, shooter)
		}
	}

	diag.EventType = eventType
	diag.Branch = branch
	e.logMatchDiagnostics(fixtureID, diag)

	// SIP-0270 step 1: the tick's shared spatial signal, computed ONCE here (before detail/tx) and
	// reused everywhere below (detail enrichment + the "state" broadcast) — laneOrAmbient has a
	// single call site in this file; moving it here instead of adding a second one keeps that true,
	// so the live lane/RNG sequence is unchanged, just read earlier.
	tickLane := laneOrAmbient(phase.AttackLane, rand.Float64())
	tickLaneSource := "ambient"
	if phase.AttackLane == "l" || phase.AttackLane == "c" || phase.AttackLane == "r" {
		tickLaneSource = "selected"
	}
	tickBallPosition := ballPositionForTick(attackSide, branch)

	// SIP-0306 Phase 4: when the defending side actually sprang its offside trap this tick
	// (success = blocked, backfire = sprung but beaten), its back line visibly steps up -- staging
	// only, phase.OffsideState above already recorded the real decision this never touches.
	trapPushSide := trapPushSideForTick(attackSide, phase.OffsideState)

	// Suspense and outcome are selected independently; keep heading actions semantically neutral.
	harmonizedDescription := harmonizeSuspenseDescription(suspenseText, fallback)
	if harmonizedDescription != fallback && detail != "" {
		var detailPayload map[string]interface{}
		if json.Unmarshal([]byte(detail), &detailPayload) == nil {
			detailPayload["description"] = harmonizedDescription
			if rawDetail, marshalErr := json.Marshal(detailPayload); marshalErr == nil {
				detail = string(rawDetail)
			}
		}
		fallback = harmonizedDescription
	}

	// SIP-0270 step 1: persist the same lane/side/position used live into the event's own detail,
	// so the replay doesn't have to re-derive (or randomize) them later.
	if eventType != "" {
		detail = withSpatialDetail(detail, tickLane, tickLaneSource, attackSide, tickBallPosition)
		detail = withPhaseStats(detail, phase)
	}

	// SIP-0208: attach the deciding talent to goal/save events for the chronicle.
	if talentDetail != "" && (eventType == "goal" || eventType == "gk_save") && strings.HasSuffix(detail, "}") {
		detail = detail[:len(detail)-1] + talentDetail + "}"
	}

	cards, err := e.planGoCards(fixtureID, state.CurrentMinute, homeTraits, awayTraits)
	if err != nil {
		return err
	}
	injuries, err := e.planGoInjuries(fixtureID, state.CurrentMinute, homeTraits, awayTraits, state.HomeEffortLevel, state.AwayEffortLevel, cards)
	if err != nil {
		return err
	}
	effects := append(cards, injuries...)
	awardKind := ""
	if eventType == "near_miss" || eventType == "attack_attempt" {
		awardKind = setPieceAwardKind(eventType, fixtureRand(fixtureID).Float64())
	}
	if awardKind != "" {
		effects = append(effects, e.planSetPieceAward(fixtureID, teamSide, state.CurrentMinute, awardKind, effects))
	}
	plan := newTickEffectsPlan(state, effects)
	eventID, err := e.commitOrdinaryTick(&state, eventType, teamSide, eventPlayerID, detail, plan)
	if err != nil {
		return err
	}
	state.TickSequence++
	for _, notify := range goalNotifications {
		e.runNotificationTask(notify)
	}

	// SIP-0137: compute possession percentages and avg freshness for broadcast
	if eventType != "" {
		e.broadcastEvent(fixtureID, eventID, state.CurrentMinute, eventType, teamSide, fallback, state.HomeScore, state.AwayScore, suspenseText)
	}
	homePossPct, awayPossPct := possessionPct(state)
	homeAvgFresh = e.avgFreshnessForSide(fixtureID, "home", state.HomeFreshnessSpent)
	awayAvgFresh = e.avgFreshnessForSide(fixtureID, "away", state.AwayFreshnessSpent)

	// SIP-0265/0267: one lane per tick, shared by the 2D ball and the 3D position frame. tickLane/
	// tickBallPosition were computed once, before the transaction (SIP-0270 step 1), and reused here
	// unchanged — not recomputed, so this stays the same single source of truth for the tick.
	frame := e.positionFrame(fixtureID, state.CurrentMinute, attackSide, branch, tickLane, state.HomeFormationID, state.AwayFormationID, trapPushSide, homeTactics.ManMarking, awayTactics.ManMarking)
	// preShotFrame, when set, is chased BEFORE frame instead of jumping straight to it -- the
	// assist's penultimate pass, shown at the real passer's position, ahead of the final one that
	// reaches the shooter (see the goal branch below).
	var preShotFrame *MatchFrame
	if (eventType == "midfield_duel" || eventType == "possession_control") && eventPlayerID != nil {
		anchorBallToPlayer(&frame, teamSide, *eventPlayerID)
		// SIP-0306 Phase 4 part 4: only midfield_duel is a real contested battle -- possession_control
		// is explicitly the calm, no-danger tick (loc text says so), so it stays as one player alone.
		if eventType == "midfield_duel" {
			homeSlots, awaySlots := e.lineupFor(fixtureID, intOr0(state.HomeFormationID), intOr0(state.AwayFormationID))
			applyMidfieldDuelChallenge(&frame, teamSide, homeSlots, awaySlots)
		}
	} else if (eventType == "goal" || eventType == "near_miss" || eventType == "gk_save") && shotPlayerID != nil {
		// Bugfix 2026-12-20, reported live: the ball for a shot outcome was placed at a generic
		// depth near the box, never anchored to any real player, so it visibly came "from nowhere"
		// instead of reaching the actual shooter's feet before the result. shotPlayerID is always
		// the shooter, even on a gk_save where eventPlayerID is the goalkeeper instead.
		//
		// Also reported live, same day: a defender or midfielder who scores cannot be shown shooting
		// from their own normal (deep) formation zone -- the goal must read as a move that reaches
		// the box, assister's penultimate pass included when there is a real one. applyShooterRun
		// moves the shooter (and the ball with them) to a believable in-the-box spot regardless of
		// their role; for a goal with a genuine, different assister, the ball is chased to the
		// assister's own (unmodified, realistic) position first, then to the shooter's new one.
		if eventType == "goal" && shotAssisterID > 0 && shotAssisterID != *shotPlayerID {
			assist := frame
			assist.Players = append([]PlayerPos(nil), frame.Players...)
			anchorBallToPlayer(&assist, teamSide, shotAssisterID)
			preShotFrame = &assist
		}
		applyShooterRun(&frame, teamSide, *shotPlayerID, tickLane)
	}
	// SIP-0306 Phase 4 part 5: a dribble or pace burst that just beat an opponent -- independent
	// of eventType, since phase.TalentEvent can co-occur with an "attack_attempt" (offside-blocked)
	// or a shot branch (near_miss/gk_save/goal) just as much as a midfield_duel tick.
	if phase.TalentEvent == "dribbling" || phase.TalentEvent == "velocita" {
		applyTalentBreakthrough(&frame, phase.TalentEventSide, phase.TalentEventPlayerID)
	}

	// SIP-0306 Phase 2: hand this tick's frame to the Phase 1 spatial layer as its new chase
	// target. Purely additive -- frame itself is unchanged, still broadcast as "state" below
	// exactly as before; a separate animation driver (AnimateSpectatedFixtures) decides
	// independently whether/when to broadcast the resulting interpolated "positions" snapshots.
	if preShotFrame != nil {
		e.updateSpatialTargetSequence(fixtureID, []MatchFrame{*preShotFrame, frame}, 0.2)
	} else {
		e.updateSpatialTarget(fixtureID, frame)
	}

	e.broadcast(fixtureID, streamPayload{
		"type":          "state",
		"minute":        state.CurrentMinute,
		"home_score":    state.HomeScore,
		"away_score":    state.AwayScore,
		"attack_side":   attackSide,
		"ball_position": tickBallPosition,
		// SIP-0265: lane the attack developed on (l/c/r, SIP-0215) so the 2D pitch can shift the
		// ball left/centre/right; on build-up ticks (no real lane) an ambient lane keeps the ball
		// circulating to the flanks instead of stuck centre. Cosmetic only. Computed once and
		// reused by the positions frame below so both agree on the same lane for this tick.
		"attack_lane": tickLane,
		// SIP-0259/SIP-0267: additive synthesized position frame (ball + 22 players) for 3D
		// consumers, lane-aware so the attacking side also drifts sideways. Cosmetic only — never
		// influences the simulation outcome.
		"positions":           frame,
		"home_possession_pct": homePossPct,
		"away_possession_pct": awayPossPct,
		"home_avg_freshness":  homeAvgFresh,
		"away_avg_freshness":  awayAvgFresh,
	})

	// Tactical chronicle events (offside trap / man marking)
	if teamSide != "" && eventType != "" {
		defSide := "away"
		if teamSide == "away" {
			defSide = "home"
		}
		defTac := homeTactics
		if defSide == "away" {
			defTac = awayTactics
		}
		loc := getLocale(e.fixtureLang(fixtureID))
		_, attName := e.weightedScorerIDName(fixtureID, teamSide, 0)

		// SIP-0306 Phase 4: tied to THIS tick's real resolveOffsideGate backfire instead of a
		// decoupled re-roll against the team's static trap training -- the old condition
		// (defTac.Fuorigioco < 50 + a fresh rand.Float64()<0.25) could narrate "trap fails" on a
		// goal/near_miss that had nothing to do with the trap that tick at all. phase.OffsideState
		// == "backfire" already implies trap active + undertrained + this tick's own dice roll.
		if isOffsideTrapFailNarratable(phase.OffsideState, eventType) {
			phrases := loc.OffsideTrapFail
			desc := fmt.Sprintf(phrases[rand.Intn(len(phrases))], attName)
			det := fmt.Sprintf(`{"description":%q}`, desc)
			evID, err2 := e.commitAuxiliaryEvent("INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, 'offside_trap_fail', ?, ?)",
				fixtureID, state.CurrentMinute, defSide, det)
			if err2 == nil {
				e.broadcastEvent(fixtureID, evID, state.CurrentMinute, "offside_trap_fail", defSide, desc, state.HomeScore, state.AwayScore, "")
			}
		}

		// "Offside trap success" used to live here as a decoupled proxy (static training level +
		// its own rand.Float64()<0.20 re-roll, gated on near_miss/gk_save) that could fire on a
		// tick where no trap decision happened at all. Removed: the "attack_attempt" case above now
		// narrates the REAL resolveOffsideGate block (phase.OffsideState == "success") with the same
		// loc.OffsideTrapSuccess phrases, tied to the tick that actually earned them.

		// Man marking stop: man marking active, attack stopped
		if defTac.ManMarking &&
			(eventType == "near_miss" || eventType == "gk_save" || eventType == "midfield_duel") && rand.Float64() < 0.20 {
			defName := e.randomPlayerName(fixtureID, defSide, "DF")
			phrases := loc.ManMarkingStop
			desc := fmt.Sprintf(phrases[rand.Intn(len(phrases))], defName, attName)
			det := fmt.Sprintf(`{"description":%q}`, desc)
			evID, err2 := e.commitAuxiliaryEvent("INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, 'man_marking_stop', ?, ?)",
				fixtureID, state.CurrentMinute, defSide, det)
			if err2 == nil {
				e.broadcastEvent(fixtureID, evID, state.CurrentMinute, "man_marking_stop", defSide, desc, state.HomeScore, state.AwayScore, "")
			}
		}

		// SIP-0208 Phase 3: dedicated duel-talent chronicle events, only when the talent
		// actually decided the action (see resolveThreePhaseCore / decideDuelTalentEvent).
		eventHolder := talentHolder{PlayerID: phase.TalentEventPlayerID, Name: phase.TalentEventPlayerName, Level: phase.TalentEventLevel}
		switch phase.TalentEvent {
		case "dribbling":
			if len(loc.TalentDribbling) > 0 {
				desc := fmt.Sprintf(loc.TalentDribbling[rand.Intn(len(loc.TalentDribbling))], eventHolder.Name)
				e.emitTalentEvent(fixtureID, state, "talent_dribbling_success", phase.TalentEventSide, "dribbling", eventHolder, desc)
			}
		case "velocita":
			if len(loc.TalentSpeedBreak) > 0 {
				desc := fmt.Sprintf(loc.TalentSpeedBreak[rand.Intn(len(loc.TalentSpeedBreak))], eventHolder.Name)
				e.emitTalentEvent(fixtureID, state, "talent_speed_break", phase.TalentEventSide, "velocita", eventHolder, desc)
			}
		case "colpo_di_testa":
			if len(loc.TalentHeadingOpen) > 0 {
				desc := fmt.Sprintf(loc.TalentHeadingOpen[rand.Intn(len(loc.TalentHeadingOpen))], eventHolder.Name)
				e.emitTalentEvent(fixtureID, state, "talent_heading_open_play", phase.TalentEventSide, "colpo_di_testa", eventHolder, desc)
			}
		case "visione":
			if len(loc.TalentVision) > 0 {
				desc := fmt.Sprintf(loc.TalentVision[rand.Intn(len(loc.TalentVision))], eventHolder.Name)
				e.emitTalentEvent(fixtureID, state, "talent_vision", phase.TalentEventSide, "visione", eventHolder, desc)
			}
		case "creativita":
			if len(loc.TalentCreativity) > 0 {
				desc := fmt.Sprintf(loc.TalentCreativity[rand.Intn(len(loc.TalentCreativity))], eventHolder.Name)
				e.emitTalentEvent(fixtureID, state, "talent_creativity", phase.TalentEventSide, "creativita", eventHolder, desc)
			}
		case "marcatura":
			if len(loc.TalentMarkingStop) > 0 {
				desc := fmt.Sprintf(loc.TalentMarkingStop[rand.Intn(len(loc.TalentMarkingStop))], eventHolder.Name, attName)
				e.emitTalentEvent(fixtureID, state, "talent_marking_stop", phase.TalentEventSide, "marcatura", eventHolder, desc)
			}
		}

		creditHolder := talentHolder{PlayerID: phase.TalentPlayerID, Name: phase.TalentPlayerName, Level: phase.TalentLevel}
		if phase.TalentCredit != "" && creditHolder.PlayerID > 0 {
			var eventName, desc string
			switch phase.TalentCredit {
			case "finalizzazione":
				eventName = "talent_finishing"
				desc = fmt.Sprintf(loc.TalentFinishing[rand.Intn(len(loc.TalentFinishing))], creditHolder.Name)
			case "freddezza":
				eventName = "talent_composure"
				desc = fmt.Sprintf(loc.TalentComposure[rand.Intn(len(loc.TalentComposure))], creditHolder.Name)
			case "riflessi":
				eventName = "talent_reflex_save"
				desc = fmt.Sprintf(loc.TalentReflexSave[rand.Intn(len(loc.TalentReflexSave))], creditHolder.Name)
			}
			if eventName != "" {
				e.emitTalentEvent(fixtureID, state, eventName, phase.TalentSide, phase.TalentCredit, creditHolder, desc)
			}
		}
	}

	// Card and injury outcomes were durably planned with the primary checkpoint.
	if err := e.resumeTickEffects(&state, true); err != nil {
		return err
	}

	// SIP-0083: CPU dynamic effort change in last 20 minutes
	e.maybeCpuAdjustEffort(fixtureID, &state)

	// SIP-0105: the CPU's live AI. It decides BEFORE the command loop runs, so an order given
	// this minute is carried out this minute.
	e.maybeCpuLiveActions(fixtureID, &state)

	// Pending substitutions from match_command table
	e.processMatchCommands(fixtureID, state.CurrentMinute)

	// Keep the set-piece award as the final event of this tick. The next tick
	// can then resolve it deterministically before any unrelated action.
	if err := e.resumeTickEffects(&state, false); err != nil {
		return err
	}
	if awardKind != "" {
		return nil
	}

	matchLimit = matchMinuteLimit(state.Phase)
	if state.ClockVersion == 0 && state.CurrentMinute >= matchLimit {
		return e.finishOrExtendKnockout(fixtureID, &state)
	}

	return nil
}

func competitionAffectsLeagueStandings(competitionType string) bool {
	return competitionType == "league"
}

func competitionServesSuspensions(competitionType string) bool {
	return competitionType == "league" || competitionType == "cup" || competitionType == "playoff"
}

// finishOrExtendKnockout guarantees one winner for cups and decisive friendlies.
func (e *MatchEngine) finishOrExtendKnockout(fixtureID int, state *models.MatchState) error {
	if !e.fixtureRequiresWinner(fixtureID) || state.HomeScore != state.AwayScore {
		return e.endMatch(fixtureID)
	}

	if !isExtraTimePlayingPhase(state.Phase) && state.Phase != phaseExtraTimeBreak && state.Phase != phaseExtraTimeWait {
		state.Phase = phaseExtraTimeWait
		state.CurrentMinute = 90
		description := getLocale(e.fixtureLang(fixtureID)).ExtraTimeWait
		tx, err := e.DB.Beginx()
		if err != nil {
			return err
		}
		if _, err = tx.Exec("UPDATE match_state SET phase = ?, current_minute = 90, half_time_ticks = 0 WHERE fixture_id = ?", phaseExtraTimeWait, fixtureID); err != nil {
			tx.Rollback()
			return err
		}
		res, err := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 90, 'extra_time_interval', 'home', ?)", fixtureID, fmt.Sprintf(`{"description":%q}`, description))
		if err != nil {
			tx.Rollback()
			return err
		}
		if err = e.commitTimelineTick(tx.Tx, state); err != nil {
			return err
		}
		eventID, _ := res.LastInsertId()
		e.broadcastEvent(fixtureID, eventID, 90, "extra_time_interval", "home", description, state.HomeScore, state.AwayScore, "")
		return nil
	}

	if state.CurrentMinute < 120 {
		return nil
	}
	state.Phase = phaseShootoutWait
	state.CurrentMinute = 120
	state.HalfTimeTicks = 0
	description := getLocale(e.fixtureLang(fixtureID)).ShootoutWait
	tx, err := e.DB.Beginx()
	if err != nil {
		return err
	}
	if _, err = tx.Exec("UPDATE match_state SET phase = ?, current_minute = 120, half_time_ticks = 0 WHERE fixture_id = ?", phaseShootoutWait, fixtureID); err != nil {
		tx.Rollback()
		return err
	}
	res, err := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 120, 'penalty_shootout_wait', 'home', ?)", fixtureID, fmt.Sprintf(`{"description":%q}`, description))
	if err != nil {
		tx.Rollback()
		return err
	}
	if err = e.commitTimelineTick(tx.Tx, state); err != nil {
		return err
	}
	eventID, _ := res.LastInsertId()
	e.broadcastEvent(fixtureID, eventID, 120, "penalty_shootout_wait", "home", description, state.HomeScore, state.AwayScore, "")
	return nil
}

type shootoutKick struct {
	Sequence    int
	Round       int
	Side        string
	Taker       lineupPlayer
	Keeper      lineupPlayer
	Outcome     string
	HomeScore   int
	AwayScore   int
	SuddenDeath bool
}

type shootoutTickStep struct {
	KickIndex int
	Announce  bool
	Complete  bool
}

func nextShootoutTickStep(progress, kickCount int) shootoutTickStep {
	if progress < 0 {
		progress = 0
	}
	kickIndex := progress / 2
	return shootoutTickStep{
		KickIndex: kickIndex,
		Announce:  progress%2 == 0 && kickIndex < kickCount,
		Complete:  kickIndex >= kickCount,
	}
}

func (e *MatchEngine) fixtureRequiresWinner(fixtureID int) bool {
	var row struct {
		CompetitionType string `db:"competition_type"`
		PlayToPenalties int    `db:"play_to_penalties"`
	}
	err := e.DB.Get(&row, `
		SELECT c.type AS competition_type, COALESCE(f.play_to_penalties, 0) AS play_to_penalties
		FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		WHERE f.id = ?
	`, fixtureID)
	if err != nil {
		return false
	}
	return competitionRequiresWinner(row.CompetitionType, row.PlayToPenalties)
}

func competitionRequiresWinner(competitionType string, playToPenalties int) bool {
	return competitionType == "cup" || (competitionType == "friendly" && playToPenalties == 1)
}

func shootoutTakerScore(player lineupPlayer) float64 {
	return float64(player.SkillTR)*0.35 + float64(player.SkillTC)*0.25 +
		float64(player.SkillCP)*0.30 + float64(player.Experience)*0.10 +
		float64(player.Composure+player.SetPieceTalent)*3.0
}

func shootoutGoalChance(taker, keeper lineupPlayer) float64 {
	// Shootouts are individual duels. Match style, tactical focus and effort are
	// deliberately absent: only taker and goalkeeper attributes affect outcome.
	quality := shootoutTakerScore(taker) / 100.0
	chance := 0.60 + quality*0.22 - float64(keeper.SkillPO-50)*0.0012 - float64(keeper.Reflexes)*0.015
	return clampFloat(chance, 0.55, 0.88)
}

func simulateShootoutSequence(fixtureID int, homeTakers, awayTakers []lineupPlayer, homeKeeper, awayKeeper lineupPlayer, firstSide string) ([]shootoutKick, int, int) {
	if firstSide != "away" {
		firstSide = "home"
	}
	if len(homeTakers) == 0 {
		homeTakers = []lineupPlayer{homeKeeper}
	}
	if len(awayTakers) == 0 {
		awayTakers = []lineupPlayer{awayKeeper}
	}
	// Laws of the Game: both teams use the same number of eligible players.
	eligible := min(len(homeTakers), len(awayTakers))
	homeTakers = homeTakers[:eligible]
	awayTakers = awayTakers[:eligible]

	rng := rand.New(rand.NewSource(int64(fixtureID)*7919 + 214))
	kicks := make([]shootoutKick, 0, 12)
	homeScore, awayScore := 0, 0
	homeTaken, awayTaken := 0, 0

	for sequence := 1; sequence <= 100; sequence++ {
		side := firstSide
		if sequence%2 == 0 {
			side = oppositeSide(firstSide)
		}
		takers, keeper, taken := homeTakers, awayKeeper, homeTaken
		if side == "away" {
			takers, keeper, taken = awayTakers, homeKeeper, awayTaken
		}
		taker := takers[taken%len(takers)]
		outcome := "goal"
		if rng.Float64() >= shootoutGoalChance(taker, keeper) {
			saveShare := clampFloat(0.55+float64(keeper.SkillPO-50)*0.004+float64(keeper.Reflexes)*0.05, 0.35, 0.88)
			if rng.Float64() < saveShare {
				outcome = "saved"
			} else {
				outcome = "missed"
			}
		}

		if side == "home" {
			homeTaken++
			if outcome == "goal" {
				homeScore++
			}
		} else {
			awayTaken++
			if outcome == "goal" {
				awayScore++
			}
		}
		kicks = append(kicks, shootoutKick{
			Sequence: sequence, Round: taken + 1, Side: side, Taker: taker, Keeper: keeper,
			Outcome: outcome, HomeScore: homeScore, AwayScore: awayScore,
			SuddenDeath: homeTaken > 5 || awayTaken > 5,
		})

		if shootoutIsDecided(homeScore, awayScore, homeTaken, awayTaken) {
			break
		}
	}
	return kicks, homeScore, awayScore
}

func shootoutIsDecided(homeScore, awayScore, homeTaken, awayTaken int) bool {
	// During the first five kicks a team may win early when the opponent can no
	// longer draw. In sudden death both teams must complete the same round.
	if homeTaken < 5 || awayTaken < 5 {
		remainingHome := max(0, 5-homeTaken)
		remainingAway := max(0, 5-awayTaken)
		return homeScore > awayScore+remainingAway || awayScore > homeScore+remainingHome
	}

	return homeTaken == awayTaken && homeScore != awayScore
}

func (e *MatchEngine) shootoutLineup(fixtureID int, side string) ([]lineupPlayer, lineupPlayer) {
	takers := e.activeLineupPlayers(fixtureID, side, "")
	keepers := e.activeLineupPlayers(fixtureID, side, "GK")
	keeper := lineupPlayer{Name: e.teamName(fixtureID, side)}
	if len(keepers) > 0 {
		keeper = keepers[0]
	}

	formationColumn := "ms.home_formation_id"
	if side == "away" {
		formationColumn = "ms.away_formation_id"
	}
	var designated int
	_ = e.DB.Get(&designated, fmt.Sprintf(`
		SELECT COALESCE(f.penalty_player_id, 0)
		FROM match_state ms JOIN formation f ON f.id = %s
		WHERE ms.fixture_id = ?
	`, formationColumn), fixtureID)
	sort.SliceStable(takers, func(i, j int) bool {
		if takers[i].ID == designated {
			return true
		}
		if takers[j].ID == designated {
			return false
		}
		si, sj := shootoutTakerScore(takers[i]), shootoutTakerScore(takers[j])
		if si == sj {
			return takers[i].ID < takers[j].ID
		}
		return si > sj
	})
	return takers, keeper
}

func (e *MatchEngine) shootoutPlan(fixtureID int) ([]shootoutKick, int, int, string) {
	homeTakers, homeKeeper := e.shootoutLineup(fixtureID, "home")
	awayTakers, awayKeeper := e.shootoutLineup(fixtureID, "away")
	firstSide := kickoffSideForFixture(fixtureID)
	kicks, home, away := simulateShootoutSequence(fixtureID, homeTakers, awayTakers, homeKeeper, awayKeeper, firstSide)
	return kicks, home, away, firstSide
}

func (e *MatchEngine) startShootout(fixtureID int, state *models.MatchState) error {
	var progress struct {
		Starts  int `db:"starts"`
		Takers  int `db:"takers"`
		Results int `db:"results"`
	}
	if err := e.DB.Get(&progress, `
		SELECT
			COALESCE(SUM(type = 'penalty_shootout_start'), 0) AS starts,
			COALESCE(SUM(type = 'penalty_shootout_taker'), 0) AS takers,
			COALESCE(SUM(type IN ('penalty_shootout_goal', 'penalty_shootout_saved', 'penalty_shootout_miss')), 0) AS results
		FROM match_event WHERE fixture_id = ?
	`, fixtureID); err != nil {
		return err
	}

	// Recovery path for a worker stopped after an event commit. Derive cursor from
	// persisted events instead of replaying announcements or results.
	if progress.Starts > 0 {
		cursor := progress.Results * 2
		if progress.Takers > progress.Results {
			cursor++
		}
		tx, err := e.DB.Begin()
		if err != nil {
			return err
		}
		defer tx.Rollback()
		result, err := tx.Exec(
			"UPDATE match_state SET phase = ?, current_minute = 120, half_time_ticks = ? WHERE fixture_id = ? AND phase = ?",
			phaseShootout, cursor, fixtureID, phaseShootoutWait,
		)
		if err != nil {
			return err
		}
		rows, err := result.RowsAffected()
		if err != nil {
			return err
		}
		if rows != 1 {
			return errMatchTickStale
		}
		if err := e.commitTimelineTick(tx, state); err != nil {
			return err
		}
		state.Phase = phaseShootout
		state.HalfTimeTicks = cursor
		state.TickSequence++
		return nil
	}

	_, _, _, firstSide := e.shootoutPlan(fixtureID)
	loc := getLocale(e.fixtureLang(fixtureID))
	firstTeam := e.teamName(fixtureID, firstSide)
	description := fmt.Sprintf(loc.ShootoutStart, firstTeam)
	detail, _ := json.Marshal(map[string]interface{}{
		"description": description, "first_side": firstSide, "first_team": firstTeam,
	})

	tx, err := e.DB.Beginx()
	if err != nil {
		return err
	}
	result, err := tx.Exec(
		"UPDATE match_state SET phase = ?, current_minute = 120, half_time_ticks = 0 WHERE fixture_id = ? AND phase = ?",
		phaseShootout, fixtureID, phaseShootoutWait,
	)
	if err != nil {
		tx.Rollback()
		return err
	}
	rows, err := result.RowsAffected()
	if err != nil {
		tx.Rollback()
		return err
	}
	if rows != 1 {
		tx.Rollback()
		return errMatchTickStale
	}
	if _, err = tx.Exec("UPDATE fixture SET home_penalties = 0, away_penalties = 0 WHERE id = ?", fixtureID); err != nil {
		tx.Rollback()
		return err
	}
	res, err := e.execMatchEvent(tx,
		"INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 120, 'penalty_shootout_start', ?, ?)",
		fixtureID, firstSide, string(detail),
	)
	if err != nil {
		tx.Rollback()
		return err
	}
	eventID, err := res.LastInsertId()
	if err != nil {
		tx.Rollback()
		return err
	}
	if err = e.commitTimelineTick(tx.Tx, state); err != nil {
		return err
	}
	state.Phase = phaseShootout
	state.HalfTimeTicks = 0
	state.TickSequence++
	e.broadcastEvent(fixtureID, eventID, 120, "penalty_shootout_start", firstSide, description, state.HomeScore, state.AwayScore, "", streamPayload{
		"home_penalties": 0, "away_penalties": 0,
	})
	return nil
}

func (e *MatchEngine) advanceShootoutTick(fixtureID int, state *models.MatchState) (bool, error) {
	kicks, finalHome, finalAway, _ := e.shootoutPlan(fixtureID)
	if finalHome == finalAway || len(kicks) == 0 {
		return false, fmt.Errorf("shootout did not produce a winner for fixture %d", fixtureID)
	}

	progress := state.HalfTimeTicks
	step := nextShootoutTickStep(progress, len(kicks))
	if step.Complete {
		var summaryExists int
		if err := e.DB.Get(&summaryExists, "SELECT COUNT(*) FROM match_event WHERE fixture_id = ? AND type = 'penalty_shootout'", fixtureID); err != nil {
			return false, err
		}
		if summaryExists > 0 {
			return true, nil
		}

		description := fmt.Sprintf("Penalty shootout: %s %d-%d %s.", e.teamName(fixtureID, "home"), finalHome, finalAway, e.teamName(fixtureID, "away"))
		if e.fixtureLang(fixtureID) != "en-US" {
			description = fmt.Sprintf("Calci di rigore: %s %d-%d %s.", e.teamName(fixtureID, "home"), finalHome, finalAway, e.teamName(fixtureID, "away"))
		}
		if tpl, ok := e.pickTemplate("penalty_shootout", e.fixtureCommentarySubtype(fixtureID), "", 120, fixtureID, map[string]string{
			"home_team": e.teamName(fixtureID, "home"), "away_team": e.teamName(fixtureID, "away"),
			"home_penalties": fmt.Sprintf("%d", finalHome), "away_penalties": fmt.Sprintf("%d", finalAway),
		}); ok {
			description = tpl
		}
		detail, _ := json.Marshal(map[string]interface{}{
			"description": description, "home_penalties": finalHome, "away_penalties": finalAway,
		})
		tx, err := e.DB.Beginx()
		if err != nil {
			return false, err
		}
		if _, err = tx.Exec("UPDATE fixture SET home_penalties = ?, away_penalties = ? WHERE id = ?", finalHome, finalAway, fixtureID); err != nil {
			tx.Rollback()
			return false, err
		}
		res, err := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 120, 'penalty_shootout', 'home', ?)", fixtureID, string(detail))
		if err != nil {
			tx.Rollback()
			return false, err
		}
		eventID, err := res.LastInsertId()
		if err != nil {
			tx.Rollback()
			return false, err
		}
		if err = e.commitTimelineTick(tx.Tx, state); err != nil {
			return false, err
		}
		state.TickSequence++
		e.broadcastEvent(fixtureID, eventID, 120, "penalty_shootout", "home", description, state.HomeScore, state.AwayScore, "", streamPayload{
			"home_penalties": finalHome, "away_penalties": finalAway,
		})
		return true, nil
	}

	kick := kicks[step.KickIndex]
	loc := getLocale(e.fixtureLang(fixtureID))
	teamName := ""
	if step.Announce {
		teamName = e.teamName(fixtureID, kick.Side)
	}
	tx, err := e.DB.Beginx()
	if err != nil {
		return false, err
	}
	claim, err := tx.Exec(
		"UPDATE match_state SET half_time_ticks = ? WHERE fixture_id = ? AND phase = ? AND half_time_ticks = ?",
		progress+1, fixtureID, phaseShootout, progress,
	)
	if err != nil {
		tx.Rollback()
		return false, err
	}
	rows, err := claim.RowsAffected()
	if err != nil {
		tx.Rollback()
		return false, err
	}
	if rows != 1 {
		tx.Rollback()
		return false, errMatchTickStale
	}

	var res sql.Result
	var eventType, description string
	if step.Announce {
		beforeHome, beforeAway := kick.HomeScore, kick.AwayScore
		if kick.Outcome == "goal" {
			if kick.Side == "home" {
				beforeHome--
			} else {
				beforeAway--
			}
		}
		description = fmt.Sprintf(loc.ShootoutTaker, kick.Taker.Name, teamName)
		detail, _ := json.Marshal(map[string]interface{}{
			"description": description, "sequence": kick.Sequence, "round": kick.Round,
			"player_id": kick.Taker.ID, "player_name": kick.Taker.Name,
			"gk_id": kick.Keeper.ID, "gk_name": kick.Keeper.Name,
			"sudden_death": kick.SuddenDeath, "home_penalties": beforeHome, "away_penalties": beforeAway,
		})
		eventType = "penalty_shootout_taker"
		res, err = e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, player_id, detail) VALUES (?, 120, ?, ?, ?, ?)", fixtureID, eventType, kick.Side, kick.Taker.ID, string(detail))
	} else {
		eventType = "penalty_shootout_goal"
		description = fmt.Sprintf(loc.ShootoutGoal, kick.Taker.Name, kick.HomeScore, kick.AwayScore)
		resultPlayerID := kick.Taker.ID
		if kick.Outcome == "saved" {
			eventType = "penalty_shootout_saved"
			description = fmt.Sprintf(loc.ShootoutSaved, kick.Keeper.Name, kick.Taker.Name, kick.HomeScore, kick.AwayScore)
			resultPlayerID = kick.Keeper.ID
		} else if kick.Outcome == "missed" {
			eventType = "penalty_shootout_miss"
			description = fmt.Sprintf(loc.ShootoutMiss, kick.Taker.Name, kick.HomeScore, kick.AwayScore)
		}
		detail, _ := json.Marshal(map[string]interface{}{
			"description": description, "sequence": kick.Sequence, "round": kick.Round,
			"player_id": kick.Taker.ID, "player_name": kick.Taker.Name,
			"gk_id": kick.Keeper.ID, "gk_name": kick.Keeper.Name, "outcome": kick.Outcome,
			"home_penalties": kick.HomeScore, "away_penalties": kick.AwayScore,
			"sudden_death": kick.SuddenDeath,
		})
		if _, err = tx.Exec("UPDATE fixture SET home_penalties = ?, away_penalties = ? WHERE id = ?", kick.HomeScore, kick.AwayScore, fixtureID); err == nil {
			res, err = e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, player_id, detail) VALUES (?, 120, ?, ?, ?, ?)", fixtureID, eventType, kick.Side, resultPlayerID, string(detail))
		}
	}
	if err != nil {
		tx.Rollback()
		return false, err
	}
	eventID, err := res.LastInsertId()
	if err != nil {
		tx.Rollback()
		return false, err
	}
	if err = e.commitTimelineTick(tx.Tx, state); err != nil {
		return false, err
	}
	state.HalfTimeTicks = progress + 1
	state.TickSequence++
	penaltyHome, penaltyAway := kick.HomeScore, kick.AwayScore
	if step.Announce && kick.Outcome == "goal" {
		if kick.Side == "home" {
			penaltyHome--
		} else {
			penaltyAway--
		}
	}
	e.broadcastEvent(fixtureID, eventID, 120, eventType, kick.Side, description, state.HomeScore, state.AwayScore, "", streamPayload{
		"home_penalties": penaltyHome, "away_penalties": penaltyAway,
	})
	return false, nil
}

// snapshotFormationForFixture copies a live formation (row + slots) into an
// immutable per-fixture snapshot and returns the copy's id. SIP-0215.
//
// match_state points at the copy, so a later autoAssign() on the source formation
// (e.g. the daily CPU formation refresh) can no longer rewrite the XI of a match
// that is already being played. Idempotent: an existing snapshot for the same
// fixture+team is reused instead of duplicated.
func (e *MatchEngine) snapshotFormationForFixture(fixtureID int, sourceFormID *int) (*int, error) {
	if sourceFormID == nil {
		return nil, nil
	}

	var teamID int
	if err := e.DB.Get(&teamID, "SELECT team_id FROM formation WHERE id = ?", *sourceFormID); err != nil {
		return nil, err
	}

	var existing *int
	err := e.DB.Get(&existing,
		"SELECT id FROM formation WHERE snapshot_fixture_id = ? AND team_id = ? AND COALESCE(is_snapshot,0) = 1 ORDER BY id DESC LIMIT 1",
		fixtureID, teamID)
	if err != nil && err != sql.ErrNoRows {
		return nil, err
	}
	if existing != nil {
		return existing, nil
	}

	tx, err := e.DB.Beginx()
	if err != nil {
		return nil, err
	}
	now := time.Now().Unix()
	res, err := tx.Exec(`
		INSERT INTO formation
			(team_id, name, is_active, is_youth, is_snapshot, snapshot_fixture_id, tactic, marking,
			 offside_trap, effort_level, trained_tactic, effort, captain_player_id, penalty_player_id,
			 freekick_player_id, corner_player_id, created_at, updated_at)
		SELECT team_id, name, 0, is_youth, 1, ?, tactic, marking,
		       offside_trap, effort_level, trained_tactic, effort, captain_player_id, penalty_player_id,
		       freekick_player_id, corner_player_id, ?, ?
		FROM formation WHERE id = ?
	`, fixtureID, now, now, *sourceFormID)
	if err != nil {
		tx.Rollback()
		return nil, err
	}
	newID64, err := res.LastInsertId()
	if err != nil {
		tx.Rollback()
		return nil, err
	}
	newID := int(newID64)
	if _, err = tx.Exec(
		`INSERT INTO formation_slot (formation_id, zone, player_id)
		 SELECT ?, fs.zone, fs.player_id
		 FROM formation_slot fs
		 JOIN player p ON p.id = fs.player_id
		 WHERE fs.formation_id = ?
		   AND COALESCE(p.injury_weeks, 0) = 0
		   AND COALESCE(p.suspended_matches, 0) = 0`,
		newID, *sourceFormID,
	); err != nil {
		tx.Rollback()
		return nil, err
	}
	// #151: leaving out an injured or suspended keeper must not leave the side without one
	if err = ensureKeeperTx(tx, fixtureID, newID, teamID); err != nil {
		tx.Rollback()
		return nil, err
	}
	if err = tx.Commit(); err != nil {
		return nil, err
	}
	return &newID, nil
}

func (e *MatchEngine) persistKickoffStrengthProfiles(fixtureID int, state models.MatchState) error {
	if state.HomeStrengthProfile != nil && state.AwayStrengthProfile != nil {
		return nil
	}

	home, err := e.strengthProfileV2ForSide(fixtureID, "home", 0, true)
	if err != nil {
		return fmt.Errorf("home: %w", err)
	}
	away, err := e.strengthProfileV2ForSide(fixtureID, "away", 0, true)
	if err != nil {
		return fmt.Errorf("away: %w", err)
	}
	return e.writeKickoffStrengthProfiles(fixtureID, home, away)
}

func (e *MatchEngine) writeKickoffStrengthProfiles(fixtureID int, home, away strengthProfileV2) error {
	homeJSON, err := json.Marshal(home)
	if err != nil {
		return fmt.Errorf("marshal home: %w", err)
	}
	awayJSON, err := json.Marshal(away)
	if err != nil {
		return fmt.Errorf("marshal away: %w", err)
	}

	_, err = e.DB.Exec(`
		UPDATE match_state
		SET home_strength_profile = COALESCE(home_strength_profile, ?),
		    away_strength_profile = COALESCE(away_strength_profile, ?)
		WHERE fixture_id = ?
	`, string(homeJSON), string(awayJSON), fixtureID)
	return err
}

func (e *MatchEngine) currentActiveFormationIDs(fixtureID int) (*int, *int, error) {
	var homeFormID, awayFormID *int
	cond := e.formationSelectionCondition(fixtureID)
	if err := e.DB.Get(
		&homeFormID,
		"SELECT f.id FROM formation f JOIN fixture fix ON fix.home_team_id = f.team_id WHERE fix.id = ? AND "+cond+" ORDER BY f.updated_at DESC, f.id DESC LIMIT 1",
		fixtureID,
	); err != nil && err != sql.ErrNoRows {
		return nil, nil, err
	}
	if err := e.DB.Get(
		&awayFormID,
		"SELECT f.id FROM formation f JOIN fixture fix ON fix.away_team_id = f.team_id WHERE fix.id = ? AND "+cond+" ORDER BY f.updated_at DESC, f.id DESC LIMIT 1",
		fixtureID,
	); err != nil && err != sql.ErrNoRows {
		return nil, nil, err
	}
	return homeFormID, awayFormID, nil
}

// commitSetPieceSetup inserts the narrative-only "players get into position" tick
// between a corner/freekick/penalty award and its resolution (SIP-0297). Taker,
// corner target and goalkeeper are fixed here and carried in the event detail so
// the following resolution tick narrates the same players, instead of re-rolling
// them against the engine's non-deterministic per-fixture RNG.
func (e *MatchEngine) commitSetPieceSetup(fixtureID int, state *models.MatchState, awardKind, side string, awardPlayerID sql.NullInt64, awardDetail string) (bool, error) {
	committedState := state
	next := *state
	state = &next

	loc := getLocale(e.fixtureLang(fixtureID))
	opp := oppositeSide(side)
	takerID := 0
	taker := ""
	unavailableTaker := false
	if awardPlayerID.Valid && awardPlayerID.Int64 > 0 {
		// Commands after planning may have replaced the nominated taker.
		unavailableTaker = true
		for _, player := range e.activeLineupPlayers(fixtureID, side, "") {
			if player.ID == int(awardPlayerID.Int64) {
				takerID, taker = player.ID, player.Name
				unavailableTaker = false
				break
			}
		}
	}
	if taker == "" && !unavailableTaker && strings.TrimSpace(awardDetail) != "" {
		var awarded map[string]interface{}
		if json.Unmarshal([]byte(awardDetail), &awarded) == nil {
			if name, ok := awarded["taker_name"].(string); ok {
				taker = strings.TrimSpace(name)
			} else if name, ok := awarded["attacker_name"].(string); ok {
				taker = strings.TrimSpace(name)
			}
		}
	}
	if taker == "" {
		takerID, taker = e.randomPlayerIDName(fixtureID, side, "FW")
	}
	if taker == "" {
		taker = e.randomPlayerName(fixtureID, side, "FW")
	}
	actorID, actor := takerID, taker
	if awardKind == "corner" {
		actorID, actor = e.weightedScorerIDName(fixtureID, side, takerID)
		if actor == "" {
			actorID, actor = takerID, taker
		}
	}
	gkID, gk := e.randomPlayerIDName(fixtureID, opp, "GK")
	if gk == "" {
		gk = e.randomPlayerName(fixtureID, opp, "GK")
	}

	var description string
	switch awardKind {
	case "penalty_awarded":
		description = fmt.Sprintf(loc.PenaltySetup, gk, taker)
	case "corner":
		description = fmt.Sprintf(loc.CornerSetup, actor)
	default: // freekick
		description = fmt.Sprintf(loc.FreekickSetup, gk, taker)
	}

	detail := fmt.Sprintf(`{"description":%q,"setpiece_kind":%q,"taker_id":%d,"taker_name":%q,"actor_id":%d,"actor_name":%q,"gk_id":%d,"gk_name":%q}`,
		description, awardKind, takerID, taker, actorID, actor, gkID, gk)

	var playerID *int
	if takerID > 0 {
		playerID = &takerID
	}
	eventID, txErr := e.commitOrdinaryTick(state, "setpiece_setup", side, playerID, detail)
	if txErr != nil {
		return true, txErr
	}
	state.TickSequence++
	*committedState = *state
	e.broadcastEvent(fixtureID, eventID, state.CurrentMinute, "setpiece_setup", side, description, state.HomeScore, state.AwayScore, "")

	// SIP-0306 Phase 4 (parts 2 and 2-bis): stage the dead ball for this tick -- wall (freekick),
	// box scrum (corner), or just the taker over the spot (penalty) -- all three kinds SIP-0297
	// already fixes a taker for. Anchored player is actorID, not takerID: for a corner the two
	// already differ on purpose (weightedScorerIDName above picks who actually meets the ball,
	// while takerID is who originally won it), and the setup chronicle itself narrates the actor
	// as the one about to strike (loc.CornerSetup) -- anchoring the taker instead, as a 2026-12-19
	// oversight did, showed the wrong player standing over the ball (fixed 2026-12-20).
	if awardKind == "freekick" || awardKind == "penalty_awarded" || awardKind == "corner" {
		frame := e.setPieceFrame(fixtureID, state.CurrentMinute, side, awardKind, actorID, state.HomeFormationID, state.AwayFormationID)
		e.updateSpatialTarget(fixtureID, frame)
		e.broadcast(fixtureID, streamPayload{
			"type":          "state",
			"minute":        state.CurrentMinute,
			"home_score":    state.HomeScore,
			"away_score":    state.AwayScore,
			"attack_side":   side,
			"ball_position": frame.BallX * 100,
			"attack_lane":   "c",
			"positions":     frame,
		})
	}
	return true, nil
}

func (e *MatchEngine) resolvePendingSetPiece(fixtureID int, state *models.MatchState) (bool, error) {
	var last struct {
		ID       int           `db:"id"`
		Minute   int           `db:"minute"`
		Type     string        `db:"type"`
		TeamSide string        `db:"team_side"`
		PlayerID sql.NullInt64 `db:"player_id"`
		Detail   string        `db:"detail"`
	}
	err := e.DB.Get(&last, "SELECT id, minute, type, team_side, player_id, detail FROM match_event WHERE fixture_id = ? ORDER BY id DESC LIMIT 1", fixtureID)
	if err != nil {
		if state.ClockVersion > 0 && err != sql.ErrNoRows {
			return false, err
		}
		return false, nil
	}
	if last.Type == "corner" || last.Type == "freekick" || last.Type == "penalty_awarded" {
		return e.commitSetPieceSetup(fixtureID, state, last.Type, last.TeamSide, last.PlayerID, last.Detail)
	}
	if last.Type != "setpiece_setup" {
		return false, nil
	}
	var setup struct {
		SetpieceKind string `json:"setpiece_kind"`
		TakerID      int    `json:"taker_id"`
		TakerName    string `json:"taker_name"`
		ActorID      int    `json:"actor_id"`
		ActorName    string `json:"actor_name"`
		GkID         int    `json:"gk_id"`
		GkName       string `json:"gk_name"`
	}
	if jsonErr := json.Unmarshal([]byte(last.Detail), &setup); jsonErr != nil || setup.SetpieceKind == "" {
		return false, nil
	}
	committedState := state
	next := *state
	state = &next

	loc := getLocale(e.fixtureLang(fixtureID))
	side := last.TeamSide
	opp := oppositeSide(side)
	takerID, taker := setup.TakerID, setup.TakerName
	if takerID > 0 {
		// Commands submitted during the setup tick may have replaced the taker.
		stillAvailable := false
		for _, player := range e.activeLineupPlayers(fixtureID, side, "") {
			if player.ID == takerID {
				stillAvailable = true
				break
			}
		}
		if !stillAvailable {
			takerID, taker = 0, ""
		}
	}
	if taker == "" {
		takerID, taker = e.randomPlayerIDName(fixtureID, side, "FW")
	}
	if taker == "" {
		taker = e.randomPlayerName(fixtureID, side, "FW")
	}
	actorID, actor := setup.ActorID, setup.ActorName
	if actor == "" {
		actorID, actor = takerID, taker
	}
	gkID, gk := setup.GkID, setup.GkName
	if gk == "" {
		gkID, gk = e.randomPlayerIDName(fixtureID, opp, "GK")
	}
	if gk == "" {
		gk = e.randomPlayerName(fixtureID, opp, "GK")
	}

	eventType := "attack_attempt"
	eventSide := side
	eventPlayerID := actorID
	description := ""
	detailExtra := ""
	roll := fixtureRand(fixtureID).Float64()
	creditCode := ""
	creditSide := ""
	creditHolder := talentHolder{}

	switch setup.SetpieceKind {
	case "penalty_awarded":
		// SIP-0208: taker freddezza/calci_piazzati raise the goal chance; GK riflessi
		// raises the save chance. Talent is credited in the chronicle when decisive.
		gkReflex := e.playerTalentLevel(gkID, "riflessi")
		takerComposure := e.playerTalentLevel(takerID, "freddezza")
		takerSetPiece := e.playerTalentLevel(takerID, "calci_piazzati")
		goalThr, saveThr := penaltyTalentThresholds(gkReflex, takerComposure, takerSetPiece)
		goalWithoutComposure, _ := penaltyTalentThresholds(gkReflex, 0, takerSetPiece)
		goalWithoutSetPiece, _ := penaltyTalentThresholds(gkReflex, takerComposure, 0)
		goalWithoutReflex, saveWithoutReflex := penaltyTalentThresholds(0, takerComposure, takerSetPiece)
		switch {
		case roll < goalThr:
			eventType = "goal"
			if side == "home" {
				state.HomeScore++
			} else {
				state.AwayScore++
			}
			if takerComposure > 0 && roll >= goalWithoutComposure {
				creditCode, creditSide = "freddezza", side
				creditHolder = talentHolder{PlayerID: takerID, Name: taker, Level: takerComposure}
				description = fmt.Sprintf(loc.PenaltyScoredComposure, actor, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away"))
			} else if takerSetPiece > 0 && roll >= goalWithoutSetPiece {
				creditCode, creditSide = "calci_piazzati", side
				creditHolder = talentHolder{PlayerID: takerID, Name: taker, Level: takerSetPiece}
				description = fmt.Sprintf(loc.PenaltyScored, actor, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away"))
			} else {
				description = fmt.Sprintf(loc.PenaltyScored, actor, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away"))
			}
			detailExtra = `,"origin":"penalty","is_penalty":true`
		case roll < saveThr:
			eventType = "gk_save"
			eventSide = side
			eventPlayerID = gkID
			if gkReflex > 0 && (roll < goalWithoutReflex || roll >= saveWithoutReflex) {
				creditCode, creditSide = "riflessi", opp
				creditHolder = talentHolder{PlayerID: gkID, Name: gk, Level: gkReflex}
				description = fmt.Sprintf(loc.PenaltySavedReflex, gk, taker)
			} else {
				description = fmt.Sprintf(loc.PenaltySaved, gk, taker)
			}
			detailExtra = `,"origin":"penalty","is_penalty":true`
		default:
			eventType = "penalty_miss"
			description = fmt.Sprintf(loc.PenaltyMissed, taker)
			detailExtra = `,"origin":"penalty","is_penalty":true`
		}
	case "freekick":
		gkReflex := e.playerTalentLevel(gkID, "riflessi")
		takerComposure := e.playerTalentLevel(takerID, "freddezza")
		takerSetPiece := e.playerTalentLevel(takerID, "calci_piazzati")
		goalThr, saveThr := freeKickTalentThresholds(gkReflex, takerComposure, takerSetPiece)
		goalWithoutComposure, _ := freeKickTalentThresholds(gkReflex, 0, takerSetPiece)
		goalWithoutSetPiece, _ := freeKickTalentThresholds(gkReflex, takerComposure, 0)
		goalWithoutReflex, saveWithoutReflex := freeKickTalentThresholds(0, takerComposure, takerSetPiece)
		switch {
		case roll < goalThr:
			eventType = "goal"
			if side == "home" {
				state.HomeScore++
			} else {
				state.AwayScore++
			}
			description = fmt.Sprintf(loc.FreekickScored, actor, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away"))
			detailExtra = `,"origin":"freekick"`
			if takerSetPiece > 0 && roll >= goalWithoutSetPiece {
				creditCode, creditHolder = "calci_piazzati", talentHolder{PlayerID: takerID, Name: taker, Level: takerSetPiece}
				creditSide = side
			} else if takerComposure > 0 && roll >= goalWithoutComposure {
				creditCode, creditHolder = "freddezza", talentHolder{PlayerID: takerID, Name: taker, Level: takerComposure}
				creditSide = side
			}
		case roll < saveThr:
			eventType = "gk_save"
			eventPlayerID = gkID
			description = fmt.Sprintf(loc.FreekickSaved, gk, taker)
			detailExtra = `,"origin":"freekick"`
			if gkReflex > 0 && (roll < goalWithoutReflex || roll >= saveWithoutReflex) {
				creditCode, creditSide = "riflessi", opp
				creditHolder = talentHolder{PlayerID: gkID, Name: gk, Level: gkReflex}
			}
		case roll < 0.76:
			eventType = "near_miss"
			description = fmt.Sprintf(loc.FreekickMissed, taker)
			detailExtra = `,"origin":"freekick"`
		default:
			description = fmt.Sprintf(loc.FreekickCleared, taker)
			detailExtra = `,"origin":"freekick"`
		}
	case "corner":
		headingHolder := e.teamTalentHolder(fixtureID, side, "colpo_di_testa")
		attHeading := headingHolder.Level
		defHeading := e.teamHeadingTalentLevel(fixtureID, opp)
		takerSetPiece := e.playerTalentLevel(takerID, "calci_piazzati")
		cornerGoalThreshold := cornerTalentGoalThreshold(attHeading, defHeading, takerSetPiece)
		withoutDelivery := cornerTalentGoalThreshold(attHeading, defHeading, 0)
		withoutHeading := cornerTalentGoalThreshold(0, defHeading, takerSetPiece)
		switch {
		case roll < cornerGoalThreshold:
			eventType = "goal"
			if side == "home" {
				state.HomeScore++
			} else {
				state.AwayScore++
			}
			if headingHolder.PlayerID > 0 && roll >= withoutHeading {
				actorID, actor = headingHolder.PlayerID, headingHolder.Name
				eventPlayerID = actorID
				creditCode, creditSide, creditHolder = "colpo_di_testa", side, headingHolder
			} else if takerSetPiece > 0 && roll >= withoutDelivery {
				creditCode, creditSide = "calci_piazzati", side
				creditHolder = talentHolder{PlayerID: takerID, Name: taker, Level: takerSetPiece}
			}
			description = fmt.Sprintf(loc.CornerScored, actor, e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away"))
			detailExtra = `,"origin":"corner"`
		case roll < 0.40:
			eventType = "gk_save"
			eventPlayerID = gkID
			description = fmt.Sprintf(loc.CornerSaved, gk, actor)
			detailExtra = `,"origin":"corner"`
		case roll < 0.72:
			eventType = "near_miss"
			description = fmt.Sprintf(loc.CornerMissed, actor)
			detailExtra = `,"origin":"corner"`
		default:
			description = fmt.Sprintf(loc.CornerCleared, actor)
			detailExtra = `,"origin":"corner"`
		}
	}
	if creditCode != "" {
		detailExtra += fmt.Sprintf(`,"talent":%q,"talent_player_id":%d,"talent_player_name":%q,"talent_level":%d`,
			creditCode, creditHolder.PlayerID, creditHolder.Name, creditHolder.Level)
	}

	var playerID *int
	if eventPlayerID > 0 {
		playerID = &eventPlayerID
	}
	detail := fmt.Sprintf(`{"description":%q,"taker_name":%q,"player_attacker":%q,"player_gk":%q,"home_score":%d,"away_score":%d%s}`, description, taker, actor, gk, state.HomeScore, state.AwayScore, detailExtra)
	if eventType == "goal" {
		detail = fmt.Sprintf(`{"description":%q,"taker_name":%q,"player_attacker":%q,"scorer_name":%q,"player_gk":%q,"home_score":%d,"away_score":%d%s}`, description, taker, actor, actor, gk, state.HomeScore, state.AwayScore, detailExtra)
	}

	eventID, txErr := e.commitOrdinaryTick(state, eventType, eventSide, playerID, detail)
	if txErr != nil {
		return true, txErr
	}
	state.TickSequence++
	*committedState = *state
	e.broadcastEvent(fixtureID, eventID, state.CurrentMinute, eventType, eventSide, description, state.HomeScore, state.AwayScore, "")
	if creditCode != "" && creditHolder.PlayerID > 0 {
		var talentEvent, talentDescription string
		switch creditCode {
		case "calci_piazzati":
			talentEvent = "talent_set_piece"
			talentDescription = fmt.Sprintf(loc.TalentSetPiece[rand.Intn(len(loc.TalentSetPiece))], creditHolder.Name)
		case "colpo_di_testa":
			talentEvent = "talent_heading_goal"
			talentDescription = fmt.Sprintf(loc.TalentHeadingGoal[rand.Intn(len(loc.TalentHeadingGoal))], creditHolder.Name)
		case "freddezza":
			talentEvent = "talent_composure"
			talentDescription = fmt.Sprintf(loc.TalentComposure[rand.Intn(len(loc.TalentComposure))], creditHolder.Name)
		case "riflessi":
			talentEvent = "talent_reflex_save"
			talentDescription = fmt.Sprintf(loc.TalentReflexSave[rand.Intn(len(loc.TalentReflexSave))], creditHolder.Name)
		}
		if talentEvent != "" {
			e.emitTalentEvent(fixtureID, *state, talentEvent, creditSide, creditCode, creditHolder, talentDescription)
		}
	}
	// SIP-0137: include telemetry in set-piece state broadcast
	spHomePct, spAwayPct := possessionPct(*state)
	setPiecePayload := streamPayload{
		"type":                "state",
		"minute":              state.CurrentMinute,
		"home_score":          state.HomeScore,
		"away_score":          state.AwayScore,
		"attack_side":         side,
		"home_possession_pct": spHomePct,
		"away_possession_pct": spAwayPct,
		"home_avg_freshness":  e.avgFreshnessForSide(fixtureID, "home", state.HomeFreshnessSpent),
		"away_avg_freshness":  e.avgFreshnessForSide(fixtureID, "away", state.AwayFreshnessSpent),
	}
	// SIP-0306 Phase 4 (part 2): this is the resolution tick for the same dead ball staged in
	// commitSetPieceSetup above -- keep the pitch showing the same staged scene (wall + taker at
	// the spot) rather than snapping back to whatever ordinary-play frame preceded the award.
	// Anchored player is actorID (see the matching comment in commitSetPieceSetup); for a corner
	// header this is already reassigned above (line ~3001) to whoever actually got on the end of
	// it, not the corner taker.
	// On a goal, the ball also needs to move: freezing it at the pre-kick dead-ball spot while the
	// chronicle says GOAL made the goal read as scored before any shot was ever seen (reported
	// 2026-12-20) -- the ball never had a frame showing it anywhere near the net. Moved to the
	// scored goal's line so the last thing shown before the kickoff restart is the ball having
	// actually gone in.
	if setup.SetpieceKind == "freekick" || setup.SetpieceKind == "penalty_awarded" || setup.SetpieceKind == "corner" {
		frame := e.setPieceFrame(fixtureID, state.CurrentMinute, side, setup.SetpieceKind, actorID, state.HomeFormationID, state.AwayFormationID)
		if eventType == "goal" {
			goalDepth := 0.99
			if side == "away" {
				goalDepth = 0.01
			}
			frame.BallX = goalDepth
			anchorPlayerToBall(&frame, side, actorID)
		}
		e.updateSpatialTarget(fixtureID, frame)
		setPiecePayload["positions"] = frame
		setPiecePayload["ball_position"] = frame.BallX * 100
		setPiecePayload["attack_lane"] = "c"
	}
	e.broadcast(fixtureID, setPiecePayload)
	return true, nil
}

// yellowBanThresholds mirrors Player::YELLOW_BAN_THRESHOLDS (PHP).
var yellowBanThresholds = [...]int{5, 9, 13, 16, 18}

// yellowBanLateStart mirrors Player::YELLOW_BAN_LATE_START (PHP).
const yellowBanLateStart = 18

// disciplineLateBanCap mirrors the GM_DISCIPLINE_LATE_BAN_CAP fallback in Player::yellowCardBanLength (PHP).
func disciplineLateBanCap() int {
	raw := strings.TrimSpace(os.Getenv("GM_DISCIPLINE_LATE_BAN_CAP"))
	if raw == "" || raw == "0" {
		return 5
	}
	parsed, err := strconv.Atoi(raw)
	if err != nil || parsed <= 0 {
		return 5
	}
	return parsed
}

// yellowCardBanLength mirrors Player::yellowCardBanLength (PHP, SIP-0167).
func yellowCardBanLength(yellowCount int) int {
	for _, threshold := range yellowBanThresholds {
		if yellowCount == threshold {
			return 1
		}
	}
	if yellowCount > yellowBanLateStart {
		ban := yellowCount - yellowBanLateStart
		if cap := disciplineLateBanCap(); ban > cap {
			return cap
		}
		return ban
	}
	return 0
}

func (e *MatchEngine) planGoCards(fixtureID, minute int, homeTraits, awayTraits teamTraitProfile) ([]plannedEffect, error) {
	var compType string
	if err := e.DB.Get(&compType, `SELECT c.type FROM fixture f
		JOIN competition c ON c.id = f.competition_id WHERE f.id = ?`, fixtureID); err != nil {
		return nil, err
	}
	if compType == "friendly" || compType == "admin_test" {
		return nil, nil
	}

	teams := map[string]teamTraitProfile{"home": homeTraits, "away": awayTraits}
	var cards []plannedEffect
	for _, side := range []string{"home", "away"} {
		traits := teams[side]
		baseChance := 0.015 * traits.DisciplineScalar
		if baseChance < 0.005 {
			baseChance = 0.005
		}
		if baseChance > 0.04 {
			baseChance = 0.04
		}
		if fixtureRand(fixtureID).Float64() > baseChance {
			continue
		}
		playerID, playerName := e.randomPlayerIDName(fixtureID, side, "")
		if playerID == 0 {
			continue
		}

		// Count yellows this match
		var yellowsThisMatch int
		if err := e.DB.Get(&yellowsThisMatch,
			"SELECT COUNT(*) FROM match_event WHERE fixture_id = ? AND type = 'yellow_card' AND team_side = ? AND player_id = ?",
			fixtureID, side, playerID); err != nil {
			return nil, err
		}

		loc := getLocale(e.fixtureLang(fixtureID))
		var evType, desc string
		if yellowsThisMatch >= 1 {
			// second yellow → red
			evType = "red_card"
			desc = fmt.Sprintf(loc.RedCard, playerName)
		} else {
			evType = "yellow_card"
			desc = fmt.Sprintf(loc.YellowCard, playerName)
		}
		gameState := deriveGameState(0, 0, side, minute)
		if tpl, ok := e.pickTemplate(evType, "", gameState, minute, fixtureID, map[string]string{
			"home_team":       e.teamName(fixtureID, "home"),
			"away_team":       e.teamName(fixtureID, "away"),
			"player_attacker": playerName,
			"minute":          fmt.Sprintf("%d", minute),
		}); ok {
			desc = tpl
		}

		detail, _ := json.Marshal(map[string]string{"description": desc, "player_name": playerName})
		cards = append(cards, plannedEffect{Side: side, Kind: evType, PlayerID: playerID, Detail: string(detail)})
	}
	return cards, nil
}

func (e *MatchEngine) planGoInjuries(fixtureID, minute int, homeTraits, awayTraits teamTraitProfile, homeEffort, awayEffort int, cards []plannedEffect) ([]plannedEffect, error) {
	rng := fixtureRand(fixtureID)
	effortLevels := map[string]int{"home": homeEffort, "away": awayEffort}
	teams := map[string]teamTraitProfile{"home": homeTraits, "away": awayTraits}
	var injuries []plannedEffect
	for _, side := range []string{"home", "away"} {
		traits := teams[side]
		baseChance := 0.0005 * traits.InjuryScalar * effortInjuryMod(effortLevels[side])
		if baseChance < 0.0001 {
			baseChance = 0.0001
		}
		if baseChance > 0.0015 {
			baseChance = 0.0015
		}
		// A red planned earlier in this same tick has not reached the DB yet.
		excludedID := 0
		for _, card := range cards {
			if card.Side == side && card.Kind == "red_card" {
				excludedID = card.PlayerID
			}
		}
		playerID, playerName := pickLineupPlayerExcluding(rng, e.activeLineupPlayers(fixtureID, side, ""), excludedID)
		if playerID == 0 {
			continue
		}
		var vit playerVitals
		if err := e.DB.Get(&vit, "SELECT freshness, `condition`, form FROM player WHERE id = ?", playerID); err != nil {
			return nil, err
		}
		fatigueScalar := 1.0
		if vit.Freshness > 0 {
			switch {
			case vit.Freshness < 40:
				fatigueScalar *= 1.8
			case vit.Freshness < 60:
				fatigueScalar *= 1.3
			case vit.Freshness > 85:
				fatigueScalar *= 0.8
			}
		}
		if vit.Condition > 0 {
			switch {
			case vit.Condition < 50:
				fatigueScalar *= 1.6
			case vit.Condition < 65:
				fatigueScalar *= 1.2
			case vit.Condition > 85:
				fatigueScalar *= 0.85
			}
		}
		if vit.Form > 0 {
			switch {
			case vit.Form < 50:
				fatigueScalar *= 1.15
			case vit.Form > 80:
				fatigueScalar *= 0.9
			}
		}
		chance := baseChance * fatigueScalar
		if rng.Float64() > chance {
			continue
		}
		weeks := rng.Intn(4) + 1 // 1-4 weeks
		if traits.InjuryScalar <= 0.85 && weeks > 1 {
			weeks--
		}
		if traits.InjuryScalar >= 1.20 && weeks < 4 {
			weeks++
		}
		if vit.Condition > 0 {
			switch {
			case vit.Condition < 40 && weeks < 4:
				weeks++
			case vit.Condition > 85 && weeks > 1:
				weeks--
			}
		}
		if vit.Freshness > 85 && weeks > 1 {
			weeks--
		}
		if weeks < 1 {
			weeks = 1
		}
		if weeks > 4 {
			weeks = 4
		}
		loc := getLocale(e.fixtureLang(fixtureID))
		injType := loc.InjurySeverity[min(weeks/2, 2)]
		desc := fmt.Sprintf(loc.InjuryEvent, playerName, injType, weeks)
		gameState := deriveGameState(0, 0, side, minute)
		if tpl, ok := e.pickTemplate("injury", "", gameState, minute, fixtureID, map[string]string{
			"home_team":       e.teamName(fixtureID, "home"),
			"away_team":       e.teamName(fixtureID, "away"),
			"player_attacker": playerName,
			"injury_type":     injType,
			"minute":          fmt.Sprintf("%d", minute),
		}); ok {
			desc = tpl
		}
		detail, _ := json.Marshal(map[string]interface{}{
			"description": desc, "player_name": playerName, "injury_type": injType, "injury_weeks": weeks,
		})
		injuries = append(injuries, plannedEffect{Side: side, Kind: "injury", PlayerID: playerID, Detail: string(detail), Weeks: weeks, InjuryType: injType})
	}
	return injuries, nil
}

func (e *MatchEngine) persistPlayerInjury(playerID, weeks int, injuryType string) (bool, error) {
	result, err := e.DB.Exec(
		"UPDATE player SET injury_weeks = ?, injury_type = ?, `condition` = 0 WHERE id = ? AND COALESCE(injury_weeks, 0) = 0",
		weeks,
		injuryType,
		playerID,
	)
	if err != nil {
		return false, err
	}

	affected, err := result.RowsAffected()
	if err != nil {
		return false, err
	}
	return affected == 1, nil
}

func (e *MatchEngine) clearUnavailablePlayerAssignments(fixtureID int, side string, playerID int) {
	_, _ = e.DB.Exec("DELETE FROM man_marking WHERE marker_id = ? OR marked_id = ?", playerID, playerID)

	teamID, err := e.teamID(fixtureID, side)
	if err != nil || teamID <= 0 {
		return
	}
	_, _ = e.DB.Exec(`
		DELETE fs
		FROM formation_slot fs
		JOIN formation f ON f.id = fs.formation_id
		WHERE fs.player_id = ?
		  AND f.team_id = ?
		  AND COALESCE(f.is_active, 0) = 1
		  AND COALESCE(f.is_snapshot, 0) = 0
	`, playerID, teamID)
}

func min(a, b int) int {
	if a < b {
		return a
	}
	return b
}

// possessionPct returns (homePct, awayPct) from possession tick counters.
// Falls back to 50/50 when no ticks recorded yet.
func possessionPct(state models.MatchState) (int, int) {
	total := state.HomePossessionTicks + state.AwayPossessionTicks
	if total == 0 {
		return 50, 50
	}
	home := int(math.Round(float64(state.HomePossessionTicks) / float64(total) * 100))
	return home, 100 - home
}

// applyPossessionTick increments possession ticks for the attacking side.
// Extra tick bonus applies only when the team's trained_tactic is possesso or palla_bassa.
func applyPossessionTick(rng *rand.Rand, state *models.MatchState, attackSide string, homeTactics, awayTactics teamTactics) {
	if attackSide == "home" {
		state.HomePossessionTicks++
		if homeTactics.TrainedTactic == "possesso" || homeTactics.TrainedTactic == "palla_bassa" {
			bonus := clampFloat(homeTactics.TrainedLevel/100.0*0.30, 0, 0.3)
			if rng.Float64() < bonus {
				state.HomePossessionTicks++
			}
		}
	} else {
		state.AwayPossessionTicks++
		if awayTactics.TrainedTactic == "possesso" || awayTactics.TrainedTactic == "palla_bassa" {
			bonus := clampFloat(awayTactics.TrainedLevel/100.0*0.30, 0, 0.3)
			if rng.Float64() < bonus {
				state.AwayPossessionTicks++
			}
		}
	}
}

// halfTimeFreshnessRecoveryHundredths returns how many hundredths of a freshness point
// are recovered at half-time, based on the fitness coach's efficiency (0–100).
// Base 300 (= 3 pts) + up to 300 extra from coach (= 6 pts max).
func (e *MatchEngine) halfTimeFreshnessRecoveryHundredths(teamID int) int {
	var eff int
	_ = e.DB.Get(&eff,
		"SELECT COALESCE(MAX(efficiency), 0) FROM staff WHERE team_id = ? AND role = 'fitness_coach'",
		teamID)
	if eff < 0 {
		eff = 0
	}
	if eff > 100 {
		eff = 100
	}
	return 300 + eff*3 // 300–600 hundredths (3–6 pts)
}

// freshnessTickCostHundredths returns the freshness drain per tick in hundredths of a point.
// Target total over 90 ticks: effort0→11pts, effort25→20pts, effort50→32pts, effort75→43pts, effort100→56pts.
func freshnessTickCostHundredths(effort int) int {
	switch effort {
	case 0:
		return 12 // ≈10.8 pts/90min
	case 25:
		return 22 // ≈19.8 pts/90min
	case 75:
		return 48 // ≈43.2 pts/90min
	case 100:
		return 62 // ≈55.8 pts/90min
	default:
		return 36 // effort50 ≈32.4 pts/90min
	}
}

const (
	freshnessAgeYoungMaxDefault    = 21
	freshnessAgePrimeMaxDefault    = 28
	freshnessAgeVeteranMaxDefault  = 32
	freshnessAgeYoungMultDefault   = 0.90
	freshnessAgePrimeMultDefault   = 1.00
	freshnessAgeVeteranMultDefault = 1.07
	freshnessAgeOlderMultDefault   = 1.15
)

type freshnessAgeBands struct {
	youngMax    int
	primeMax    int
	veteranMax  int
	youngMult   float64
	primeMult   float64
	veteranMult float64
	olderMult   float64
}

// matchFreshnessAgeMultiplier mirrors PlayerAttributeHelper::matchFreshnessAgeMultiplier.
// Young players spend less freshness during a match; older players spend more.
func matchFreshnessAgeMultiplier(age int) float64 {
	age = clampInt(age, 15, 99)
	config := freshnessAgeBandsFromEnv()

	switch {
	case age <= config.youngMax:
		return config.youngMult
	case age <= config.primeMax:
		return config.primeMult
	case age <= config.veteranMax:
		return config.veteranMult
	default:
		return config.olderMult
	}
}

func freshnessAgeBandsFromEnv() freshnessAgeBands {
	config := freshnessAgeBands{
		youngMax:    freshnessAgeIntEnv("GM_FRESHNESS_AGE_YOUNG_MAX", freshnessAgeYoungMaxDefault),
		primeMax:    freshnessAgeIntEnv("GM_FRESHNESS_AGE_PRIME_MAX", freshnessAgePrimeMaxDefault),
		veteranMax:  freshnessAgeIntEnv("GM_FRESHNESS_AGE_VETERAN_MAX", freshnessAgeVeteranMaxDefault),
		youngMult:   freshnessAgeFloatEnv("GM_FRESHNESS_AGE_YOUNG_MULT", freshnessAgeYoungMultDefault, 0.50, 0.99),
		primeMult:   freshnessAgeFloatEnv("GM_FRESHNESS_AGE_PRIME_MULT", freshnessAgePrimeMultDefault, 0.75, 1.25),
		veteranMult: freshnessAgeFloatEnv("GM_FRESHNESS_AGE_VETERAN_MULT", freshnessAgeVeteranMultDefault, 0.75, 1.50),
		olderMult:   freshnessAgeFloatEnv("GM_FRESHNESS_AGE_OLDER_MULT", freshnessAgeOlderMultDefault, 1.01, 1.50),
	}

	if !(config.youngMax < config.primeMax && config.primeMax < config.veteranMax) {
		config.youngMax = freshnessAgeYoungMaxDefault
		config.primeMax = freshnessAgePrimeMaxDefault
		config.veteranMax = freshnessAgeVeteranMaxDefault
	}
	if !(config.youngMult < config.primeMult && config.primeMult <= config.veteranMult && config.veteranMult < config.olderMult) {
		config.youngMult = freshnessAgeYoungMultDefault
		config.primeMult = freshnessAgePrimeMultDefault
		config.veteranMult = freshnessAgeVeteranMultDefault
		config.olderMult = freshnessAgeOlderMultDefault
	}

	return config
}

func freshnessAgeIntEnv(key string, defaultVal int) int {
	raw := strings.TrimSpace(os.Getenv(key))
	value, err := strconv.Atoi(raw)
	if err != nil || value < 15 || value > 60 {
		return defaultVal
	}
	return value
}

func freshnessAgeFloatEnv(key string, defaultVal, min, max float64) float64 {
	value := envFloat(key, defaultVal)
	if value < min || value > max {
		return defaultVal
	}
	return value
}

// applyFreshnessTick accumulates freshness cost per tick for both sides.
func applyFreshnessTick(state *models.MatchState, homeEffort, awayEffort int) {
	state.HomeFreshnessSpent += freshnessTickCostHundredths(homeEffort)
	state.AwayFreshnessSpent += freshnessTickCostHundredths(awayEffort)
}

func clampFloat(v, min, max float64) float64 {
	if v < min {
		return min
	}
	if v > max {
		return max
	}
	return v
}

func (e *MatchEngine) processMatchCommands(fixtureID, minute int) {
	e.processMatchCommandsAtomic(fixtureID, minute)
}

func (e *MatchEngine) headCoachName(teamID int, lang string) string {
	return coachOrFallback(e.headCoachLookup(teamID), lang)
}

// headCoachLookup returns the team's head coach name, or "" when the team has none (#158:
// callers that write a sentence around the name need to know it is missing).
func (e *MatchEngine) headCoachLookup(teamID int) string {
	var name string
	_ = e.DB.Get(&name, `
		SELECT name
		FROM staff
		WHERE team_id = ? AND role = 'head_coach'
		ORDER BY efficiency DESC, id ASC
		LIMIT 1`, teamID)
	return strings.TrimSpace(name)
}

func coachOrFallback(name, lang string) string {
	if name != "" {
		return name
	}
	if lang == "en-US" {
		return "The coach"
	}
	return "L'allenatore"
}

// maybeCpuAdjustEffort: CPU teams may dynamically adjust effort in the last 20 minutes (SIP-0083).
func (e *MatchEngine) maybeCpuAdjustEffort(fixtureID int, state *models.MatchState) {
	if state.CurrentMinute < 70 || state.Phase != "SECOND_HALF" {
		return
	}
	// Only trigger occasionally (~5% of eligible ticks)
	if fixtureRand(fixtureID).Float64() > 0.05 {
		return
	}

	for _, side := range []string{"home", "away"} {
		teamID, err := e.teamID(fixtureID, side)
		if err != nil || teamID == 0 {
			continue
		}
		// Only CPU teams (user_id IS NULL)
		var isCPU int
		_ = e.DB.Get(&isCPU, "SELECT is_cpu FROM team WHERE id = ?", teamID)
		if isCPU == 0 {
			continue
		}

		scoreDiff := state.HomeScore - state.AwayScore
		if side == "away" {
			scoreDiff = -scoreDiff
		}
		currentEffortField := "home_effort_level"
		if side == "away" {
			currentEffortField = "away_effort_level"
		}
		currentEffort := state.HomeEffortLevel
		if side == "away" {
			currentEffort = state.AwayEffortLevel
		}

		newEffort := currentEffort
		switch {
		case scoreDiff < 0: // losing → push harder
			if currentEffort < 100 {
				newEffort = currentEffort + 25
				if newEffort > 100 {
					newEffort = 100
				}
			}
		case scoreDiff > 0 && state.CurrentMinute >= 80: // winning late → preserve energy
			if currentEffort > 25 {
				newEffort = currentEffort - 25
			}
		}

		if newEffort == currentEffort {
			continue
		}

		loc := getLocale(e.fixtureLang(fixtureID))
		teamName := e.teamName(fixtureID, side)
		desc := fmt.Sprintf(loc.EffortUp, teamName)
		if newEffort < currentEffort {
			desc = fmt.Sprintf(loc.EffortDown, teamName)
		}
		det := fmt.Sprintf(`{"description":%q,"effort_level":%d}`, desc, newEffort)
		_, err = e.commitAuxiliaryEventWithMutation(func(tx *sqlx.Tx) error {
			result, err := tx.Exec(fmt.Sprintf("UPDATE match_state SET %s = ? WHERE fixture_id = ?", currentEffortField), newEffort, fixtureID)
			if err != nil {
				return err
			}
			return secondaryRows(result, 0, 1)
		}, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, 'effort_change', ?, ?)",
			fixtureID, state.CurrentMinute, side, det)
		if err != nil {
			continue
		}
		if side == "home" {
			state.HomeEffortLevel = newEffort
		} else {
			state.AwayEffortLevel = newEffort
		}
	}
}

// randomPlayerIDName picks a random player (id + name) from the team.
func (e *MatchEngine) randomPlayerIDName(fixtureID int, side, posGroup string) (int, string) {
	rng := fixtureRand(fixtureID)
	if lineup := e.activeLineupPlayers(fixtureID, side, posGroup); len(lineup) > 0 {
		p := lineup[rng.Intn(len(lineup))]
		return p.ID, p.Name
	}

	if posGroup != "GK" {
		if lineup := e.activeLineupPlayers(fixtureID, side, ""); len(lineup) > 0 {
			p := lineup[rng.Intn(len(lineup))]
			return p.ID, p.Name
		}
	}

	return 0, ""
}

// scorerRoleFromRoll spreads open-play goals across the active outfield XI.
// Forwards remain most likely, while midfielders and defenders can finish moves.
func scorerRoleFromRoll(roll int) string {
	switch {
	case roll < 60:
		return "FW"
	case roll < 90:
		return "MF"
	default:
		return "DF"
	}
}

func pickLineupPlayerExcluding(rng *rand.Rand, players []lineupPlayer, excludeID int) (int, string) {
	available := make([]lineupPlayer, 0, len(players))
	for _, player := range players {
		if player.ID > 0 && player.ID != excludeID {
			available = append(available, player)
		}
	}
	if len(available) == 0 {
		return 0, ""
	}
	player := available[rng.Intn(len(available))]
	return player.ID, player.Name
}

func (e *MatchEngine) weightedScorerIDName(fixtureID int, side string, excludeID int) (int, string) {
	rng := fixtureRand(fixtureID)
	role := scorerRoleFromRoll(rng.Intn(100))
	if id, name := pickLineupPlayerExcluding(rng, e.activeLineupPlayers(fixtureID, side, role), excludeID); id > 0 {
		return id, name
	}
	return pickLineupPlayerExcluding(rng, e.activeLineupPlayers(fixtureID, side, ""), excludeID)
}

type lineupPlayer struct {
	ID             int    `db:"id"`
	Name           string `db:"name"`
	Position       string `db:"position"`
	GeneralSkill   int    `db:"general_skill"`
	Zone           int    `db:"zone"`
	SkillPO        int    `db:"skill_po"`
	SkillTC        int    `db:"skill_tc"`
	SkillTR        int    `db:"skill_tr"`
	SkillCP        int    `db:"skill_cp"`
	Experience     int    `db:"experience"`
	Composure      int    `db:"composure"`
	SetPieceTalent int    `db:"set_piece_talent"`
	Reflexes       int    `db:"reflexes"`
}

// activeLineupPlayers returns current on-pitch players from match_state formations.
// It avoids picking bench/reserve names in commentary.
func (e *MatchEngine) activeLineupPlayers(fixtureID int, side, posGroup string) []lineupPlayer {
	formationCol := "ms.home_formation_id"
	if side == "away" {
		formationCol = "ms.away_formation_id"
	}

	where := "AND p.position != 'GK'"
	args := []interface{}{fixtureID}
	switch posGroup {
	case "GK":
		where = "AND p.position = 'GK'"
	case "FW":
		where = "AND p.position IN ('FW', 'WG')"
	case "", "MF", "DF":
		if posGroup != "" {
			where = "AND p.position = ?"
			args = append(args, posGroup)
		}
	default:
		// Unknown group: keep default outfield filter.
	}

	q := fmt.Sprintf(`
		SELECT p.id, p.name, p.position, p.general_skill, fs.zone,
		       p.skill_po, p.skill_tc, p.skill_tr, p.skill_cp, p.experience,
		       COALESCE((SELECT MAX(pt.level) FROM player_talent pt WHERE pt.player_id = p.id AND pt.code = 'freddezza'), 0) AS composure,
		       COALESCE((SELECT MAX(pt.level) FROM player_talent pt WHERE pt.player_id = p.id AND pt.code = 'calci_piazzati'), 0) AS set_piece_talent,
		       COALESCE((SELECT MAX(pt.level) FROM player_talent pt WHERE pt.player_id = p.id AND pt.code = 'riflessi'), 0) AS reflexes
		FROM match_state ms
		JOIN formation_slot fs ON fs.formation_id = %s
		JOIN player p ON p.id = fs.player_id
		WHERE ms.fixture_id = ?
		  AND `+OnPitchSQL("fs.zone")+`
		  AND fs.player_id IS NOT NULL
		  AND NOT EXISTS (
		      SELECT 1 FROM match_event me
		      WHERE me.fixture_id = ms.fixture_id
		        AND me.team_side = ?
		        AND me.player_id = fs.player_id
		        AND me.type IN ('red_card','injury')
		  )
		  %s
		ORDER BY p.general_skill DESC, fs.zone ASC, p.id ASC
	`, formationCol, where)

	rows := []lineupPlayer{}
	queryArgs := append([]interface{}{fixtureID, side}, args[1:]...)
	if err := e.DB.Select(&rows, q, queryArgs...); err == nil && len(rows) > 0 {
		return rows
	}

	return nil
}

// penaltyTalentThresholds returns the goal and save cumulative thresholds for a
// penalty, adjusted by taker composure/set-piece and GK reflexes talents (SIP-0208).
// roll < goalThr → goal; goalThr ≤ roll < saveThr → save; else → miss.
func penaltyTalentThresholds(gkReflex, takerComposure, takerSetPiece int) (goalThr, saveThr float64) {
	goalThr = clampFloat(0.74+float64(takerComposure+takerSetPiece)*0.015-float64(gkReflex)*0.025, 0.58, 0.86)
	saveThr = clampFloat(goalThr+0.16+float64(gkReflex)*0.03, goalThr+0.10, 0.97)
	return
}

// playerTalentLevel returns a single player's talent level (0 if absent).
// SIP-0208: talents as a match factor + chronicle when decisive.
func (e *MatchEngine) playerTalentLevel(playerID int, code string) int {
	if playerID <= 0 {
		return 0
	}
	var lvl int
	_ = e.DB.Get(&lvl, "SELECT COALESCE(MAX(level), 0) FROM player_talent WHERE player_id = ? AND code = ?", playerID, code)
	return lvl
}

// headingCornerGoalThreshold computes the corner goal-probability threshold
// adjusted for the net heading talent advantage (attacker level minus defender level).
// Base 0.16; each net level shifts ±0.02, clamped to [0.08, 0.24].
func headingCornerGoalThreshold(attLevel, defLevel int) float64 {
	net := float64(attLevel-defLevel) * 0.02
	return clampFloat(0.16+net, 0.08, 0.24)
}

// nullableFreshness maps the avgFreshnessForSide sentinel (-1 = no players) to a
// DB-friendly value: nil (stored as NULL) for -1, otherwise the value itself.
// SIP-0209 #15: keeps the frozen match_state snapshot NULL when there is nothing
// to freeze, so the read path falls back to a live compute.
func nullableFreshness(v int) interface{} {
	if v < 0 {
		return nil
	}
	return v
}

// avgFreshnessForSide returns the live-adjusted average freshness for on-pitch players.
// spentHundredths is the accumulated freshness cost this match (in hundredths of a point).
// Returns -1 if no players found (UI should hide the widget).
func (e *MatchEngine) avgFreshnessForSide(fixtureID int, side string, spentHundredths int) int {
	formationCol := "ms.home_formation_id"
	if side == "away" {
		formationCol = "ms.away_formation_id"
	}
	type freshnessRow struct {
		Freshness float64 `db:"freshness"`
		Age       int     `db:"age"`
	}
	var rows []freshnessRow
	err := e.DB.Select(&rows, fmt.Sprintf(`
			SELECT p.freshness, p.age
			FROM match_state ms
			JOIN formation_slot fs ON fs.formation_id = %s
			JOIN player p ON p.id = fs.player_id
		WHERE ms.fixture_id = ?
		  AND `+OnPitchSQL("fs.zone")+`
		  AND fs.player_id IS NOT NULL
	`, formationCol), fixtureID)
	if err != nil || len(rows) == 0 {
		return -1
	}
	spent := float64(spentHundredths) / 100.0
	total := 0.0
	for _, row := range rows {
		total += clampFloat(row.Freshness-spent*matchFreshnessAgeMultiplier(row.Age), 1, 100)
	}
	return int(math.Round(total / float64(len(rows))))
}

// fixtureLang reads fixture.language from DB. Returns "it-IT" on any error.
func (e *MatchEngine) fixtureLang(fixtureID int) string {
	var lang string
	if err := e.DB.Get(&lang, "SELECT COALESCE(language,'it-IT') FROM fixture WHERE id=?", fixtureID); err != nil || lang == "" {
		return "it-IT"
	}
	return lang
}

func shouldEnrichMatchAnalysis(eventType string) bool {
	return eventType == "half_time_analysis" || eventType == "full_time_analysis"
}

func (e *MatchEngine) fixtureAllowsLLMAnalysis(fixtureID int) bool {
	var eligible int
	err := e.DB.Get(&eligible, `
		SELECT CASE WHEN c.type <> 'youth'
			AND SUM(CASE WHEN t.is_cpu = 0 AND t.user_id IS NOT NULL THEN 1 ELSE 0 END) > 0
			THEN 1 ELSE 0 END
		FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		JOIN team t ON t.id IN (f.home_team_id, f.away_team_id)
		WHERE f.id = ?
		GROUP BY f.id, c.type
	`, fixtureID)
	return err == nil && eligible == 1
}

func (e *MatchEngine) enrichOrStreamAnalysis(fixtureID int, eventID int64, eventType string, minute int, teamSide, prompt, fallback string) {
	if e.fixtureAllowsLLMAnalysis(fixtureID) {
		e.enrichEventAsync(fixtureID, eventID, eventType, minute, teamSide, prompt, fallback)
		return
	}
	if envBool("GM_COMMENTARY_STREAM_ENABLED", true) && strings.TrimSpace(fallback) != "" {
		e.streamTemplateText(fixtureID, eventID, fallback, commentaryMeta{
			EventType: eventType,
			Minute:    minute,
			TeamSide:  teamSide,
			Source:    "template",
		})
	}
}

func (e *MatchEngine) duplicatesEssentialPhaseText(fixtureID int, analysisType, text string) bool {
	essentialType := "half_time"
	if analysisType == "full_time_analysis" {
		essentialType = "full_time"
	}
	var raw string
	if err := e.DB.Get(&raw, "SELECT detail FROM match_event WHERE fixture_id = ? AND type = ? ORDER BY id DESC LIMIT 1", fixtureID, essentialType); err != nil {
		return false
	}
	var detail map[string]interface{}
	if json.Unmarshal([]byte(raw), &detail) != nil {
		return false
	}
	description, _ := detail["description"].(string)
	return strings.EqualFold(strings.TrimSpace(description), strings.TrimSpace(text))
}

func (e *MatchEngine) analysisPreservesShootoutResult(eventID int64, text string) bool {
	var raw string
	if err := e.DB.Get(&raw, "SELECT detail FROM match_event WHERE id = ?", eventID); err != nil {
		return true
	}
	var detail struct {
		HomePenalties *int `json:"home_penalties"`
		AwayPenalties *int `json:"away_penalties"`
	}
	if json.Unmarshal([]byte(raw), &detail) != nil || detail.HomePenalties == nil || detail.AwayPenalties == nil {
		return true
	}
	want := fmt.Sprintf("%d-%d", *detail.HomePenalties, *detail.AwayPenalties)
	normalized := strings.NewReplacer("–", "-", "—", "-", " ", "").Replace(text)
	return strings.Contains(normalized, want)
}

func (e *MatchEngine) analysisRepeatsMatchScore(eventID int64, text string) bool {
	var raw string
	if err := e.DB.Get(&raw, "SELECT detail FROM match_event WHERE id = ?", eventID); err != nil {
		return false
	}
	var detail struct {
		Home int `json:"home"`
		Away int `json:"away"`
	}
	if json.Unmarshal([]byte(raw), &detail) != nil {
		return false
	}
	return textRepeatsScore(text, detail.Home, detail.Away)
}

func textRepeatsScore(text string, homeScore, awayScore int) bool {
	normalized := strings.NewReplacer("–", "-", "—", "-", ":", "-", " ", "").Replace(text)
	homeAway := fmt.Sprintf("%d-%d", homeScore, awayScore)
	awayHome := fmt.Sprintf("%d-%d", awayScore, homeScore)
	return strings.Contains(normalized, homeAway) || strings.Contains(normalized, awayHome)
}

func (e *MatchEngine) insertMatchAnalysisEvent(fixtureID, minute int, eventType string, homeScore, awayScore int, fallback string, penalties ...int64) (int64, error) {
	var existingID int64
	err := e.DB.Get(&existingID, "SELECT id FROM match_event WHERE fixture_id = ? AND type = ? ORDER BY id DESC LIMIT 1", fixtureID, eventType)
	if err == nil && existingID > 0 {
		return existingID, nil
	}
	if err != nil && err != sql.ErrNoRows {
		return 0, err
	}
	detail := fmt.Sprintf(`{"home":%d,"away":%d,"description":%q}`, homeScore, awayScore, fallback)
	if len(penalties) >= 2 {
		detail = fmt.Sprintf(`{"home":%d,"away":%d,"home_penalties":%d,"away_penalties":%d,"description":%q}`,
			homeScore, awayScore, penalties[0], penalties[1], fallback)
	}
	return e.commitAuxiliaryEvent("INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, ?, 'home', ?)",
		fixtureID, minute, eventType, detail,
	)
}

func (e *MatchEngine) broadcastAnalysisEvent(fixtureID int, eventID int64, minute int, eventType, fallback string, homeScore, awayScore int, penalties ...int64) {
	streamCommentary := envBool("GM_COMMENTARY_STREAM_ENABLED", true) && strings.TrimSpace(fallback) != ""
	payload := streamPayload{
		"type":              "event",
		"id":                eventID,
		"minute":            minute,
		"event_type":        eventType,
		"team_side":         "home",
		"description":       fallback,
		"home_score":        homeScore,
		"away_score":        awayScore,
		"commentary_stream": streamCommentary,
	}
	if len(penalties) >= 2 {
		payload["home_penalties"] = penalties[0]
		payload["away_penalties"] = penalties[1]
	}
	e.broadcast(fixtureID, payload)
}

// enrichEventAsync enriches only persistent half-time/full-time analysis rows.
// Never blocks tick loop and never rewrites action or essential phase events.
func (e *MatchEngine) enrichEventAsync(
	fixtureID int,
	eventID int64,
	eventType string,
	minute int,
	teamSide string,
	prompt string,
	fallback string,
) {
	if isInstantFixture(fixtureID) {
		return // SIP-0319: no LLM text for instant fixtures
	}
	if !shouldEnrichMatchAnalysis(eventType) {
		log.Printf("[MATCH %d] LLM skip for unsupported analysis type %s", fixtureID, eventType)
		return
	}
	lang := e.fixtureLang(fixtureID)
	meta := commentaryMeta{
		EventType: eventType,
		Minute:    minute,
		TeamSide:  teamSide,
		Source:    "llm",
	}
	if !envBool("GM_LLM_ENABLED", true) || !envBool("GM_LLM_MATCH_ANALYSIS_ENABLED", true) {
		log.Printf("[MATCH %d] LLM skip for %s: GM_LLM_ENABLED=%v GM_LLM_MATCH_ANALYSIS_ENABLED=%v",
			fixtureID, eventType, envBool("GM_LLM_ENABLED", true), envBool("GM_LLM_MATCH_ANALYSIS_ENABLED", true))
		if envBool("GM_COMMENTARY_STREAM_ENABLED", true) && strings.TrimSpace(fallback) != "" {
			meta.Source = "template"
			e.streamTemplateText(fixtureID, eventID, fallback, meta)
		}
		return
	}

	streamStarted := false
	var onToken func(string)
	// Half-time text must be validated before display: otherwise a forbidden
	// score can briefly appear token-by-token before fallback replacement.
	if eventType != "half_time_analysis" {
		onToken = func(token string) {
			if strings.TrimSpace(token) == "" {
				return
			}
			if !streamStarted {
				streamStarted = true
				e.emitCommentaryEvent(fixtureID, eventID, "start", "", "", meta)
			}
			e.emitCommentaryEvent(fixtureID, eventID, "token", token, "", meta)
		}
	}
	text := e.CallOllama(prompt, lang, onToken)
	if e.duplicatesEssentialPhaseText(fixtureID, eventType, text) {
		text = ""
	}
	if eventType == "half_time_analysis" && e.analysisRepeatsMatchScore(eventID, text) {
		text = ""
	}
	if eventType == "full_time_analysis" && !e.analysisPreservesShootoutResult(eventID, text) {
		text = ""
	}

	if text == "" || text == fallback {
		if streamStarted {
			e.emitCommentaryEvent(fixtureID, eventID, "done", "", fallback, meta)
		} else if envBool("GM_COMMENTARY_STREAM_ENABLED", true) && strings.TrimSpace(fallback) != "" {
			meta.Source = "template"
			e.streamTemplateText(fixtureID, eventID, fallback, meta)
		}
		return
	}
	// Update only the description field inside the existing JSON detail
	var existing map[string]interface{}
	row := e.DB.QueryRow("SELECT detail FROM match_event WHERE id = ?", eventID)
	var raw string
	if err := row.Scan(&raw); err == nil {
		if err2 := json.Unmarshal([]byte(raw), &existing); err2 == nil {
			existing["description"] = text
			if updated, err3 := json.Marshal(existing); err3 == nil {
				_, _ = e.DB.Exec("UPDATE match_event SET detail = ? WHERE id = ?", string(updated), eventID)
				e.broadcast(fixtureID, streamPayload{"type": "event_update", "id": eventID, "description": text})
				e.emitCommentaryEvent(fixtureID, eventID, "done", "", text, meta)
			}
		}
	}
}

func (e *MatchEngine) enrichPreMatch(fixtureID int, eventID int64, payload PreMatchPayload) {
	lang := e.fixtureLang(fixtureID)
	meta := commentaryMeta{
		EventType: "pre_match",
		Minute:    0,
		TeamSide:  "home",
		Source:    "llm",
	}
	if !envBool("GM_LLM_ENABLED", true) || !envBool("GM_LLM_PREMATCH_ENABLED", true) {
		log.Printf("[MATCH %d] LLM skip for pre_match: GM_LLM_ENABLED=%v GM_LLM_PREMATCH_ENABLED=%v",
			fixtureID, envBool("GM_LLM_ENABLED", true), envBool("GM_LLM_PREMATCH_ENABLED", true))
		if envBool("GM_COMMENTARY_STREAM_ENABLED", true) && strings.TrimSpace(payload.Fallback) != "" {
			meta.Source = "template"
			e.streamTemplateText(fixtureID, eventID, payload.Fallback, meta)
		}
		return
	}

	streamStarted := false
	text := e.CallOllamaLong(payload.Prompt, lang, func(token string) {
		if strings.TrimSpace(token) == "" {
			return
		}
		if !streamStarted {
			streamStarted = true
			e.emitCommentaryEvent(fixtureID, eventID, "start", "", "", meta)
		}
		e.emitCommentaryEvent(fixtureID, eventID, "token", token, "", meta)
	})

	if text == "" || text == payload.Fallback {
		if streamStarted {
			e.emitCommentaryEvent(fixtureID, eventID, "done", "", payload.Fallback, meta)
		}
		return
	}

	var existing map[string]interface{}
	row := e.DB.QueryRow("SELECT detail FROM match_event WHERE id = ?", eventID)
	var raw string
	if err := row.Scan(&raw); err == nil {
		if err2 := json.Unmarshal([]byte(raw), &existing); err2 == nil {
			existing["description"] = text
			if _, hasWeather := existing["weather"]; !hasWeather {
				existing["weather"] = payload.Weather
			}
			if _, hasField := existing["field_condition"]; !hasField {
				existing["field_condition"] = payload.FieldCondition
			}
			if _, hasSpectators := existing["spectators"]; !hasSpectators {
				existing["spectators"] = payload.Spectators
			}
			if updated, err3 := json.Marshal(existing); err3 == nil {
				_, _ = e.DB.Exec("UPDATE match_event SET detail = ? WHERE id = ?", string(updated), eventID)
				e.broadcast(fixtureID, streamPayload{
					"type":            "event_update",
					"id":              eventID,
					"description":     text,
					"weather":         payload.Weather,
					"field_condition": payload.FieldCondition,
					"spectators":      payload.Spectators,
				})
				e.emitCommentaryEvent(fixtureID, eventID, "done", "", text, meta)
			}
		}
	}
}

// teamName fetches home or away team name for a fixture.
// randomPlayerName picks a random player name from the team for a given position group.
// posGroup: "FW" | "MF" | "DF" | "" (any outfield)
func (e *MatchEngine) randomPlayerName(fixtureID int, side string, posGroup string) string {
	if lineup := e.activeLineupPlayers(fixtureID, side, posGroup); len(lineup) > 0 {
		return lineup[rand.Intn(len(lineup))].Name
	}

	if posGroup != "GK" {
		if lineup := e.activeLineupPlayers(fixtureID, side, ""); len(lineup) > 0 {
			return lineup[rand.Intn(len(lineup))].Name
		}
	}

	if posGroup == "GK" {
		return "il portiere"
	}
	return "un giocatore"
}

func (e *MatchEngine) teamName(fixtureID int, side string) string {
	var name string
	col := "home_team_id"
	if side == "away" {
		col = "away_team_id"
	}
	_ = e.DB.Get(&name, "SELECT t.name FROM team t JOIN fixture f ON f."+col+" = t.id WHERE f.id = ?", fixtureID)
	return name
}

func (e *MatchEngine) teamID(fixtureID int, side string) (int, error) {
	var teamID int
	col := "home_team_id"
	if side == "away" {
		col = "away_team_id"
	}
	err := e.DB.Get(&teamID, "SELECT "+col+" FROM fixture WHERE id = ?", fixtureID)
	return teamID, err
}

func (e *MatchEngine) fixtureCompetitionType(fixtureID int) string {
	var competitionType string
	_ = e.DB.Get(&competitionType, `
		SELECT c.type
		FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		WHERE f.id = ?
	`, fixtureID)
	return competitionType
}

func commentaryCompetitionSubtype(competitionType, countryCode string) string {
	switch strings.ToLower(strings.TrimSpace(competitionType)) {
	case "league":
		return "league"
	case "friendly":
		return "friendly"
	case "youth":
		return "youth"
	case "playoff":
		return "playoff"
	case "cup":
		if strings.EqualFold(strings.TrimSpace(countryCode), "XX") {
			return "champions"
		}
		return "national_cup"
	default:
		return ""
	}
}

func (e *MatchEngine) fixtureCommentarySubtype(fixtureID int) string {
	var row struct {
		CompetitionType string `db:"competition_type"`
		CountryCode     string `db:"country_code"`
	}
	if err := e.DB.Get(&row, `
		SELECT c.type AS competition_type, COALESCE(c.country_code, '') AS country_code
		FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		WHERE f.id = ?
	`, fixtureID); err != nil {
		return ""
	}
	return commentaryCompetitionSubtype(row.CompetitionType, row.CountryCode)
}

func (e *MatchEngine) telegramMatchScope(fixtureID int) string {
	switch e.fixtureCompetitionType(fixtureID) {
	case "friendly":
		return "friendly"
	case "youth":
		return "youth"
	default:
		return "league"
	}
}

func telegramMatchCategory(scope, event string) string {
	scope = strings.ToLower(strings.TrimSpace(scope))
	event = strings.ToLower(strings.TrimSpace(event))
	switch scope {
	case "friendly", "youth":
	default:
		scope = "league"
	}
	switch event {
	case "start", "goals", "injuries", "suspensions", "results":
	default:
		event = "start"
	}
	return "match_" + scope + "_" + event
}

func telegramMatchPreferenceColumn(category string) string {
	switch category {
	case "match_league_start":
		return "tg_notify_match_league_start"
	case "match_league_goals":
		return "tg_notify_match_league_goals"
	case "match_league_injuries":
		return "tg_notify_match_league_injuries"
	case "match_league_suspensions":
		return "tg_notify_match_league_suspensions"
	case "match_league_results":
		return "tg_notify_match_league_results"
	case "match_friendly_start":
		return "tg_notify_match_friendly_start"
	case "match_friendly_goals":
		return "tg_notify_match_friendly_goals"
	case "match_friendly_injuries":
		return "tg_notify_match_friendly_injuries"
	case "match_friendly_suspensions":
		return "tg_notify_match_friendly_suspensions"
	case "match_friendly_results":
		return "tg_notify_match_friendly_results"
	case "match_youth_start":
		return "tg_notify_match_youth_start"
	case "match_youth_goals":
		return "tg_notify_match_youth_goals"
	case "match_youth_injuries":
		return "tg_notify_match_youth_injuries"
	case "match_youth_suspensions":
		return "tg_notify_match_youth_suspensions"
	case "match_youth_results":
		return "tg_notify_match_youth_results"
	default:
		return ""
	}
}

func (e *MatchEngine) formationSelectionCondition(fixtureID int) string {
	// SIP-0215: never pick a per-fixture snapshot as the SOURCE formation. The youth
	// branch has no is_active filter, so without this guard a previous snapshot
	// (is_youth = 1) could be selected as the live formation.
	notSnapshot := "COALESCE(f.is_snapshot, 0) = 0"
	if e.fixtureCompetitionType(fixtureID) == "youth" {
		return "f.is_youth = 1 AND " + notSnapshot
	}
	return "f.is_active = 1 AND COALESCE(f.is_youth, 0) = 0 AND " + notSnapshot
}

// teamUserID returns the user_id of the manager who owns this team (0 if CPU or error).
func (e *MatchEngine) teamUserID(fixtureID int, side string) int {
	teamID, err := e.teamID(fixtureID, side)
	if err != nil || teamID <= 0 {
		return 0
	}
	var userID int
	if err := e.DB.Get(&userID, "SELECT COALESCE(user_id, 0) FROM team WHERE id = ?", teamID); err != nil {
		return 0
	}
	return userID
}

// insertMatchNotification writes a news_item and a notification_delivery row
// directly into the DB (bypassing PHP). The PHP notification/dispatch worker
// picks up the delivery row and sends Telegram asynchronously (SIP-0080).
func (e *MatchEngine) insertMatchNotification(fixtureID, userID int, category, icon, title, body, telegramText, telegramCategory string) {
	// SIP-0169: admin test fixtures may use real clubs, but must never create
	// manager news or Telegram deliveries.
	if fixtureID <= 0 || userID <= 0 || e.fixtureCompetitionType(fixtureID) == "admin_test" {
		return
	}
	now := time.Now().Unix()

	res, err := e.DB.Exec(`
		INSERT INTO news_item (user_id, category, icon, title, body, link_url, is_read, priority, created_at)
		VALUES (?, ?, ?, ?, ?, '', 0, 0, ?)
	`, userID, category, icon, title, body, now)
	if err != nil {
		log.Printf("[NOTIF] news_item insert failed user=%d: %v", userID, err)
		return
	}
	newsItemID, _ := res.LastInsertId()

	// Check telegram_enabled before inserting delivery row
	var tgEnabled int
	_ = e.DB.Get(&tgEnabled, "SELECT COALESCE(telegram_enabled, 0) FROM user WHERE id = ?", userID)
	if tgEnabled == 0 || telegramText == "" {
		return
	}

	var tgPref int
	telegramColumn := telegramMatchPreferenceColumn(telegramCategory)
	if telegramColumn == "" {
		telegramColumn = "tg_notify_match"
	}
	_ = e.DB.Get(&tgPref, "SELECT COALESCE("+telegramColumn+", 1) FROM user WHERE id = ?", userID)
	if tgPref == 0 {
		return
	}

	_, err = e.DB.Exec(`
		INSERT INTO notification_delivery (user_id, news_item_id, channel, status, telegram_text, attempts, created_at, updated_at)
		VALUES (?, ?, 'telegram', 'pending', ?, 0, ?, ?)
	`, userID, newsItemID, telegramText, now, now)
	if err != nil {
		log.Printf("[NOTIF] delivery insert failed user=%d: %v", userID, err)
	}
}

// disciplineNotification builds the in-app/Telegram discipline notification
// content for a card event, mirroring PHP's NotificationService::discipline()
// (SIP-0171). ok is false when no suspension was incurred (e.g. a yellow card
// below the ban threshold), in which case no notification should be sent —
// this matches PHP's createDisciplineNews(), which only notifies if $matches > 0.
func disciplineNotification(loc matchLocale, playerName, reason string, matches int) (title, body, tg string, ok bool) {
	if matches <= 0 {
		return "", "", "", false
	}
	title = fmt.Sprintf(loc.DisciplineNotifTitle, playerName, reason)
	body = fmt.Sprintf(loc.DisciplineNotifBody, matches)
	tg = fmt.Sprintf(loc.DisciplineNotifTg, playerName, reason, matches)
	return title, body, tg, true
}

// injuryNotification builds the in-app/Telegram injury notification content
// for an injury event, mirroring PHP's NotificationService::injury() (SIP-0171).
func injuryNotification(loc matchLocale, playerName, severity string, weeks int) (title, body, tg string) {
	title = fmt.Sprintf(loc.InjuryNotifTitle, playerName, severity)
	body = fmt.Sprintf(loc.InjuryNotifBody, weeks)
	tg = fmt.Sprintf(loc.InjuryNotifTg, playerName, severity, weeks)
	return title, body, tg
}

type teamTraitProfile struct {
	Bonus            float64
	DisciplineScalar float64
	InjuryScalar     float64
	HasCarismatico   bool
	GkHeightMod      float64 // >1.0 when this team's GK is short → opposing team scores more easily
}

type playerVitals struct {
	Freshness int `db:"freshness"`
	Condition int `db:"condition"`
	Form      int `db:"form"`
}

func (e *MatchEngine) playerVitals(playerID int) playerVitals {
	var vit playerVitals
	_ = e.DB.Get(&vit, "SELECT freshness, `condition`, form FROM player WHERE id = ?", playerID)
	return vit
}

func (e *MatchEngine) teamTraitsProfile(fixtureID int, side string, isLosing bool, isHome bool) teamTraitProfile {
	profile := teamTraitProfile{
		Bonus:            1.0,
		DisciplineScalar: 1.0,
		InjuryScalar:     1.0,
		GkHeightMod:      1.0,
	}
	teamID, err := e.teamID(fixtureID, side)
	if err != nil || teamID <= 0 {
		return profile
	}

	type traitRow struct {
		Character string `db:"character"`
	}
	rows := []traitRow{}
	err = e.DB.Select(&rows, `
		SELECT COALESCE(p.character, '') AS character
		FROM formation f
		JOIN formation_slot fs ON fs.formation_id = f.id
		JOIN player p ON p.id = fs.player_id
		WHERE f.team_id = ? AND `+e.formationSelectionCondition(fixtureID)+`
		  AND `+OnPitchSQL("fs.zone")+`
		  AND fs.player_id IS NOT NULL
	`, teamID)
	if err != nil || len(rows) == 0 {
		rows = []traitRow{}
		err = e.DB.Select(&rows, `
			SELECT COALESCE(character, '') AS character
			FROM player
			WHERE team_id = ?
			ORDER BY general_skill DESC
			LIMIT 11
		`, teamID)
		if err != nil || len(rows) == 0 {
			return profile
		}
	}

	total := 0.0
	count := 0
	for _, row := range rows {
		total += MatchTraitScalar(row.Character, isLosing, isHome)
		count++
		switch normalizeTrait(row.Character) {
		case "carismatico":
			profile.HasCarismatico = true
			profile.Bonus *= 1.01
		case "corretto":
			profile.DisciplineScalar *= 0.70
		case "grintoso":
			profile.DisciplineScalar *= 1.05
		case "irrequieto":
			profile.DisciplineScalar *= 1.15
		case "egoista":
			// SIP-0024: selfish → more fouls/frustration when things don't go their way
			profile.DisciplineScalar *= 1.12
		case "fantasioso":
			// SIP-0024: creative → sometimes reckless
			profile.DisciplineScalar *= 0.97
		case "diligente":
			profile.InjuryScalar *= 0.90
		case "costante":
			profile.InjuryScalar *= 0.95
		}
	}
	if count > 0 {
		avg := total / float64(count)
		profile.Bonus = clampFloat(avg*profile.Bonus, 0.80, 1.25)
	}
	profile.DisciplineScalar = clampFloat(profile.DisciplineScalar, 0.50, 1.50)
	profile.InjuryScalar = clampFloat(profile.InjuryScalar, 0.60, 1.40)

	// SIP-0073: Physical Fitness Index — same formula as PhysicalHelper::teamPfi() in PHP.
	// Parity: clamp [0.92, 1.04], BMI deviation × 0.02 penalty from 1.04 peak.
	type physRow struct {
		HeightCm int    `db:"height_cm"`
		WeightKg int    `db:"weight_kg"`
		Position string `db:"position"`
	}
	var physRows []physRow
	_ = e.DB.Select(&physRows, `
		SELECT COALESCE(p.height_cm, 180) AS height_cm,
		       COALESCE(p.weight_kg, 75)  AS weight_kg,
		       p.position
		FROM formation f
		JOIN formation_slot fs ON fs.formation_id = f.id
		JOIN player p ON p.id = fs.player_id
		WHERE f.team_id = ? AND `+e.formationSelectionCondition(fixtureID)+`
		  AND `+OnPitchSQL("fs.zone")+`
		  AND fs.player_id IS NOT NULL
	`, teamID)
	if len(physRows) > 0 {
		pfiSum := 0.0
		for _, pr := range physRows {
			pfiSum += physicalFitnessMod(pr.HeightCm, pr.WeightKg, pr.Position)
		}
		teamPFI := pfiSum / float64(len(physRows))
		profile.Bonus = clampFloat(profile.Bonus*teamPFI, 0.80, 1.25)
	}

	// SIP-0073: GK height penalty — parity with PhysicalHelper::gkHeightPenalty().
	// GkHeightMod > 1.0 means this team's GK is short → opponents score more easily.
	profile.GkHeightMod = 1.0
	var gkHRow struct {
		HeightCm int `db:"height_cm"`
	}
	if qErr := e.DB.Get(&gkHRow, `
		SELECT COALESCE(p.height_cm, 183) AS height_cm
		FROM player p
		WHERE p.team_id = ? AND p.position = 'GK'
		ORDER BY p.general_skill DESC
		LIMIT 1
	`, teamID); qErr == nil && gkHRow.HeightCm < 183 {
		profile.GkHeightMod = 1.0 + float64(183-gkHRow.HeightCm)*0.005
	}

	return profile
}

// physicalFitnessMod returns PFI in [0.92, 1.04].
// Parity: mirrors PhysicalHelper::pfi() in PHP (SIP-0073).
func physicalFitnessMod(heightCm, weightKg int, position string) float64 {
	if heightCm <= 0 {
		return 1.0
	}
	h := float64(heightCm) / 100.0
	bmi := float64(weightKg) / (h * h)
	refBmi := map[string]float64{"GK": 24.0, "DF": 23.5, "MF": 22.5, "FW": 22.0}
	pos := "FW"
	switch {
	case position == "GK" || position == "PO":
		pos = "GK"
	case position == "DF" || position == "DS" || position == "DD" || position == "DC" || position == "D":
		pos = "DF"
	case position == "MF" || position == "CS" || position == "CD" || position == "CC" || position == "C":
		pos = "MF"
	}
	ref := refBmi[pos]
	dev := bmi - ref
	if dev < 0 {
		dev = -dev
	}
	pfi := 1.04 - dev*0.02
	if pfi < 0.92 {
		return 0.92
	}
	if pfi > 1.04 {
		return 1.04
	}
	return pfi
}

// teamTactics holds the active trained tactic + its level, fuorigioco for the offside trap,
// and formation settings. Only the trained_tactic contributes offensive/defensive modifiers.
type teamTactics struct {
	TrainedTactic     string  // formation.trained_tactic
	TrainedLevel      float64 // training level of the active tactic (0–100)
	Fuorigioco        float64 // training level used when offside_trap is enabled
	ManMarkingLevel   float64 // team training level (0-100)
	ZoneMarkingLevel  float64 // team training level (0-100)
	OffsideTrapActive bool
	ManMarking        bool
	Staff             strengthV2StaffProfile
}

// loadTeamTactics fetches the active trained_tactic level and fuorigioco level for a team.
func (e *MatchEngine) loadTeamTactics(teamID int, trainedTactic string) teamTactics {
	if teamID <= 0 {
		return teamTactics{Fuorigioco: 10, ManMarkingLevel: 100, ZoneMarkingLevel: 100}
	}
	type row struct {
		Pressing        int `db:"pressing"`
		Contropiede     int `db:"contropiede"`
		Possesso        int `db:"possesso"`
		PallaBassa      int `db:"palla_bassa"`
		LancioLungo     int `db:"lancio_lungo"`
		Catenaccio      int `db:"catenaccio"`
		Fuorigioco      int `db:"fuorigioco"`
		AmpiezzaFasce   int `db:"ampiezza_fasce"`
		AttaccoCentrale int `db:"attacco_centrale"`
		MarcaturaUomo   int `db:"marcatura_uomo"`
		MarcaturaZona   int `db:"marcatura_zona"`
	}
	var r row
	err := e.DB.Get(&r,
		"SELECT pressing, contropiede, possesso, palla_bassa, lancio_lungo, catenaccio, fuorigioco, ampiezza_fasce, attacco_centrale, marcatura_uomo, marcatura_zona FROM training_tactic WHERE team_id = ? ORDER BY season DESC LIMIT 1",
		teamID)
	if err != nil {
		return teamTactics{TrainedTactic: trainedTactic, Fuorigioco: 10, ManMarkingLevel: 100, ZoneMarkingLevel: 100}
	}
	var level int
	switch trainedTactic {
	case "pressing":
		level = r.Pressing
	case "contropiede":
		level = r.Contropiede
	case "possesso":
		level = r.Possesso
	case "palla_bassa":
		level = r.PallaBassa
	case "lancio_lungo":
		level = r.LancioLungo
	case "catenaccio":
		level = r.Catenaccio
	case "fuorigioco":
		level = r.Fuorigioco
	case "ampiezza_fasce":
		level = r.AmpiezzaFasce
	case "attacco_centrale":
		level = r.AttaccoCentrale
	}
	return teamTactics{
		TrainedTactic:    trainedTactic,
		TrainedLevel:     float64(level),
		Fuorigioco:       float64(r.Fuorigioco),
		ManMarkingLevel:  float64(r.MarcaturaUomo),
		ZoneMarkingLevel: float64(r.MarcaturaZona),
	}
}

// loadFormationTactics reads offside_trap, marking and trained_tactic for a side.
//
// SIP-0215: it reads the fixture's SNAPSHOT, not the live active formation. The snapshot
// froze the players so a mid-match edit could not rewrite the XI, but tactics kept leaking
// in through the live formation on every tick — the same hole, one door further along.
// Tactics still change during a match, but only through a live command, which rewrites the
// snapshot (see the "tactic" case in the command loop), exactly like a substitution does.
//
// Fixtures that started before snapshots existed have none: those fall back to the live
// formation, which is what they ran on anyway.
func (e *MatchEngine) loadFormationTactics(fixtureID int, side string) (offsideTrapActive bool, manMarking bool, trainedTactic string) {
	if fixtureID <= 0 {
		return true, false, ""
	}
	formationCol := "ms.home_formation_id"
	if side == "away" {
		formationCol = "ms.away_formation_id"
	}
	var row struct {
		OffsideTrap   int    `db:"offside_trap"`
		Marking       string `db:"marking"`
		TrainedTactic string `db:"trained_tactic"`
	}
	err := e.DB.Get(&row, fmt.Sprintf(
		`SELECT COALESCE(f.offside_trap, 1) AS offside_trap,
		        COALESCE(f.marking, 'zone') AS marking,
		        COALESCE(f.trained_tactic, '') AS trained_tactic
		 FROM match_state ms
		 JOIN formation f ON f.id = %s
		 WHERE ms.fixture_id = ?`, formationCol), fixtureID)
	if err == nil {
		return row.OffsideTrap > 0, row.Marking == "man", row.TrainedTactic
	}

	teamID, tErr := e.teamID(fixtureID, side)
	if tErr != nil || teamID <= 0 {
		return true, false, ""
	}
	err = e.DB.Get(&row,
		"SELECT COALESCE(offside_trap, 1) AS offside_trap, COALESCE(marking, 'zone') AS marking, COALESCE(trained_tactic, '') AS trained_tactic FROM formation WHERE team_id = ? AND is_active = 1 AND is_youth = 0 ORDER BY updated_at DESC LIMIT 1",
		teamID)
	if err != nil {
		return true, false, ""
	}
	return row.OffsideTrap > 0, row.Marking == "man", row.TrainedTactic
}

type tickStrength struct {
	MidScore float64
	AttScore float64
	DefScore float64
	ShotPow  float64
	GKPow    float64
	CrBonus  float64
	// SIP-0208: team-max action-talent levels (0-3) for open-play effects.
	Finalizzazione int
	Freddezza      int
	Riflessi       int
	Dribbling      int
	Marcatura      int
	Velocita       int
	Creativita     int
	Visione        int
	Colpo          int // colpo_di_testa (open-play aerial, SIP-0208 Phase 3)
}

type phaseOutcome struct {
	Branch                string
	ActionWindow          float64
	MidWinner             string
	AttackSide            string
	AttackSuccess         bool
	ShotSuccess           bool
	OffsideState          string
	TalentCredit          string // SIP-0208: talent flavour attached to the goal/save detail
	TalentEvent           string // SIP-0208 Phase 3: dedicated duel-talent chronicle event (dribbling/marcatura/velocita/colpo_di_testa)
	TalentPlayerID        int
	TalentPlayerName      string
	TalentLevel           int
	TalentSide            string
	TalentEventPlayerID   int
	TalentEventPlayerName string
	TalentEventLevel      int
	TalentEventSide       string
	AttackLane            string // SIP-0215: lane the attack developed on (l/c/r), when lane matchups are active
}

func (e *MatchEngine) resolveThreePhaseTick(
	fixtureID int,
	state models.MatchState,
	chance float64,
	baseGoalThreshold float64,
	homeTactics, awayTactics teamTactics,
	homeBonus, awayBonus, homePressureMod, awayPressureMod float64,
	homeEffort, awayEffort int,
	homeShotGkHeightMod, awayShotGkHeightMod float64,
) phaseOutcome {
	// SIP-0215: one profile load per side drives MID, lane ATT/DEF and SHOT/GK.
	// On any load error the aggregate fallback remains available.
	homeProfile, hpErr := e.strengthProfileV2ForSide(fixtureID, "home", state.HomeFreshnessSpent, true)
	awayProfile, apErr := e.strengthProfileV2ForSide(fixtureID, "away", state.AwayFreshnessSpent, true)
	var homeProfilePtr, awayProfilePtr *strengthProfileV2
	home := tickStrength{MidScore: 50, AttScore: 50, DefScore: 50, ShotPow: 50, GKPow: 50, CrBonus: 50}
	away := home
	if hpErr == nil && apErr == nil {
		homeProfilePtr = &homeProfile
		awayProfilePtr = &awayProfile
		home = tickStrengthFromStrengthProfileV2(homeProfile)
		away = tickStrengthFromStrengthProfileV2(awayProfile)
	} else {
		if hpErr != nil {
			log.Printf("[MATCH %d] warning: StrengthProfile v2 unavailable for home: %v", fixtureID, hpErr)
		}
		if apErr != nil {
			log.Printf("[MATCH %d] warning: StrengthProfile v2 unavailable for away: %v", fixtureID, apErr)
		}
	}
	home = e.withTeamActionTalents(home, fixtureID, "home")
	away = e.withTeamActionTalents(away, fixtureID, "away")

	out := resolveThreePhaseCore(
		fixtureRand(fixtureID),
		chance,
		baseGoalThreshold,
		home,
		away,
		homeProfilePtr,
		awayProfilePtr,
		homeTactics,
		awayTactics,
		homeBonus,
		awayBonus,
		homePressureMod,
		awayPressureMod,
		homeEffort,
		awayEffort,
		homeShotGkHeightMod,
		awayShotGkHeightMod,
	)
	if out.TalentEvent != "" && out.AttackSide != "" {
		side := out.AttackSide
		if out.TalentEvent == "marcatura" {
			side = oppositeSide(side)
		}
		holder := e.teamTalentHolder(fixtureID, side, out.TalentEvent)
		if holder.PlayerID > 0 {
			out.TalentEventPlayerID = holder.PlayerID
			out.TalentEventPlayerName = holder.Name
			out.TalentEventLevel = holder.Level
			out.TalentEventSide = side
		} else {
			out.TalentEvent = ""
		}
	}
	if out.TalentCredit != "" && out.AttackSide != "" {
		side := out.AttackSide
		if out.TalentCredit == "riflessi" {
			side = oppositeSide(side)
		}
		holder := e.teamTalentHolder(fixtureID, side, out.TalentCredit)
		if holder.PlayerID > 0 {
			out.TalentPlayerID = holder.PlayerID
			out.TalentPlayerName = holder.Name
			out.TalentLevel = holder.Level
			out.TalentSide = side
		} else {
			out.TalentCredit = ""
		}
	}
	return out
}

// resolveThreePhaseCore is the single pure resolver used by live matches and
// calibration batches. Profiles are optional: nil keeps the aggregate fallback.
func resolveThreePhaseCore(
	rng *rand.Rand,
	chance float64,
	baseGoalThreshold float64,
	home, away tickStrength,
	homeProfile, awayProfile *strengthProfileV2,
	homeTactics, awayTactics teamTactics,
	homeBonus, awayBonus, homePressureMod, awayPressureMod float64,
	homeEffort, awayEffort int,
	homeShotGkHeightMod, awayShotGkHeightMod float64,
) phaseOutcome {
	actionWindow := clampFloat(baseGoalThreshold*6.5*((eventPaceMod(homeEffort)+eventPaceMod(awayEffort))/2.0), 7.0, 22.0)
	out := phaseOutcome{ActionWindow: actionWindow}
	if chance >= actionWindow {
		return out
	}

	laneEnabled := homeProfile != nil && awayProfile != nil

	attSide, speedCredit := resolveLongBallBypass(rng, homeTactics, awayTactics, home.Velocita, away.Velocita)
	if attSide == "" {
		attSide = resolveMidDuel(rng, home, away, homeTactics, awayTactics, homePressureMod, awayPressureMod, homeEffort, awayEffort)
		out.MidWinner = attSide
	} else {
		out.MidWinner = attSide + "_long_ball"
		if speedCredit != "" {
			out.TalentEvent = speedCredit // SIP-0208 Phase 3: velocita broke the line
		}
	}
	out.AttackSide = attSide

	atk, def := home, away
	atkTac, defTac := homeTactics, awayTactics
	atkBonus, atkPressure := homeBonus, homePressureMod
	atkEffort, defEffort := homeEffort, awayEffort
	shotGkHeightMod := homeShotGkHeightMod
	atkProfile, defProfile := homeProfile, awayProfile
	if attSide == "away" {
		atk, def = away, home
		atkTac, defTac = awayTactics, homeTactics
		atkBonus, atkPressure = awayBonus, awayPressureMod
		atkEffort, defEffort = awayEffort, homeEffort
		shotGkHeightMod = awayShotGkHeightMod
		atkProfile, defProfile = awayProfile, homeProfile
	}

	blocked, backfire := resolveOffsideGate(rng, atkTac, defTac)
	if blocked {
		out.OffsideState = "success"
		out.Branch = "attack_attempt"
		return out
	}
	if backfire {
		out.OffsideState = "backfire"
	} else {
		out.OffsideState = "none"
	}

	var duelTalent string // SIP-0208 Phase 3: dribbling/marcatura credit from the attack duel
	if laneEnabled {
		// SIP-0215: select the attack lane (focus-weighted) and resolve att vs def on
		// that lane against the mirrored defending lane. Staff/cross/readiness are
		// already inside the profile values → not re-applied here.
		matchup := evaluateStrengthV2LaneMatchupWithFocus(*atkProfile, *defProfile, atkTac.TrainedTactic, atkTac.TrainedLevel)
		lane := selectAttackLane(rng, matchup)
		out.AttackLane = lane
		laneDuel := matchup.Attack[lane]
		defMidSupport := laneValueV2(defProfile.Mid, laneDuel.DefendingLane)
		out.AttackSuccess, duelTalent = resolveLaneAttackDuel(rng, laneDuel, defMidSupport, atkTac, defTac, atk, def, atkBonus, atkPressure, atkEffort, defEffort, backfire)
	} else {
		out.AttackSuccess, duelTalent = resolveAttackDuel(rng, atk, def, atkTac, defTac, atkBonus, atkPressure, atkEffort, defEffort, backfire)
	}
	if !out.AttackSuccess {
		out.Branch = "attack_attempt"
		if duelTalent == "marcatura" { // defender's marking stopped the attack
			out.TalentEvent = "marcatura"
		}
		return out
	}
	if duelTalent != "" { // attacker talent beat the defensive phase
		out.TalentEvent = duelTalent
	}

	scored, missType, shotTalent := resolveShotDuel(rng, atk, def, shotGkHeightMod)
	out.ShotSuccess = scored
	out.TalentCredit = shotTalent
	if scored {
		if attSide == "home" {
			out.Branch = "goal_home"
		} else {
			out.Branch = "goal_away"
		}
		return out
	}
	if attSide == "home" {
		out.Branch = "home_critical_save_or_miss"
	} else {
		out.Branch = "away_critical_save_or_miss"
	}
	if missType != "" {
		out.OffsideState = strings.TrimSpace(out.OffsideState + ":" + missType)
	}
	return out
}

// resolveLongBallBypass returns the side that broke the line with a long ball (or empty) and,
// when velocita boosted a successful bypass, the "velocita" chronicle credit (SIP-0208 Ph.3).
func resolveLongBallBypass(rng *rand.Rand, home, away teamTactics, homeVel, awayVel int) (string, string) {
	p := activeTalentParams()
	homeChance := longBallBypassChance(home, homeVel, p)
	awayChance := longBallBypassChance(away, awayVel, p)
	if homeChance <= 0 && awayChance <= 0 {
		return "", ""
	}
	roll := rng.Float64()
	side := ""
	switch {
	case roll < homeChance && roll >= awayChance:
		side = "home"
	case roll < awayChance && roll >= homeChance:
		side = "away"
	case roll < homeChance && roll < awayChance:
		if rng.Intn(2) == 0 {
			side = "home"
		} else {
			side = "away"
		}
	}
	if side == "" {
		return "", ""
	}
	vel := homeVel
	baseChance := longBallBypassChance(home, 0, p)
	boostedChance := homeChance
	if side == "away" {
		vel = awayVel
		baseChance = longBallBypassChance(away, 0, p)
		boostedChance = awayChance
	}
	credit := ""
	if vel > 0 && roll >= baseChance && roll < boostedChance && talentAntiSpamRoll(vel) {
		credit = "velocita"
	}
	return side, credit
}

func longBallBypassChance(t teamTactics, velocita int, p talentParams) float64 {
	if t.TrainedTactic != "lancio_lungo" {
		return 0
	}
	base := clampFloat(0.04+t.TrainedLevel/100.0*0.12, 0.0, 0.16)
	return clampFloat(base+cappedTalentBonus(velocita, p.SpeedBreakPerLevel, p.SpeedBreakCap), 0.0, 0.24)
}

func resolveMidDuel(rng *rand.Rand, home, away tickStrength, homeTactics, awayTactics teamTactics, homePressure, awayPressure float64, homeEffort, awayEffort int) string {
	// SIP-0208: velocita/creativita give an edge winning the midfield transition.
	homeMid := home.MidScore * midMultForTactic(homeTactics) * staffGateMultiplier(homeTactics.Staff, "MF") * phasePressureMod(homePressure) * phaseEffortMod(homeEffort)
	awayMid := away.MidScore * midMultForTactic(awayTactics) * staffGateMultiplier(awayTactics.Staff, "MF") * phasePressureMod(awayPressure) * phaseEffortMod(awayEffort)
	homeMid *= 1.0 + float64(home.Velocita)*0.02 + float64(home.Creativita)*0.02
	awayMid *= 1.0 + float64(away.Velocita)*0.02 + float64(away.Creativita)*0.02
	if duel(rng, homeMid, awayMid) {
		return "home"
	}
	return "away"
}

func midMultForTactic(t teamTactics) float64 {
	level := t.TrainedLevel / 100.0
	switch t.TrainedTactic {
	case "pressing":
		return 1.0 + level*0.08
	case "possesso":
		return 1.0 + level*0.10
	default:
		return 1.0
	}
}

// midfieldPossessionLean returns P(home controls the ball) on a non-action tick,
// based on relative midfield strength × mid tactic. SIP-0206: makes the live
// possession bar reflect midfield dominance continuously, not just on shots.
// Clamped so a strong midfield leans possession without ever fully monopolising it.
func midfieldPossessionLean(homeMid, awayMid float64, homeTac, awayTac teamTactics) float64 {
	h := math.Max(1, homeMid*midMultForTactic(homeTac)*staffGateMultiplier(homeTac.Staff, "MF"))
	a := math.Max(1, awayMid*midMultForTactic(awayTac)*staffGateMultiplier(awayTac.Staff, "MF"))
	return clampFloat(h/(h+a), 0.30, 0.70)
}

// ballDepthForBranch returns how far the attacking side pushed on this tick,
// as a fraction toward its target goal (0.5 = centre, 1.0 = goal line).
// Visualization only (SIP-0206 ball-position bar): possession→attack→shot→goal.
// fillQuietBranch turns a quiet "none" tick into a light build-up action (SIP-0266) so the live feed
// never goes dead: mostly a midfield duel (which already has varied phrases), sometimes possession
// control. Purely cosmetic — the caller's action switch renders it, no score/state change. Any other
// branch is returned unchanged.
func fillQuietBranch(branch string, roll float64) string {
	if branch != "none" {
		return branch
	}
	if roll < 0.55 {
		return "midfield_duel"
	}
	return "possession_control"
}

// laneOrAmbient gives the 2D pitch a lane (l/c/r) every tick: the real SIP-0215 attack lane when
// present, otherwise a weighted ambient lane so the ball circulates to the flanks during build-up
// instead of staying glued to the centre (build-up/possession ticks carry no real lane). Cosmetic.
func laneOrAmbient(phaseLane string, roll float64) string {
	if phaseLane == "l" || phaseLane == "c" || phaseLane == "r" {
		return phaseLane
	}
	switch {
	case roll < 0.30:
		return "l"
	case roll < 0.60:
		return "r"
	default:
		return "c"
	}
}

func ballDepthForBranch(branch string) float64 {
	switch branch {
	case "goal_restart":
		return 0.5
	case "goal_home", "goal_away":
		return 1.00
	case "home_critical_save_or_miss", "away_critical_save_or_miss":
		return 0.88 // shot taken, saved/missed
	case "long_shot_home", "long_shot_away":
		return 0.85
	case "counter_attack_home", "counter_attack_away":
		return 0.78
	case "attack_attempt":
		return 0.74 // reached the defence
	case "midfield_duel":
		return 0.62
	case "possession_control":
		return 0.58
	default: // none / ambient
		return 0.55
	}
}

// ballPositionForTick maps the attacking side + phase depth to a 0..100 bar,
// where 0 = home goal line, 50 = centre, 100 = away goal line.
func ballPositionForTick(attackSide, branch string) float64 {
	depth := ballDepthForBranch(branch)
	if attackSide == "away" {
		return clampFloat(100.0-depth*100.0, 0, 100)
	}
	return clampFloat(depth*100.0, 0, 100)
}

// withSpatialDetail persists SIP-0270's shared per-tick spatial signal (the same values already
// sent live via SSE — see the "state" broadcast in RunTick) into an event's own detail JSON, so a
// later replay reads them back instead of re-deriving or randomizing them. Decode/modify/re-encode,
// the same tolerant pattern already used above for description harmonization: an empty or
// non-JSON detail is returned unchanged rather than risking a half-written payload.
func withSpatialDetail(detail, lane, laneSource, attackSide string, ballPosition float64) string {
	if detail == "" {
		return detail
	}
	var payload map[string]interface{}
	if json.Unmarshal([]byte(detail), &payload) != nil {
		return detail
	}
	payload["attack_lane"] = lane
	payload["attack_lane_source"] = laneSource
	payload["attack_side"] = attackSide
	payload["ball_position"] = ballPosition
	raw, err := json.Marshal(payload)
	if err != nil {
		return detail
	}
	return string(raw)
}

// resolveAttackDuel returns whether the attack beat the defence, plus the duel talent that
// decided it (dribbling/marcatura, or empty). SIP-0208 Phase 3.
func resolveAttackDuel(rng *rand.Rand, atk, def tickStrength, atkTac, defTac teamTactics, atkBonus, atkPressure float64, atkEffort, defEffort int, offsideBackfire bool) (bool, string) {
	p := activeTalentParams()
	atkPlain := (atk.AttScore + atk.CrBonus*0.12) * attackMultForTactic(atkTac) * staffGateMultiplier(atkTac.Staff, "FW") * atkBonus * phasePressureMod(atkPressure) * phaseEffortMod(atkEffort)
	if offsideBackfire {
		atkPlain *= 1.12
	}
	creaBonus := float64(atk.Creativita) * 0.02
	visBonus := float64(atk.Visione) * 0.02
	headingBonus := openPlayHeadingBonus(atk.Colpo, def.Colpo, atk.CrBonus, atk.AttScore, p)
	dribBonus := cappedTalentBonus(atk.Dribbling, p.DribblingPerLevel, p.DribblingCap)
	common := (1.0 + headingBonus) * (1.0 + dribBonus)
	atkCore := atkPlain * (1.0 + creaBonus + visBonus)
	atkForce := atkCore * common
	atkNoDrib := atkCore * (1.0 + headingBonus)
	atkNoColpo := atkCore * (1.0 + dribBonus)
	atkNoVis := atkPlain * (1.0 + creaBonus) * common
	atkNoCrea := atkPlain * (1.0 + visBonus) * common
	defNoMark := (def.DefScore + def.MidScore*0.18) * defMultForTactic(defTac) * markingTrainingMultiplier(defTac, "") * staffGateMultiplier(defTac.Staff, "DF") * phaseEffortMod(defEffort)
	defForce := defNoMark * (1.0 + cappedTalentBonus(def.Marcatura, p.MarkingPerLevel, p.MarkingCap))
	won := duel(rng, atkForce, defForce)
	return won, attackDuelCredit(won, atk.Dribbling, def.Marcatura, atk.Colpo-def.Colpo, atk.Visione, atk.Creativita, headingBonus, atkForce, atkNoDrib, atkNoColpo, atkNoVis, atkNoCrea, defForce, defNoMark, p)
}

// selectAttackLane picks the lane the attack develops on, weighted by the midfield
// lane-selection probabilities (already focus-weighted in the matchup). SIP-0215.
func selectAttackLane(rng *rand.Rand, matchup strengthV2LaneMatchup) string {
	lanes := []string{"l", "c", "r"}
	roll := rng.Float64() * 100.0
	cum := 0.0
	for _, lane := range lanes {
		cum += matchup.Mid[lane].SelectionProbability
		if roll <= cum {
			return lane
		}
	}
	return "c"
}

func laneValueV2(band laneStrengthV2, lane string) float64 {
	switch lane {
	case "l":
		return band.L
	case "r":
		return band.R
	default:
		return band.C
	}
}

// resolveLaneAttackDuel resolves the attack vs defence on the SELECTED lane
// (attacker lane vs the mirrored defending lane). SIP-0215.
//
// att.Attacking / att.Defending come from the v2 profile, which already bakes in
// skills, role-fit, lane-fit (foot), experience, STAFF and readiness. So we must NOT
// re-apply staff, cross or readiness here — that is the double application removed by
// this block. Only the non-profile axes remain: non-lane tactic style, marking/
// catenaccio, pressure, effort, talents and the offside backfire.
func resolveLaneAttackDuel(rng *rand.Rand, att strengthV2LaneDuel, defMidSupport float64, atkTac, defTac teamTactics, atk, def tickStrength, atkBonus, atkPressure float64, atkEffort, defEffort int, offsideBackfire bool) (bool, string) {
	p := activeTalentParams()
	atkPlain := att.Attacking * attackMultForTactic(atkTac) * atkBonus * phasePressureMod(atkPressure) * phaseEffortMod(atkEffort)
	if offsideBackfire {
		atkPlain *= 1.12
	}
	creaBonus := float64(atk.Creativita) * 0.02
	visBonus := float64(atk.Visione) * 0.02
	headingBonus := openPlayHeadingBonus(atk.Colpo, def.Colpo, atk.CrBonus, atk.AttScore, p)
	dribBonus := cappedTalentBonus(atk.Dribbling, p.DribblingPerLevel, p.DribblingCap)
	common := (1.0 + headingBonus) * (1.0 + dribBonus)
	atkCore := atkPlain * (1.0 + creaBonus + visBonus)
	atkForce := atkCore * common
	atkNoDrib := atkCore * (1.0 + headingBonus)
	atkNoColpo := atkCore * (1.0 + dribBonus)
	atkNoVis := atkPlain * (1.0 + creaBonus) * common
	atkNoCrea := atkPlain * (1.0 + visBonus) * common
	defNoMark := (att.Defending + defMidSupport*0.18) * defMultForTactic(defTac) * markingTrainingMultiplier(defTac, att.DefendingLane) * phaseEffortMod(defEffort)
	defForce := defNoMark * (1.0 + cappedTalentBonus(def.Marcatura, p.MarkingPerLevel, p.MarkingCap))
	won := duel(rng, atkForce, defForce)
	return won, attackDuelCredit(won, atk.Dribbling, def.Marcatura, atk.Colpo-def.Colpo, atk.Visione, atk.Creativita, headingBonus, atkForce, atkNoDrib, atkNoColpo, atkNoVis, atkNoCrea, defForce, defNoMark, p)
}

func attackMultForTactic(t teamTactics) float64 {
	level := t.TrainedLevel / 100.0
	switch t.TrainedTactic {
	case "contropiede":
		return 1.0 + level*0.075
	case "palla_bassa":
		return 1.0 + level*0.05
	case "lancio_lungo":
		return 1.0 + level*0.10
	// SIP-0215: ampiezza_fasce / attacco_centrale no longer add a generic attack
	// force here — they now weight LANE SELECTION (strengthV2LaneSelectionWeights),
	// so applying them again would double-count the focus effect.
	default:
		return 1.0
	}
}

func defMultForTactic(t teamTactics) float64 {
	level := t.TrainedLevel / 100.0
	mod := 1.0
	if t.TrainedTactic == "catenaccio" {
		mod += level * 0.12
	}
	return mod
}

// markingTrainingMultiplier mirrors PHP TacticalTrainingHelper::markingMultiplier.
// Empty lane is legacy/no-lane fallback and uses the arithmetic mean of L/C/R.
func markingTrainingMultiplier(t teamTactics, lane string) float64 {
	level := t.ZoneMarkingLevel
	centralDelta, wideDelta := 0.02, 0.06
	if t.ManMarking {
		level = t.ManMarkingLevel
		centralDelta, wideDelta = 0.10, -0.04
	}
	ratio := clampFloat(level, 0, 100) / 100.0
	delta := wideDelta
	if lane == "c" {
		delta = centralDelta
	} else if lane == "" {
		delta = (centralDelta + 2*wideDelta) / 3
	}
	return 1.0 + delta*ratio
}

func resolveShotDuel(rng *rand.Rand, atk, def tickStrength, gkHeightMod float64) (bool, string, string) {
	baseShot, shotPow, baseGK, gkPow := shotTalentPowers(atk, def, gkHeightMod)
	atkRoll, gkRoll := rng.Float64(), rng.Float64()
	scored := atkRoll*math.Max(1, shotPow) > gkRoll*math.Max(1, gkPow)
	credit := decisiveShotTalent(scored, atkRoll, gkRoll, baseShot, shotPow, baseGK, gkPow, atk, def)
	if scored {
		return true, "goal", credit
	}
	if rng.Float64() < 0.55 {
		return false, "gk_save", credit
	}
	return false, "near_miss", ""
}

func resolveOffsideGate(rng *rand.Rand, atkTac, defTac teamTactics) (blocked bool, backfire bool) {
	if !defTac.OffsideTrapActive {
		return false, false
	}
	level := clampFloat(defTac.Fuorigioco, 0, 100)
	longBallPenalty := 0.0
	if atkTac.TrainedTactic == "lancio_lungo" {
		longBallPenalty = atkTac.TrainedLevel / 100.0 * 0.04
	}
	if level >= 50 {
		successChance := clampFloat(0.04+level/100.0*0.10-longBallPenalty, 0.02, 0.14)
		return rng.Float64() < successChance, false
	}
	backfireChance := clampFloat((50.0-level)/50.0*0.10+longBallPenalty, 0.02, 0.16)
	return false, rng.Float64() < backfireChance
}

func duel(rng *rand.Rand, a, b float64) bool {
	a = math.Max(1, a)
	b = math.Max(1, b)
	return rng.Float64()*a > rng.Float64()*b
}

// emitTalentEvent inserts a dedicated SIP-0208 Phase 3 talent chronicle event and broadcasts it.
func (e *MatchEngine) emitTalentEvent(fixtureID int, state models.MatchState, evType, side, code string, holder talentHolder, desc string) {
	det := fmt.Sprintf(`{"description":%q,"talent":%q,"player_name":%q,"talent_level":%d}`, desc, code, holder.Name, holder.Level)
	evID, err := e.commitAuxiliaryEvent("INSERT INTO match_event (fixture_id, minute, type, team_side, player_id, detail) VALUES (?, ?, ?, ?, ?, ?)",
		fixtureID, state.CurrentMinute, evType, side, holder.PlayerID, det)
	if err != nil {
		return
	}
	streamCommentary := envBool("GM_COMMENTARY_STREAM_ENABLED", true) && strings.TrimSpace(desc) != ""
	e.broadcast(fixtureID, streamPayload{
		"type":              "event",
		"id":                evID,
		"minute":            state.CurrentMinute,
		"event_type":        evType,
		"team_side":         side,
		"description":       desc,
		"home_score":        state.HomeScore,
		"away_score":        state.AwayScore,
		"talent":            code,
		"player_name":       holder.Name,
		"talent_level":      holder.Level,
		"commentary_stream": streamCommentary,
	})
	if streamCommentary {
		e.streamTemplateEventAsync(fixtureID, evID, evType, state.CurrentMinute, side, desc, 0)
	}
}

func phasePressureMod(v float64) float64 {
	return clampFloat(v, 0.90, 1.15)
}

func phaseEffortMod(effort int) float64 {
	return 0.92 + clampFloat(float64(effort), 0, 100)/100.0*0.16
}

func (e *MatchEngine) withTeamActionTalents(out tickStrength, fixtureID int, side string) tickStrength {
	tal := e.teamActionTalents(fixtureID, side)
	out.Finalizzazione = tal["finalizzazione"]
	out.Freddezza = tal["freddezza"]
	out.Riflessi = tal["riflessi"]
	out.Dribbling = tal["dribbling"]
	out.Marcatura = tal["marcatura"]
	out.Velocita = tal["velocita"]
	out.Creativita = tal["creativita"]
	out.Visione = tal["visione"]
	out.Colpo = tal["colpo_di_testa"]
	return out
}

func tickStrengthFromStrengthProfileV2(profile strengthProfileV2) tickStrength {
	return tickStrength{
		MidScore: profile.Mid.Overall,
		AttScore: profile.Att.Overall,
		DefScore: profile.Def.Overall,
		ShotPow:  profile.Shot,
		GKPow:    profile.GK,
		CrBonus:  profile.Cross,
	}
}

// teamSetPieceMod returns a goal-probability multiplier in [1.0, 1.06] based on the
// best skill_cp in the team's active XI. Parity: PHP FormationRoleHelper::precisionCapForSetPiece (SIP-0075).
func (e *MatchEngine) teamSetPieceMod(teamID, fixtureID int) float64 {
	if teamID <= 0 {
		return 1.0
	}
	var maxSkillCp int
	err := e.DB.Get(&maxSkillCp,
		`SELECT COALESCE(MAX(p.skill_cp), 0)
		 FROM formation f
		 JOIN formation_slot fs ON fs.formation_id = f.id
		 JOIN player p ON p.id = fs.player_id
		 WHERE f.team_id = ? AND `+e.formationSelectionCondition(fixtureID)+` AND fs.player_id IS NOT NULL`,
		teamID)
	if err != nil || maxSkillCp == 0 {
		return 1.0
	}
	// 14% of shots are set pieces; skill_cp 100 → +30% precision cap → ~4.2% extra conversion
	return 1.0 + float64(maxSkillCp)/100.0*0.06
}

// pressureAsymmetricCap returns the asymmetric pressure cap based on score gap (SIP-0199).
func pressureAsymmetricCap(scoreSelf, scoreOpponent int) float64 {
	lead := scoreSelf - scoreOpponent
	switch {
	case lead <= -2:
		return 1.45
	case lead == -1:
		return 1.30
	case lead == 0:
		return 1.18
	case lead == 1:
		return 1.08
	default: // >= 2
		return 1.03
	}
}

func (e *MatchEngine) pressureGoalMod(fixtureID int, side string, minute int, homeScore int, awayScore int) float64 {
	var dangerous, attacks, setPieces int
	_ = e.DB.Get(&dangerous,
		`SELECT COUNT(*)
		 FROM match_event
		 WHERE fixture_id = ? AND team_side = ? AND type IN ('near_miss','gk_save')`,
		fixtureID, side)
	_ = e.DB.Get(&attacks,
		`SELECT COUNT(*)
		 FROM match_event
		 WHERE fixture_id = ? AND team_side = ? AND type = 'attack_attempt'`,
		fixtureID, side)
	_ = e.DB.Get(&setPieces,
		`SELECT COUNT(*)
		 FROM match_event
		 WHERE fixture_id = ? AND team_side = ? AND type IN ('corner','freekick','penalty_awarded')`,
		fixtureID, side)

	bonus := float64(dangerous)*0.08 + float64(attacks)*0.02 + float64(setPieces)*0.10
	if minute >= 60 {
		bonus += float64(minute-59) * 0.004
	}
	if homeScore+awayScore == 0 {
		if minute >= 55 {
			bonus += 0.12
		}
		if minute >= 75 {
			bonus += 0.18
		}
	}
	var scoreSelf, scoreOpponent int
	if side == "home" {
		scoreSelf, scoreOpponent = homeScore, awayScore
	} else {
		scoreSelf, scoreOpponent = awayScore, homeScore
	}
	cap := pressureAsymmetricCap(scoreSelf, scoreOpponent)
	return clampFloat(1.0+bonus, 1.0, cap)
}

// freshnessGoalMod converts average freshness (0–100) into a goal modifier (SIP-0199).
func freshnessGoalMod(avgFreshness int) float64 {
	f := float64(avgFreshness)
	switch {
	case f >= 50:
		return clampFloat(0.96+(f-50)/50*0.08, 0.96, 1.04)
	case f >= 30:
		return clampFloat(0.90+(f-30)/20*0.06, 0.90, 0.96)
	default: // < 30 — Stamina Cliff hard floor
		return 0.90
	}
}

func effectiveEffort(declaredEffort, lead int) int {
	eff := declaredEffort
	if eff < 0 {
		eff = 0
	}
	if eff > 100 {
		eff = 100
	}
	if lead >= 4 && eff > 45 {
		return 45
	}
	if lead >= 3 && eff > 60 {
		return 60
	}
	return eff
}

func eventPaceMod(effort int) float64 {
	return clampFloat(0.90+float64(effort)/100*0.20, 0.90, 1.10)
}

// applyEffortDecay — SIP-0201: reduces effectiveEffort after minute 60 based on live freshness.
// Applied after gestione tattica cap (SIP-0199). Floor 30.
// Divisor=30 maps the 60-90' window to [0,1]; coefficient=0.50 gives ~20% decay at 80' with freshness 40%.
func applyEffortDecay(eff, minute, avgFreshness int) int {
	if minute <= 60 {
		return eff
	}
	progress := math.Min(1.0, float64(minute-60)/30.0)
	fatigueFactor := 1.0 - float64(avgFreshness)/100.0
	decayFactor := 1.0 - progress*fatigueFactor*0.50
	decayed := int(math.Round(float64(eff) * decayFactor))
	if decayed < 30 {
		decayed = 30
	}
	return decayed
}

func strengthGoalMod(attackingStrength, defendingStrength float64) float64 {
	return clampFloat(1+(attackingStrength-defendingStrength)*0.006, 0.82, 1.18)
}

// strengthGoalModFull extends strengthGoalMod with a midfield possession gate (SIP-0204).
// Midfield controls how many attack opportunities are created; att-vs-def controls quality.
// midWeight models possession share: equal teams → 0.50; +50 mid gap → cap 0.65.
// Result multiplied by 2 to normalise [0.35,0.65] → [0.70,1.30].
func strengthGoalModFull(myAtt, myMid, theirDef, theirMid float64) float64 {
	midGap := myMid - theirMid
	midWeight := clampFloat(0.50+midGap*0.003, 0.35, 0.65)
	attMod := strengthGoalMod(myAtt, theirDef)
	return clampFloat(midWeight*2.0*attMod, 0.70, 1.30)
}

func normalizedZoneRole(zone int) string {
	row := normalizedZoneRow(zone)
	switch {
	case row == 1:
		return "GK"
	case row >= 2 && row <= 4:
		return "DF"
	case row >= 8 && row <= 10:
		return "FW"
	default:
		return "MF"
	}
}

func normalizedZoneRow(zone int) int {
	forceDisplay := false
	if zone >= 1001 && zone <= 1063 {
		zone -= 1000
		forceDisplay = true
	}
	// SIP-0212: only treat 10/64 as GK for RAW inputs. A stored-display zone decodes
	// to a DISPLAY cell (1-63); display cell 10 is an attacking cell, not the GK zone
	// (display GK is 64, which a stored-display value can never reach). Applying the
	// GK shortcut here dropped a striker into the GK role in teamPhaseStrength.
	if !forceDisplay && (zone == 10 || zone == 64) {
		return 1
	}
	if !forceDisplay {
		row := zone / 10
		lane := zone % 10
		if row >= 2 && row <= 10 && lane >= 1 && lane <= 3 {
			return row
		}
	}
	if zone >= 1 && zone <= 63 {
		legacyRow := ((zone - 1) / 7) + 1
		return 11 - legacyRow
	}
	return 6
}

func roleFitForZone(playerRole, expectedRole string) float64 {
	playerRole = strings.ToUpper(playerRole)
	if playerRole == expectedRole {
		return 1.0
	}
	if expectedRole == "GK" || playerRole == "GK" {
		return 0.18
	}
	switch expectedRole {
	case "DF":
		switch playerRole {
		case "MF":
			return 0.70
		case "FW":
			return 0.40
		case "WG":
			return 0.55
		default:
			return 0.55
		}
	case "MF":
		switch playerRole {
		case "DF", "FW":
			return 0.78
		case "WG":
			return 0.86
		default:
			return 0.70
		}
	case "FW":
		switch playerRole {
		case "MF":
			return 0.80
		case "DF":
			return 0.55
		case "WG":
			return 0.92
		default:
			return 0.70
		}
	default:
		return 0.70
	}
}

func readinessMod(form, freshness, condition float64) float64 {
	form = clampFloat(form, 0, 100) / 100
	freshness = clampFloat(freshness, 0, 100) / 100
	condition = clampFloat(condition, 0, 100) / 100
	formMult := form*0.25 + 0.75
	freshMult := freshness*0.10 + 0.90
	condMult := condition*0.10 + 0.90
	return formMult * freshMult * condMult
}

func zoneWeightedSkill(expectedRole string, p playerSkillRow) float64 {
	switch expectedRole {
	case "GK":
		return p.SkillPo*0.72 + p.SkillDf*0.16 + p.SkillCn*0.12
	case "DF":
		return p.SkillDf*0.46 + p.SkillCn*0.24 + p.SkillPa*0.20 + p.SkillPo*0.10
	case "MF":
		return p.SkillPa*0.32 + p.SkillRg*0.28 + p.SkillCn*0.18 + p.SkillTc*0.14 + p.SkillCr*0.08
	case "FW":
		return p.SkillTr*0.36 + p.SkillTc*0.28 + p.SkillCr*0.20 + p.SkillPa*0.12 + p.SkillRg*0.04
	default:
		return 50
	}
}

type playerSkillRow struct {
	Position  string  `db:"position"`
	SkillPo   float64 `db:"skill_po"`
	SkillDf   float64 `db:"skill_df"`
	SkillCn   float64 `db:"skill_cn"`
	SkillPa   float64 `db:"skill_pa"`
	SkillRg   float64 `db:"skill_rg"`
	SkillTc   float64 `db:"skill_tc"`
	SkillTr   float64 `db:"skill_tr"`
	SkillCr   float64 `db:"skill_cr"`
	SkillCp   float64 `db:"skill_cp"`
	Form      float64 `db:"form"`
	Freshness float64 `db:"freshness"`
	Condition float64 `db:"condition"`
	Age       int     `db:"age"`
	SlotZone  int     `db:"slot_zone"`
}

type teamStrengthProfile struct {
	Overall float64
	GK      float64
	Def     float64
	Mid     float64
	Att     float64
}

// teamStrengthOVR adapts the canonical StrengthProfile v2 to legacy diagnostics.
func (e *MatchEngine) teamStrengthOVR(fixtureID int, side string) teamStrengthProfile {
	profile, err := e.strengthProfileV2ForSide(fixtureID, side, 0, true)
	if err != nil {
		log.Printf("[MATCH %d] warning: StrengthProfile v2 summary unavailable for %s: %v", fixtureID, side, err)
		return teamStrengthProfile{Overall: 50, GK: 50, Def: 50, Mid: 50, Att: 50}
	}
	return teamStrengthProfile{
		Overall: profile.Overall,
		GK:      profile.GK,
		Def:     profile.Def.Overall,
		Mid:     profile.Mid.Overall,
		Att:     profile.Att.Overall,
	}
}

// strengthGoalModPair returns cached formation strength and goal modifiers (SIP-0199).
// Results are cached per fixtureID to avoid per-tick DB queries.
func (e *MatchEngine) strengthGoalModPair(fixtureID int) matchStrengthSnapshot {
	matchStrengthCacheMu.RLock()
	if cached, ok := matchStrengthCache[fixtureID]; ok {
		matchStrengthCacheMu.RUnlock()
		return cached
	}
	matchStrengthCacheMu.RUnlock()

	homeStaff, _ := e.loadStrengthV2StaffProfile(fixtureID, "home")
	awayStaff, _ := e.loadStrengthV2StaffProfile(fixtureID, "away")
	home := e.teamStrengthOVR(fixtureID, "home")
	away := e.teamStrengthOVR(fixtureID, "away")

	snapshot := matchStrengthSnapshot{
		HomeOverall: home.Overall,
		AwayOverall: away.Overall,
		HomeMod:     strengthGoalModFull(home.Att, home.Mid, away.Def, away.Mid),
		AwayMod:     strengthGoalModFull(away.Att, away.Mid, home.Def, home.Mid),
		HomeMid:     home.Mid,
		AwayMid:     away.Mid,
		HomeStaff:   homeStaff,
		AwayStaff:   awayStaff,
	}

	matchStrengthCacheMu.Lock()
	matchStrengthCache[fixtureID] = snapshot
	matchStrengthCacheMu.Unlock()
	return snapshot
}

func (e *MatchEngine) EndMatch(fixtureID int) error {
	return e.withMatchTickLock(fixtureID, func() error { return e.endMatch(fixtureID) })
}

func (e *MatchEngine) endMatch(fixtureID int) error {
	var status int
	if err := e.DB.Get(&status, "SELECT status FROM fixture WHERE id = ?", fixtureID); err != nil {
		return err
	}
	if status == 2 {
		e.clocks.Delete(fixtureID)
		e.spatial.Delete(fixtureID) // SIP-0306 Phase 2: drop the animation layer for a finished fixture
		clearMatchStrengthCache(fixtureID)
		clearFixtureRand(fixtureID)
		return nil
	}
	if status != 1 {
		return fmt.Errorf("fixture %d is not playing", fixtureID)
	}
	// SIP-0199/SIP-0206: clear strength cache for this fixture
	clearMatchStrengthCache(fixtureID)
	defer clearFixtureRand(fixtureID)
	var state models.MatchState
	if err := e.DB.Get(&state, "SELECT * FROM match_state WHERE fixture_id = ?", fixtureID); err != nil {
		return err
	}
	if state.PendingTickEffects != nil {
		plan, err := decodeTickEffects(*state.PendingTickEffects, state)
		if err != nil {
			return err
		}
		effects := plan.orderedEffects()
		pendingAward := isSetPieceAward(effects[len(effects)-1].Kind)
		if err := e.resumeTickEffects(&state, false); err != nil {
			return err
		}
		if pendingAward {
			if _, err := e.resolvePendingSetPiece(fixtureID, &state); err != nil {
				return err
			}
		}
		return e.endMatch(fixtureID)
	}
	// EndMatch can recover in a fresh process, without a preceding playing tick.
	// Preserve the durable period even when phase is already FINISHED.
	e.clocks.Store(fixtureID, matchClock{Version: state.ClockVersion, Minute: state.CurrentMinute,
		Added: state.AddedMinute, End: state.ClockPeriodEnd, Phase: state.Phase})
	var fx struct {
		CompetitionID   int           `db:"competition_id"`
		CompetitionType string        `db:"type"`
		HomeTeamID      int           `db:"home_team_id"`
		AwayTeamID      int           `db:"away_team_id"`
		HomePenalties   sql.NullInt64 `db:"home_penalties"`
		AwayPenalties   sql.NullInt64 `db:"away_penalties"`
	}
	if err := e.DB.Get(&fx, `
		SELECT f.competition_id, c.type, f.home_team_id, f.away_team_id,
		       f.home_penalties, f.away_penalties
		FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		WHERE f.id = ?
	`, fixtureID); err != nil {
		return err
	}

	loc := getLocale(e.fixtureLang(fixtureID))
	fallback := fmt.Sprintf(loc.FullTimeFallback, e.teamName(fixtureID, "home"), state.HomeScore, e.teamName(fixtureID, "away"), state.AwayScore)
	if tpl, ok := e.pickTemplate("full_time", "", deriveGameState(state.HomeScore, state.AwayScore, "home", state.CurrentMinute), state.CurrentMinute, fixtureID, map[string]string{
		"home_team":  e.teamName(fixtureID, "home"),
		"away_team":  e.teamName(fixtureID, "away"),
		"score_home": fmt.Sprintf("%d", state.HomeScore),
		"score_away": fmt.Sprintf("%d", state.AwayScore),
		"minute":     fmt.Sprintf("%d", state.CurrentMinute),
	}); ok {
		fallback = tpl
	}
	detail := fmt.Sprintf(`{"home":%d,"away":%d,"description":%q}`, state.HomeScore, state.AwayScore, fallback)
	if fx.HomePenalties.Valid && fx.AwayPenalties.Valid {
		if e.fixtureLang(fixtureID) == "en-US" {
			fallback += fmt.Sprintf(" Penalties %d-%d.", fx.HomePenalties.Int64, fx.AwayPenalties.Int64)
		} else {
			fallback += fmt.Sprintf(" Rigori %d-%d.", fx.HomePenalties.Int64, fx.AwayPenalties.Int64)
		}
		detail = fmt.Sprintf(`{"home":%d,"away":%d,"home_penalties":%d,"away_penalties":%d,"description":%q}`,
			state.HomeScore, state.AwayScore, fx.HomePenalties.Int64, fx.AwayPenalties.Int64, fallback)
	}

	// SIP-0209 #15: freeze the "as played" average freshness before the tx applies
	// the match freshness cost, so the report keeps this value even after the daily
	// update mutates player.freshness. -1 (no players) is stored as NULL.
	frozenHomeFresh := nullableFreshness(e.avgFreshnessForSide(fixtureID, "home", state.HomeFreshnessSpent))
	frozenAwayFresh := nullableFreshness(e.avgFreshnessForSide(fixtureID, "away", state.AwayFreshnessSpent))

	tx, err := e.DB.Beginx()
	if err != nil {
		return err
	}
	defer tx.Rollback()
	if err = tx.Get(&status, "SELECT status FROM fixture WHERE id = ? FOR UPDATE", fixtureID); err != nil {
		return err
	}
	if status == 2 {
		return nil
	}
	if status != 1 {
		return fmt.Errorf("fixture %d changed status before finalization", fixtureID)
	}
	isAdminTest := fx.CompetitionType == "admin_test"
	// SIP-0319: youth fixtures keep the post-match effects they had in the PHP engine
	// (standings, stats, youth growth, result notification) and nothing else.
	isYouth := fx.CompetitionType == "youth"
	if _, err = tx.Exec("UPDATE fixture SET status = 2, home_score = ?, away_score = ? WHERE id = ?", state.HomeScore, state.AwayScore, fixtureID); err != nil { // 2 = STATUS_FINISHED
		tx.Rollback()
		return err
	}
	if !isAdminTest && !isYouth {
		if err = e.creditMatchRevenueTx(tx, fixtureID); err != nil {
			tx.Rollback()
			return err
		}
	}
	if err = e.savePlayerStatsTx(tx, fixtureID, &state, fx.HomeTeamID, fx.AwayTeamID); err != nil {
		tx.Rollback()
		return err
	}
	var postCommit []func()
	if err = e.applyMatchRatingsTx(tx, fixtureID, state.HomeScore, state.AwayScore, &postCommit); err != nil {
		return err
	}

	if !isAdminTest && !isYouth {
		if err = e.applyFixtureExperienceTx(tx, fixtureID, &state, fx.CompetitionType == "friendly"); err != nil {
			tx.Rollback()
			return err
		}
	}
	if isYouth {
		if err = applyYouthStandingsTx(tx, fixtureID, fx.CompetitionID, fx.HomeTeamID, fx.AwayTeamID, state.HomeScore, state.AwayScore); err != nil {
			tx.Rollback()
			return err
		}
		if err = applyYouthMatchGrowthTx(tx, fixtureID); err != nil {
			tx.Rollback()
			return err
		}
	}
	if !isAdminTest && !isYouth {
		if err = e.applyMatchFreshnessCostTx(tx, fixtureID, state.HomeFreshnessSpent, state.AwayFreshnessSpent, fx.HomeTeamID); err != nil {
			return err
		}
		if err = e.applyPostMatchVitalsTx(tx, fixtureID, state.HomeScore, state.AwayScore); err != nil {
			return err
		}
	}
	if competitionAffectsLeagueStandings(fx.CompetitionType) {
		if err = e.applyStandings(tx, fixtureID, state.HomeScore, state.AwayScore); err != nil {
			tx.Rollback()
			return err
		}
	}
	if competitionServesSuspensions(fx.CompetitionType) {
		if err = e.serveSuspensionsTx(tx, fixtureID, fx.HomeTeamID, fx.AwayTeamID); err != nil {
			tx.Rollback()
			return err
		}
	}
	if _, err = tx.Exec("UPDATE match_state SET phase = 'FINISHED', home_avg_freshness = ?, away_avg_freshness = ? WHERE fixture_id = ?", frozenHomeFresh, frozenAwayFresh, fixtureID); err != nil {
		tx.Rollback()
		return err
	}
	res, err2 := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, 'full_time', 'home', ?)", fixtureID, state.CurrentMinute, detail)
	if err2 != nil {
		tx.Rollback()
		return err2
	}
	eventID, err := res.LastInsertId()
	if err != nil {
		return err
	}
	penaltyWinner := fx.HomePenalties.Valid && fx.AwayPenalties.Valid && fx.HomePenalties.Int64 != fx.AwayPenalties.Int64
	if !isAdminTest && !isYouth && fx.CompetitionType != "friendly" && (state.HomeScore != state.AwayScore || penaltyWinner) {
		winner := fx.HomeTeamID
		if state.AwayScore > state.HomeScore || (state.HomeScore == state.AwayScore && fx.AwayPenalties.Int64 > fx.HomePenalties.Int64) {
			winner = fx.AwayTeamID
		}
		if _, err := tx.Exec(`
			UPDATE team t SET t.coach_rest_available = 1 WHERE t.id = ?
			AND t.user_id IS NOT NULL
			AND EXISTS (SELECT 1 FROM staff s WHERE s.team_id = t.id AND s.role = 'head_coach' AND s.trait = 'rest_day')
		`, winner); err != nil {
			return err
		}
	}
	result, err := tx.Exec("UPDATE match_state SET tick_sequence = tick_sequence + 1, next_tick_at = NULL WHERE fixture_id = ? AND tick_sequence = ?", fixtureID, state.TickSequence)
	if err != nil {
		return err
	}
	changed, err := result.RowsAffected()
	if err != nil {
		return err
	}
	if changed != 1 {
		return errMatchTickStale
	}
	if err = tx.Commit(); err != nil {
		return err
	}
	// Keep the final clock available for all synchronous full-time events,
	// then release fixture caches before giving up the shared fixture lock.
	defer func() {
		e.clocks.Delete(fixtureID)
		e.spatial.Delete(fixtureID) // SIP-0306 Phase 2: drop the animation layer for a finished fixture
		clearMatchStrengthCache(fixtureID)
	}()
	for _, notify := range postCommit {
		e.runNotificationTask(notify)
	}
	e.broadcastEvent(fixtureID, eventID, state.CurrentMinute, "full_time", "home", fallback, state.HomeScore, state.AwayScore, "")

	// SIP-0080: full-time notification for both managers
	ftHome := e.teamName(fixtureID, "home")
	ftAway := e.teamName(fixtureID, "away")
	ftTitle := fmt.Sprintf(loc.FullTimeNotif, ftHome, state.HomeScore, state.AwayScore, ftAway)
	ftTg := fmt.Sprintf(loc.FullTimeNotifTg, ftHome, state.HomeScore, state.AwayScore, ftAway)
	if fx.HomePenalties.Valid && fx.AwayPenalties.Valid {
		penaltySuffix := fmt.Sprintf(" (pens %d-%d)", fx.HomePenalties.Int64, fx.AwayPenalties.Int64)
		if e.fixtureLang(fixtureID) != "en-US" {
			penaltySuffix = fmt.Sprintf(" (rig. %d-%d)", fx.HomePenalties.Int64, fx.AwayPenalties.Int64)
		}
		ftTitle += penaltySuffix
		ftTg += penaltySuffix
	}
	if !isAdminTest {
		scope := e.telegramMatchScope(fixtureID)
		e.notifyMatchAsync(fixtureID, e.teamUserID(fixtureID, "home"), "match", "🏁", ftTitle, "", ftTg, telegramMatchCategory(scope, "results"))
		e.notifyMatchAsync(fixtureID, e.teamUserID(fixtureID, "away"), "match", "🏁", ftTitle, "", ftTg, telegramMatchCategory(scope, "results"))
	}
	if isYouth {
		return nil // SIP-0319: no post-match analysis for youth fixtures
	}

	// SIP-0230: persistent analysis is separate from concise full-time event.
	penaltyScores := make([]int64, 0, 2)
	if fx.HomePenalties.Valid && fx.AwayPenalties.Valid {
		penaltyScores = append(penaltyScores, fx.HomePenalties.Int64, fx.AwayPenalties.Int64)
	}
	analysisFallback := e.buildMatchAnalysisFallback(fixtureID, "full_time_analysis", state.HomeScore, state.AwayScore, penaltyScores...)
	analysisID, analysisErr := e.insertMatchAnalysisEvent(fixtureID, state.CurrentMinute, "full_time_analysis", state.HomeScore, state.AwayScore, analysisFallback, penaltyScores...)
	if analysisErr != nil {
		log.Printf("[MATCH %d] full-time analysis insert failed: %v", fixtureID, analysisErr)
	} else {
		e.broadcastAnalysisEvent(fixtureID, analysisID, state.CurrentMinute, "full_time_analysis", analysisFallback, state.HomeScore, state.AwayScore, penaltyScores...)
	}

	// LLM enrichment for persistent full-time analysis.
	ftLang := e.fixtureLang(fixtureID)
	var prompt string
	penaltyPrompt := ""
	if fx.HomePenalties.Valid && fx.AwayPenalties.Valid {
		penaltyPrompt = fmt.Sprintf(" Penalty shootout result is exactly %d-%d.", fx.HomePenalties.Int64, fx.AwayPenalties.Int64)
		if ftLang != "en-US" {
			penaltyPrompt = fmt.Sprintf(" Risultato esatto ai rigori: %d-%d.", fx.HomePenalties.Int64, fx.AwayPenalties.Int64)
		}
	}
	if ftLang == "en-US" {
		prompt = fmt.Sprintf("Full time. Final score is exactly: %s %d-%d %s.%s Rewrite the base text in one coherent sentence. Do not change winner, score, home/away order, or invent player names. Base text: %q",
			e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away"), penaltyPrompt, fallback)
	} else {
		prompt = fmt.Sprintf("Partita finita. Risultato finale esatto: %s %d-%d %s.%s Riscrivi il testo base in una frase coerente. Non cambiare vincitore, punteggio, ordine casa/trasferta e non inventare nomi giocatori. Testo base: %q",
			e.teamName(fixtureID, "home"), state.HomeScore, state.AwayScore, e.teamName(fixtureID, "away"), penaltyPrompt, fallback)
	}
	if analysisErr == nil {
		e.enrichOrStreamAnalysisAsync(fixtureID, analysisID, "full_time_analysis", state.CurrentMinute, "home", prompt, analysisFallback)
	}

	return nil
}

func (e *MatchEngine) creditMatchRevenueTx(tx *sqlx.Tx, fixtureID int) error {
	var fx struct {
		ID                 int           `db:"id"`
		Status             int           `db:"status"`
		RevenueCredited    int           `db:"revenue_credited"`
		HomeTeamID         int           `db:"home_team_id"`
		AwayTeamID         int           `db:"away_team_id"`
		CompetitionID      int           `db:"competition_id"`
		CompetitionType    string        `db:"competition_type"`
		MatchDate          int64         `db:"match_date"`
		HomeScore          sql.NullInt64 `db:"home_score"`
		AwayScore          sql.NullInt64 `db:"away_score"`
		HomePenalties      sql.NullInt64 `db:"home_penalties"`
		AwayPenalties      sql.NullInt64 `db:"away_penalties"`
		FriendlySpectators sql.NullInt64 `db:"friendly_spectators"`
		AwayName           string        `db:"away_name"`
	}
	if err := tx.Get(&fx, `
		SELECT f.id, f.status, COALESCE(f.revenue_credited, 0) AS revenue_credited,
		       f.home_team_id, f.away_team_id, f.competition_id, f.match_date,
		       f.home_score, f.away_score, f.home_penalties, f.away_penalties,
		       f.friendly_spectators, c.type AS competition_type,
		       COALESCE(at.name, '?') AS away_name
		FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		LEFT JOIN team at ON at.id = f.away_team_id
		WHERE f.id = ?
		FOR UPDATE
	`, fixtureID); err != nil {
		return err
	}
	if fx.Status != 2 || fx.RevenueCredited == 1 {
		return nil
	}
	if fx.CompetitionType == "admin_test" {
		_, err := tx.Exec("UPDATE fixture SET revenue_credited = 1, updated_at = ? WHERE id = ?", time.Now().Unix(), fixtureID)
		return err
	}

	var stadium struct {
		ID                  int `db:"id"`
		Capacity            int `db:"capacity"`
		TicketPrice         int `db:"ticket_price"`
		FriendlyTicketPrice int `db:"friendly_ticket_price"`
		FailureActive       int `db:"failure_active"`
	}
	if err := tx.Get(&stadium, `
		SELECT id, capacity, ticket_price, friendly_ticket_price, COALESCE(failure_active, 0) AS failure_active
		FROM stadium
		WHERE team_id = ?
		LIMIT 1
	`, fx.HomeTeamID); err != nil {
		if err == sql.ErrNoRows {
			_, markErr := tx.Exec("UPDATE fixture SET revenue_credited = 1, updated_at = ? WHERE id = ?", time.Now().Unix(), fixtureID)
			return markErr
		}
		return err
	}

	// SIP-0289 DEP-10: damaged seats are unusable regardless of which side settles
	// the fixture first. Tracked spectator counts (fx.FriendlySpectators) already
	// came from a count that itself used operative capacity when it was recorded,
	// so only the two capacity-driven branches below need it here.
	operativeCapacity, err := operativeStadiumCapacityCore(tx, fx.HomeTeamID, stadium.Capacity)
	if err != nil {
		return err
	}

	revenue := 0
	if fx.CompetitionType == "friendly" && fx.FriendlySpectators.Valid {
		revenue = int(fx.FriendlySpectators.Int64) * stadium.FriendlyTicketPrice
	} else if fx.CompetitionType == "friendly" {
		revenue = calculateGoMatchRevenue(operativeCapacity, stadium.TicketPrice, 0.45, stadium.FailureActive)
	} else {
		attendance, err := e.competitiveAttendanceTx(tx, fx.CompetitionID, fx.HomeTeamID, fx.AwayTeamID, fx.MatchDate)
		if err != nil {
			return err
		}
		revenue = calculateGoMatchRevenue(operativeCapacity, stadium.TicketPrice, attendance, stadium.FailureActive)
	}

	now := time.Now().Unix()
	if revenue > 0 {
		if _, err := tx.Exec("UPDATE team SET budget = budget + ?, updated_at = ? WHERE id = ?", revenue, now, fx.HomeTeamID); err != nil {
			return err
		}
		if _, err := tx.Exec("UPDATE stadium SET season_revenue = season_revenue + ?, updated_at = ? WHERE id = ?", revenue, now, stadium.ID); err != nil {
			return err
		}
		// Issue #83: written in the home manager's saved language, as the PHP side does.
		var lang string
		if err := tx.Get(&lang, "SELECT COALESCE(u.language, 'it-IT') FROM team t LEFT JOIN user u ON u.id = t.user_id WHERE t.id = ?", fx.HomeTeamID); err != nil {
			lang = "it-IT"
		}
		desc := matchRevenueDescription(lang, fx.AwayName)
		if _, err := tx.Exec(`
			INSERT INTO team_transaction (team_id, wallet, category, amount, description, created_at)
			VALUES (?, 'budget', 'match_revenue', ?, ?, ?)
		`, fx.HomeTeamID, revenue, desc, now); err != nil {
			return err
		}
	}

	// SIP-0221: pay the winner's sponsor win bonus. Runs in the same transaction and
	// under the same revenue_credited idempotency gate, so it is paid exactly once.
	bonusHomeScore, bonusAwayScore := fx.HomeScore, fx.AwayScore
	if bonusHomeScore.Valid && bonusAwayScore.Valid && bonusHomeScore.Int64 == bonusAwayScore.Int64 &&
		fx.HomePenalties.Valid && fx.AwayPenalties.Valid {
		bonusHomeScore = fx.HomePenalties
		bonusAwayScore = fx.AwayPenalties
	}
	if err := e.creditSponsorWinBonusTx(tx, fx.CompetitionType, fx.HomeTeamID, fx.AwayTeamID, bonusHomeScore, bonusAwayScore, fx.MatchDate); err != nil {
		return err
	}

	// SIP-0222: hand post-match rewards (weekly result missions + achievements) back to
	// PHP, which owns that logic. Emitting the event here — once, in the finish tx — means
	// official fixtures finally credit those rewards, which only the dead PHP tick used to.
	if err := e.enqueueMatchRewardsEventTx(tx, fixtureID, fx.HomeTeamID, fx.AwayTeamID, fx.CompetitionType); err != nil {
		return err
	}

	_, err = tx.Exec("UPDATE fixture SET revenue_credited = 1, updated_at = ? WHERE id = ?", now, fixtureID)
	return err
}

// enqueueMatchRewardsEventTx drops a match.rewards event for the orchestrator to hand to
// PHP. Official fixtures grant result missions; friendlies grant activity/young-player
// missions only. Youth/admin tests grant nothing. CPU-vs-CPU games are skipped.
func (e *MatchEngine) enqueueMatchRewardsEventTx(tx *sqlx.Tx, fixtureID, homeTeamID, awayTeamID int, competitionType string) error {
	switch competitionType {
	case "admin_test", "youth":
		return nil
	}

	var humans int
	if err := tx.Get(&humans,
		"SELECT COUNT(*) FROM team WHERE id IN (?, ?) AND is_cpu = 0 AND user_id IS NOT NULL",
		homeTeamID, awayTeamID); err != nil {
		return err
	}
	if humans == 0 {
		return nil
	}

	now := time.Now().Unix()
	_, err := tx.Exec(`
		INSERT INTO orchestrator_event
			(event_type, aggregate_type, aggregate_id, status, attempts, available_at, created_at)
		VALUES ('match.rewards', 'fixture', ?, 'pending', 0, ?, ?)
	`, fixtureID, now, now)
	return err
}

// creditSponsorWinBonusTx credits the winning team's active-sponsor win bonus for an
// official competitive fixture. SIP-0221: the win_bonus was defined and shown to the
// user but never actually paid — there was no post-match trigger. Exhibitions
// (friendly), youth and admin_test fixtures pay nothing; draws pay nothing (there is
// no draw_bonus column). If the winner has no sponsor active at match time, or the
// bonus is zero, it is a silent no-op.
func (e *MatchEngine) creditSponsorWinBonusTx(tx *sqlx.Tx, competitionType string, homeTeamID, awayTeamID int, homeScore, awayScore sql.NullInt64, matchDate int64) error {
	switch competitionType {
	case "friendly", "admin_test", "youth":
		return nil
	}
	if !homeScore.Valid || !awayScore.Valid || homeScore.Int64 == awayScore.Int64 {
		return nil
	}
	winner := homeTeamID
	if awayScore.Int64 > homeScore.Int64 {
		winner = awayTeamID
	}

	// Sponsor active at the date of the match; latest signed contract wins ties.
	var bonus int
	err := tx.Get(&bonus, `
		SELECT s.win_bonus
		FROM team_sponsor ts
		JOIN sponsor s ON s.id = ts.sponsor_id
		WHERE ts.team_id = ?
		  AND ts.signed_at <= ?
		  AND ? < ts.ends_at
		ORDER BY ts.signed_at DESC
		LIMIT 1
	`, winner, matchDate, matchDate)
	if err != nil {
		if err == sql.ErrNoRows {
			return nil
		}
		return err
	}
	if bonus <= 0 {
		return nil
	}

	now := time.Now().Unix()
	if _, err := tx.Exec("UPDATE team SET budget = budget + ?, updated_at = ? WHERE id = ?", bonus, now, winner); err != nil {
		return err
	}
	_, err = tx.Exec(`
		INSERT INTO team_transaction (team_id, wallet, category, amount, description, created_at)
		VALUES (?, 'budget', 'sponsor_bonus', ?, 'Bonus vittoria sponsor', ?)
	`, winner, bonus, now)
	return err
}

// matchRevenueDescription mirrors the PHP catalogue entry 'Match revenue vs {team}'.
func matchRevenueDescription(lang, awayName string) string {
	if lang == "en-US" {
		return fmt.Sprintf("Match revenue vs %s", awayName)
	}
	return fmt.Sprintf("Incasso partita contro %s", awayName)
}

func calculateGoMatchRevenue(capacity, ticketPrice int, attendance float64, failureActive int) int {
	if attendance < 0 {
		attendance = 0
	}
	if attendance > 1 {
		attendance = 1
	}
	revenue := int(float64(capacity) * attendance * float64(ticketPrice))
	if failureActive > 0 {
		penalty := envFloat("GM_STADIUM_FAILURE_REVENUE_PENALTY", 0.25)
		revenue = int(math.Round(float64(revenue) * (1 - penalty)))
	}
	if revenue < 0 {
		return 0
	}
	return revenue
}

func envFloat(key string, defaultVal float64) float64 {
	raw := strings.TrimSpace(os.Getenv(key))
	if raw == "" {
		return defaultVal
	}
	v, err := strconv.ParseFloat(raw, 64)
	if err != nil {
		return defaultVal
	}
	return v
}

// attendanceFromContext is the pure formula behind the competitive attendance factor: given each
// team's league position (0 = unknown/not in the standing yet), the standing size, and how far the
// season has progressed, returns the same 0.10..1.0 factor competitiveAttendanceTx has always
// computed. Extracted (SIP-0264 audit, 2026-09-23) so it's unit-testable without a DB and so the
// pre-match spectator narration (BuildPreMatchPayload) can share the exact same math the real
// revenue crediting uses, instead of an unrelated random number — see competitiveAttendanceCore.
func attendanceFromContext(homePos, awayPos, totalTeams, roundsPlayed, totalRounds int) float64 {
	base := 0.60
	if totalTeams > 0 {
		if homePos > 0 {
			posRatio := 1 - (float64(homePos-1) / math.Max(1, float64(totalTeams-1)))
			base += (posRatio - 0.5) * 0.30
		}
		if awayPos > 0 {
			awayRatio := 1 - (float64(awayPos-1) / math.Max(1, float64(totalTeams-1)))
			base += (awayRatio - 0.5) * 0.20
		}
	}
	if totalRounds > 0 {
		progress := float64(roundsPlayed) / float64(totalRounds)
		if progress <= 0.10 {
			base += 0.12
		} else if progress >= 0.90 {
			base += 0.18
		}
	}
	if base < 0.10 {
		return 0.10
	}
	if base > 1.0 {
		return 1.0
	}
	return base
}

// sqlxGetter is the minimal subset of *sqlx.DB / *sqlx.Tx that competitiveAttendanceCore needs, so
// the SAME query logic runs inside the revenue-crediting transaction and standalone (pre-match
// narration) without duplicating it.
type sqlxGetter interface {
	Get(dest interface{}, query string, args ...interface{}) error
	Select(dest interface{}, query string, args ...interface{}) error
}

// operativeStadiumCapacityCore mirrors Stadium::operativeCapacity() (PHP, SIP-0289
// DEP-10): built capacity minus seats a post-match damage incident has made
// unusable (active or still under repair). Shares sqlxGetter with
// competitiveAttendanceCore so the exact same query runs inside the revenue-crediting
// transaction and in the standalone pre-match narration.
//
// Before this, creditMatchRevenueTx credited official-match revenue on raw stadium
// capacity: the PHP-side fix (Stadium::operativeCapacity(), MatchRevenueService)
// never reached the Go worker, which settles most official fixtures first (it ticks
// matches live; PHP's periodic sweep only catches whatever Go has not already
// claimed via the shared revenue_credited flag).
func operativeStadiumCapacityCore(q sqlxGetter, teamID, capacity int) (int, error) {
	var damaged int
	if err := q.Get(&damaged, `
		SELECT COALESCE(SUM(seats_damaged), 0)
		FROM stadium_damage_incident
		WHERE team_id = ? AND status IN ('active', 'repairing')
	`, teamID); err != nil {
		return 0, err
	}
	operative := capacity - damaged
	if operative < 0 {
		return 0, nil
	}
	return operative, nil
}

func competitiveAttendanceCore(q sqlxGetter, competitionID, homeTeamID, awayTeamID int, matchDate int64) (float64, error) {
	var rows []struct {
		TeamID int `db:"team_id"`
	}
	if err := q.Select(&rows, `
		SELECT team_id
		FROM standing
		WHERE competition_id = ?
		ORDER BY points DESC, (goals_for - goals_against) DESC, goals_for DESC, team_id ASC
	`, competitionID); err != nil {
		return 0, err
	}

	totalTeams := len(rows)
	position := map[int]int{}
	for i, row := range rows {
		position[row.TeamID] = i + 1
	}

	totalRounds := 0
	if err := q.Get(&totalRounds, "SELECT COUNT(*) FROM fixture WHERE competition_id = ?", competitionID); err != nil {
		return 0, err
	}
	roundsPlayed := 0
	if err := q.Get(&roundsPlayed, "SELECT COUNT(*) FROM fixture WHERE competition_id = ? AND status = 2 AND match_date <= ?", competitionID, matchDate); err != nil {
		return 0, err
	}

	return attendanceFromContext(position[homeTeamID], position[awayTeamID], totalTeams, roundsPlayed, totalRounds), nil
}

// competitiveAttendanceTx is the revenue-crediting entry point (runs inside the credit transaction).
// Behavior is byte-for-byte unchanged from before this was extracted: same queries, same formula.
func (e *MatchEngine) competitiveAttendanceTx(tx *sqlx.Tx, competitionID, homeTeamID, awayTeamID int, matchDate int64) (float64, error) {
	return competitiveAttendanceCore(tx, competitionID, homeTeamID, awayTeamID, matchDate)
}

func (e *MatchEngine) applyStandings(tx *sqlx.Tx, fixtureID int, homeScore, awayScore int) error {
	var fixture struct {
		CompetitionID   int
		HomeTeamID      int
		AwayTeamID      int
		CompetitionType string
	}

	err := tx.QueryRow(`
		SELECT f.competition_id, f.home_team_id, f.away_team_id, c.type
		FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		WHERE f.id = ?
	`, fixtureID).Scan(&fixture.CompetitionID, &fixture.HomeTeamID, &fixture.AwayTeamID, &fixture.CompetitionType)
	if err != nil {
		return err
	}

	if !competitionAffectsLeagueStandings(fixture.CompetitionType) {
		return nil
	}

	if err := updateStandingTx(tx, fixture.CompetitionID, fixture.HomeTeamID, homeScore, awayScore); err != nil {
		return err
	}
	return updateStandingTx(tx, fixture.CompetitionID, fixture.AwayTeamID, awayScore, homeScore)
}

type playerStatRow struct {
	TeamID          int
	Goals           int
	Assists         int
	YellowCards     int
	RedCards        int
	MinutesPlayed   int
	PenaltiesScored int
	PenaltiesMissed int
	Saves           int
	CleanSheet      int
}

func (e *MatchEngine) blankPlayerStatRow(teamID int) *playerStatRow {
	return &playerStatRow{
		TeamID:          teamID,
		Goals:           0,
		Assists:         0,
		YellowCards:     0,
		RedCards:        0,
		MinutesPlayed:   0,
		PenaltiesScored: 0,
		PenaltiesMissed: 0,
		Saves:           0,
		CleanSheet:      0,
	}
}

// OnPitchSQL is the ONE rule for "is this slot on the pitch", shared by the engine and the
// CPU-formation safety net. It used to be duplicated in main.go with a hand-copied variant
// that had drifted — the copy omitted the GK display zone (64), so a valid XI counted as 10
// starters and the safety net wrongly rebuilt it as 4-4-2, destroying the coach's module.
// One rule, one place: the count the engine plays with is the count the safety net checks.
func OnPitchSQL(column string) string {
	// Includes the GK display zone (64) and the stored-display encoding (offset +1000,
	// range 1001-1063) used by the PHP frontend, alongside the canonical zones.
	return fmt.Sprintf("(((%s = 10) OR ((%s BETWEEN 20 AND 103) AND (MOD(%s,10) BETWEEN 1 AND 3))) OR (%s BETWEEN 1 AND 63) OR (%s = 64) OR (%s BETWEEN 1001 AND 1063))", column, column, column, column, column, column)
}

func normalizeToCurrentZone(zone int) int {
	if zone == 64 {
		return 10
	}
	// Current zones: GK=10 or row*10+lane where row 2..10, lane 1..3
	if zone == 10 {
		return 10
	}
	row := zone / 10
	lane := zone % 10
	if row >= 2 && row <= 10 && lane >= 1 && lane <= 3 {
		return zone
	}
	// Legacy zones 1..63
	if zone >= 1 && zone <= 63 {
		legacyRow := ((zone - 1) / 7) + 1
		legacyCol := ((zone - 1) % 7) + 1
		newRow := 11 - legacyRow
		newLane := 2
		if legacyCol <= 2 {
			newLane = 1
		} else if legacyCol >= 6 {
			newLane = 3
		}
		if newRow < 2 {
			newRow = 2
		}
		if newRow > 10 {
			newRow = 10
		}
		return newRow*10 + newLane
	}
	return 62
}

func toDisplayZone(zone int) int {
	if zone == 64 || zone == 10 {
		return 64
	}
	n := normalizeToCurrentZone(zone)
	if n == 10 {
		return 64
	}
	// If already current, map row/lane to legacy col/row.
	row := n / 10
	lane := n % 10
	if row >= 2 && row <= 10 && lane >= 1 && lane <= 3 {
		legacyRow := 11 - row
		legacyCol := 4
		if lane == 1 {
			legacyCol = 2
		} else if lane == 3 {
			legacyCol = 6
		}
		return ((legacyRow - 1) * 7) + legacyCol
	}
	if zone >= 1 && zone <= 63 {
		return zone
	}
	return 32
}

func zoneToQuadrant(zone int) string {
	n := normalizeToCurrentZone(zone)
	if n == 10 {
		return "gk"
	}
	row := n / 10
	lane := n % 10
	band := "mid"
	switch {
	case row >= 2 && row <= 4:
		band = "def"
	case row >= 8 && row <= 10:
		band = "att"
	}
	side := "c"
	if lane == 1 {
		side = "l"
	} else if lane == 3 {
		side = "r"
	}
	return band + "_" + side
}

func (e *MatchEngine) savePlayerStatsTx(tx *sqlx.Tx, fixtureID int, state *models.MatchState, homeTeamID, awayTeamID int) error {
	stats := map[int]*playerStatRow{}
	ensure := func(playerID int, teamID int) *playerStatRow {
		if s, ok := stats[playerID]; ok {
			return s
		}
		s := e.blankPlayerStatRow(teamID)
		stats[playerID] = s
		return s
	}

	// Goals
	type goalRow struct {
		PlayerID *int   `db:"player_id"`
		TeamSide string `db:"team_side"`
		Detail   string `db:"detail"`
	}
	var goals []goalRow
	if err := e.DB.Select(&goals, "SELECT player_id, team_side, detail FROM match_event WHERE fixture_id = ? AND type = 'goal'", fixtureID); err != nil {
		return err
	}
	for _, g := range goals {
		if g.PlayerID == nil || *g.PlayerID <= 0 {
			continue
		}
		teamID := awayTeamID
		if g.TeamSide == "home" {
			teamID = homeTeamID
		}
		row := ensure(*g.PlayerID, teamID)
		row.Goals++
		if strings.Contains(strings.ToLower(g.Detail), `"origin":"penalty"`) || strings.Contains(strings.ToLower(g.Detail), `"reason":"penalty"`) {
			row.PenaltiesScored++
		}

		var detail map[string]interface{}
		if err := json.Unmarshal([]byte(g.Detail), &detail); err == nil {
			assistID := intFromAny(detail["assister_id"])
			if assistID > 0 && assistID != *g.PlayerID {
				ensure(assistID, teamID).Assists++
			}
		}
	}

	// Cards. Friendly cards are ignored even if old events exist.
	if e.fixtureCompetitionType(fixtureID) != "friendly" {
		type cardRow struct {
			PlayerID *int   `db:"player_id"`
			TeamSide string `db:"team_side"`
			Type     string `db:"type"`
		}
		var cards []cardRow
		if err := e.DB.Select(&cards, "SELECT player_id, team_side, type FROM match_event WHERE fixture_id = ? AND type IN ('yellow_card','red_card')", fixtureID); err != nil {
			return err
		}
		for _, c := range cards {
			if c.PlayerID == nil || *c.PlayerID <= 0 {
				continue
			}
			teamID := awayTeamID
			if c.TeamSide == "home" {
				teamID = homeTeamID
			}
			row := ensure(*c.PlayerID, teamID)
			if c.Type == "yellow_card" {
				row.YellowCards++
			} else if c.Type == "red_card" {
				row.RedCards++
			}
		}
	}

	// GK saves
	type saveRow struct {
		PlayerID *int `db:"player_id"`
	}
	var saves []saveRow
	if err := e.DB.Select(&saves, "SELECT player_id FROM match_event WHERE fixture_id = ? AND type = 'gk_save' AND player_id IS NOT NULL", fixtureID); err != nil {
		return err
	}
	for _, s := range saves {
		if s.PlayerID == nil || *s.PlayerID <= 0 {
			continue
		}
		var teamID int
		if err := e.DB.Get(&teamID, "SELECT team_id FROM player WHERE id = ? LIMIT 1", *s.PlayerID); err != nil {
			continue
		}
		row := ensure(*s.PlayerID, teamID)
		row.Saves++
	}

	// Missed penalties: the column existed but was never filled by the Go engine.
	// SIP-0319: the PHP youth engine counted them, so youth stats stay the same.
	type missRow struct {
		PlayerID *int   `db:"player_id"`
		TeamSide string `db:"team_side"`
	}
	var misses []missRow
	if err := e.DB.Select(&misses, "SELECT player_id, team_side FROM match_event WHERE fixture_id = ? AND type = 'penalty_miss' AND player_id IS NOT NULL", fixtureID); err != nil {
		return err
	}
	for _, m := range misses {
		if m.PlayerID == nil || *m.PlayerID <= 0 {
			continue
		}
		teamID := awayTeamID
		if m.TeamSide == "home" {
			teamID = homeTeamID
		}
		ensure(*m.PlayerID, teamID).PenaltiesMissed++
	}

	homeMinutes := e.computeMinutesPlayedForSideTx(tx, fixtureID, state.HomeFormationID, homeTeamID, "home")
	awayMinutes := e.computeMinutesPlayedForSideTx(tx, fixtureID, state.AwayFormationID, awayTeamID, "away")
	for pid, mins := range homeMinutes {
		row := ensure(pid, homeTeamID)
		row.MinutesPlayed = mins
	}
	for pid, mins := range awayMinutes {
		row := ensure(pid, awayTeamID)
		row.MinutesPlayed = mins
	}

	// Clean sheet
	for pid, row := range stats {
		if row.MinutesPlayed <= 0 {
			continue
		}
		var p struct {
			Position string `db:"position"`
			TeamID   int    `db:"team_id"`
		}
		if err := e.DB.Get(&p, "SELECT position, team_id FROM player WHERE id = ? LIMIT 1", pid); err != nil {
			continue
		}
		if strings.ToUpper(p.Position) != "GK" {
			continue
		}
		conceded := state.HomeScore
		if p.TeamID == homeTeamID {
			conceded = state.AwayScore
		}
		if conceded == 0 {
			row.CleanSheet = 1
		}
	}

	now := time.Now().Unix()
	for pid, s := range stats {
		if _, err := tx.Exec(`
			INSERT INTO player_stat
			    (fixture_id, player_id, team_id, goals, assists, yellow_cards, red_cards, minutes_played, penalties_scored, penalties_missed, saves, clean_sheet, created_at)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE
			    goals = VALUES(goals),
			    assists = VALUES(assists),
			    yellow_cards = VALUES(yellow_cards),
			    red_cards = VALUES(red_cards),
			    minutes_played = VALUES(minutes_played),
			    penalties_scored = VALUES(penalties_scored),
			    penalties_missed = VALUES(penalties_missed),
			    saves = VALUES(saves),
			    clean_sheet = VALUES(clean_sheet)
		`, fixtureID, pid, s.TeamID, s.Goals, s.Assists, s.YellowCards, s.RedCards, s.MinutesPlayed, s.PenaltiesScored, s.PenaltiesMissed, s.Saves, s.CleanSheet, now); err != nil {
			return err
		}
	}
	return nil
}

func (e *MatchEngine) extractLineupPlayerIDsTx(tx *sqlx.Tx, formationID int, teamID int) []int {
	if formationID > 0 {
		q := fmt.Sprintf("SELECT DISTINCT player_id FROM formation_slot WHERE formation_id = ? AND player_id IS NOT NULL AND %s ORDER BY player_id ASC", OnPitchSQL("zone"))
		rows, err := tx.Query(q, formationID)
		if err == nil {
			defer rows.Close()
			out := make([]int, 0, 16)
			for rows.Next() {
				var pid int
				if err2 := rows.Scan(&pid); err2 == nil && pid > 0 {
					out = append(out, pid)
				}
			}
			if len(out) > 0 {
				return out
			}
		}
	}

	fallback := []int{}
	if err := e.DB.Select(&fallback, "SELECT id FROM player WHERE team_id = ? ORDER BY general_skill DESC, id ASC LIMIT 11", teamID); err == nil {
		return fallback
	}
	return []int{}
}

type minuteAction struct {
	Minute int
	Kind   string
	Out    int
	In     int
	Pid    int
}

func (e *MatchEngine) computeMinutesPlayedForSideTx(tx *sqlx.Tx, fixtureID int, formationIDPtr *int, teamID int, side string) map[int]int {
	formationID := 0
	if formationIDPtr != nil {
		formationID = *formationIDPtr
	}
	finalLineup := e.extractLineupPlayerIDsTx(tx, formationID, teamID)

	type subRow struct {
		Minute int    `db:"minute"`
		Detail string `db:"detail"`
	}
	var subRows []subRow
	_ = e.DB.Select(&subRows, "SELECT minute, detail FROM match_event WHERE fixture_id = ? AND type = 'substitution' AND team_side = ? ORDER BY minute ASC, id ASC", fixtureID, side)

	initial := append([]int{}, finalLineup...)
	for i := len(subRows) - 1; i >= 0; i-- {
		var d map[string]interface{}
		_ = json.Unmarshal([]byte(subRows[i].Detail), &d)
		outID := intFromAny(d["out"])
		inID := intFromAny(d["in"])
		if inID > 0 {
			tmp := make([]int, 0, len(initial))
			for _, id := range initial {
				if id != inID {
					tmp = append(tmp, id)
				}
			}
			initial = tmp
		}
		if outID > 0 && !containsInt(initial, outID) {
			initial = append(initial, outID)
		}
	}

	activeSince := map[int]int{}
	minutes := map[int]int{}
	for _, pid := range initial {
		if pid <= 0 {
			continue
		}
		activeSince[pid] = 0
		minutes[pid] = 0
	}

	actions := make([]minuteAction, 0, len(subRows)+4)
	for _, sub := range subRows {
		var d map[string]interface{}
		_ = json.Unmarshal([]byte(sub.Detail), &d)
		actions = append(actions, minuteAction{
			Minute: clampInt(sub.Minute, 0, 90),
			Kind:   "sub",
			Out:    intFromAny(d["out"]),
			In:     intFromAny(d["in"]),
		})
	}

	type redRow struct {
		Minute   int  `db:"minute"`
		PlayerID *int `db:"player_id"`
	}
	var redRows []redRow
	_ = e.DB.Select(&redRows, "SELECT minute, player_id FROM match_event WHERE fixture_id = ? AND type = 'red_card' AND team_side = ? ORDER BY minute ASC, id ASC", fixtureID, side)
	for _, rr := range redRows {
		if rr.PlayerID == nil || *rr.PlayerID <= 0 {
			continue
		}
		actions = append(actions, minuteAction{
			Minute: clampInt(rr.Minute, 0, 90),
			Kind:   "red",
			Pid:    *rr.PlayerID,
		})
	}

	sort.Slice(actions, func(i, j int) bool {
		if actions[i].Minute == actions[j].Minute {
			return actions[i].Kind < actions[j].Kind
		}
		return actions[i].Minute < actions[j].Minute
	})

	for _, a := range actions {
		m := a.Minute
		if a.Kind == "sub" {
			if a.Out > 0 {
				if since, ok := activeSince[a.Out]; ok {
					minutes[a.Out] += maxInt(0, m-since)
					delete(activeSince, a.Out)
				}
			}
			if a.In > 0 {
				if _, ok := activeSince[a.In]; !ok {
					activeSince[a.In] = m
					if _, ok2 := minutes[a.In]; !ok2 {
						minutes[a.In] = 0
					}
				}
			}
			continue
		}
		if a.Pid > 0 {
			if since, ok := activeSince[a.Pid]; ok {
				minutes[a.Pid] += maxInt(0, m-since)
				delete(activeSince, a.Pid)
			}
		}
	}

	for pid, since := range activeSince {
		minutes[pid] += maxInt(0, 90-since)
	}
	return minutes
}

func intFromAny(v interface{}) int {
	switch t := v.(type) {
	case float64:
		return int(t)
	case int:
		return t
	case int64:
		return int(t)
	case string:
		i, _ := strconv.Atoi(strings.TrimSpace(t))
		return i
	default:
		return 0
	}
}

func containsInt(list []int, v int) bool {
	for _, x := range list {
		if x == v {
			return true
		}
	}
	return false
}

func maxInt(a, b int) int {
	if a > b {
		return a
	}
	return b
}

func clampInt(v, lo, hi int) int {
	if v < lo {
		return lo
	}
	if v > hi {
		return hi
	}
	return v
}

func (e *MatchEngine) applyFixtureExperienceTx(tx *sqlx.Tx, fixtureID int, state *models.MatchState, isFriendly bool) error {
	type statRow struct {
		PlayerID      int `db:"player_id"`
		MinutesPlayed int `db:"minutes_played"`
	}
	var statRows []statRow
	if err := tx.Select(&statRows, "SELECT player_id, minutes_played FROM player_stat WHERE fixture_id = ?", fixtureID); err != nil {
		return err
	}
	if len(statRows) == 0 {
		return nil
	}

	formationIDs := []int{}
	if state.HomeFormationID != nil && *state.HomeFormationID > 0 {
		formationIDs = append(formationIDs, *state.HomeFormationID)
	}
	if state.AwayFormationID != nil && *state.AwayFormationID > 0 {
		formationIDs = append(formationIDs, *state.AwayFormationID)
	}
	if len(formationIDs) == 0 {
		return nil
	}

	q := fmt.Sprintf("SELECT player_id, zone FROM formation_slot WHERE player_id IS NOT NULL AND %s AND formation_id IN (%s)", OnPitchSQL("zone"), placeholders(len(formationIDs)))
	args := make([]interface{}, 0, len(formationIDs))
	for _, id := range formationIDs {
		args = append(args, id)
	}
	rows, err := tx.Query(q, args...)
	if err != nil {
		return err
	}
	defer rows.Close()

	playerZones := map[int]int{}
	for rows.Next() {
		var pid, zone int
		if err2 := rows.Scan(&pid, &zone); err2 != nil {
			continue
		}
		if pid > 0 {
			playerZones[pid] = normalizeToCurrentZone(zone)
		}
	}

	for _, row := range statRows {
		if row.PlayerID <= 0 || row.MinutesPlayed <= 0 {
			continue
		}
		zone, ok := playerZones[row.PlayerID]
		if !ok {
			continue
		}

		officialCredits := 0
		friendlyCredits := 0
		if isFriendly {
			if row.MinutesPlayed >= 45 {
				friendlyCredits = 1
			}
		} else {
			if row.MinutesPlayed >= 60 {
				officialCredits = 2
			} else {
				officialCredits = 1
			}
		}
		if officialCredits == 0 && friendlyCredits == 0 {
			continue
		}

		quadrant := zoneToQuadrant(zone)
		displayZone := toDisplayZone(zone)
		if _, err = tx.Exec(`
			INSERT INTO player_quadrant_exp (player_id, quadrant, official_credits, friendly_credits)
			VALUES (?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE
			  official_credits = official_credits + VALUES(official_credits),
			  friendly_credits = friendly_credits + VALUES(friendly_credits)
		`, row.PlayerID, quadrant, officialCredits, friendlyCredits); err != nil {
			return err
		}
		if _, err = tx.Exec(`
			INSERT INTO player_cell_exp (player_id, zone, official_credits, friendly_credits)
			VALUES (?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE
			  official_credits = official_credits + VALUES(official_credits),
			  friendly_credits = friendly_credits + VALUES(friendly_credits)
		`, row.PlayerID, displayZone, officialCredits, friendlyCredits); err != nil {
			return err
		}
	}
	return nil
}

// applyMatchFreshnessCostTx commits the accumulated per-tick freshness drain to each player.
// homeSpentH / awaySpentH are the total cost in hundredths of a point for a full 90-min player.
// Players with fewer minutes get a proportional share.
func (e *MatchEngine) applyMatchFreshnessCostTx(tx *sqlx.Tx, fixtureID, homeSpentH, awaySpentH, homeTeamID int) error {
	type row struct {
		PlayerID int `db:"player_id"`
		Minutes  int `db:"minutes_played"`
		TeamID   int `db:"team_id"`
		Age      int `db:"age"`
	}
	var rows []row
	// The side comes from player_stat (the team he played for), not from player.team_id:
	// a player released while the match was on has no team any more, and a NULL there
	// used to fail the full-time transaction, leaving the fixture stuck in play.
	if err := tx.Select(&rows,
		"SELECT ps.player_id, ps.minutes_played, ps.team_id, p.age FROM player_stat ps JOIN player p ON p.id=ps.player_id WHERE ps.fixture_id=? AND ps.minutes_played>0",
		fixtureID); err != nil || len(rows) == 0 {
		return err
	}

	for _, r := range rows {
		spentH := awaySpentH
		if r.TeamID == homeTeamID {
			spentH = homeSpentH
		}
		// Scale by minutes played (full cost = 90 min)
		mins := r.Minutes
		if mins > 90 {
			mins = 90
		}
		cost := int(math.Round(float64(spentH) * float64(mins) / 90.0 / 100.0 * matchFreshnessAgeMultiplier(r.Age)))
		if cost < 1 {
			cost = 1
		}
		if _, err := tx.Exec("UPDATE player SET freshness=GREATEST(1, freshness-?) WHERE id=?", cost, r.PlayerID); err != nil {
			return err
		}
	}
	return nil
}

// computeMatchRating calculates a player's 1-10 match rating from their stats.
// Extracted as a pure function for unit testing.
func computeMatchRating(goals, assists, saves, cleanSheet, yellowCards, redCards, minutesPlayed int, isGK bool, teamWon, teamLost bool) float64 {
	r := 6.0
	r += float64(goals) * 1.2
	r += float64(assists) * 0.7
	if isGK {
		r += float64(saves) * 0.4
		r += float64(cleanSheet) * 0.5
	}
	r -= float64(yellowCards) * 0.5
	r -= float64(redCards) * 2.0

	// Minutes bonus
	switch {
	case minutesPlayed >= 90:
		r += 0.2
	case minutesPlayed < 20:
		r -= 1.0
	case minutesPlayed < 45:
		r -= 0.5
	}

	// Result bonus
	if teamWon {
		r += 0.3
	} else if teamLost {
		r -= 0.3
	}

	if r < 1.0 {
		r = 1.0
	}
	if r > 10.0 {
		r = 10.0
	}
	// Round to one decimal
	return math.Round(r*10) / 10
}

// applyMatchRatingsTx computes and persists the per-player rating for a fixture.
// Also fires a Man of the Match notification for the home team manager.
func (e *MatchEngine) applyMatchRatingsTx(tx *sqlx.Tx, fixtureID, homeScore, awayScore int, postCommit *[]func()) error {
	type statRow struct {
		PlayerID   int    `db:"player_id"`
		TeamID     int    `db:"team_id"`
		Goals      int    `db:"goals"`
		Assists    int    `db:"assists"`
		Saves      int    `db:"saves"`
		CleanSheet int    `db:"clean_sheet"`
		Yellow     int    `db:"yellow_cards"`
		Red        int    `db:"red_cards"`
		Minutes    int    `db:"minutes_played"`
		Position   string `db:"position"`
	}

	var rows []statRow
	if err := tx.Select(&rows, `
		SELECT ps.player_id, ps.team_id, ps.goals, ps.assists, ps.saves, ps.clean_sheet,
		       ps.yellow_cards, ps.red_cards, ps.minutes_played, p.position
		FROM player_stat ps
		JOIN player p ON p.id = ps.player_id
		WHERE ps.fixture_id = ? AND ps.minutes_played > 0`, fixtureID); err != nil || len(rows) == 0 {
		return err
	}

	type fixtureInfo struct {
		HomeTeamID int `db:"home_team_id"`
		AwayTeamID int `db:"away_team_id"`
	}
	var fx fixtureInfo
	if err := e.DB.Get(&fx, "SELECT home_team_id, away_team_id FROM fixture WHERE id = ?", fixtureID); err != nil {
		return err
	}

	type teamResult struct{ won, lost bool }
	resultFor := func(teamID int) teamResult {
		if teamID == fx.HomeTeamID {
			return teamResult{won: homeScore > awayScore, lost: homeScore < awayScore}
		}
		return teamResult{won: awayScore > homeScore, lost: awayScore < homeScore}
	}

	var motmPlayerID int
	var motmRating float64
	var motmTeamID int

	for _, r := range rows {
		res := resultFor(r.TeamID)
		isGK := strings.ToUpper(r.Position) == "GK"
		rating := computeMatchRating(r.Goals, r.Assists, r.Saves, r.CleanSheet, r.Yellow, r.Red, r.Minutes, isGK, res.won, res.lost)

		if _, err := tx.Exec("UPDATE player_stat SET rating = ? WHERE fixture_id = ? AND player_id = ?", rating, fixtureID, r.PlayerID); err != nil {
			return err
		}

		if rating > motmRating {
			motmRating = rating
			motmPlayerID = r.PlayerID
			motmTeamID = r.TeamID
		}
	}

	// Capture immutable arguments now; dispatch only after finalization commits.
	// SIP-0319: instant (youth) fixtures send no man-of-the-match notification.
	if motmPlayerID > 0 && !isInstantFixture(fixtureID) {
		notify := func(pid, tid, fid, hs, as int, rating float64) {
			var playerName string
			_ = e.DB.Get(&playerName, "SELECT CONCAT(name, ' ', surname) FROM player WHERE id = ?", pid)
			if playerName == "" {
				return
			}
			var homeName, awayName string
			_ = e.DB.Get(&homeName, "SELECT name FROM team WHERE id = ?", fx.HomeTeamID)
			_ = e.DB.Get(&awayName, "SELECT name FROM team WHERE id = ?", fx.AwayTeamID)

			lang := e.fixtureLang(fid)
			loc := getLocale(lang)
			title := fmt.Sprintf(loc.MotmNotifTitle, playerName, rating)
			body := fmt.Sprintf(loc.MotmNotifBody, playerName, rating, homeName, hs, as, awayName)

			userID := e.teamUserID(fid, func() string {
				if tid == fx.HomeTeamID {
					return "home"
				}
				return "away"
			}())
			e.insertMatchNotification(fid, userID, "match", "⭐", title, body, "", telegramMatchCategory(e.telegramMatchScope(fid), "results"))
		}
		*postCommit = append(*postCommit, func() {
			notify(motmPlayerID, motmTeamID, fixtureID, homeScore, awayScore, motmRating)
		})
	}

	return nil
}

// postMatchVitals computes new form and condition values after a match.
// Extracted as a pure function so it can be unit-tested without a DB.
func postMatchVitals(form, cond, teamFor, teamAgainst, redCards, minutes int) (newForm, newCond int) {
	formDelta := 0
	switch {
	case teamFor > teamAgainst:
		formDelta = 2
	case teamFor < teamAgainst:
		if teamAgainst-teamFor > 2 {
			formDelta = -5
		} else {
			formDelta = -3
		}
	}
	if redCards > 0 {
		formDelta -= 4
	}

	condDelta := -4
	if minutes >= 60 {
		condDelta = -8
	}

	newForm = form + formDelta
	if newForm < 10 {
		newForm = 10
	}
	if newForm > 99 {
		newForm = 99
	}
	newCond = cond + condDelta
	if newCond < 5 {
		newCond = 5
	}
	if newCond > 99 {
		newCond = 99
	}
	return
}

// applyPostMatchVitalsTx updates form and condition for every player who played,
// based on match result (win/draw/loss/heavy-loss) and individual events (red card).
// Also drains condition proportionally to minutes played.
// Writes training_log rows for visibility in the progression chart.
func (e *MatchEngine) applyPostMatchVitalsTx(tx *sqlx.Tx, fixtureID, homeScore, awayScore int) error {
	type playerRow struct {
		PlayerID int `db:"player_id"`
		TeamID   int `db:"team_id"`
		Minutes  int `db:"minutes_played"`
		RedCards int `db:"red_cards"`
		Form     int `db:"form"`
		Cond     int `db:"condition"`
	}

	var rows []playerRow
	if err := tx.Select(&rows, `
		SELECT ps.player_id, ps.team_id, ps.minutes_played, ps.red_cards,
		       p.form, p.`+"`condition`"+`
		FROM player_stat ps
		JOIN player p ON p.id = ps.player_id
		WHERE ps.fixture_id = ? AND ps.minutes_played > 0`, fixtureID); err != nil || len(rows) == 0 {
		return err
	}

	// Determine which teams played and their scores
	type fixtureTeams struct {
		HomeTeamID    int `db:"home_team_id"`
		AwayTeamID    int `db:"away_team_id"`
		CompetitionID int `db:"competition_id"`
	}
	var fx fixtureTeams
	if err := e.DB.Get(&fx, "SELECT home_team_id, away_team_id, competition_id FROM fixture WHERE id = ?", fixtureID); err != nil {
		return err
	}

	var season int
	_ = e.DB.Get(&season, "SELECT season FROM competition WHERE id = ? LIMIT 1", fx.CompetitionID)
	if season <= 0 {
		season = 1
	}

	now := time.Now().Unix()

	for _, r := range rows {
		isHome := r.TeamID == fx.HomeTeamID
		var teamFor, teamAgainst int
		if isHome {
			teamFor, teamAgainst = homeScore, awayScore
		} else {
			teamFor, teamAgainst = awayScore, homeScore
		}

		newForm, newCond := postMatchVitals(r.Form, r.Cond, teamFor, teamAgainst, r.RedCards, r.Minutes)

		if _, err := tx.Exec("UPDATE player SET form=?, `condition`=? WHERE id=?", newForm, newCond, r.PlayerID); err != nil {
			return err
		}

		formXp := float64(newForm - r.Form)
		condXp := float64(newCond - r.Cond)
		// training_log entries (week=0 signals a match event, not a training week)
		if _, err := tx.Exec(`INSERT INTO training_log (team_id,player_id,week,season,stat,xp_gained,new_value,created_at) VALUES (?,?,0,?,?,?,?,?)`,
			r.TeamID, r.PlayerID, season, "form_match", formXp, newForm, now); err != nil {
			return err
		}
		if _, err := tx.Exec(`INSERT INTO training_log (team_id,player_id,week,season,stat,xp_gained,new_value,created_at) VALUES (?,?,0,?,?,?,?,?)`,
			r.TeamID, r.PlayerID, season, "condition_match", condXp, newCond, now); err != nil {
			return err
		}
	}
	return nil
}

func placeholders(n int) string {
	if n <= 0 {
		return ""
	}
	parts := make([]string, n)
	for i := 0; i < n; i++ {
		parts[i] = "?"
	}
	return strings.Join(parts, ",")
}

func (e *MatchEngine) serveSuspensionsTx(tx *sqlx.Tx, fixtureID, homeTeamID, awayTeamID int) error {
	if _, err := tx.Exec(`
		UPDATE player p
		SET p.suspended_matches = p.suspended_matches - 1
		WHERE p.team_id IN (?, ?)
		  AND p.suspended_matches > 0
		  AND NOT EXISTS (
		    SELECT 1
		    FROM match_event me
		    WHERE me.fixture_id = ?
		      AND me.player_id = p.id
		      AND me.type IN ('yellow_card', 'red_card')
		  )
	`, homeTeamID, awayTeamID, fixtureID); err != nil {
		return err
	}
	return nil
}

func updateStandingTx(tx *sqlx.Tx, competitionID int, teamID int, goalsFor int, goalsAgainst int) error {
	won, drawn, lost, points := 0, 0, 0, 0
	if goalsFor > goalsAgainst {
		won = 1
		points = 3
	} else if goalsFor == goalsAgainst {
		drawn = 1
		points = 1
	} else {
		lost = 1
	}

	now := time.Now().Unix()
	res, err := tx.Exec(`
		UPDATE standing
		SET played = played + 1,
		    won = won + ?,
		    drawn = drawn + ?,
		    lost = lost + ?,
		    points = points + ?,
		    goals_for = goals_for + ?,
		    goals_against = goals_against + ?,
		    updated_at = ?
		WHERE competition_id = ? AND team_id = ?
	`, won, drawn, lost, points, goalsFor, goalsAgainst, now, competitionID, teamID)
	if err != nil {
		return err
	}

	rows, err := res.RowsAffected()
	if err != nil {
		return err
	}
	if rows > 0 {
		return nil
	}

	_, err = tx.Exec(`
		INSERT INTO standing
		    (competition_id, team_id, points, played, won, drawn, lost, goals_for, goals_against, created_at, updated_at)
		VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?)
	`, competitionID, teamID, points, won, drawn, lost, goalsFor, goalsAgainst, now, now)
	return err
}

// ── Ollama client ─────────────────────────────────────────────────────────────

type OllamaRequest struct {
	Model   string                 `json:"model"`
	Prompt  string                 `json:"prompt"`
	Stream  bool                   `json:"stream"`
	Options map[string]interface{} `json:"options"`
}

type OllamaResponse struct {
	Response string `json:"response"`
}

// CallOllama calls Ollama with stream=true to avoid idle timeouts on slow CPU inference.
// Each line is a JSON chunk {"response":"token","done":false}; we accumulate tokens until done=true.
// SIP-0079: lang is passed to strictOllamaPrompt for bilingual instruction.
func (e *MatchEngine) CallOllama(prompt, lang string, onToken func(string)) string {
	if !envBool("GM_LLM_ENABLED", true) || !envBool("GM_LLM_MATCH_ANALYSIS_ENABLED", true) {
		return ""
	}
	payload := OllamaRequest{
		Model:  llmModel(),
		Prompt: strictOllamaPrompt(prompt, lang),
		Stream: true,
		Options: map[string]interface{}{
			"temperature":    0.30,
			"top_p":          0.75,
			"repeat_penalty": 1.12,
			"num_predict":    40, // ~40 tokens — enough for one Italian sentence without truncation
		},
	}
	body, err := json.Marshal(payload)
	if err != nil {
		return ""
	}

	// 60s timeout: streaming keeps data flowing so the connection stays alive.
	// With num_predict=25 the worst-case CPU generation is ~30s.
	client := http.Client{Timeout: llmTimeoutMs(60000)}
	resp, err := client.Post(llmEndpoint(), "application/json", bytes.NewBuffer(body))
	if err != nil {
		return ""
	}
	defer resp.Body.Close()

	type streamChunk struct {
		Response string `json:"response"`
		Done     bool   `json:"done"`
	}

	var accumulated string
	dec := json.NewDecoder(resp.Body)
	for {
		var chunk streamChunk
		if err := dec.Decode(&chunk); err != nil {
			break // EOF or error
		}
		accumulated += chunk.Response
		if onToken != nil && chunk.Response != "" {
			onToken(chunk.Response)
		}
		if chunk.Done {
			break
		}
	}

	return cleanOllamaText(accumulated)
}

func (e *MatchEngine) CallOllamaLong(facts, lang string, onToken func(string)) string {
	if !envBool("GM_LLM_ENABLED", true) || !envBool("GM_LLM_PREMATCH_ENABLED", true) {
		return ""
	}
	payload := OllamaRequest{
		Model:  llmModel(),
		Prompt: longOllamaPrompt(facts, lang),
		Stream: true,
		Options: map[string]interface{}{
			"temperature":    0.22,
			"top_p":          0.70,
			"repeat_penalty": 1.15,
			"num_predict":    220,
		},
	}
	body, err := json.Marshal(payload)
	if err != nil {
		return ""
	}

	client := http.Client{Timeout: llmTimeoutMs(90000)}
	resp, err := client.Post(llmEndpoint(), "application/json", bytes.NewBuffer(body))
	if err != nil {
		return ""
	}
	defer resp.Body.Close()

	type streamChunk struct {
		Response string `json:"response"`
		Done     bool   `json:"done"`
	}

	var accumulated string
	dec := json.NewDecoder(resp.Body)
	for {
		var chunk streamChunk
		if err := dec.Decode(&chunk); err != nil {
			break
		}
		accumulated += chunk.Response
		if onToken != nil && chunk.Response != "" {
			onToken(chunk.Response)
		}
		if chunk.Done {
			break
		}
	}

	return cleanOllamaLongText(accumulated)
}

// SIP-0079: lang is BCP-47 (it-IT or en-US). Default it-IT if unknown.
func strictOllamaPrompt(facts, lang string) string {
	if lang == "en-US" {
		return "Write football commentary in English.\n" +
			"Mandatory rules:\n" +
			"- one sentence only;\n" +
			"- maximum 22 words;\n" +
			"- use only supplied data;\n" +
			"- do not invent names, actions, scores or context;\n" +
			"- no preamble, no quotes.\n" +
			"Data: " + facts
	}
	return "Scrivi telecronaca calcio italiana.\n" +
		"Regole obbligatorie:\n" +
		"- una sola frase;\n" +
		"- massimo 22 parole;\n" +
		"- usa solo dati forniti;\n" +
		"- non inventare nomi, azioni, risultato o contesto;\n" +
		"- niente preamboli, niente virgolette.\n" +
		"Dati: " + facts
}

func longOllamaPrompt(facts, lang string) string {
	if lang == "en-US" {
		return "Write a coherent English football pre-match report.\n" +
			"Mandatory rules:\n" +
			"- 3 to 4 sentences, fluid text;\n" +
			"- 70-120 words;\n" +
			"- use only supplied data;\n" +
			"- mention stadium, fans, weather, pitch, standings, opponent;\n" +
			"- do not invent goals, past events or external facts;\n" +
			"- no emoji, no quotes.\n" +
			"Data: " + facts
	}
	return "Scrivi pre-partita calcio italiana coerente.\n" +
		"Regole obbligatorie:\n" +
		"- 3 o 4 frasi, testo fluido;\n" +
		"- 70-120 parole;\n" +
		"- usa solo dati forniti;\n" +
		"- cita stadio, spettatori, meteo, campo, classifica, avversario;\n" +
		"- non inventare gol, azioni già avvenute, o fatti esterni;\n" +
		"- niente emoji, niente virgolette.\n" +
		"Dati: " + facts
}

func cleanOllamaText(text string) string {
	text = strings.TrimSpace(strings.ReplaceAll(text, "\n", " "))
	text = strings.Trim(text, " \"'")
	text = strings.Join(strings.Fields(text), " ")
	if text == "" || len([]rune(text)) > 220 {
		return ""
	}
	if len(strings.Fields(text)) > 28 {
		return ""
	}
	lower := strings.ToLower(text)
	for _, banned := range []string{"non posso", "mi dispiace", "assistente", "come ai", "azionisti", "borsa", "finanza"} {
		if strings.Contains(lower, banned) {
			return ""
		}
	}
	return text
}

func (e *MatchEngine) streamTemplateText(fixtureID int, eventID int64, text string, meta commentaryMeta) {
	if !e.hasStreamClients(fixtureID) {
		return
	}
	if meta.Source == "" {
		meta.Source = "template"
	}
	chunks := splitTemplateChunks(text, templateStreamMode())
	e.emitCommentaryEvent(fixtureID, eventID, "start", "", "", meta)
	if len(chunks) == 0 {
		e.emitCommentaryEvent(fixtureID, eventID, "done", "", text, meta)
		return
	}
	delay := templateChunkDelayMs()
	for _, c := range chunks {
		if !e.hasStreamClients(fixtureID) {
			return
		}
		if strings.TrimSpace(c) == "" {
			continue
		}
		e.emitCommentaryEvent(fixtureID, eventID, "token", c, "", meta)
		if delay > 0 {
			time.Sleep(time.Duration(delay) * time.Millisecond)
		}
	}
	e.emitCommentaryEvent(fixtureID, eventID, "done", "", text, meta)
}

func splitTemplateChunks(text string, mode string) []string {
	trimmed := strings.TrimSpace(text)
	if trimmed == "" {
		return nil
	}
	if mode == "clause" {
		repl := strings.NewReplacer("...", ". ", "!", "! ", "?", "? ", ";", "; ", ":", ": ")
		parts := strings.Fields(repl.Replace(trimmed))
		if len(parts) == 0 {
			return []string{trimmed}
		}
		var out []string
		var buf []string
		for _, p := range parts {
			buf = append(buf, p)
			if strings.HasSuffix(p, ".") || strings.HasSuffix(p, "!") || strings.HasSuffix(p, "?") || len(buf) >= 6 {
				out = append(out, strings.Join(buf, " ")+" ")
				buf = buf[:0]
			}
		}
		if len(buf) > 0 {
			out = append(out, strings.Join(buf, " ")+" ")
		}
		return out
	}
	words := strings.Fields(trimmed)
	out := make([]string, 0, len(words))
	for _, w := range words {
		out = append(out, w+" ")
	}
	return out
}

func templateStreamMode() string {
	v := strings.ToLower(strings.TrimSpace(os.Getenv("GM_TEMPLATE_STREAM_MODE")))
	if v == "clause" {
		return "clause"
	}
	return "token"
}

func templateChunkDelayMs() int {
	raw := strings.TrimSpace(os.Getenv("GM_TEMPLATE_STREAM_CHUNK_MS"))
	if raw == "" {
		return 120
	}
	n := 120
	fmt.Sscanf(raw, "%d", &n)
	if n < 0 {
		return 0
	}
	if n > 2000 {
		return 2000
	}
	return n
}

func suspenseDelayMs() int {
	raw := strings.TrimSpace(os.Getenv("GM_SUSPENSE_DELAY_MS"))
	if raw == "" {
		return 2500
	}
	n := 2500
	fmt.Sscanf(raw, "%d", &n)
	if n < 300 {
		return 300
	}
	if n > 10000 {
		return 10000
	}
	return n
}

// goalThresholdFromEnv reads GM_GOAL_THRESHOLD (float, default 2.2).
// Higher = more goals. Calibration depends on SIP-0199 dynamic modifiers.
func goalThresholdFromEnv() float64 {
	raw := strings.TrimSpace(os.Getenv("GM_GOAL_THRESHOLD"))
	if raw == "" {
		return 2.2
	}
	v, err := strconv.ParseFloat(raw, 64)
	if err != nil || v <= 0 {
		return 2.2
	}
	return v
}

func envBool(key string, defaultVal bool) bool {
	v := strings.ToLower(strings.TrimSpace(os.Getenv(key)))
	if v == "" {
		return defaultVal
	}
	switch v {
	case "1", "true", "yes", "on":
		return true
	case "0", "false", "no", "off":
		return false
	default:
		return defaultVal
	}
}

func (e *MatchEngine) pickTemplate(eventType, subtype, gameState string, minute, fixtureID int, tokens map[string]string) (string, bool) {
	return e.pickTemplateWhere(eventType, subtype, gameState, minute, fixtureID, tokens, nil)
}

// pickTemplateWhere is pickTemplate with an optional filter on the raw template text, applied
// before the subtype/game-state preference (#158: drop lines that name a coach the team lacks).
func (e *MatchEngine) pickTemplateWhere(eventType, subtype, gameState string, minute, fixtureID int, tokens map[string]string, keep func(text string) bool) (string, bool) {
	rows := []commentaryTemplateRow{}
	query := `
		SELECT id, text, weight, COALESCE(subtype, '') AS subtype, COALESCE(game_state, '') AS game_state
		FROM commentary_template
		WHERE enabled = 1
		  AND event_type = ?
		  AND language = ?
		  AND (subtype IS NULL OR subtype = '' OR ? = '' OR subtype = ?)
		  AND (game_state IS NULL OR game_state = '' OR ? = '' OR game_state = ?)
		  AND (min_minute IS NULL OR min_minute <= ?)
		  AND (max_minute IS NULL OR max_minute >= ?)
		ORDER BY
		  CASE WHEN game_state = ? THEN 0 ELSE 1 END,
		  CASE WHEN subtype = ? THEN 0 ELSE 1 END,
		  weight DESC,
		  id DESC
	`
	lang := e.fixtureLang(fixtureID)
	loadRows := func(language string) error {
		rows = nil
		return e.DB.Select(&rows, query, eventType, language, subtype, subtype, gameState, gameState, minute, minute, gameState, subtype)
	}
	err := loadRows(lang)
	if err == nil && len(rows) == 0 && lang != "it-IT" {
		err = loadRows("it-IT")
		if err == nil && len(rows) > 0 {
			lang = "it-IT"
		}
	}
	if err != nil || len(rows) == 0 {
		return "", false
	}
	rows = filterTemplateRows(rows, keep)
	rows = preferCommentaryContext(rows, subtype, gameState)
	if len(rows) == 0 {
		return "", false
	}

	home := e.teamName(fixtureID, "home")
	away := e.teamName(fixtureID, "away")
	defaultTokens := map[string]string{
		"home_team":       home,
		"away_team":       away,
		"attacking_team":  home,
		"score_home":      "0",
		"score_away":      "0",
		"minute":          fmt.Sprintf("%d", minute),
		"player_attacker": "un giocatore",
		"player_defender": "il difensore",
		"player_gk":       "il portiere",
		"player_assist":   "un compagno",
		"player_in":       "il nuovo entrato",
		"player_out":      "il giocatore uscente",
		"spectators":      "numerosi",
		"game_state":      gameState,
		"stadium":         "lo stadio",
		"competition":     "la competizione",
		"weather":         "meteo stabile",
		"field_condition": "campo in buone condizioni",
		"home_rank":       "non disponibile",
		"away_rank":       "non disponibile",
		"home_penalties":  "0",
		"away_penalties":  "0",
	}
	if lang == "en-US" {
		defaultTokens["player_attacker"] = "a player"
		defaultTokens["player_defender"] = "the defender"
		defaultTokens["player_gk"] = "the goalkeeper"
		defaultTokens["player_assist"] = "a teammate"
		defaultTokens["player_in"] = "the substitute"
		defaultTokens["player_out"] = "the outgoing player"
		defaultTokens["spectators"] = "many"
		defaultTokens["stadium"] = "the stadium"
		defaultTokens["competition"] = "the competition"
		defaultTokens["weather"] = "stable weather"
		defaultTokens["field_condition"] = "a good pitch"
		defaultTokens["home_rank"] = "not available"
		defaultTokens["away_rank"] = "not available"
	}
	for k, v := range tokens {
		defaultTokens[k] = v
	}

	recent := e.recentDescriptions(fixtureID, eventType, 5)
	recentSet := map[string]bool{}
	for _, t := range recent {
		recentSet[strings.TrimSpace(t)] = true
	}

	candidates := make([]commentaryTemplateRow, 0, len(rows))
	for _, row := range rows {
		rendered := renderTemplateText(row.Text, defaultTokens)
		if strings.TrimSpace(rendered) == "" {
			continue
		}
		if recentSet[strings.TrimSpace(rendered)] {
			continue
		}
		candidates = append(candidates, row)
	}
	if len(candidates) == 0 {
		candidates = rows
	}

	total := 0
	for _, c := range candidates {
		w := c.Weight
		if w <= 0 {
			w = 1
		}
		total += w
	}
	if total <= 0 {
		return "", false
	}
	roll := rand.Intn(total) + 1
	sum := 0
	chosen := candidates[len(candidates)-1]
	for _, c := range candidates {
		w := c.Weight
		if w <= 0 {
			w = 1
		}
		sum += w
		if roll <= sum {
			chosen = c
			break
		}
	}

	out := strings.TrimSpace(renderTemplateText(chosen.Text, defaultTokens))
	if out == "" {
		return "", false
	}
	return out, true
}

func preferCommentaryContext(rows []commentaryTemplateRow, subtype, gameState string) []commentaryTemplateRow {
	bestScore := -1
	best := make([]commentaryTemplateRow, 0, len(rows))
	for _, row := range rows {
		rowSubtype := strings.TrimSpace(row.Subtype)
		rowGameState := strings.TrimSpace(row.GameState)
		if (subtype == "" && rowSubtype != "") ||
			(subtype != "" && rowSubtype != "" && rowSubtype != subtype) ||
			(gameState == "" && rowGameState != "") ||
			(gameState != "" && rowGameState != "" && rowGameState != gameState) {
			continue
		}

		score := 0
		if subtype != "" && rowSubtype == subtype {
			score += 2
		}
		if gameState != "" && rowGameState == gameState {
			score++
		}
		if score > bestScore {
			bestScore = score
			best = []commentaryTemplateRow{row}
		} else if score == bestScore {
			best = append(best, row)
		}
	}
	return best
}

func (e *MatchEngine) recentDescriptions(fixtureID int, eventType string, limit int) []string {
	type row struct {
		Detail string `db:"detail"`
	}
	rows := []row{}
	err := e.DB.Select(&rows, `
		SELECT detail
		FROM match_event
		WHERE fixture_id = ? AND type = ?
		ORDER BY id DESC
		LIMIT ?
	`, fixtureID, eventType, limit)
	if err != nil || len(rows) == 0 {
		return nil
	}
	out := make([]string, 0, len(rows))
	for _, row := range rows {
		d := map[string]interface{}{}
		if err := json.Unmarshal([]byte(row.Detail), &d); err != nil {
			continue
		}
		if desc, ok := d["description"].(string); ok && strings.TrimSpace(desc) != "" {
			out = append(out, desc)
		}
	}
	return out
}

func renderTemplateText(template string, tokens map[string]string) string {
	out := template
	for k, v := range tokens {
		out = strings.ReplaceAll(out, "{"+k+"}", v)
	}
	return out
}

func cleanOllamaLongText(text string) string {
	text = strings.TrimSpace(strings.ReplaceAll(text, "\n", " "))
	text = strings.Trim(text, " \"'")
	text = strings.Join(strings.Fields(text), " ")
	if text == "" || len([]rune(text)) > 850 {
		return ""
	}
	words := len(strings.Fields(text))
	if words < 35 || words > 150 {
		return ""
	}
	lower := strings.ToLower(text)
	for _, banned := range []string{"non posso", "mi dispiace", "assistente", "come ai", "azionisti", "borsa", "finanza"} {
		if strings.Contains(lower, banned) {
			return ""
		}
	}
	return text
}

func (e *MatchEngine) buildHalfTimeFallback(fixtureID int, homeScore, awayScore int) string {
	loc := getLocale(e.fixtureLang(fixtureID))
	home := e.teamName(fixtureID, "home")
	away := e.teamName(fixtureID, "away")
	if tpl, ok := e.pickTemplate("half_time", "", deriveGameState(homeScore, awayScore, "home", 45), 45, fixtureID, map[string]string{
		"home_team":  home,
		"away_team":  away,
		"score_home": fmt.Sprintf("%d", homeScore),
		"score_away": fmt.Sprintf("%d", awayScore),
		"minute":     "45",
	}); ok {
		return tpl
	}

	switch {
	case homeScore == awayScore:
		return fmt.Sprintf(loc.HalfTimeFallbacks[0], home, homeScore, awayScore, away)
	case homeScore > awayScore:
		return fmt.Sprintf(loc.HalfTimeFallbacks[1], home, homeScore, awayScore, away)
	default:
		return fmt.Sprintf(loc.HalfTimeFallbacks[2], away, awayScore, homeScore, home)
	}
}

func (e *MatchEngine) buildMatchAnalysisFallback(fixtureID int, eventType string, homeScore, awayScore int, penalties ...int64) string {
	home := e.teamName(fixtureID, "home")
	away := e.teamName(fixtureID, "away")
	if e.fixtureLang(fixtureID) == "en-US" {
		if eventType == "half_time_analysis" {
			if homeScore == awayScore {
				return "The first half was tactically balanced: both teams need quicker transitions and greater precision in the final third."
			}
			effective, opponent := home, away
			if awayScore > homeScore {
				effective, opponent = away, home
			}
			return fmt.Sprintf("%s were more effective in the decisive phases; %s need more pressure and quicker transitions.", effective, opponent)
		}
		if len(penalties) >= 2 && penalties[0] != penalties[1] {
			winner := home
			if penalties[1] > penalties[0] {
				winner = away
			}
			return fmt.Sprintf("%s %d-%d %s; %s win the penalty shootout %d-%d.", home, homeScore, awayScore, away, winner, penalties[0], penalties[1])
		}
		return fmt.Sprintf("%s %d-%d %s. The final score closes the match.", home, homeScore, awayScore, away)
	}
	if eventType == "half_time_analysis" {
		if homeScore == awayScore {
			return "Primo tempo tatticamente equilibrato: servono transizioni piu rapide e maggiore precisione negli ultimi metri."
		}
		effective, opponent := home, away
		if awayScore > homeScore {
			effective, opponent = away, home
		}
		return fmt.Sprintf("%s ha sfruttato meglio le fasi decisive; %s deve aumentare pressione e velocita delle transizioni.", effective, opponent)
	}
	if len(penalties) >= 2 && penalties[0] != penalties[1] {
		winner := home
		if penalties[1] > penalties[0] {
			winner = away
		}
		return fmt.Sprintf("%s %d-%d %s; ai rigori vince %s %d-%d.", home, homeScore, awayScore, away, winner, penalties[0], penalties[1])
	}
	return fmt.Sprintf("%s %d-%d %s. Il risultato conclusivo chiude la partita.", home, homeScore, awayScore, away)
}

func deriveGameState(homeScore, awayScore int, side string, minute int) string {
	diff := homeScore - awayScore
	if side == "away" {
		diff = awayScore - homeScore
	}

	if minute >= 80 {
		if diff < 0 {
			return "late_push"
		}
		if diff > 0 {
			return "time_wasting"
		}
		return "late_push"
	}

	if diff > 0 {
		return "winning"
	}
	if diff < 0 {
		if minute >= 60 {
			return "high_press"
		}
		return "losing"
	}
	if minute >= 60 {
		return "balanced"
	}
	return "drawing"
}
