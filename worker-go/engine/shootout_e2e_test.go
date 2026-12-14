package engine

import (
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"reflect"
	"regexp"
	"strconv"
	"testing"

	"github.com/go-sql-driver/mysql"
	"github.com/jmoiron/sqlx"
	"gold-manager-worker/models"
)

// Seed the dedicated database with GM_SIP286_E2E_STAGE=shootout before opting in.
func TestShootoutIsolatedDatabase(t *testing.T) {
	dsn := os.Getenv("GM_SIP286_E2E_DSN")
	if dsn == "" {
		t.Skip("set dedicated GM_SIP286_E2E_DSN and GM_SIP286_E2E_FIXTURE_ID; seed stage shootout")
	}
	config, err := mysql.ParseDSN(dsn)
	if err != nil || config == nil || !regexp.MustCompile(`^gold_manager_sip286_e2e_[0-9]+$`).MatchString(config.DBName) {
		t.Fatal("dedicated isolated database required")
	}
	id, err := strconv.Atoi(os.Getenv("GM_SIP286_E2E_FIXTURE_ID"))
	if err != nil || id <= 0 {
		t.Fatal("positive fixture ID required")
	}
	db, err := sqlx.Connect("mysql", dsn)
	if err != nil {
		t.Fatal("cannot connect to isolated test database")
	}
	defer db.Close()
	db.SetMaxOpenConns(8)
	var database string
	if err := db.Get(&database, "SELECT DATABASE()"); err != nil || database != config.DBName {
		t.Fatal("isolated database selection mismatch")
	}
	t.Setenv("GM_SHOOTOUT_PAUSE_TICKS", "1")
	t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "false")
	e := &MatchEngine{DB: db}
	defer e.DrainAccessoryTasks()

	type fixtureSnapshot struct {
		Status        int           `db:"status"`
		HomeScore     int           `db:"home_score"`
		AwayScore     int           `db:"away_score"`
		HomePenalties sql.NullInt64 `db:"home_penalties"`
		AwayPenalties sql.NullInt64 `db:"away_penalties"`
		Revenue       int           `db:"revenue_credited"`
		PlayToPenalty int           `db:"play_to_penalties"`
		Type          string        `db:"type"`
	}
	type eventSnapshot struct {
		ID     int64  `db:"id"`
		Type   string `db:"type"`
		Side   string `db:"team_side"`
		Detail string `db:"detail"`
	}
	read := func() (models.MatchState, fixtureSnapshot, []eventSnapshot) {
		t.Helper()
		var state models.MatchState
		var fixture fixtureSnapshot
		var events []eventSnapshot
		if err := db.Get(&state, "SELECT * FROM match_state WHERE fixture_id = ?", id); err != nil {
			t.Fatal(err)
		}
		if err := db.Get(&fixture, `SELECT f.status, f.home_score, f.away_score,
			f.home_penalties, f.away_penalties, f.revenue_credited, f.play_to_penalties, c.type
			FROM fixture f JOIN competition c ON c.id = f.competition_id WHERE f.id = ?`, id); err != nil {
			t.Fatal(err)
		}
		if err := db.Select(&events, "SELECT id, type, team_side, detail FROM match_event WHERE fixture_id = ? ORDER BY id", id); err != nil {
			t.Fatal(err)
		}
		return state, fixture, events
	}
	initial, initialFixture, initialEvents := read()
	if initial.Phase != "SHOOTOUT_WAIT" || initial.CurrentMinute != 120 || initial.ClockVersion != 1 || initial.ClockPeriodEnd != 120 || initial.TickSequence != 9 || initial.NextTickAt == nil || initial.HalfTimeTicks != 0 || initial.HomeScore != 1 || initial.AwayScore != 1 || initial.HomeFormationID == nil || initial.AwayFormationID == nil || initialFixture.Status != 1 || initialFixture.Type != "friendly" || initialFixture.PlayToPenalty != 1 || initialFixture.HomeScore != 1 || initialFixture.AwayScore != 1 {
		t.Fatal("fresh shootout-stage fixture required: friendly, tied 1-1, SHOOTOUT_WAIT at 120, sequence 9, complete formations")
	}
	for _, event := range initialEvents {
		switch event.Type {
		case "penalty_shootout_start", "penalty_shootout_taker", "penalty_shootout_goal", "penalty_shootout_saved", "penalty_shootout_miss", "penalty_shootout", "full_time":
			t.Fatal("seed must not contain shootout or full-time events")
		}
	}

	// DDL stays outside engine transactions; the trigger targets only this fixture.
	trigger := fmt.Sprintf("sip286_fail_shootout_%d", id)
	if _, err := db.Exec(fmt.Sprintf(`CREATE TRIGGER %s BEFORE UPDATE ON match_state FOR EACH ROW
		BEGIN IF NEW.fixture_id = %d AND NEW.tick_sequence > OLD.tick_sequence THEN
		SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='sip286 shootout checkpoint fault'; END IF; END`, trigger, id)); err != nil {
		t.Fatal(err)
	}
	triggerPresent := true
	defer func() {
		if triggerPresent {
			if _, err := db.Exec("DROP TRIGGER " + trigger); err != nil {
				t.Errorf("drop shootout fault trigger: %v", err)
			}
		}
	}()
	err = e.RunTick(id)
	var fault *mysql.MySQLError
	if !errors.As(err, &fault) || fault.Number != 1644 || fault.Message != "sip286 shootout checkpoint fault" {
		t.Fatalf("start must fail at injected checkpoint, got %v", err)
	}
	rolledBack, rolledBackFixture, rolledBackEvents := read()
	if !reflect.DeepEqual(initial, rolledBack) || initialFixture != rolledBackFixture || !reflect.DeepEqual(initialEvents, rolledBackEvents) {
		t.Fatal("failed start persisted phase, cursor, clock, event or penalties")
	}
	if _, err := db.Exec("DROP TRIGGER " + trigger); err != nil {
		t.Fatal(err)
	}
	triggerPresent = false
	if err := e.RunTick(id); err != nil {
		t.Fatal(err)
	}
	state, fixture, events := read()
	if state.Phase != "SHOOTOUT" || state.HalfTimeTicks != 0 || state.TickSequence != 10 || state.NextTickAt == nil || *state.NextTickAt != *initial.NextTickAt+5 || !fixture.HomePenalties.Valid || !fixture.AwayPenalties.Valid || fixture.HomePenalties.Int64 != 0 || fixture.AwayPenalties.Int64 != 0 || len(events) != len(initialEvents)+1 || events[len(events)-1].Type != "penalty_shootout_start" {
		t.Fatal("start did not commit exactly one event and timeline checkpoint with zero penalties")
	}

	// Validate persisted announcements/results, rather than calling private shootout helpers.
	home, away, cursor := 0, 0, 0
	previousSide := ""
	for tick := 0; tick < 100 && fixture.Status != 2; tick++ {
		before, beforeEvents := state, events
		if err := e.RunTick(id); err != nil {
			t.Fatalf("shootout tick %d: %v", tick, err)
		}
		state, fixture, events = read()
		if len(events) < len(beforeEvents) || !reflect.DeepEqual(events[:len(beforeEvents)], beforeEvents) {
			t.Fatal("tick changed previously persisted events")
		}
		added := events[len(beforeEvents):]
		if state.CurrentMinute != 120 || state.ClockVersion != 1 || state.ClockPeriodEnd != 120 || state.HomeScore != 1 || state.AwayScore != 1 || fixture.HomeScore != 1 || fixture.AwayScore != 1 {
			t.Fatal("shootout changed match score or clock period")
		}
		if fixture.Status == 2 {
			if len(added) < 2 || added[0].Type != "penalty_shootout" || added[1].Type != "full_time" || state.Phase != "FINISHED" || state.TickSequence != before.TickSequence+2 || state.NextTickAt != nil || state.HalfTimeTicks != cursor || cursor == 0 || cursor%2 != 0 || home == away {
				t.Fatalf("invalid finish: added=%v phase=%s seq=%d previous=%d cursor=%d stored=%d", added, state.Phase, state.TickSequence, before.TickSequence, cursor, state.HalfTimeTicks)
			}
			for _, event := range added[2:] {
				if event.Type != "full_time_analysis" {
					t.Fatalf("unexpected extra terminal event: %s", event.Type)
				}
			}
			for _, event := range added[:2] {
				var detail struct {
					Home int `json:"home_penalties"`
					Away int `json:"away_penalties"`
				}
				if err := json.Unmarshal([]byte(event.Detail), &detail); err != nil || detail.Home != home || detail.Away != away {
					t.Fatal("summary/full-time penalties differ from persisted results")
				}
			}
		} else {
			if fixture.Status != 1 || state.Phase != "SHOOTOUT" || len(added) != 1 || state.TickSequence != before.TickSequence+1 || state.NextTickAt == nil || before.NextTickAt == nil || *state.NextTickAt != *before.NextTickAt+5 || state.HalfTimeTicks != cursor+1 {
				t.Fatal("tick must advance cursor, event and timeline exactly once")
			}
			event := added[0]
			var detail struct {
				Sequence int `json:"sequence"`
				Home     int `json:"home_penalties"`
				Away     int `json:"away_penalties"`
			}
			if err := json.Unmarshal([]byte(event.Detail), &detail); err != nil {
				t.Fatal(err)
			}
			if detail.Sequence != cursor/2+1 || (event.Side != "home" && event.Side != "away") {
				t.Fatal("duplicated/skipped shootout sequence or invalid side")
			}
			if cursor%2 == 0 {
				if event.Type != "penalty_shootout_taker" || event.Side == previousSide {
					t.Fatal("expected one alternating taker announcement")
				}
				previousSide = event.Side
			} else {
				if event.Side != previousSide {
					t.Fatal("result side differs from announced taker")
				}
				switch event.Type {
				case "penalty_shootout_goal":
					if event.Side == "home" {
						home++
					} else {
						away++
					}
				case "penalty_shootout_saved", "penalty_shootout_miss":
				default:
					t.Fatal("expected one shootout result")
				}
			}
			if detail.Home != home || detail.Away != away {
				t.Fatal("event score duplicated or differs from result sequence")
			}
			cursor++
		}
		if !fixture.HomePenalties.Valid || !fixture.AwayPenalties.Valid || fixture.HomePenalties.Int64 != int64(home) || fixture.AwayPenalties.Int64 != int64(away) {
			t.Fatal("fixture penalties differ from event sequence")
		}
	}
	if fixture.Status != 2 || fixture.Revenue != 1 {
		t.Fatal("shootout did not finish and credit revenue within 100 ticks")
	}
	counts := make(map[string]int)
	for _, event := range events {
		counts[event.Type]++
	}
	if counts["penalty_shootout_start"] != 1 || counts["penalty_shootout"] != 1 || counts["full_time"] != 1 || counts["penalty_shootout_taker"] != cursor/2 {
		t.Fatal("duplicated or missing shootout boundary/taker events")
	}

	// Capture complete side-effect rows so retries cannot silently rewrite stats or vitals.
	sideEffects := func() []string {
		t.Helper()
		var snapshots []string
		for _, query := range []string{
			"SELECT * FROM team ORDER BY id",
			"SELECT * FROM player ORDER BY id",
			"SELECT * FROM player_stat ORDER BY id",
			"SELECT * FROM standing ORDER BY id",
			"SELECT * FROM player_quadrant_exp ORDER BY player_id, quadrant",
			"SELECT * FROM player_cell_exp ORDER BY player_id, zone",
		} {
			rows, err := db.Queryx(query)
			if err != nil {
				t.Fatal(err)
			}
			var data []map[string]interface{}
			for rows.Next() {
				row := make(map[string]interface{})
				if err := rows.MapScan(row); err != nil {
					rows.Close()
					t.Fatal(err)
				}
				data = append(data, row)
			}
			iterationErr := rows.Err()
			rows.Close()
			if iterationErr != nil {
				t.Fatal(iterationErr)
			}
			encoded, err := json.Marshal(data)
			if err != nil {
				t.Fatal(err)
			}
			snapshots = append(snapshots, string(encoded))
		}
		return snapshots
	}
	finishedEffects := sideEffects()
	for retry := 0; retry < 2; retry++ {
		// Fresh engine also exercises recovery without process-local state.
		if err := (&MatchEngine{DB: db}).RunTick(id); err != nil {
			t.Fatal(err)
		}
		retried, retriedFixture, retriedEvents := read()
		if !reflect.DeepEqual(state, retried) || fixture != retriedFixture || !reflect.DeepEqual(events, retriedEvents) || !reflect.DeepEqual(finishedEffects, sideEffects()) {
			t.Fatal("finished retry repeated timeline, events, scores, revenue, standings, stats, experience or player effects")
		}
	}
}
