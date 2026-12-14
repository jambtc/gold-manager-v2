package engine

import (
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"strings"
	"unicode/utf8"

	"gold-manager-worker/models"
)

// Versions 1/2 store cards/injuries; version 3 can end with a set-piece award.
type plannedEffect struct {
	Side       string `json:"side"`
	Kind       string `json:"kind"`
	PlayerID   int    `json:"player_id"`
	Detail     string `json:"detail"`
	Weeks      int    `json:"weeks,omitempty"`
	InjuryType string `json:"injury_type,omitempty"`
}

type tickEffectsPlan struct {
	Version      int             `json:"version"`
	FixtureID    int             `json:"fixture_id"`
	Sequence     int64           `json:"sequence"`
	Minute       int             `json:"minute"`
	Added        int             `json:"added"`
	Period       int             `json:"period"`
	ClockVersion int             `json:"clock_version"`
	Phase        string          `json:"phase"`
	Cursor       int             `json:"cursor"`
	Cards        []plannedEffect `json:"cards,omitempty"`
	Effects      []plannedEffect `json:"effects,omitempty"`
}

func newTickEffectsPlan(state models.MatchState, effects []plannedEffect) *tickEffectsPlan {
	if len(effects) == 0 {
		return nil
	}
	return &tickEffectsPlan{Version: 3, FixtureID: state.FixtureID, Sequence: state.TickSequence + 1,
		Minute: state.CurrentMinute, Added: state.AddedMinute, Period: state.ClockPeriodEnd,
		ClockVersion: state.ClockVersion, Phase: state.Phase, Effects: effects}
}

func (p tickEffectsPlan) orderedEffects() []plannedEffect {
	if p.Version == 1 {
		return p.Cards
	}
	return p.Effects
}

func (p tickEffectsPlan) validate(state models.MatchState, sequence int64) error {
	effects := p.orderedEffects()
	if (p.Version < 1 || p.Version > 3) || (p.Version == 1 && len(p.Effects) != 0) || (p.Version > 1 && len(p.Cards) != 0) ||
		p.FixtureID <= 0 || p.FixtureID != state.FixtureID || p.Sequence <= 0 || p.Sequence != sequence ||
		p.Minute != state.CurrentMinute || p.Added != state.AddedMinute || p.Period != state.ClockPeriodEnd ||
		p.ClockVersion != state.ClockVersion || p.Phase != state.Phase || playingPeriodEnd(p.Phase) == 0 ||
		p.Minute < 1 || p.Minute > 120 || p.Added < 0 ||
		len(effects) < 1 || len(effects) > 5 || (p.Version < 3 && len(effects) > 4) || (p.Version == 1 && len(effects) > 2) || p.Cursor < 0 || p.Cursor >= len(effects) {
		return errors.New("invalid or stale tick effects plan")
	}
	seen := map[string]bool{}
	injuriesStarted := false
	reds := map[int]bool{}
	for i, effect := range effects {
		if isSetPieceAward(effect.Kind) {
			if p.Version != 3 || i != len(effects)-1 || effect.Weeks != 0 || effect.InjuryType != "" || effect.PlayerID < 0 || reds[effect.PlayerID] {
				return errors.New("invalid planned set-piece award")
			}
			for _, previous := range effects[:i] {
				if previous.Kind == "injury" && effect.PlayerID > 0 && previous.PlayerID == effect.PlayerID {
					return errors.New("injured planned set-piece taker")
				}
			}
			if err := validateSetPieceAward(effect); err != nil {
				return err
			}
			continue
		}
		group := "effect:"
		if effect.Kind == "injury" {
			group = "injury:"
			injuriesStarted = true
			if p.Version < 2 || effect.Weeks < 1 || effect.Weeks > 4 || effect.InjuryType == "" || !utf8.ValidString(effect.InjuryType) || utf8.RuneCountInString(effect.InjuryType) > 10 || reds[effect.PlayerID] {
				return errors.New("invalid planned injury")
			}
		} else if (effect.Kind != "yellow_card" && effect.Kind != "red_card") || injuriesStarted || effect.Weeks != 0 || effect.InjuryType != "" {
			return errors.New("invalid planned effect")
		}
		if (effect.Side != "home" && effect.Side != "away") || seen[group+effect.Side] || effect.PlayerID <= 0 || len(effect.Detail) > 32768 {
			return errors.New("invalid planned effect")
		}
		var detail struct {
			Description string `json:"description"`
			PlayerName  string `json:"player_name"`
			InjuryType  string `json:"injury_type"`
			Weeks       int    `json:"injury_weeks"`
		}
		if err := json.Unmarshal([]byte(effect.Detail), &detail); err != nil || detail.PlayerName == "" || detail.Description == "" {
			return errors.New("invalid planned effect detail")
		}
		if effect.Kind == "injury" && (detail.InjuryType != effect.InjuryType || detail.Weeks != effect.Weeks) {
			return errors.New("inconsistent planned injury detail")
		}
		if effect.Kind == "red_card" {
			reds[effect.PlayerID] = true
		}
		seen[group+effect.Side] = true
	}
	return nil
}

func decodeTickEffects(raw string, state models.MatchState) (tickEffectsPlan, error) {
	var plan tickEffectsPlan
	if len(raw) > 65535 {
		return plan, errors.New("tick effects plan too large")
	}
	decoder := json.NewDecoder(strings.NewReader(raw))
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(&plan); err != nil {
		return plan, fmt.Errorf("decode tick effects plan: %w", err)
	}
	if err := decoder.Decode(new(interface{})); err != io.EOF {
		return plan, errors.New("trailing tick effects plan data")
	}
	return plan, plan.validate(state, state.TickSequence)
}

// Each cursor advance commits with its gameplay mutation and event.
// A new engine rereads that cursor: no new random draw or repeated effect.
// Caller must own the shared fixture tick lock throughout recovery/publication.
func (e *MatchEngine) resumeTickEffects(state *models.MatchState, stopBeforeAward bool) error {
	for state.PendingTickEffects != nil {
		if stopBeforeAward {
			plan, err := decodeTickEffects(*state.PendingTickEffects, *state)
			if err != nil {
				return err
			}
			if isSetPieceAward(plan.orderedEffects()[plan.Cursor].Kind) {
				return nil
			}
		}
		effect, result, next, err := e.consumePlannedEffect(state.FixtureID)
		if err != nil {
			return err
		}
		state.PendingTickEffects = next
		if result.EventID != 0 {
			e.publishPlannedEffect(state.FixtureID, state.CurrentMinute, effect, result)
		}
	}
	return nil
}

func (e *MatchEngine) consumePlannedEffect(fixtureID int) (plannedEffect, secondaryEventResult, *string, error) {
	var effect plannedEffect
	var result secondaryEventResult
	tx, err := e.DB.Beginx()
	if err != nil {
		return effect, result, nil, err
	}
	defer tx.Rollback()
	state := models.MatchState{FixtureID: fixtureID}
	if err = tx.Get(&state, `SELECT pending_tick_effects, tick_sequence, current_minute, added_minute,
		clock_period_end, clock_version, phase FROM match_state WHERE fixture_id = ? FOR UPDATE`, fixtureID); err != nil {
		return effect, result, nil, err
	}
	if state.PendingTickEffects == nil {
		return effect, result, nil, nil
	}
	plan, err := decodeTickEffects(*state.PendingTickEffects, state)
	if err != nil {
		return effect, result, nil, err
	}
	effects := plan.orderedEffects()
	effect = effects[plan.Cursor]
	column := "home_team_id"
	if effect.Side == "away" {
		column = "away_team_id"
	}
	var teamID int
	if err = tx.Get(&teamID, "SELECT "+column+" FROM fixture WHERE id = ?", fixtureID); err != nil || teamID <= 0 {
		if err == nil {
			err = errors.New("invalid planned effect team")
		}
		return effect, result, nil, err
	}
	e.cacheClock(state)
	in := secondaryEventInput{FixtureID: fixtureID, Minute: plan.Minute, PlayerID: effect.PlayerID, Side: effect.Side, Detail: effect.Detail}
	if isSetPieceAward(effect.Kind) {
		if effect.PlayerID > 0 {
			var playerID int
			err = tx.Get(&playerID, "SELECT id FROM player WHERE id = ? AND team_id = ? FOR UPDATE", effect.PlayerID, teamID)
		}
		if err == nil {
			result.EventID, err = e.insertSecondaryEvent(tx, in, effect.Kind)
		}
	} else if effect.Kind == "injury" {
		result.EventID, err = e.applyInjuryEventTx(tx, teamID, injuryEventInput{secondaryEventInput: in, Weeks: effect.Weeks, InjuryType: effect.InjuryType})
	} else {
		result, err = e.applyCardEventTx(tx, teamID, cardEventInput{secondaryEventInput: in, Kind: effect.Kind})
	}
	// A player transferred between planning and consumption can no longer be
	// found on the expected roster. Retrying the same lookup would wedge the
	// fixture forever, so this follows the same no-op convention already used
	// for a live (non-durable) injury in commitInjuryEvent: skip, no event,
	// and let the cursor below advance past it like an already-applied effect.
	if err == sql.ErrNoRows {
		log.Printf("[MATCH %d] skipped planned %s effect for player %d — no longer on target roster", fixtureID, effect.Kind, effect.PlayerID)
		err, result = nil, secondaryEventResult{}
	}
	if err != nil {
		return effect, secondaryEventResult{}, nil, err
	}
	plan.Cursor++
	var next *string
	if plan.Cursor < len(effects) {
		encoded, err := json.Marshal(plan)
		if err != nil {
			return effect, secondaryEventResult{}, nil, err
		}
		value := string(encoded)
		next = &value
	}
	changed, err := tx.Exec("UPDATE match_state SET pending_tick_effects = ? WHERE fixture_id = ? AND tick_sequence = ?", next, fixtureID, state.TickSequence)
	if err == nil {
		err = secondaryRows(changed, 1, 1)
	}
	if err != nil {
		return effect, secondaryEventResult{}, nil, err
	}
	if err = tx.Commit(); err != nil {
		return effect, secondaryEventResult{}, nil, err
	}
	return effect, result, next, nil
}

func (e *MatchEngine) publishPlannedEffect(fixtureID, minute int, effect plannedEffect, result secondaryEventResult) {
	var detail struct {
		Description string `json:"description"`
		PlayerName  string `json:"player_name"`
	}
	_ = json.Unmarshal([]byte(effect.Detail), &detail)
	if isSetPieceAward(effect.Kind) {
		e.broadcastEvent(fixtureID, result.EventID, minute, effect.Kind, effect.Side, detail.Description, 0, 0, "")
		return
	}
	loc := getLocale(e.fixtureLang(fixtureID))
	if effect.Kind == "injury" {
		clearMatchStrengthCache(fixtureID)
		e.broadcastEvent(fixtureID, result.EventID, minute, "injury", effect.Side, detail.Description, 0, 0, "", streamPayload{
			"player_name": detail.PlayerName, "injury_type": effect.InjuryType, "injury_weeks": effect.Weeks,
		})
		title, body, telegram := injuryNotification(loc, detail.PlayerName, effect.InjuryType, effect.Weeks)
		e.notifyMatchAsync(fixtureID, e.teamUserID(fixtureID, effect.Side), "injury", "🏥", title, body, telegram,
			telegramMatchCategory(e.telegramMatchScope(fixtureID), "injuries"))
		return
	}
	reason := loc.CardReasonSecondYellow
	if effect.Kind == "yellow_card" {
		reason = fmt.Sprintf(loc.CardReasonYellowBan, result.YellowCards)
	} else {
		clearMatchStrengthCache(fixtureID)
	}
	e.broadcastEvent(fixtureID, result.EventID, minute, effect.Kind, effect.Side, detail.Description, 0, 0, "")
	if title, body, telegram, ok := disciplineNotification(loc, detail.PlayerName, reason, result.DisciplineMatches); ok {
		e.notifyMatchAsync(fixtureID, e.teamUserID(fixtureID, effect.Side), "discipline", "🟥", title, body,
			telegram, telegramMatchCategory(e.telegramMatchScope(fixtureID), "suspensions"))
	}
}
