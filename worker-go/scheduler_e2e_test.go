package main

import (
	"context"
	"errors"
	"fmt"
	"os"
	"regexp"
	"strconv"
	"testing"
	"time"

	"github.com/go-sql-driver/mysql"
	"github.com/jmoiron/sqlx"
	"gold-manager-worker/engine"
)

// Real MariaDB + production dispatcher/RunScheduledTick. This measures pause
// checkpoints, not full-match capacity: shared test teams never play actions.
func TestSchedulerIsolatedDatabase(t *testing.T) {
	dsn := os.Getenv("GM_SIP286_E2E_DSN")
	if dsn == "" {
		t.Skip("dedicated isolated database required")
	}
	config, err := mysql.ParseDSN(dsn)
	if err != nil || !regexp.MustCompile(`^gold_manager_sip286_e2e_[0-9]+$`).MatchString(config.DBName) {
		t.Fatal("isolated SIP286 database required")
	}
	baseID, err := strconv.Atoi(os.Getenv("GM_SIP286_E2E_FIXTURE_ID"))
	if err != nil || baseID < 1900000000 {
		t.Fatal("dedicated fixture ID required")
	}
	previousDB, previousEngine := db, matchEngine
	db, err = sqlx.Connect("mysql", dsn)
	if err != nil {
		t.Fatal("cannot connect to isolated database")
	}
	defer func() { db.Close(); db, matchEngine = previousDB, previousEngine }()
	t.Setenv("GM_HALF_TIME_TICKS", "100")
	t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "0")
	for _, workers := range []int{1, 4} {
		for _, count := range []int{8, 64, 128, 256} {
			t.Run(fmt.Sprintf("workers%d/fixtures%d", workers, count), func(t *testing.T) {
				db.SetMaxOpenConns(matchDBConnections(workers))
				matchEngine = &engine.MatchEngine{DB: db}
				if _, err := db.Exec("DELETE FROM match_state WHERE fixture_id <> ?", baseID); err != nil {
					t.Fatal(err)
				}
				if _, err := db.Exec("DELETE FROM fixture WHERE id <> ?", baseID); err != nil {
					t.Fatal(err)
				}
				for i := 1; i < count; i++ {
					if _, err := db.Exec(`INSERT INTO fixture (id, competition_id, home_team_id, away_team_id, match_date, status, home_score, away_score, language, season, created_at, updated_at)
						SELECT ?, competition_id, home_team_id, away_team_id, match_date, 1, 0, 0, language, season, created_at, updated_at FROM fixture WHERE id = ?`, baseID+i, baseID); err != nil {
						t.Fatal(err)
					}
					if _, err := db.Exec(`INSERT INTO match_state (fixture_id, current_minute, phase, home_score, away_score, clock_version, half_time_ticks)
						VALUES (?,45,'HALF_TIME',0,0,0,0)`, baseID+i); err != nil {
						t.Fatal(err)
					}
				}
				if _, err := db.Exec("UPDATE fixture SET status=1"); err != nil {
					t.Fatal(err)
				}
				if _, err := db.Exec(`UPDATE match_state SET phase='HALF_TIME',current_minute=45,clock_version=0,half_time_ticks=0,
					tick_sequence=0,next_tick_at=UNIX_TIMESTAMP()`); err != nil {
					t.Fatal(err)
				}
				var scheduled int64
				if err := db.Get(&scheduled, "SELECT match_date FROM fixture WHERE id=?", baseID); err != nil {
					t.Fatal(err)
				}
				dispatcher, err := newMatchDispatcher(workers)
				if err != nil {
					t.Fatal(err)
				}
				ctx, cancel := context.WithTimeout(context.Background(), 40*time.Second)
				defer cancel()
				done := make(chan error, 1)
				started := time.Now()
				go func() { done <- dispatcher.Run(ctx) }()
				var complete int
				for complete != count && ctx.Err() == nil {
					if err := db.Get(&complete, "SELECT COUNT(*) FROM match_state WHERE tick_sequence>=1"); err != nil {
						cancel()
						<-done
						t.Fatal(err)
					}
					time.Sleep(10 * time.Millisecond)
				}
				cancel()
				if err := <-done; err != nil && !errors.Is(err, context.Canceled) {
					t.Fatal(err)
				}
				if complete != count {
					t.Fatalf("starved fixtures: committed=%d want=%d", complete, count)
				}
				var invalid int
				if err := db.Get(&invalid, `SELECT COUNT(*) FROM match_state ms JOIN fixture f ON f.id=ms.fixture_id
					WHERE tick_sequence<>1 OR half_time_ticks<>1 OR next_tick_at IS NULL OR current_minute<>45 OR f.match_date<>?`, scheduled); err != nil {
					t.Fatal(err)
				}
				if invalid != 0 || db.Stats().InUse != 0 {
					t.Fatalf("inconsistent checkpoints=%d DB=%+v", invalid, db.Stats())
				}
				t.Logf("pause checkpoint matrix: fixtures=%d workers=%d elapsed_ms=%d max_db_connections=%d", count, workers, time.Since(started).Milliseconds(), db.Stats().MaxOpenConnections)
			})
		}
	}
}
