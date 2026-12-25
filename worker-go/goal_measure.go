package main

import (
	"encoding/json"
	"flag"
	"fmt"
	"log"
	"math/rand"
	"os"
	"strings"

	"gold-manager-worker/engine"
)

// SIP-0319 phase 4: "goal-measure" replays real league fixtures with the real squads
// in instant mode and reports the goal distribution, to calibrate GM_GOAL_THRESHOLD
// in minutes instead of a season. Instant mode writes to the database on every tick
// (state, stats, condition, injuries), so the command runs ONLY on a throw-away copy
// whose name ends in "_sim" (see scripts/goal-threshold-sim.sh); it refuses any
// other database. The LLM is switched off for the run.

const simDatabaseSuffix = "_sim"

// isSimDatabase accepts only a throw-away copy, never the game database.
func isSimDatabase(name string) bool {
	name = strings.TrimSpace(name)
	return len(name) > len(simDatabaseSuffix) && strings.HasSuffix(name, simDatabaseSuffix)
}

type goalResult struct {
	Home, Away int
}

type goalSummary struct {
	Threshold      string  `json:"threshold"`
	Seed           int64   `json:"seed"`
	Matches        int     `json:"matches"`
	Failed         int     `json:"failed"`
	AverageGoals   float64 `json:"average_goals"`
	AverageHome    float64 `json:"average_home_goals"`
	AverageAway    float64 `json:"average_away_goals"`
	NilNilPercent  float64 `json:"nil_nil_percent"`
	SixPlusPercent float64 `json:"six_plus_percent"`
	HomeWinPercent float64 `json:"home_win_percent"`
	DrawPercent    float64 `json:"draw_percent"`
	AwayWinPercent float64 `json:"away_win_percent"`
	GoalsHistogram []int   `json:"goals_histogram"` // index = total goals, last bucket = 8 or more
}

func percent(n, total int) float64 {
	if total == 0 {
		return 0
	}
	return float64(n) * 100 / float64(total)
}

func summarizeGoals(results []goalResult, failed int, threshold string, seed int64) goalSummary {
	s := goalSummary{Threshold: threshold, Seed: seed, Matches: len(results), Failed: failed, GoalsHistogram: make([]int, 9)}
	if len(results) == 0 {
		return s
	}
	home, away, nilNil, sixPlus, homeWins, draws, awayWins := 0, 0, 0, 0, 0, 0, 0
	for _, r := range results {
		home += r.Home
		away += r.Away
		total := r.Home + r.Away
		if total == 0 {
			nilNil++
		}
		if total >= 6 {
			sixPlus++
		}
		switch {
		case r.Home > r.Away:
			homeWins++
		case r.Home == r.Away:
			draws++
		default:
			awayWins++
		}
		if total > 8 {
			total = 8
		}
		s.GoalsHistogram[total]++
	}
	n := float64(len(results))
	s.AverageHome = float64(home) / n
	s.AverageAway = float64(away) / n
	s.AverageGoals = float64(home+away) / n
	s.NilNilPercent = percent(nilNil, len(results))
	s.SixPlusPercent = percent(sixPlus, len(results))
	s.HomeWinPercent = percent(homeWins, len(results))
	s.DrawPercent = percent(draws, len(results))
	s.AwayWinPercent = percent(awayWins, len(results))
	return s
}

// claimMeasureFixture resets a league fixture of the copy and marks it playing,
// the same clean start the youth claim uses. The stored weather is kept: it is
// part of the real conditions the threshold is measured under (SIP-0315).
func claimMeasureFixture(fixtureID int) error {
	tx, err := db.Beginx()
	if err != nil {
		return err
	}
	defer tx.Rollback()
	for _, q := range []string{
		"DELETE FROM match_event WHERE fixture_id = ?",
		"DELETE FROM match_state WHERE fixture_id = ?",
		"DELETE FROM player_stat WHERE fixture_id = ?",
	} {
		if _, err := tx.Exec(q, fixtureID); err != nil {
			return err
		}
	}
	if _, err := tx.Exec("UPDATE fixture SET weather = ? WHERE id = ? AND weather IS NULL", engine.NeutralWeatherCode, fixtureID); err != nil {
		return err
	}
	if _, err := tx.Exec("UPDATE fixture SET status = 1, home_score = 0, away_score = 0, started_at = UNIX_TIMESTAMP() WHERE id = ?", fixtureID); err != nil {
		return err
	}
	return tx.Commit()
}

// runGoalMeasureCommand handles "goal-measure [-fixtures N] [-seed S]".
func runGoalMeasureCommand(args []string) int {
	fs := flag.NewFlagSet("goal-measure", flag.ContinueOnError)
	limit := fs.Int("fixtures", 200, "finished league fixtures to replay, most recent first, with today's squads")
	seed := fs.Int64("seed", 319, "random seed, same value for every threshold to compare like with like")
	if err := fs.Parse(args); err != nil {
		return 2
	}
	if *limit < 1 || *limit > 2000 {
		log.Println("goal-measure: -fixtures must be between 1 and 2000")
		return 2
	}
	var dbName string
	if err := db.Get(&dbName, "SELECT DATABASE()"); err != nil || !isSimDatabase(dbName) {
		log.Printf("goal-measure: refusing to run on database %q: only a throw-away copy ending in %q is allowed", dbName, simDatabaseSuffix)
		return 2
	}
	// no LLM calls for a measurement run
	_ = os.Setenv("GM_LLM_ENABLED", "0")
	rand.Seed(*seed)

	ids := []int{}
	if err := db.Select(&ids, `
		SELECT f.id FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		WHERE c.type = 'league' AND f.status = 2
		ORDER BY f.match_date DESC, f.id DESC
		LIMIT ?`, *limit); err != nil {
		log.Printf("goal-measure: fixture select error: %v", err)
		return 1
	}
	if len(ids) == 0 {
		log.Println("goal-measure: no finished league fixture to replay")
		return 1
	}

	results := make([]goalResult, 0, len(ids))
	failed := 0
	for _, id := range ids {
		if err := claimMeasureFixture(id); err != nil {
			failed++
			log.Printf("goal-measure: fixture %d claim error: %v", id, err)
			continue
		}
		if err := ensureCPUFormationsForFixture(id); err != nil {
			failed++
			log.Printf("goal-measure: fixture %d formations: %v", id, err)
			continue
		}
		if err := matchEngine.RunInstant(id); err != nil {
			failed++
			log.Printf("goal-measure: fixture %d: %v", id, err)
			continue
		}
		var r goalResult
		if err := db.QueryRow("SELECT home_score, away_score FROM fixture WHERE id = ?", id).Scan(&r.Home, &r.Away); err != nil {
			failed++
			continue
		}
		results = append(results, r)
	}
	matchEngine.DrainAccessoryTasks()

	s := summarizeGoals(results, failed, strings.TrimSpace(os.Getenv("GM_GOAL_THRESHOLD")), *seed)
	out, _ := json.Marshal(s)
	fmt.Println(string(out))
	if len(results) == 0 {
		return 1
	}
	return 0
}
