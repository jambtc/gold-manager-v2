package engine

import (
	"errors"
	"testing"

	"gold-manager-worker/models"
)

func TestSubstitutionTimelineMariaDB(t *testing.T) {
	t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "false")
	db := localTickTestDB(t)
	db.SetMaxOpenConns(1)
	for _, query := range []string{
		"CREATE TEMPORARY TABLE fixture (id INT PRIMARY KEY, home_team_id INT, away_team_id INT, language VARCHAR(10)) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE match_state (fixture_id INT PRIMARY KEY, current_minute INT, added_minute INT DEFAULT 0, stoppage_seconds INT DEFAULT 0, half_time_ticks INT DEFAULT 0, home_subs_used INT DEFAULT 0, tick_sequence BIGINT DEFAULT 9, next_tick_at BIGINT DEFAULT 1000) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE formation (id INT PRIMARY KEY, team_id INT) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE formation_slot (formation_id INT, player_id INT, zone INT) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE player (id INT PRIMARY KEY, team_id INT, name VARCHAR(40), number INT, position VARCHAR(5), injury_weeks INT DEFAULT 0, suspended_matches INT DEFAULT 0, `condition` INT DEFAULT 100, is_youth INT DEFAULT 0) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE match_command (id INT PRIMARY KEY, fixture_id INT, team_id INT, command_type VARCHAR(30), payload TEXT, processed INT DEFAULT 0, executed_at_minute INT NULL) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE match_event (id INT PRIMARY KEY AUTO_INCREMENT, fixture_id INT, minute INT, added_minute INT, clock_period_end INT, type VARCHAR(40), team_side VARCHAR(10), player_id INT NULL, detail TEXT) ENGINE=InnoDB",
		"INSERT INTO fixture VALUES (42, 10, 20, 'en-US')",
		"INSERT INTO match_state (fixture_id, current_minute) VALUES (42, 44)",
		"INSERT INTO formation VALUES (5, 10)",
		"INSERT INTO formation_slot VALUES (5, 2, 1038)",
		"INSERT INTO formation_slot VALUES (5, 4, 1039), (5, 6, 1040), (5, 8, 1041)",
		"INSERT INTO player (id, team_id, name, number, position, `condition`) VALUES (2, 10, 'Outgoing', 4, 'MF', 100), (3, 10, 'Incoming', 9, 'MF', 0)",
		"INSERT INTO player (id, team_id, name, number, position) VALUES (4,10,'Out2',5,'MF'),(5,10,'In2',10,'MF'),(6,10,'Out3',6,'MF'),(7,10,'In3',11,'MF'),(8,10,'Out4',7,'MF'),(9,10,'In4',12,'MF')",
	} {
		if _, err := db.Exec(query); err != nil {
			t.Fatal(err)
		}
	}
	payload := `{"out":2,"in":3}`
	if _, err := db.Exec("INSERT INTO match_command (id, fixture_id, team_id, command_type, payload) VALUES (8, 42, 10, 'substitution', ?)", payload); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Exec(`INSERT INTO match_command (id, fixture_id, team_id, command_type, payload) VALUES
		(9,42,10,'substitution','{"out":4,"in":5}'),
		(10,42,10,'substitution','{"out":6,"in":7}'),
		(11,42,10,'substitution','{"out":8,"in":9}')`); err != nil {
		t.Fatal(err)
	}
	form := 5
	state := models.MatchState{FixtureID: 42, TickSequence: 8, ClockVersion: 1, Phase: "FIRST_HALF", CurrentMinute: 44, HomeFormationID: &form}
	e := &MatchEngine{DB: db}
	if handled, err := e.runSubstitutionTick(&state); handled || !errors.Is(err, errMatchTickStale) {
		t.Fatalf("expected stale substitution rollback: %v %v", handled, err)
	}
	var player, processed, events int
	var storedPayload string
	if err := db.Get(&player, "SELECT player_id FROM formation_slot WHERE zone = 1038"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&processed, "SELECT SUM(processed) FROM match_command"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&storedPayload, "SELECT payload FROM match_command WHERE id = 8"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&events, "SELECT COUNT(*) FROM match_event"); err != nil {
		t.Fatal(err)
	}
	if player != 2 || processed != 0 || storedPayload != payload || events != 0 || state.CurrentMinute != 44 {
		t.Fatal("stale checkpoint consumed slot, command, event or caller clock")
	}
	state.TickSequence = 9
	restarted := &MatchEngine{DB: db}
	if handled, err := restarted.runSubstitutionTick(&state); !handled || err != nil {
		t.Fatalf("substitution retry failed: %v %v", handled, err)
	}
	if err := db.Get(&player, "SELECT player_id FROM formation_slot WHERE zone = 1038"); err != nil {
		t.Fatal(err)
	}
	var saved models.MatchState
	if err := db.Get(&saved, "SELECT * FROM match_state"); err != nil {
		t.Fatal(err)
	}
	if player != 3 || saved.CurrentMinute != 45 || saved.HomeSubsUsed != 1 || saved.StoppageSeconds != 60 || saved.TickSequence != 10 || saved.NextTickAt == nil || *saved.NextTickAt != 1005 || state.TickSequence != 10 {
		t.Fatalf("incoherent committed substitution: player=%d state=%+v", player, saved)
	}
	for i := 1; i < 4; i++ {
		// Recover the committed clock into a fresh engine for each remaining pair.
		if err := db.Get(&state, "SELECT * FROM match_state"); err != nil {
			t.Fatal(err)
		}
		restarted = &MatchEngine{DB: db}
		if handled, err := restarted.runSubstitutionTick(&state); !handled || err != nil {
			t.Fatalf("batch continuation %d failed: handled=%v error=%v", i, handled, err)
		}
		if state.CurrentMinute != 45 || state.AddedMinute != 0 || state.HomeSubsUsed != i+1 || state.StoppageSeconds != (i+1)*60 || state.TickSequence != int64(10+i) {
			t.Fatalf("batch animation advanced match clock or lost a change: %+v", state)
		}
	}
	if handled, err := restarted.runSubstitutionTick(&state); handled || err != nil {
		t.Fatalf("consumed command re-executed: %v %v", handled, err)
	}
	if err := db.Get(&events, "SELECT COUNT(*) FROM match_event"); err != nil {
		t.Fatal(err)
	}
	if events != 5 {
		t.Fatalf("expected one batch start and four substitutions, got %d", events)
	}
	if err := db.Get(&saved, "SELECT * FROM match_state"); err != nil {
		t.Fatal(err)
	}
	if saved.TickSequence != 13 || saved.NextTickAt == nil || *saved.NextTickAt != 1020 {
		t.Fatalf("animation ticks must still checkpoint their deadlines: %+v", saved)
	}
	var distinctClocks int
	if err := db.Get(&distinctClocks, "SELECT COUNT(DISTINCT minute, added_minute, clock_period_end) FROM match_event WHERE type = 'substitution'"); err != nil || distinctClocks != 1 {
		t.Fatalf("batch did not retain one clock: clocks=%d error=%v", distinctClocks, err)
	}
}
