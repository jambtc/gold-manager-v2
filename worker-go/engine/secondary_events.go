package engine

import (
	"database/sql"
	"fmt"
	"strings"

	"github.com/jmoiron/sqlx"
)

// Planning, commentary and RNG remain in the caller, under the fixture tick lock.
// These events belong to the primary tick: never advance its sequence/deadline.
type secondaryEventInput struct {
	FixtureID, Minute, PlayerID int
	Side, Detail                string
}

type cardEventInput struct {
	secondaryEventInput
	Kind string // yellow_card or red_card, already chosen by the caller
}

type secondaryEventResult struct {
	EventID           int64
	YellowCards       int
	DisciplineMatches int // added yellow ban, or total remaining ban for a red
}

type injuryEventInput struct {
	secondaryEventInput
	Weeks      int
	InjuryType string
}

func (in secondaryEventInput) validate() error {
	if in.FixtureID <= 0 || in.PlayerID <= 0 || in.Minute < 0 || (in.Side != "home" && in.Side != "away") {
		return fmt.Errorf("invalid secondary event identity")
	}
	return nil
}

// Lock state first, matching other tick transactions. Resolve ownership on this
// connection, not through helpers which may use another pooled connection.
func (e *MatchEngine) beginSecondaryEvent(in secondaryEventInput) (*sqlx.Tx, int, error) {
	tx, err := e.DB.Beginx()
	if err != nil {
		return nil, 0, err
	}
	var fixtureID, teamID int
	err = tx.Get(&fixtureID, "SELECT fixture_id FROM match_state WHERE fixture_id = ? FOR UPDATE", in.FixtureID)
	if err == nil {
		column := "home_team_id"
		if in.Side == "away" {
			column = "away_team_id"
		}
		err = tx.Get(&teamID, "SELECT "+column+" FROM fixture WHERE id = ?", in.FixtureID)
	}
	if err == nil && (fixtureID != in.FixtureID || teamID <= 0) {
		err = fmt.Errorf("invalid secondary event fixture/team")
	}
	if err != nil {
		_ = tx.Rollback()
		return nil, 0, err
	}
	return tx, teamID, nil
}

func secondaryRows(result sql.Result, minimum, maximum int64) error {
	n, err := result.RowsAffected()
	if err != nil {
		return err
	}
	if n < minimum || (maximum >= 0 && n > maximum) {
		return fmt.Errorf("unexpected secondary event affected rows: %d", n)
	}
	return nil
}

// execMatchEvent also writes the clock. Zero changed clock rows is legitimate
// for a secondary event at the primary tick's already-persisted clock position.
// The state row is known to exist and locked by beginSecondaryEvent.
type secondaryEventExecutor struct{ eventExecutor }

func (x secondaryEventExecutor) Exec(query string, args ...interface{}) (sql.Result, error) {
	res, err := x.eventExecutor.Exec(query, args...)
	if err == nil {
		minimum := int64(0)
		if strings.HasPrefix(query, "INSERT INTO match_event ") {
			minimum = 1
		}
		err = secondaryRows(res, minimum, 1)
	}
	return res, err
}

func (e *MatchEngine) insertSecondaryEvent(tx *sqlx.Tx, in secondaryEventInput, kind string) (int64, error) {
	var playerID interface{}
	if in.PlayerID > 0 {
		playerID = in.PlayerID
	}
	res, err := e.execMatchEvent(secondaryEventExecutor{tx},
		"INSERT INTO match_event (fixture_id, minute, type, team_side, player_id, detail) VALUES (?, ?, ?, ?, ?, ?)",
		in.FixtureID, in.Minute, kind, in.Side, playerID, in.Detail)
	if err != nil {
		return 0, err
	}
	id, err := res.LastInsertId()
	if err != nil {
		return 0, err
	}
	if id <= 0 {
		return 0, fmt.Errorf("invalid secondary event ID: %d", id)
	}
	return id, nil
}

// Return publishable data only after commit. Yellow counters must be read under
// a player lock: planning-time values can be stale across different fixtures.
func (e *MatchEngine) commitCardEvent(in cardEventInput) (secondaryEventResult, error) {
	if err := in.secondaryEventInput.validate(); err != nil {
		return secondaryEventResult{}, err
	}
	if in.Kind != "yellow_card" && in.Kind != "red_card" {
		return secondaryEventResult{}, fmt.Errorf("invalid card event kind")
	}
	tx, teamID, err := e.beginSecondaryEvent(in.secondaryEventInput)
	if err != nil {
		return secondaryEventResult{}, err
	}
	defer tx.Rollback()
	out, err := e.applyCardEventTx(tx, teamID, in)
	if err != nil {
		return secondaryEventResult{}, err
	}
	if err = tx.Commit(); err != nil {
		return secondaryEventResult{}, err
	}
	return out, nil
}

// Caller owns the match_state lock and commits the event with its durable plan
// cursor. Never publish or commit a nested transaction from this helper.
func (e *MatchEngine) applyCardEventTx(tx *sqlx.Tx, teamID int, in cardEventInput) (secondaryEventResult, error) {
	var player struct {
		Yellow    int `db:"yellow_cards"`
		Suspended int `db:"suspended_matches"`
	}
	if err := tx.Get(&player, "SELECT yellow_cards, suspended_matches FROM player WHERE id = ? AND team_id = ? FOR UPDATE", in.PlayerID, teamID); err != nil {
		return secondaryEventResult{}, err
	}
	out := secondaryEventResult{YellowCards: player.Yellow}
	var res sql.Result
	var err error
	if in.Kind == "red_card" {
		// Preserve existing Go semantics: a red sets a minimum, not an added ban.
		out.DisciplineMatches = max(player.Suspended, 1)
		res, err = tx.Exec("UPDATE player SET red_cards = red_cards+1, suspended_matches = GREATEST(suspended_matches,1) WHERE id = ?", in.PlayerID)
	} else {
		out.YellowCards++
		out.DisciplineMatches = yellowCardBanLength(out.YellowCards)
		res, err = tx.Exec("UPDATE player SET yellow_cards = ?, suspended_matches = suspended_matches + ? WHERE id = ?", out.YellowCards, out.DisciplineMatches, in.PlayerID)
	}
	if err == nil {
		err = secondaryRows(res, 1, 1)
	}
	if err != nil {
		return secondaryEventResult{}, err
	}
	if in.Kind == "red_card" {
		column := "home_ejected"
		if in.Side == "away" {
			column = "away_ejected"
		}
		res, err = tx.Exec("UPDATE match_state SET "+column+" = 1 WHERE fixture_id = ?", in.FixtureID)
		if err == nil {
			err = secondaryRows(res, 0, 1) // flag may already be set for this team
		}
		if err != nil {
			return secondaryEventResult{}, err
		}
	}
	out.EventID, err = e.insertSecondaryEvent(tx, in.secondaryEventInput, in.Kind)
	if err != nil {
		return secondaryEventResult{}, err
	}
	return out, nil
}

// A missing/already-injured player returns (0, nil), with no durable writes.
// All notifications, broadcasts and cache invalidation belong after this call.
func (e *MatchEngine) commitInjuryEvent(in injuryEventInput) (int64, error) {
	if err := in.secondaryEventInput.validate(); err != nil {
		return 0, err
	}
	if in.Weeks < 1 || in.Weeks > 4 || in.InjuryType == "" {
		return 0, fmt.Errorf("invalid injury severity")
	}
	tx, teamID, err := e.beginSecondaryEvent(in.secondaryEventInput)
	if err != nil {
		return 0, err
	}
	defer tx.Rollback()
	id, err := e.applyInjuryEventTx(tx, teamID, in)
	if err == sql.ErrNoRows {
		return 0, nil
	}
	if err != nil || id == 0 {
		return 0, err
	}
	if err = tx.Commit(); err != nil {
		return 0, err
	}
	return id, nil
}

// The durable effects consumer commits the injury and its cursor together.
func (e *MatchEngine) applyInjuryEventTx(tx *sqlx.Tx, teamID int, in injuryEventInput) (int64, error) {
	var weeks int
	err := tx.Get(&weeks, "SELECT COALESCE(injury_weeks, 0) FROM player WHERE id = ? AND team_id = ? FOR UPDATE", in.PlayerID, teamID)
	if err == nil && weeks != 0 {
		return 0, nil
	}
	if err != nil {
		return 0, err
	}
	res, err := tx.Exec("UPDATE player SET injury_weeks = ?, injury_type = ?, `condition` = 0 WHERE id = ? AND COALESCE(injury_weeks, 0) = 0", in.Weeks, in.InjuryType, in.PlayerID)
	if err == nil {
		err = secondaryRows(res, 1, 1)
	}
	if err != nil {
		return 0, err
	}
	res, err = tx.Exec("DELETE FROM man_marking WHERE marker_id = ? OR marked_id = ?", in.PlayerID, in.PlayerID)
	if err == nil {
		err = secondaryRows(res, 0, -1)
	}
	if err != nil {
		return 0, err
	}
	res, err = tx.Exec(`DELETE fs FROM formation_slot fs
		JOIN formation f ON f.id = fs.formation_id
		WHERE fs.player_id = ? AND f.team_id = ?
		AND COALESCE(f.is_active, 0) = 1 AND COALESCE(f.is_snapshot, 0) = 0`, in.PlayerID, teamID)
	if err == nil {
		err = secondaryRows(res, 0, -1)
	}
	if err != nil {
		return 0, err
	}
	id, err := e.insertSecondaryEvent(tx, in.secondaryEventInput, "injury")
	if err != nil {
		return 0, err
	}
	return id, nil
}
