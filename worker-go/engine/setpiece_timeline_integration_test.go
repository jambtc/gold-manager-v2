package engine

import (
	"encoding/json"
	"errors"
	"testing"

	"github.com/jmoiron/sqlx"
	"gold-manager-worker/models"
)

func setPieceTimelineTestDB(t *testing.T) *sqlx.DB {
	db := localTickTestDB(t)
	db.SetMaxOpenConns(1)
	for _, query := range []string{
		"CREATE TEMPORARY TABLE fixture (id INT PRIMARY KEY, home_team_id INT, away_team_id INT, language VARCHAR(10), match_date INT DEFAULT 123, home_score INT DEFAULT 0, away_score INT DEFAULT 0) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE team (id INT PRIMARY KEY, name VARCHAR(40)) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE match_state (id INT PRIMARY KEY, fixture_id INT UNIQUE, phase VARCHAR(20), current_minute INT, clock_version INT DEFAULT 1, added_minute INT DEFAULT 2, clock_period_end INT DEFAULT 45, home_formation_id INT DEFAULT 5, away_formation_id INT DEFAULT 6, home_score INT DEFAULT 0, away_score INT DEFAULT 0, home_possession_ticks INT DEFAULT 0, away_possession_ticks INT DEFAULT 0, home_freshness_spent INT DEFAULT 0, away_freshness_spent INT DEFAULT 0, restart_goal_id INT NULL, restart_side VARCHAR(10) NULL, stoppage_seconds INT DEFAULT 0, tick_sequence BIGINT DEFAULT 9, next_tick_at BIGINT DEFAULT 1000, pending_tick_effects TEXT NULL) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE formation_slot (formation_id INT, player_id INT, zone INT) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE player (id INT PRIMARY KEY, name VARCHAR(40), team_id INT DEFAULT 10, position VARCHAR(5), general_skill INT DEFAULT 50, skill_po INT DEFAULT 50, skill_tc INT DEFAULT 50, skill_tr INT DEFAULT 50, skill_cp INT DEFAULT 50, experience INT DEFAULT 50, freshness INT DEFAULT 100, age INT DEFAULT 25) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE player_talent (player_id INT, code VARCHAR(30), level INT) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE match_event (id INT PRIMARY KEY AUTO_INCREMENT, fixture_id INT, minute INT, added_minute INT DEFAULT 2, clock_period_end INT DEFAULT 45, type VARCHAR(40), team_side VARCHAR(10), player_id INT NULL, detail TEXT) ENGINE=InnoDB",
		"INSERT INTO fixture (id, home_team_id, away_team_id, language) VALUES (42, 10, 20, 'en-US')",
		"INSERT INTO team VALUES (10, 'Home'), (20, 'Away')",
		"INSERT INTO match_state (id, fixture_id, phase, current_minute) VALUES (7, 42, 'FIRST_HALF', 45)",
		"INSERT INTO formation_slot VALUES (5, 2, 1038), (5, 3, 1025), (6, 4, 64)",
		"INSERT INTO player (id, name, position) VALUES (2, 'Taker', 'FW'), (3, 'Finisher', 'MF'), (4, 'Keeper', 'GK')",
	} {
		if _, err := db.Exec(query); err != nil {
			t.Fatal(err)
		}
	}
	return db
}

func TestSetPieceTimelineMariaDB(t *testing.T) {
	for _, award := range []string{"penalty_awarded", "freekick", "corner"} {
		t.Run(award, func(t *testing.T) {
			t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "false")
			db := setPieceTimelineTestDB(t)
			if _, err := db.Exec("INSERT INTO match_event (fixture_id, minute, type, team_side, player_id, detail) VALUES (42, 45, ?, 'home', 2, '{}')", award); err != nil {
				t.Fatal(err)
			}
			var state models.MatchState
			if err := db.Get(&state, "SELECT * FROM match_state"); err != nil {
				t.Fatal(err)
			}
			state.TickSequence = 8
			e := &MatchEngine{DB: db}
			e.cacheClock(state)
			if handled, err := e.resolvePendingSetPiece(42, &state); !handled || !errors.Is(err, errMatchTickStale) {
				t.Fatalf("expected stale set-piece rollback: %v %v", handled, err)
			}
			if state.HomeScore != 0 || state.AwayScore != 0 || state.TickSequence != 8 {
				t.Fatalf("failed set piece changed caller state: %+v", state)
			}
			if err := db.Get(&state, "SELECT * FROM match_state"); err != nil {
				t.Fatal(err)
			}
			if state.HomeScore != 0 || state.TickSequence != 9 || state.RestartGoalID != nil || *state.NextTickAt != 1000 {
				t.Fatalf("failed set piece partially committed: %+v", state)
			}
			restarted := &MatchEngine{DB: db}
			restarted.cacheClock(state)
			// SIP-0297: the first retry only commits the narrative setup tick.
			if handled, err := restarted.resolvePendingSetPiece(42, &state); !handled || err != nil {
				t.Fatalf("set-piece setup failed: %v %v", handled, err)
			}
			if state.TickSequence != 10 {
				t.Fatal("caller checkpoint not updated after setup")
			}
			var setupType string
			if err := db.Get(&setupType, "SELECT type FROM match_event ORDER BY id DESC LIMIT 1"); err != nil || setupType != "setpiece_setup" {
				t.Fatalf("setup tick missing: %s %v", setupType, err)
			}
			if handled, err := restarted.resolvePendingSetPiece(42, &state); !handled || err != nil {
				t.Fatalf("set-piece retry failed: %v %v", handled, err)
			}
			if state.TickSequence != 11 {
				t.Fatal("caller checkpoint not updated after resolution")
			}
			if handled, err := restarted.resolvePendingSetPiece(42, &state); handled || err != nil {
				t.Fatalf("resolved award executed twice: %v %v", handled, err)
			}
			if err := db.Get(&state, "SELECT * FROM match_state"); err != nil {
				t.Fatal(err)
			}
			var count, score, scheduled int
			for _, read := range []struct {
				query string
				value *int
			}{
				{"SELECT COUNT(*) FROM match_event", &count},
				{"SELECT home_score FROM fixture", &score},
				{"SELECT match_date FROM fixture", &scheduled},
			} {
				if err := db.Get(read.value, read.query); err != nil {
					t.Fatal(err)
				}
			}
			if count != 3 || score != state.HomeScore || scheduled != 123 || state.TickSequence != 11 || *state.NextTickAt != 1010 || state.AddedMinute != 2 || state.ClockPeriodEnd != 45 {
				t.Fatalf("incoherent resolution checkpoint: count=%d score=%d state=%+v", count, score, state)
			}
			if state.HomeScore == 1 && (state.RestartGoalID == nil || state.RestartSide == nil || *state.RestartSide != "away" || state.StoppageSeconds != 60) {
				t.Fatal("set-piece goal lost its centre restart")
			}
		})
	}
}

func TestSetPieceAwardRecoveryMariaDB(t *testing.T) {
	for _, kind := range []string{"corner", "freekick", "penalty_awarded"} {
		for _, fault := range []string{"event", "cursor"} {
			t.Run(kind+"/"+fault, func(t *testing.T) {
				t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "false")
				db := setPieceTimelineTestDB(t)
				var state models.MatchState
				if err := db.Get(&state, "SELECT * FROM match_state"); err != nil {
					t.Fatal(err)
				}
				e := &MatchEngine{DB: db}
				e.cacheClock(state)
				plan := newTickEffectsPlan(state, []plannedEffect{awardPlanEffect(kind)})
				if _, err := e.commitOrdinaryTick(&state, "attack_attempt", "home", nil, "{}", plan); err != nil {
					t.Fatal(err)
				}
				state.TickSequence++
				if err := e.resumeTickEffects(&state, true); err != nil {
					t.Fatal(err)
				}
				// A command event must precede the final award, not hide it.
				if _, err := db.Exec("INSERT INTO match_event (fixture_id,minute,type,team_side,detail) VALUES (42,45,'tactic_change','home','{}')"); err != nil {
					t.Fatal(err)
				}
				query := "ALTER TABLE match_event ADD CONSTRAINT award_fault CHECK (type <> '" + kind + "')"
				if fault == "cursor" {
					query = "ALTER TABLE match_state ADD CONSTRAINT award_fault CHECK (pending_tick_effects IS NOT NULL)"
				}
				if _, err := db.Exec(query); err != nil {
					t.Fatal(err)
				}
				if _, _, _, err := (&MatchEngine{DB: db}).consumePlannedEffect(42); err == nil {
					t.Fatal("award fault must roll back")
				}
				var count int
				if err := db.Get(&count, "SELECT COUNT(*) FROM match_event"); err != nil || count != 2 {
					t.Fatalf("partial award: count=%d err=%v", count, err)
				}
				var saved models.MatchState
				if err := db.Get(&saved, "SELECT * FROM match_state"); err != nil {
					t.Fatal(err)
				}
				if saved.PendingTickEffects == nil || saved.TickSequence != 10 || saved.AddedMinute != 2 || *saved.NextTickAt != 1005 {
					t.Fatalf("failed award lost plan: %+v", saved)
				}
				table := "match_event"
				if fault == "cursor" {
					table = "match_state"
				}
				if _, err := db.Exec("ALTER TABLE " + table + " DROP CONSTRAINT award_fault"); err != nil {
					t.Fatal(err)
				}
				restarted := &MatchEngine{DB: db}
				if err := restarted.resumeTickEffects(&saved, false); err != nil {
					t.Fatal(err)
				}
				if err := restarted.resumeTickEffects(&saved, false); err != nil {
					t.Fatal(err)
				}
				var last struct {
					Kind   string `db:"type"`
					Minute int    `db:"minute"`
					Added  int    `db:"added_minute"`
					Period int    `db:"clock_period_end"`
				}
				if err := db.Get(&last, "SELECT type,minute,added_minute,clock_period_end FROM match_event ORDER BY id DESC LIMIT 1"); err != nil {
					t.Fatal(err)
				}
				if last.Kind != kind || last.Minute != 45 || last.Added != 2 || last.Period != 45 {
					t.Fatalf("award not final or clock lost: %+v", last)
				}
				if err := db.Get(&count, "SELECT COUNT(*) FROM match_event"); err != nil || count != 3 {
					t.Fatalf("duplicate award: %d %v", count, err)
				}
				if err := db.Get(&saved, "SELECT * FROM match_state"); err != nil {
					t.Fatal(err)
				}
				if saved.PendingTickEffects != nil || saved.TickSequence != 10 || *saved.NextTickAt != 1005 {
					t.Fatalf("award advanced primary checkpoint: %+v", saved)
				}
				// The nominated player can leave before the kick; do not reuse him.
				if _, err := db.Exec("DELETE FROM formation_slot WHERE player_id=2"); err != nil {
					t.Fatal(err)
				}
				// SIP-0297: the setup tick is where the taker is actually re-resolved.
				if handled, err := restarted.resolvePendingSetPiece(42, &saved); !handled || err != nil {
					t.Fatalf("recovered award not set up: %v %v", handled, err)
				}
				var setupRaw string
				if err := db.Get(&setupRaw, "SELECT detail FROM match_event ORDER BY id DESC LIMIT 1"); err != nil {
					t.Fatal(err)
				}
				var setupDetail struct {
					Taker string `json:"taker_name"`
				}
				if err := json.Unmarshal([]byte(setupRaw), &setupDetail); err != nil || setupDetail.Taker != "Finisher" {
					t.Fatalf("unavailable taker reused at setup: %s %v", setupRaw, err)
				}
				if handled, err := restarted.resolvePendingSetPiece(42, &saved); !handled || err != nil {
					t.Fatalf("recovered award not resolved: %v %v", handled, err)
				}
				if handled, err := restarted.resolvePendingSetPiece(42, &saved); handled || err != nil {
					t.Fatalf("award resolved twice: %v %v", handled, err)
				}
				var raw string
				if err := db.Get(&raw, "SELECT detail FROM match_event ORDER BY id DESC LIMIT 1"); err != nil {
					t.Fatal(err)
				}
				var detail struct {
					Taker string `json:"taker_name"`
				}
				if err := json.Unmarshal([]byte(raw), &detail); err != nil || detail.Taker != "Finisher" {
					t.Fatalf("unavailable taker reused: %s %v", raw, err)
				}
				if saved.TickSequence != 12 {
					t.Fatalf("resolution missing checkpoint: %+v", saved)
				}
				var scheduled int
				if err := db.Get(&scheduled, "SELECT match_date FROM fixture"); err != nil || scheduled != 123 {
					t.Fatalf("calendar changed: %d %v", scheduled, err)
				}
			})
		}
	}
}

func TestSetPieceAwardPlannerMariaDB(t *testing.T) {
	for _, kind := range []string{"corner", "freekick", "penalty_awarded"} {
		t.Run(kind, func(t *testing.T) {
			db := setPieceTimelineTestDB(t)
			e := &MatchEngine{DB: db}
			preferred := 2
			if kind == "corner" {
				preferred = 3
			}
			for _, exclusion := range []string{"none", "preferred", "all"} {
				var effects []plannedEffect
				if exclusion != "none" {
					effects = append(effects, plannedEffect{Kind: "red_card", Side: "home", PlayerID: preferred})
				}
				if exclusion == "all" {
					effects = append(effects, plannedEffect{Kind: "injury", Side: "home", PlayerID: 5 - preferred})
				}
				award := e.planSetPieceAward(42, "home", 45, kind, effects)
				want := preferred
				if exclusion == "preferred" {
					want = 5 - preferred
				}
				if exclusion == "all" {
					want = 0
				}
				if award.PlayerID != want || award.Kind != kind {
					t.Fatalf("exclusion=%s unexpected award: %+v", exclusion, award)
				}
				if err := validateSetPieceAward(award); err != nil {
					t.Fatal(err)
				}
			}
		})
	}
}
