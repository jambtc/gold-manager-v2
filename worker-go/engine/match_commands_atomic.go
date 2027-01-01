package engine

import (
	"context"
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"strconv"
	"time"

	"github.com/jmoiron/sqlx"
	"gold-manager-worker/models"
)

type matchCommandOutcome uint8

const (
	matchCommandPending matchCommandOutcome = iota
	matchCommandApplied
	matchCommandRejected
)

// matchCommandHandler must use tx for ALL reads, mutations and chronicle writes.
// Errors are execution failures, never rejections. Pending defers execution (for
// example, versioned-clock substitutions belong to runSubstitutionTick).
// Do not call helpers using e.DB, start/commit transactions, publish events or
// mutate caches here. Stage publication data locally; publish only after this
// helper returns Applied with nil error. Rejected discards any handler writes.
type matchCommandHandler func(tx *sqlx.Tx, command models.MatchCommand) (matchCommandOutcome, error)

// consumeMatchCommandAtomic keeps ownership/payload checks and execution inside
// one transaction. Wrapping the old processMatchCommands method is NOT safe.
// Lock order matches runSubstitutionTick: match_state, then match_command.
func consumeMatchCommandAtomic(ctx context.Context, db *sqlx.DB, fixtureID, commandID, minute int, handle matchCommandHandler) (matchCommandOutcome, error) {
	if db == nil || handle == nil || fixtureID <= 0 || commandID <= 0 || minute < 0 {
		return matchCommandPending, fmt.Errorf("invalid atomic match command arguments")
	}
	tx, err := db.BeginTxx(ctx, nil)
	if err != nil {
		return matchCommandPending, err
	}
	defer tx.Rollback()

	var locked int
	if err = tx.GetContext(ctx, &locked, "SELECT fixture_id FROM match_state WHERE fixture_id = ? FOR UPDATE", fixtureID); err != nil {
		return matchCommandPending, err
	}
	command := models.MatchCommand{FixtureID: fixtureID}
	err = tx.GetContext(ctx, &command,
		"SELECT id, team_id, command_type, COALESCE(payload, '') AS payload FROM match_command WHERE fixture_id = ? AND id = ? AND processed = 0 FOR UPDATE",
		fixtureID, commandID)
	if errors.Is(err, sql.ErrNoRows) {
		return matchCommandPending, nil
	}
	if err != nil {
		return matchCommandPending, err
	}
	// An explicit rejection must not commit even accidental partial gameplay writes.
	if _, err = tx.ExecContext(ctx, "SAVEPOINT match_command_gameplay"); err != nil {
		return matchCommandPending, err
	}
	outcome, err := handle(tx, command)
	if err != nil {
		return matchCommandPending, err
	}
	switch outcome {
	case matchCommandPending:
		return matchCommandPending, nil
	case matchCommandRejected:
		if _, err = tx.ExecContext(ctx, "ROLLBACK TO SAVEPOINT match_command_gameplay"); err != nil {
			return matchCommandPending, err
		}
	case matchCommandApplied:
	default:
		return matchCommandPending, fmt.Errorf("invalid match command outcome: %d", outcome)
	}
	result, err := tx.ExecContext(ctx,
		"UPDATE match_command SET processed = 1, executed_at_minute = ? WHERE fixture_id = ? AND id = ? AND processed = 0",
		minute, fixtureID, commandID)
	if err != nil {
		return matchCommandPending, err
	}
	count, err := result.RowsAffected()
	if err != nil {
		return matchCommandPending, err
	}
	if count != 1 {
		return matchCommandPending, fmt.Errorf("match command processed marker changed: %d rows", count)
	}
	if err = tx.Commit(); err != nil {
		// Commit errors can be ambiguous. Never publish; reread the durable marker
		// on retry rather than assuming either success or rollback.
		return matchCommandPending, err
	}
	return outcome, nil
}

type atomicTacticCommand struct {
	Tactic        string `json:"tactic"`
	Marking       string `json:"marking"`
	OffsideTrap   int    `json:"offside_trap"`
	TrainedTactic string `json:"trained_tactic"`
}

// processMatchCommandsAtomic replaces the old consumer; do not run both.
// Integration: replace processMatchCommands's body with
// e.processMatchCommandsAtomic(fixtureID, minute). Existing callers stay unchanged.
func (e *MatchEngine) processMatchCommandsAtomic(fixtureID, minute int) {
	var commands []models.MatchCommand
	if err := e.DB.Select(&commands,
		"SELECT id, team_id, command_type, COALESCE(payload, '') AS payload FROM match_command WHERE fixture_id = ? AND processed = 0 ORDER BY id ASC LIMIT 10",
		fixtureID); err != nil {
		log.Printf("[MATCH %d] command selection failed: %v", fixtureID, err)
		return
	}
	for _, candidate := range commands {
		// These helpers only read cosmetic data and may use e.DB. Run before
		// Begin, including pickTemplate's locale, team and recent-text reads.
		// On cosmetic query failure they retain their existing localized fallbacks.
		lang := e.fixtureLang(fixtureID)
		loc := getLocale(lang)
		var teamName, tacticDescription string
		switch candidate.CommandType {
		case "effort_change":
			_ = e.DB.Get(&teamName, "SELECT name FROM team WHERE id = ?", candidate.TeamID)
		case "tactic":
			var payload atomicTacticCommand
			if json.Unmarshal([]byte(candidate.Payload), &payload) == nil && payload.Tactic != "" {
				coachName := e.headCoachLookup(candidate.TeamID)
				coach := coachOrFallback(coachName, lang)
				tacticDescription = fmt.Sprintf(loc.TacticChange, coach)
				// #158: the line must describe the change actually made, read against what is in play.
				subtype := ""
				if prev, err := e.tacticInPlayForTeam(fixtureID, candidate.TeamID); err == nil {
					subtype = tacticChangeSubtype(prev, cpuTacticDecision(payload))
				}
				var keep func(string) bool
				if coachName == "" {
					keep = templateDoesNotNameCoach
				}
				if template, ok := e.pickTemplateWhere("tactic_change", subtype, "", minute, fixtureID, map[string]string{
					"coach": coach, "tactic": payload.Tactic, "marking": payload.Marking,
					"offside_trap": strconv.Itoa(payload.OffsideTrap), "trained_tactic": payload.TrainedTactic,
				}, keep); ok {
					tacticDescription = template
				}
			}
		}
		var eventID int64
		var eventType, side, description string
		var tactic atomicTacticCommand
		outcome, err := consumeMatchCommandAtomic(context.Background(), e.DB, fixtureID, candidate.ID, minute,
			func(tx *sqlx.Tx, command models.MatchCommand) (matchCommandOutcome, error) {
				// Cosmetics must describe the command actually locked, not stale input.
				if command.TeamID != candidate.TeamID || command.CommandType != candidate.CommandType || command.Payload != candidate.Payload {
					return matchCommandPending, nil
				}
				var home, away int
				if err := tx.QueryRow("SELECT home_team_id, away_team_id FROM fixture WHERE id = ?", fixtureID).Scan(&home, &away); err != nil {
					return matchCommandPending, err
				}
				side = "home"
				if command.TeamID <= 0 || (command.TeamID != home && command.TeamID != away) {
					return matchCommandRejected, nil
				}
				if command.TeamID == away {
					side = "away"
				}
				var detail string
				var playerID int
				switch command.CommandType {
				case "substitution":
					if clock, ok := e.clocks.Load(fixtureID); ok && clock.(matchClock).Version > 0 {
						return matchCommandPending, nil
					}
					state := models.MatchState{FixtureID: fixtureID}
					if err := tx.Get(&state, "SELECT home_formation_id, away_formation_id, home_subs_used, away_subs_used, clock_version FROM match_state WHERE fixture_id = ?", fixtureID); err != nil {
						return matchCommandPending, err
					}
					if state.ClockVersion > 0 {
						return matchCommandPending, nil
					}
					var order substitutionOrder
					if json.Unmarshal([]byte(command.Payload), &order) != nil {
						return matchCommandRejected, nil
					}
					// Share the queue's team, slot, red-card, availability, re-entry
					// and substitution-limit checks rather than duplicate game rules.
					pair, valid, err := substitutionPair(tx, &state, command.TeamID, home, away, order)
					if err != nil {
						return matchCommandPending, err
					}
					if !valid {
						return matchCommandRejected, nil
					}
					formationID, subsCol := state.HomeFormationID, "home_subs_used"
					if side == "away" {
						formationID, subsCol = state.AwayFormationID, "away_subs_used"
					}
					result, err := tx.Exec("UPDATE formation_slot SET player_id = ? WHERE formation_id = ? AND player_id = ? LIMIT 1", order.In, *formationID, order.Out)
					if err != nil {
						return matchCommandPending, err
					}
					count, err := result.RowsAffected()
					if err != nil {
						return matchCommandPending, err
					}
					if count != 1 {
						return matchCommandPending, fmt.Errorf("substitution slot changed")
					}
					if _, err := tx.Exec(fmt.Sprintf("UPDATE match_state SET %s = %s + 1 WHERE fixture_id = ?", subsCol, subsCol), fixtureID); err != nil {
						return matchCommandPending, err
					}
					eventType, playerID = "substitution", order.In
					description = fmt.Sprintf(loc.Substitution, pair["out_name"], pair["in_name"])
					encoded, err := json.Marshal(map[string]interface{}{
						"description": description, "out": order.Out, "in": order.In,
						"out_name": pair["out_name"], "in_name": pair["in_name"],
					})
					if err != nil {
						return matchCommandPending, err
					}
					detail = string(encoded)
				case "effort_change":
					var payload struct {
						EffortLevel *int `json:"effort_level"`
					}
					if json.Unmarshal([]byte(command.Payload), &payload) != nil || payload.EffortLevel == nil {
						return matchCommandRejected, nil
					}
					effort := *payload.EffortLevel
					if effort < 0 || effort > 100 || effort%25 != 0 {
						return matchCommandRejected, nil
					}
					col := "home_effort_level"
					if side == "away" {
						col = "away_effort_level"
					}
					if _, err := tx.Exec(fmt.Sprintf("UPDATE match_state SET %s = ? WHERE fixture_id = ?", col), effort, fixtureID); err != nil {
						return matchCommandPending, err
					}
					eventType = "effort_change"
					description = fmt.Sprintf(loc.EffortChange, teamName, effort)
					encoded, err := json.Marshal(map[string]interface{}{"description": description, "effort_level": effort})
					if err != nil {
						return matchCommandPending, err
					}
					detail = string(encoded)
				case "tactic":
					if json.Unmarshal([]byte(command.Payload), &tactic) != nil || tactic.Tactic == "" {
						return matchCommandRejected, nil
					}
					formCol := "home_formation_id"
					if side == "away" {
						formCol = "away_formation_id"
					}
					var formationID int
					if err := tx.Get(&formationID, fmt.Sprintf("SELECT COALESCE(%s, 0) FROM match_state WHERE fixture_id = ?", formCol), fixtureID); err != nil {
						return matchCommandPending, err
					}
					if formationID <= 0 {
						return matchCommandRejected, nil
					}
					var owner int
					if err := tx.Get(&owner, "SELECT team_id FROM formation WHERE id = ? FOR UPDATE", formationID); err != nil {
						if errors.Is(err, sql.ErrNoRows) {
							return matchCommandRejected, nil
						}
						return matchCommandPending, err
					}
					if owner != command.TeamID {
						return matchCommandRejected, nil
					}
					var trained interface{}
					if tactic.TrainedTactic != "" {
						trained = tactic.TrainedTactic
					}
					if _, err := tx.Exec("UPDATE formation SET tactic = ?, marking = ?, offside_trap = ?, trained_tactic = ?, updated_at = ? WHERE id = ?",
						tactic.Tactic, tactic.Marking, tactic.OffsideTrap, trained, time.Now().Unix(), formationID); err != nil {
						return matchCommandPending, err
					}
					eventType, description = "tactic_change", tacticDescription
					encoded, err := json.Marshal(map[string]interface{}{
						"type": eventType, "tactic": tactic.Tactic, "marking": tactic.Marking,
						"offside_trap": tactic.OffsideTrap, "trained_tactic": tactic.TrainedTactic, "description": description,
					})
					if err != nil {
						return matchCommandPending, err
					}
					detail = string(encoded)
				default:
					return matchCommandRejected, nil
				}
				// execMatchEvent is safe with tx: its event and clock writes use
				// only the supplied executor, not the pooled DB connection.
				var result sql.Result
				var err error
				if eventType == "substitution" {
					result, err = e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, player_id, detail) VALUES (?, ?, 'substitution', ?, ?, ?)", fixtureID, minute, side, playerID, detail)
				} else if eventType == "effort_change" {
					result, err = e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, 'effort_change', ?, ?)", fixtureID, minute, side, detail)
				} else {
					result, err = e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, 'tactic_change', ?, ?)", fixtureID, minute, side, detail)
				}
				if err != nil {
					return matchCommandPending, err
				}
				eventID, err = result.LastInsertId()
				if err != nil {
					return matchCommandPending, err
				}
				if eventID <= 0 {
					return matchCommandPending, fmt.Errorf("invalid match command event ID: %d", eventID)
				}
				return matchCommandApplied, nil
			})
		if err != nil {
			log.Printf("[MATCH %d] command %d failed; retry pending: %v", fixtureID, candidate.ID, err)
			return
		}
		if outcome != matchCommandApplied {
			continue
		}
		if eventType == "substitution" {
			clearMatchStrengthCache(fixtureID)
		}
		if eventType == "tactic_change" {
			e.broadcastTacticChange(fixtureID, eventID, minute, side, description, tactic.Tactic, tactic.Marking, tactic.OffsideTrap, tactic.TrainedTactic)
		} else {
			e.broadcastEvent(fixtureID, eventID, minute, eventType, side, description, 0, 0, "")
		}
	}
}
