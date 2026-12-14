package engine

import (
	"errors"
	"testing"

	"gold-manager-worker/models"
)

func TestOrdinaryTickMariaDB(t *testing.T) {
	db := localTickTestDB(t)
	db.SetMaxOpenConns(1)
	for _, query := range []string{
		"CREATE TEMPORARY TABLE match_state (id INT PRIMARY KEY, fixture_id INT UNIQUE, phase VARCHAR(20), current_minute INT, added_minute INT DEFAULT 0, clock_period_end INT DEFAULT 45, home_score INT DEFAULT 0, away_score INT DEFAULT 0, home_possession_ticks INT DEFAULT 0, away_possession_ticks INT DEFAULT 0, home_freshness_spent INT DEFAULT 0, away_freshness_spent INT DEFAULT 0, restart_goal_id INT NULL, restart_side VARCHAR(10) NULL, stoppage_seconds INT DEFAULT 0, tick_sequence BIGINT DEFAULT 9, next_tick_at BIGINT DEFAULT 1000, pending_tick_effects TEXT NULL) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE fixture (id INT PRIMARY KEY, match_date INT, home_score INT DEFAULT 0, away_score INT DEFAULT 0) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE match_event (id INT PRIMARY KEY AUTO_INCREMENT, fixture_id INT, minute INT, added_minute INT DEFAULT 0, clock_period_end INT DEFAULT 0, type VARCHAR(20), team_side VARCHAR(10) CHECK (team_side IN ('home', 'away')), player_id INT NULL, detail TEXT) ENGINE=InnoDB",
		"INSERT INTO fixture (id, match_date) VALUES (42, 123)",
		"INSERT INTO match_state (id, fixture_id, phase, current_minute) VALUES (7, 42, 'FIRST_HALF', 44)",
	} {
		if _, err := db.Exec(query); err != nil {
			t.Fatal(err)
		}
	}
	e := &MatchEngine{DB: db}
	state := models.MatchState{ID: 7, FixtureID: 42, Phase: "FIRST_HALF", CurrentMinute: 45, AddedMinute: 2, ClockVersion: 1, ClockPeriodEnd: 45, TickSequence: 9, HomeScore: 1, HomePossessionTicks: 21, AwayPossessionTicks: 19, HomeFreshnessSpent: 200, AwayFreshnessSpent: 210}
	e.cacheClock(state)
	if _, err := e.commitOrdinaryTick(&state, "goal", "invalid", nil, "{}"); err == nil {
		t.Fatal("expected event constraint failure")
	}
	var saved models.MatchState
	if err := db.Get(&saved, "SELECT * FROM match_state WHERE fixture_id = 42"); err != nil {
		t.Fatal(err)
	}
	if saved.HomeScore != 0 || saved.CurrentMinute != 44 || saved.TickSequence != 9 || saved.RestartGoalID != nil || *saved.NextTickAt != 1000 {
		t.Fatalf("failed ordinary tick partially persisted: %+v", saved)
	}
	goalID, err := e.commitOrdinaryTick(&state, "goal", "home", nil, "{}")
	if err != nil || goalID <= 0 {
		t.Fatalf("goal commit id=%d err=%v", goalID, err)
	}
	// Replaying the original snapshot must roll back goal, score and restart together.
	restarted := &MatchEngine{DB: db}
	if _, err := restarted.commitOrdinaryTick(&state, "goal", "home", nil, "{}"); !errors.Is(err, errMatchTickStale) {
		t.Fatalf("duplicate ordinary tick accepted: %v", err)
	}
	if err := db.Get(&saved, "SELECT * FROM match_state WHERE fixture_id = 42"); err != nil {
		t.Fatal(err)
	}
	if saved.HomeScore != 1 || saved.CurrentMinute != 45 || saved.AddedMinute != 2 || saved.ClockPeriodEnd != 45 || saved.TickSequence != 10 || *saved.NextTickAt != 1005 || saved.RestartGoalID == nil || int64(*saved.RestartGoalID) != goalID || saved.RestartSide == nil || *saved.RestartSide != "away" || saved.StoppageSeconds != 60 {
		t.Fatalf("incoherent goal checkpoint: %+v", saved)
	}
	if saved.HomePossessionTicks != 21 || saved.AwayPossessionTicks != 19 || saved.HomeFreshnessSpent != 200 || saved.AwayFreshnessSpent != 210 {
		t.Fatalf("goal lost possession or freshness: %+v", saved)
	}
	var count, score, scheduled, added int
	for _, read := range []struct {
		query string
		value *int
	}{
		{"SELECT COUNT(*) FROM match_event", &count},
		{"SELECT home_score FROM fixture WHERE id = 42", &score},
		{"SELECT match_date FROM fixture WHERE id = 42", &scheduled},
		{"SELECT added_minute FROM match_event", &added},
	} {
		if err := db.Get(read.value, read.query); err != nil {
			t.Fatal(err)
		}
	}
	if count != 1 || score != 1 || scheduled != 123 || added != 2 {
		t.Fatalf("goal publication inconsistent: events=%d score=%d scheduled=%d added=%d", count, score, scheduled, added)
	}
}
