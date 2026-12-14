package engine

import (
	"errors"
	"os"
	"regexp"
	"strconv"
	"testing"

	"github.com/go-sql-driver/mysql"
	"github.com/jmoiron/sqlx"
	"gold-manager-worker/models"
)

func TestFinalizationIsolatedDatabase(t *testing.T) {
	dsn := os.Getenv("GM_SIP286_E2E_DSN")
	if dsn == "" {
		t.Skip("set dedicated GM_SIP286_E2E_DSN and GM_SIP286_E2E_FIXTURE_ID")
	}
	config, err := mysql.ParseDSN(dsn)
	if err != nil || !regexp.MustCompile(`^gold_manager_sip286_e2e_[0-9]+$`).MatchString(config.DBName) {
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
	t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "false")
	e := &MatchEngine{DB: db}
	defer e.DrainAccessoryTasks()
	var initialBudget float64
	if err := db.Get(&initialBudget, "SELECT SUM(budget) FROM team"); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Exec("CREATE TRIGGER sip286_fail_finish BEFORE UPDATE ON match_state FOR EACH ROW BEGIN IF NEW.next_tick_at IS NULL AND OLD.next_tick_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='sip286 checkpoint fault'; END IF; END"); err != nil {
		t.Fatal(err)
	}
	defer db.Exec("DROP TRIGGER IF EXISTS sip286_fail_finish")
	var fault *mysql.MySQLError
	if err := e.EndMatch(id); !errors.As(err, &fault) || fault.Number != 1644 || fault.Message != "sip286 checkpoint fault" {
		t.Fatalf("expected injected checkpoint failure, got %v", err)
	}
	var state models.MatchState
	var status, stats, played int
	var budget float64
	if err := db.Get(&state, "SELECT * FROM match_state WHERE fixture_id = ?", id); err != nil {
		t.Fatal(err)
	}
	for _, read := range []struct {
		query string
		value interface{}
	}{
		{"SELECT status FROM fixture", &status}, {"SELECT COUNT(*) FROM player_stat", &stats},
		{"SELECT COALESCE(SUM(played),0) FROM standing", &played}, {"SELECT SUM(budget) FROM team", &budget},
	} {
		if err := db.Get(read.value, read.query); err != nil {
			t.Fatal(err)
		}
	}
	if status != 1 || stats != 0 || played != 0 || budget != initialBudget || state.Phase != "SECOND_HALF" || state.TickSequence != 9 || state.NextTickAt == nil {
		t.Fatalf("partial finalization: status=%d stats=%d played=%d budget=%f state=%+v", status, stats, played, budget, state)
	}
	if _, err := db.Exec("DROP TRIGGER sip286_fail_finish"); err != nil {
		t.Fatal(err)
	}
	if err := e.EndMatch(id); err != nil {
		t.Fatal(err)
	}
	if _, cached := e.clocks.Load(id); cached {
		t.Fatal("finished fixture clock retained")
	}
	if err := db.Get(&state, "SELECT * FROM match_state WHERE fixture_id = ?", id); err != nil {
		t.Fatal(err)
	}
	var fullTimes, revenue int
	if err := db.Get(&fullTimes, "SELECT COUNT(*) FROM match_event WHERE fixture_id = ? AND type = 'full_time'", id); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&revenue, "SELECT revenue_credited FROM fixture WHERE id = ?", id); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&played, "SELECT SUM(played) FROM standing"); err != nil {
		t.Fatal(err)
	}
	if state.Phase != "FINISHED" || state.TickSequence != 10 || state.NextTickAt != nil || fullTimes != 1 || played != 2 || revenue != 1 {
		t.Fatalf("incomplete finalization: state=%+v full_times=%d played=%d revenue=%d", state, fullTimes, played, revenue)
	}
	var finalPeriod int
	if err := db.Get(&finalPeriod, "SELECT clock_period_end FROM match_event WHERE fixture_id = ? AND type = 'full_time'", id); err != nil || finalPeriod != 90 {
		t.Fatalf("fresh-process final clock period=%d error=%v", finalPeriod, err)
	}
	if err := db.Get(&budget, "SELECT SUM(budget) FROM team"); err != nil {
		t.Fatal(err)
	}
	if err := e.EndMatch(id); err != nil && !errors.Is(err, ErrMatchTickBusy) {
		t.Fatal(err)
	}
	var retriedBudget float64
	if err := db.Get(&retriedBudget, "SELECT SUM(budget) FROM team"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&played, "SELECT SUM(played) FROM standing"); err != nil {
		t.Fatal(err)
	}
	if err := db.Get(&fullTimes, "SELECT COUNT(*) FROM match_event WHERE fixture_id = ? AND type = 'full_time'", id); err != nil {
		t.Fatal(err)
	}
	if retriedBudget != budget || played != 2 || fullTimes != 1 {
		t.Fatal("retry duplicated revenue, standings or full-time event")
	}
}
