package engine

import (
	"errors"
	"fmt"
	"testing"

	"gold-manager-worker/models"
)

func TestKickoffTimelineMariaDB(t *testing.T) {
	for _, version := range []int{0, 1} {
		t.Run(fmt.Sprintf("clock_%d", version), func(t *testing.T) {
			testKickoffTimelineMariaDB(t, version)
		})
	}
}

func testKickoffTimelineMariaDB(t *testing.T, version int) {
	t.Helper()
	db := localTickTestDB(t)
	// One session keeps TEMPORARY tables private and shadows production table names.
	db.SetMaxOpenConns(1)
	for _, query := range []string{
		"CREATE TEMPORARY TABLE match_state (fixture_id INT PRIMARY KEY, phase VARCHAR(20), current_minute INT, clock_version INT, added_minute INT DEFAULT 0, clock_period_end INT DEFAULT 0, tick_sequence BIGINT NOT NULL DEFAULT 0, next_tick_at BIGINT NULL) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE fixture (id INT PRIMARY KEY, match_date INT, started_at INT NULL) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE match_event (id INT PRIMARY KEY AUTO_INCREMENT, fixture_id INT, minute INT, added_minute INT DEFAULT 0, clock_period_end INT DEFAULT 0, type VARCHAR(20), team_side VARCHAR(10) CHECK (team_side IN ('home', 'away')), detail TEXT) ENGINE=InnoDB",
		"INSERT INTO fixture (id, match_date) VALUES (42, 123)",
	} {
		if _, err := db.Exec(query); err != nil {
			t.Fatal(err)
		}
	}
	if _, err := db.Exec("INSERT INTO match_state (fixture_id, phase, current_minute, clock_version) VALUES (42, 'NOT_STARTED', 0, ?)", version); err != nil {
		t.Fatal(err)
	}
	e := &MatchEngine{DB: db}
	e.cacheClock(models.MatchState{FixtureID: 42, Phase: "NOT_STARTED", ClockVersion: version, ClockPeriodEnd: 45})
	// Constraint failure happens after the state update; the whole checkpoint must roll back.
	if _, err := e.commitKickoff(42, "invalid", "{}"); err == nil {
		t.Fatal("expected event constraint failure")
	}
	var state models.MatchState
	if err := db.Get(&state, "SELECT * FROM match_state WHERE fixture_id = 42"); err != nil {
		t.Fatal(err)
	}
	if state.Phase != "NOT_STARTED" || state.TickSequence != 0 || state.NextTickAt != nil {
		t.Fatalf("partial checkpoint survived rollback: %+v", state)
	}
	var before, after int64
	if err := db.Get(&before, "SELECT UNIX_TIMESTAMP()"); err != nil {
		t.Fatal(err)
	}
	if _, err := e.commitKickoff(42, "home", "{}"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&after, "SELECT UNIX_TIMESTAMP()"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&state, "SELECT * FROM match_state WHERE fixture_id = 42"); err != nil {
		t.Fatal(err)
	}
	if state.Phase != "FIRST_HALF" || state.TickSequence != 1 || state.NextTickAt == nil || *state.NextTickAt < before+5 || *state.NextTickAt > after+5 {
		t.Fatalf("invalid committed checkpoint: %+v", state)
	}
	wantEnd := 0
	if version > 0 {
		wantEnd = 45
	}
	var eventEnd int
	if err := db.Get(&eventEnd, "SELECT clock_period_end FROM match_event"); err != nil {
		t.Fatal(err)
	}
	// Existing clock contract: kickoff is a boundary event (period 0), state enters period 45.
	if state.ClockPeriodEnd != wantEnd || eventEnd != 0 {
		t.Fatalf("checkpoint lost clock: state=%d event=%d", state.ClockPeriodEnd, eventEnd)
	}
	var startedAt, matchDate int64
	if err := db.Get(&startedAt, "SELECT started_at FROM fixture WHERE id = 42"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&matchDate, "SELECT match_date FROM fixture WHERE id = 42"); err != nil {
		t.Fatal(err)
	}
	if startedAt < before || startedAt > after || matchDate != 123 {
		t.Fatalf("kickoff changed scheduled time: started=%d scheduled=%d", startedAt, matchDate)
	}
	// Simulate a fresh engine retrying after the successful commit response was lost.
	restarted := &MatchEngine{DB: db}
	if _, err := restarted.commitKickoff(42, "home", "{}"); !errors.Is(err, errKickoffNotPending) {
		t.Fatalf("restart accepted duplicate kickoff: %v", err)
	}
	var retried models.MatchState
	if err := db.Get(&retried, "SELECT * FROM match_state WHERE fixture_id = 42"); err != nil {
		t.Fatal(err)
	}
	var count int
	if err := db.Get(&count, "SELECT COUNT(*) FROM match_event"); err != nil {
		t.Fatal(err)
	}
	if count != 1 || retried.TickSequence != 1 || retried.NextTickAt == nil || *retried.NextTickAt != *state.NextTickAt {
		t.Fatalf("retry altered checkpoint: events=%d state=%+v", count, retried)
	}
}
