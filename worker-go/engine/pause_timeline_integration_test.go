package engine

import (
	"errors"
	"testing"

	"gold-manager-worker/models"
)

func TestPauseTimelineMariaDB(t *testing.T) {
	db := localTickTestDB(t)
	db.SetMaxOpenConns(1)
	if _, err := db.Exec("CREATE TEMPORARY TABLE match_state (fixture_id INT PRIMARY KEY, phase VARCHAR(20), current_minute INT, half_time_ticks INT CHECK (half_time_ticks >= 0), tick_sequence BIGINT NOT NULL DEFAULT 0, next_tick_at BIGINT NULL) ENGINE=InnoDB"); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Exec("INSERT INTO match_state (fixture_id, phase, current_minute, half_time_ticks) VALUES (42, 'HALF_TIME', 45, 0)"); err != nil {
		t.Fatal(err)
	}
	e := &MatchEngine{DB: db}
	var before, after int64
	if err := db.Get(&before, "SELECT UNIX_TIMESTAMP()"); err != nil {
		t.Fatal(err)
	}
	state := models.MatchState{FixtureID: 42, TickSequence: 0, HalfTimeTicks: 1}
	if err := e.persistPauseTick(&state); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&after, "SELECT UNIX_TIMESTAMP()"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&state, "SELECT * FROM match_state WHERE fixture_id = 42"); err != nil {
		t.Fatal(err)
	}
	if state.TickSequence != 1 || state.HalfTimeTicks != 1 || state.NextTickAt == nil || *state.NextTickAt < before+5 || *state.NextTickAt > after+5 {
		t.Fatalf("invalid initial pause checkpoint: %+v", state)
	}
	// Late deadlines advance one tick from persisted time, without skipping gameplay.
	if _, err := db.Exec("UPDATE match_state SET next_tick_at = 1000 WHERE fixture_id = 42"); err != nil {
		t.Fatal(err)
	}
	state.HalfTimeTicks = 2
	restarted := &MatchEngine{DB: db}
	if err := restarted.persistPauseTick(&state); err != nil {
		t.Fatal(err)
	}
	// Replay a stale read with a different counter: the counter write must roll back too.
	state.HalfTimeTicks = 3
	if err := restarted.persistPauseTick(&state); !errors.Is(err, errMatchTickStale) {
		t.Fatalf("stale pause tick accepted: %v", err)
	}
	if err := db.Get(&state, "SELECT * FROM match_state WHERE fixture_id = 42"); err != nil {
		t.Fatal(err)
	}
	if state.TickSequence != 2 || state.HalfTimeTicks != 2 || state.NextTickAt == nil || *state.NextTickAt != 1005 || state.Phase != "HALF_TIME" || state.CurrentMinute != 45 {
		t.Fatalf("stale retry or late deadline changed phase: %+v", state)
	}
	state.HalfTimeTicks = -1
	if err := restarted.persistPauseTick(&state); err == nil {
		t.Fatal("expected counter constraint failure")
	}
	if err := db.Get(&state, "SELECT * FROM match_state WHERE fixture_id = 42"); err != nil {
		t.Fatal(err)
	}
	if state.TickSequence != 2 || state.HalfTimeTicks != 2 || *state.NextTickAt != 1005 {
		t.Fatalf("failed counter advanced checkpoint: %+v", state)
	}
}
