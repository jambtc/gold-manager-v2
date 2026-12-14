package engine

import (
	"encoding/json"
	"testing"

	"gold-manager-worker/models"
)

func TestTickEffectsMariaDBCrashAndCursorRollback(t *testing.T) {
	db := localTickTestDB(t)
	db.SetMaxOpenConns(1)
	for _, query := range []string{
		`CREATE TEMPORARY TABLE match_state (id INT PRIMARY KEY, fixture_id INT UNIQUE, phase VARCHAR(20),
		 current_minute INT, clock_version INT DEFAULT 1, added_minute INT DEFAULT 0, clock_period_end INT DEFAULT 45,
		 home_score INT DEFAULT 0, away_score INT DEFAULT 0, home_possession_ticks INT DEFAULT 0, away_possession_ticks INT DEFAULT 0,
		 home_freshness_spent INT DEFAULT 0, away_freshness_spent INT DEFAULT 0, home_ejected INT DEFAULT 0, away_ejected INT DEFAULT 0,
		 tick_sequence BIGINT DEFAULT 9, next_tick_at BIGINT DEFAULT 1000, pending_tick_effects TEXT NULL,
		 CONSTRAINT cursor_fault CHECK (pending_tick_effects IS NULL OR JSON_EXTRACT(pending_tick_effects,'$.cursor') = 0)) ENGINE=InnoDB`,
		`CREATE TEMPORARY TABLE fixture (id INT PRIMARY KEY, home_team_id INT, away_team_id INT, match_date INT,
		 home_score INT DEFAULT 0, away_score INT DEFAULT 0) ENGINE=InnoDB`,
		`CREATE TEMPORARY TABLE player (id INT PRIMARY KEY, team_id INT, yellow_cards INT, red_cards INT,
		 suspended_matches INT) ENGINE=InnoDB`,
		`CREATE TEMPORARY TABLE match_event (id INT PRIMARY KEY AUTO_INCREMENT, fixture_id INT, minute INT,
		 added_minute INT DEFAULT 0, clock_period_end INT DEFAULT 0, type VARCHAR(40), team_side VARCHAR(10), player_id INT NULL, detail TEXT) ENGINE=InnoDB`,
		"INSERT INTO fixture (id,home_team_id,away_team_id,match_date) VALUES (42,10,20,123)",
		"INSERT INTO match_state (id,fixture_id,phase,current_minute) VALUES (7,42,'FIRST_HALF',31)",
		"INSERT INTO player VALUES (77,10,4,0,0),(88,20,2,0,2)",
	} {
		if _, err := db.Exec(query); err != nil {
			t.Fatal(err)
		}
	}
	state, plan := cardPlanFixture()
	plan.Cards = append(plan.Cards, plannedEffect{Side: "away", Kind: "red_card", PlayerID: 88,
		Detail: `{"description":"Red card","player_name":"Away"}`})
	e := &MatchEngine{DB: db}
	e.cacheClock(state)
	state.TickSequence = 8
	plan.Sequence = 9
	if _, err := e.commitOrdinaryTick(&state, "possession_control", "home", nil, "{}", plan); err == nil {
		t.Fatal("stale primary must fail")
	}
	var saved models.MatchState
	if err := db.Get(&saved, "SELECT * FROM match_state"); err != nil {
		t.Fatal(err)
	}
	if saved.PendingTickEffects != nil || saved.CurrentMinute != 31 || saved.TickSequence != 9 {
		t.Fatalf("stale primary leaked plan: %+v", saved)
	}
	state.TickSequence, plan.Sequence = 9, 10
	if _, err := e.commitOrdinaryTick(&state, "possession_control", "home", nil, "{}", plan); err != nil {
		t.Fatal(err)
	}
	if _, _, _, err := (&MatchEngine{DB: db}).consumePlannedEffect(42); err == nil {
		t.Fatal("cursor fault must roll card and event back")
	}
	var yellows, suspended, events int
	if err := db.Get(&yellows, "SELECT yellow_cards FROM player WHERE id=77"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&suspended, "SELECT suspended_matches FROM player WHERE id=77"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&events, "SELECT COUNT(*) FROM match_event"); err != nil {
		t.Fatal(err)
	}
	if yellows != 4 || suspended != 0 || events != 1 {
		t.Fatalf("failed cursor partially committed: yellow=%d ban=%d events=%d", yellows, suspended, events)
	}
	if _, err := db.Exec("ALTER TABLE match_state DROP CONSTRAINT cursor_fault"); err != nil {
		t.Fatal(err)
	}
	_, first, next, err := (&MatchEngine{DB: db}).consumePlannedEffect(42)
	if err != nil || first.EventID == 0 || first.YellowCards != 5 || first.DisciplineMatches != 1 || next == nil {
		t.Fatalf("first recovery failed: result=%+v next=%v err=%v", first, next, err)
	}
	var stored tickEffectsPlan
	if err := json.Unmarshal([]byte(*next), &stored); err != nil || stored.Cursor != 1 {
		t.Fatalf("cursor not durable: %+v %v", stored, err)
	}
	// A stale caller must not overwrite the remaining effects, even before CAS.
	state.PendingTickEffects = nil
	state.TickSequence = 10
	plan.Sequence = 11
	for _, replacement := range []*tickEffectsPlan{nil, plan} {
		if _, err := e.commitOrdinaryTick(&state, "goal", "home", nil, "{}", replacement); err == nil {
			t.Fatal("unconsumed plan overwritten")
		}
	}
	_, second, next, err := (&MatchEngine{DB: db}).consumePlannedEffect(42)
	if err != nil || second.EventID == 0 || second.DisciplineMatches != 2 || next != nil {
		t.Fatalf("second recovery failed: result=%+v next=%v err=%v", second, next, err)
	}
	_, repeated, _, err := (&MatchEngine{DB: db}).consumePlannedEffect(42)
	if err != nil || repeated.EventID != 0 {
		t.Fatalf("recovery duplicated completed effects: %+v %v", repeated, err)
	}
	if err := db.Get(&saved, "SELECT * FROM match_state"); err != nil {
		t.Fatal(err)
	}
	if saved.TickSequence != 10 || saved.NextTickAt == nil || *saved.NextTickAt != 1005 || saved.CurrentMinute != 32 || saved.PendingTickEffects != nil || saved.AwayEjected != 1 {
		t.Fatalf("recovery advanced timeline or lost state: %+v", saved)
	}
	if err := db.Get(&events, "SELECT COUNT(*) FROM match_event"); err != nil || events != 3 {
		t.Fatalf("event count=%d error=%v", events, err)
	}
	if err := db.Get(&yellows, "SELECT yellow_cards FROM player WHERE id=77"); err != nil || yellows != 5 {
		t.Fatalf("yellow counter=%d error=%v", yellows, err)
	}
	var reds, period, scheduled int
	if err := db.Get(&reds, "SELECT red_cards FROM player WHERE id=88"); err != nil || reds != 1 {
		t.Fatalf("red counter=%d error=%v", reds, err)
	}
	if err := db.Get(&period, "SELECT MIN(clock_period_end) FROM match_event"); err != nil || period != 45 {
		t.Fatalf("event period=%d error=%v", period, err)
	}
	if err := db.Get(&scheduled, "SELECT match_date FROM fixture"); err != nil || scheduled != 123 {
		t.Fatalf("calendar changed: %d %v", scheduled, err)
	}
}

func TestInjuryEffectsMariaDBCrashAndCursorRollback(t *testing.T) {
	for _, fault := range []string{"event", "cursor"} {
		t.Run(fault, func(t *testing.T) {
			db := localTickTestDB(t)
			db.SetMaxOpenConns(1)
			for _, query := range []string{
				`CREATE TEMPORARY TABLE match_state (id INT PRIMARY KEY, fixture_id INT UNIQUE, phase VARCHAR(20),
				current_minute INT, clock_version INT DEFAULT 1, added_minute INT DEFAULT 0, clock_period_end INT DEFAULT 45,
				home_score INT DEFAULT 0, away_score INT DEFAULT 0, home_possession_ticks INT DEFAULT 0, away_possession_ticks INT DEFAULT 0,
				home_freshness_spent INT DEFAULT 0, away_freshness_spent INT DEFAULT 0, home_ejected INT DEFAULT 0, away_ejected INT DEFAULT 0,
				tick_sequence BIGINT DEFAULT 9, next_tick_at BIGINT DEFAULT 1000, pending_tick_effects TEXT NULL) ENGINE=InnoDB`,
				`CREATE TEMPORARY TABLE fixture (id INT PRIMARY KEY, home_team_id INT, away_team_id INT,
				match_date INT, home_score INT DEFAULT 0, away_score INT DEFAULT 0) ENGINE=InnoDB`,
				`CREATE TEMPORARY TABLE player (id INT PRIMARY KEY, team_id INT, yellow_cards INT DEFAULT 0,
				red_cards INT DEFAULT 0, suspended_matches INT DEFAULT 0, injury_weeks INT DEFAULT 0,
				injury_type VARCHAR(255), ` + "`condition`" + ` INT DEFAULT 75) ENGINE=InnoDB`,
				`CREATE TEMPORARY TABLE match_event (id INT PRIMARY KEY AUTO_INCREMENT, fixture_id INT, minute INT,
				added_minute INT DEFAULT 0, clock_period_end INT DEFAULT 0, type VARCHAR(40), team_side VARCHAR(10), player_id INT NULL, detail TEXT) ENGINE=InnoDB`,
				`CREATE TEMPORARY TABLE formation (id INT PRIMARY KEY, team_id INT, is_active INT, is_snapshot INT) ENGINE=InnoDB`,
				`CREATE TEMPORARY TABLE formation_slot (id INT PRIMARY KEY, formation_id INT, player_id INT, zone INT) ENGINE=InnoDB`,
				`CREATE TEMPORARY TABLE man_marking (id INT PRIMARY KEY, marker_id INT, marked_id INT) ENGINE=InnoDB`,
				"INSERT INTO fixture (id,home_team_id,away_team_id,match_date) VALUES (42,10,20,123)",
				"INSERT INTO match_state (id,fixture_id,phase,current_minute) VALUES (7,42,'FIRST_HALF',31)",
				"INSERT INTO player (id,team_id) VALUES (77,10),(88,20),(99,20)",
				"INSERT INTO formation VALUES (1,10,1,0),(2,10,1,1),(3,10,0,0),(4,20,1,0),(5,30,1,0)",
				"INSERT INTO formation_slot VALUES (1,1,77,23),(2,2,77,23),(3,3,77,23),(4,4,99,40),(5,5,77,23)",
				"INSERT INTO man_marking VALUES (1,77,88),(2,88,99),(3,1,2)",
			} {
				if _, err := db.Exec(query); err != nil {
					t.Fatal(err)
				}
			}
			query := "ALTER TABLE match_event ADD CONSTRAINT effect_fault CHECK (type <> 'injury')"
			if fault == "cursor" {
				query = "ALTER TABLE match_state ADD CONSTRAINT effect_fault CHECK (pending_tick_effects IS NULL OR JSON_EXTRACT(pending_tick_effects,'$.cursor') <> 3)"
			}
			if _, err := db.Exec(query); err != nil {
				t.Fatal(err)
			}
			state, old := cardPlanFixture()
			effects := append(old.Cards, plannedEffect{Side: "away", Kind: "red_card", PlayerID: 88,
				Detail: `{"description":"Red","player_name":"Away"}`}, injuryPlanEffect("home", 77), injuryPlanEffect("away", 99))
			plan := newTickEffectsPlan(state, effects)
			plan.Version = 2 // Recovery must also accept plans written by the previous worker.
			e := &MatchEngine{DB: db}
			e.cacheClock(state)
			if _, err := e.commitOrdinaryTick(&state, "possession_control", "home", nil, "{}", plan); err != nil {
				t.Fatal(err)
			}
			for i := 0; i < 2; i++ {
				if _, _, _, err := (&MatchEngine{DB: db}).consumePlannedEffect(42); err != nil {
					t.Fatal(err)
				}
			}
			if _, _, _, err := (&MatchEngine{DB: db}).consumePlannedEffect(42); err == nil {
				t.Fatal("injury fault must roll back")
			}
			var weeks, condition, slots, markings, events int
			if err := db.Get(&weeks, "SELECT injury_weeks FROM player WHERE id=77"); err != nil {
				t.Fatal(err)
			}
			if err := db.Get(&condition, "SELECT `condition` FROM player WHERE id=77"); err != nil {
				t.Fatal(err)
			}
			if err := db.Get(&slots, "SELECT COUNT(*) FROM formation_slot"); err != nil {
				t.Fatal(err)
			}
			if err := db.Get(&markings, "SELECT COUNT(*) FROM man_marking"); err != nil {
				t.Fatal(err)
			}
			if err := db.Get(&events, "SELECT COUNT(*) FROM match_event"); err != nil {
				t.Fatal(err)
			}
			if weeks != 0 || condition != 75 || slots != 5 || markings != 3 || events != 3 {
				t.Fatalf("partial injury: weeks=%d condition=%d slots=%d marks=%d events=%d", weeks, condition, slots, markings, events)
			}
			table := "match_event"
			if fault == "cursor" {
				table = "match_state"
			}
			if _, err := db.Exec("ALTER TABLE " + table + " DROP CONSTRAINT effect_fault"); err != nil {
				t.Fatal(err)
			}
			for i := 0; i < 2; i++ {
				effect, result, next, err := (&MatchEngine{DB: db}).consumePlannedEffect(42)
				if err != nil || effect.Kind != "injury" || result.EventID == 0 || (next == nil) != (i == 1) {
					t.Fatalf("injury recovery: %+v %+v %v", effect, result, err)
				}
			}
			if _, result, _, err := (&MatchEngine{DB: db}).consumePlannedEffect(42); err != nil || result.EventID != 0 {
				t.Fatalf("duplicate injury: %+v %v", result, err)
			}
			var saved models.MatchState
			if err := db.Get(&saved, "SELECT * FROM match_state"); err != nil {
				t.Fatal(err)
			}
			if saved.TickSequence != 10 || saved.CurrentMinute != 32 || saved.PendingTickEffects != nil || saved.NextTickAt == nil || *saved.NextTickAt != 1005 {
				t.Fatalf("timeline moved: %+v", saved)
			}
			for _, id := range []int{77, 99} {
				if err := db.Get(&weeks, "SELECT injury_weeks FROM player WHERE id=?", id); err != nil || weeks != 2 {
					t.Fatalf("injury missing: %d %v", weeks, err)
				}
				if err := db.Get(&condition, "SELECT `condition` FROM player WHERE id=?", id); err != nil || condition != 0 {
					t.Fatalf("condition wrong: %d %v", condition, err)
				}
			}
			if err := db.Get(&slots, "SELECT COUNT(*) FROM formation_slot"); err != nil || slots != 3 {
				t.Fatalf("snapshot/inactive/foreign slots modified: %d %v", slots, err)
			}
			if err := db.Get(&markings, "SELECT COUNT(*) FROM man_marking"); err != nil || markings != 1 {
				t.Fatalf("markings wrong: %d %v", markings, err)
			}
			if err := db.Get(&events, "SELECT COUNT(*) FROM match_event"); err != nil || events != 5 {
				t.Fatalf("events wrong: %d %v", events, err)
			}
		})
	}
}
