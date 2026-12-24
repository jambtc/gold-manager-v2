package engine

import (
	"encoding/json"
	"errors"
	"fmt"
	"strings"
	"sync"
	"time"

	"github.com/jmoiron/sqlx"
)

// SIP-0319: instant mode plays a whole fixture in one run with the live formulas:
// no wall-clock pacing, no stream to the browser, no LLM text and, apart from the
// final result, no manager notification. It is used for youth (Primavera) fixtures,
// which the live scheduler skips on purpose.

// instantFixtures holds the fixtures currently played in instant mode.
var instantFixtures sync.Map

// maxInstantTicks bounds one instant run. A regular match needs about 100-130
// ticks (90 minutes, stoppage, half-time pause); the margin covers extra time.
const maxInstantTicks = 1000

// ErrInstantNotFinished is returned when a fixture does not reach full time
// within maxInstantTicks.
var ErrInstantNotFinished = errors.New("instant match did not reach full time")

// youthKeptEventTypes are the only events kept for a youth fixture: player stats,
// youth standings, the admin standings rebuild and the scorer sheet are computed
// from them. Everything else is internal to the simulation and is dropped.
var youthKeptEventTypes = []string{"goal", "yellow_card", "red_card", "gk_save", "penalty_miss", "substitution"}

func isInstantFixture(fixtureID int) bool {
	_, ok := instantFixtures.Load(fixtureID)
	return ok
}

// instantNotificationAllowed keeps only the full-time result notification, the
// one the youth matches have always sent.
func instantNotificationAllowed(fixtureID int, telegramCategory string) bool {
	return !isInstantFixture(fixtureID) || strings.HasSuffix(telegramCategory, "_results")
}

// RunInstant plays a fixture already marked as playing (status 1) until full time,
// then keeps only the essential events. The caller owns admission (status 0 -> 1).
func (e *MatchEngine) RunInstant(fixtureID int) error {
	instantFixtures.Store(fixtureID, struct{}{})
	defer instantFixtures.Delete(fixtureID)

	for tick := 0; tick < maxInstantTicks; tick++ {
		if err := e.RunTick(fixtureID); err != nil && !errors.Is(err, errMatchTickStale) {
			return fmt.Errorf("fixture %d instant tick %d: %w", fixtureID, tick, err)
		}
		var status int
		if err := e.DB.Get(&status, "SELECT status FROM fixture WHERE id = ?", fixtureID); err != nil {
			return err
		}
		if status == 2 {
			return e.pruneInstantEvents(fixtureID)
		}
	}
	return fmt.Errorf("fixture %d: %w", fixtureID, ErrInstantNotFinished)
}

// pruneInstantEvents deletes the internal events of a finished instant fixture.
func (e *MatchEngine) pruneInstantEvents(fixtureID int) error {
	query, args, err := sqlx.In("DELETE FROM match_event WHERE fixture_id = ? AND type NOT IN (?)", fixtureID, youthKeptEventTypes)
	if err != nil {
		return err
	}
	_, err = e.DB.Exec(e.DB.Rebind(query), args...)
	return err
}

// youthStandingDelta mirrors the PHP youth standings update (MatchEngine::updateStanding):
// result, goals, penalty goals, clean sheet and biggest win at home or away.
type youthStandingDelta struct {
	Won, Drawn, Lost, Points       int
	GoalsFor, GoalsAgainst         int
	PenaltiesFor, PenaltiesAgainst int
	CleanSheet                     int
	WinMarginHome, WinMarginAway   int
}

func youthStandingFor(goalsFor, goalsAgainst, penaltiesFor, penaltiesAgainst int, isHome bool) youthStandingDelta {
	d := youthStandingDelta{
		GoalsFor: goalsFor, GoalsAgainst: goalsAgainst,
		PenaltiesFor: penaltiesFor, PenaltiesAgainst: penaltiesAgainst,
	}
	if goalsAgainst == 0 {
		d.CleanSheet = 1
	}
	switch {
	case goalsFor > goalsAgainst:
		d.Won, d.Points = 1, 3
		if isHome {
			d.WinMarginHome = goalsFor - goalsAgainst
		} else {
			d.WinMarginAway = goalsFor - goalsAgainst
		}
	case goalsFor == goalsAgainst:
		d.Drawn, d.Points = 1, 1
	default:
		d.Lost = 1
	}
	return d
}

// isPenaltyGoalDetail matches MatchEngine::isPenaltyGoal on the PHP side.
func isPenaltyGoalDetail(raw string) bool {
	var detail map[string]interface{}
	if json.Unmarshal([]byte(raw), &detail) != nil {
		return false
	}
	for _, key := range []string{"origin", "reason"} {
		if v, ok := detail[key].(string); ok && strings.EqualFold(v, "penalty") {
			return true
		}
	}
	isPenalty, _ := detail["is_penalty"].(bool)
	return isPenalty
}

// applyYouthStandingsTx updates both youth standing rows for a finished fixture.
func applyYouthStandingsTx(tx *sqlx.Tx, fixtureID, competitionID, homeTeamID, awayTeamID, homeScore, awayScore int) error {
	type goalRow struct {
		Side   string `db:"team_side"`
		Detail string `db:"detail"`
	}
	var goals []goalRow
	if err := tx.Select(&goals, "SELECT team_side, COALESCE(detail, '') AS detail FROM match_event WHERE fixture_id = ? AND type = 'goal'", fixtureID); err != nil {
		return err
	}
	homePens, awayPens := 0, 0
	for _, g := range goals {
		if !isPenaltyGoalDetail(g.Detail) {
			continue
		}
		if g.Side == "home" {
			homePens++
		} else {
			awayPens++
		}
	}
	if err := updateYouthStandingTx(tx, competitionID, homeTeamID, youthStandingFor(homeScore, awayScore, homePens, awayPens, true)); err != nil {
		return err
	}
	return updateYouthStandingTx(tx, competitionID, awayTeamID, youthStandingFor(awayScore, homeScore, awayPens, homePens, false))
}

func updateYouthStandingTx(tx *sqlx.Tx, competitionID, teamID int, d youthStandingDelta) error {
	now := time.Now().Unix()
	res, err := tx.Exec(`
		UPDATE standing
		SET played = played + 1, won = won + ?, drawn = drawn + ?, lost = lost + ?, points = points + ?,
		    goals_for = goals_for + ?, goals_against = goals_against + ?,
		    penalties_for = penalties_for + ?, penalties_against = penalties_against + ?,
		    clean_sheets = clean_sheets + ?,
		    biggest_win_home = GREATEST(COALESCE(biggest_win_home, 0), ?),
		    biggest_win_away = GREATEST(COALESCE(biggest_win_away, 0), ?),
		    updated_at = ?
		WHERE competition_id = ? AND team_id = ?`,
		d.Won, d.Drawn, d.Lost, d.Points, d.GoalsFor, d.GoalsAgainst, d.PenaltiesFor, d.PenaltiesAgainst,
		d.CleanSheet, d.WinMarginHome, d.WinMarginAway, now, competitionID, teamID)
	if err != nil {
		return err
	}
	if rows, err := res.RowsAffected(); err != nil || rows > 0 {
		return err
	}
	_, err = tx.Exec(`
		INSERT INTO standing
		    (competition_id, team_id, points, played, won, drawn, lost, goals_for, goals_against,
		     penalties_for, penalties_against, clean_sheets, biggest_win_home, biggest_win_away, created_at, updated_at)
		VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
		competitionID, teamID, d.Points, d.Won, d.Drawn, d.Lost, d.GoalsFor, d.GoalsAgainst,
		d.PenaltiesFor, d.PenaltiesAgainst, d.CleanSheet, d.WinMarginHome, d.WinMarginAway, now, now)
	return err
}

// applyYouthMatchGrowthTx mirrors MatchEngine::applyYouthMatchGrowth: every youth
// player with at least 30 minutes gains +1 general skill, capped at potential.
func applyYouthMatchGrowthTx(tx *sqlx.Tx, fixtureID int) error {
	_, err := tx.Exec(`
		UPDATE player p
		JOIN player_stat ps ON ps.player_id = p.id AND ps.fixture_id = ?
		SET p.general_skill = LEAST(p.potential, p.general_skill + 1)
		WHERE ps.minutes_played >= 30 AND p.is_youth = 1`, fixtureID)
	return err
}
