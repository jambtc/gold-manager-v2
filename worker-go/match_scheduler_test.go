package main

import (
	"context"
	"crypto/sha256"
	"database/sql/driver"
	"errors"
	"fmt"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/DATA-DOG/go-sqlmock"
	"github.com/jmoiron/sqlx"
)

// Match the complete SQL contract: active, due, non-youth, fallback deadline,
// stable deadline/ID ordering, and no LIMIT or pagination. sqlmock does not
// execute predicates or sorting; MariaDB semantics require integration tests.
const matchSchedulerDueSQL = `
	SELECT f.id, COALESCE(ms.next_tick_at, f.started_at, f.match_date) AS deadline
	FROM fixture f JOIN competition c ON c.id = f.competition_id
	LEFT JOIN match_state ms ON ms.fixture_id = f.id
	WHERE f.status = 1 AND c.type <> 'youth' AND f.match_date <= UNIX_TIMESTAMP()
	AND (ms.next_tick_at IS NULL OR ms.next_tick_at <= UNIX_TIMESTAMP())
	ORDER BY deadline, f.id`

// These tests replace package-global db and must not run in parallel.
func newMatchSchedulerMock(t *testing.T, matcher sqlmock.QueryMatcher) sqlmock.Sqlmock {
	t.Helper()
	raw, mock, err := sqlmock.New(sqlmock.QueryMatcherOption(matcher))
	if err != nil {
		t.Fatal(err)
	}
	previous := db
	db = sqlx.NewDb(raw, "mysql")
	t.Cleanup(func() {
		db = previous
		for i := 0; i < raw.Stats().OpenConnections; i++ {
			mock.ExpectClose()
		}
		if err := raw.Close(); err != nil {
			t.Errorf("close mock DB: %v", err)
		}
		if err := mock.ExpectationsWereMet(); err != nil {
			t.Error(err)
		}
	})
	return mock
}

func TestLoadDueFixturesCompleteOrderedNonYouthSnapshot(t *testing.T) {
	for _, count := range []int{0, 8, 64, 65, 128, 256, 257} {
		t.Run(fmt.Sprint(count), func(t *testing.T) {
			mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherEqual)
			rows := sqlmock.NewRows([]string{"id", "deadline"})
			const base int64 = 1700000000
			for i := 0; i < count; i++ {
				// ID ascends within ties but decreases between deadline groups.
				rows.AddRow(10000-2*(i/2)+i%2, base+int64(i/2))
			}
			mock.ExpectQuery(matchSchedulerDueSQL).WithoutArgs().WillReturnRows(rows).RowsWillBeClosed()
			fixtures, err := loadDueFixtures(context.Background(), time.Unix(base+1000, 0))
			if err != nil {
				t.Fatal(err)
			}
			if len(fixtures) != count {
				t.Fatalf("snapshot truncated: got %d fixtures, want %d", len(fixtures), count)
			}
			for i, fixture := range fixtures {
				wantID := 10000 - 2*(i/2) + i%2
				wantDeadline := time.Unix(base+int64(i/2), 0)
				if fixture.ID != wantID || !fixture.Deadline.Equal(wantDeadline) {
					t.Fatalf("fixture %d: got %+v, want ID %d deadline %v", i, fixture, wantID, wantDeadline)
				}
			}
		})
	}
}

func TestLoadDueFixturesErrorsDiscardPartialSnapshot(t *testing.T) {
	queryErr := errors.New("due query failed")
	rowErr := errors.New("due row read failed")
	for _, tc := range []struct {
		name string
		rows *sqlmock.Rows
		err  error
		want error
	}{
		{name: "query", err: queryErr, want: queryErr},
		{name: "row", rows: sqlmock.NewRows([]string{"id", "deadline"}).AddRow(1, 100).AddRow(2, 101).RowError(1, rowErr), want: rowErr},
		{name: "scan ID", rows: sqlmock.NewRows([]string{"id", "deadline"}).AddRow(1, 100).AddRow("invalid", 101)},
		{name: "null deadline", rows: sqlmock.NewRows([]string{"id", "deadline"}).AddRow(1, 100).AddRow(2, nil)},
	} {
		t.Run(tc.name, func(t *testing.T) {
			mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherEqual)
			query := mock.ExpectQuery(matchSchedulerDueSQL).WithoutArgs()
			if tc.err != nil {
				query.WillReturnError(tc.err)
			} else {
				query.WillReturnRows(tc.rows).RowsWillBeClosed()
			}
			fixtures, err := loadDueFixtures(context.Background(), time.Time{})
			if err == nil || fixtures != nil {
				t.Fatalf("error must discard partial snapshot: fixtures=%v error=%v", fixtures, err)
			}
			if tc.want != nil && !errors.Is(err, tc.want) {
				t.Fatalf("got %v, want %v", err, tc.want)
			}
		})
	}
}

func waitMatchScheduler(t *testing.T, done <-chan struct{}) {
	t.Helper()
	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Fatal("scheduler did not reach expected state")
	}
}

func TestRunPeriodicCancellation(t *testing.T) {
	t.Run("already canceled", func(t *testing.T) {
		ctx, cancel := context.WithCancel(context.Background())
		cancel()
		var calls atomic.Int32
		done := make(chan struct{})
		go func() { defer close(done); runPeriodic(ctx, time.Hour, func() { calls.Add(1) }) }()
		waitMatchScheduler(t, done)
		if calls.Load() != 0 {
			t.Fatal("work ran after cancellation")
		}
	})
	t.Run("waiting for next interval", func(t *testing.T) {
		ctx, cancel := context.WithCancel(context.Background())
		defer cancel()
		var calls atomic.Int32
		started := make(chan struct{})
		done := make(chan struct{})
		go func() {
			defer close(done)
			runPeriodic(ctx, time.Hour, func() { calls.Add(1); close(started) })
		}()
		waitMatchScheduler(t, started) // First invocation is immediate.
		cancel()
		waitMatchScheduler(t, done)
		if calls.Load() != 1 {
			t.Fatalf("got %d calls, want 1", calls.Load())
		}
	})
	t.Run("running work drains despite ready ticker", func(t *testing.T) {
		ctx, cancel := context.WithCancel(context.Background())
		defer cancel()
		var calls atomic.Int32
		started := make(chan struct{}, 8)
		release := make(chan struct{})
		defer close(release)
		done := make(chan struct{})
		go func() {
			defer close(done)
			runPeriodic(ctx, time.Nanosecond, func() { calls.Add(1); started <- struct{}{}; <-release })
		}()
		waitMatchScheduler(t, started)
		cancel()
		select {
		case <-done:
			t.Fatal("returned before running work finished")
		default:
		}
		release <- struct{}{}
		waitMatchScheduler(t, done)
		if calls.Load() != 1 {
			t.Fatalf("work restarted after cancellation: %d calls", calls.Load())
		}
	})
}

func TestPreMatchMilestoneNonPositive(t *testing.T) {
	for _, seconds := range []int64{0, -1} {
		t.Run(fmt.Sprint(seconds), func(t *testing.T) {
			stage, minutes, ok := preMatchMilestone(seconds)
			if stage != "" || minutes != 0 || ok {
				t.Fatalf("preMatchMilestone(%d) = (%q,%d,%v), want (\"\",0,false)", seconds, stage, minutes, ok)
			}
		})
	}
}

func TestMatchDBConnectionsBounds(t *testing.T) {
	for _, tc := range []struct{ workers, want int }{
		{-100, 20}, {-1, 20}, {0, 20}, {1, 20}, {2, 23}, {3, 26}, {4, 29}, {5, 29}, {100, 29},
	} {
		t.Run(fmt.Sprint(tc.workers), func(t *testing.T) {
			if got := matchDBConnections(tc.workers); got != tc.want {
				t.Fatalf("matchDBConnections(%d) = %d, want %d", tc.workers, got, tc.want)
			}
		})
	}
}

func TestTimelineSchemaProbeReadOnly(t *testing.T) {
	for _, missing := range []bool{false, true} {
		t.Run(fmt.Sprint(missing), func(t *testing.T) {
			mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherEqual)
			query := mock.ExpectQuery("SELECT tick_sequence, next_tick_at, pending_tick_effects FROM match_state LIMIT 0").WithoutArgs()
			if missing {
				query.WillReturnError(errors.New("unknown column"))
			} else {
				query.WillReturnRows(sqlmock.NewRows([]string{"tick_sequence", "next_tick_at", "pending_tick_effects"})).RowsWillBeClosed()
			}
			if err := requireTimelineSchema(context.Background()); (err != nil) != missing {
				t.Fatalf("schema probe error=%v missing=%t", err, missing)
			}
		})
	}
}

func TestAdmissionsAdvancePastBlockedFixturesAndWrap(t *testing.T) {
	mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherRegexp)
	oldDate, oldID := admissionCursorDate, admissionCursorID
	admissionCursorDate, admissionCursorID = 0, 0
	t.Cleanup(func() { admissionCursorDate, admissionCursorID = oldDate, oldID })
	t.Setenv("GM_MATCH_CATCHUP_WINDOW_SECONDS", "604800")
	for _, step := range []struct {
		cursorDate       int64
		cursorID, nextID int
		nextDate         int64
	}{
		{0, 0, 5, 200}, {200, 5, 6, 201}, {201, 6, 0, 0},
	} {
		rows := sqlmock.NewRows([]string{"id", "status", "match_date"})
		if step.nextID != 0 {
			rows.AddRow(step.nextID, 0, step.nextDate)
		}
		mock.ExpectQuery(`SELECT f.id, f.status, f.match_date[\s\S]*ORDER BY f.match_date, f.id LIMIT 256`).
			WithArgs(sqlmock.AnyArg(), sqlmock.AnyArg(), int64(604800), step.cursorDate, step.cursorDate, step.cursorID).
			WillReturnRows(rows)
		if step.nextID != 0 {
			// Failed eligibility is fail-closed, before formation mutation.
			mock.ExpectQuery(`SELECT COUNT\(\*\)[\s\S]*JOIN fixture f1`).WithArgs(step.nextID, step.nextID).
				WillReturnError(errors.New("team eligibility unavailable"))
		}
		processFixtureAdmissions()
		if admissionCursorDate != step.nextDate || admissionCursorID != step.nextID {
			t.Fatalf("cursor did not advance/wrap: date=%d ID=%d", admissionCursorDate, admissionCursorID)
		}
	}
}

func TestRunMatchSchedulerAcquireFailsBeforeLanes(t *testing.T) {
	wantErr := errors.New("lease acquire failed")
	database := strings.Repeat("long_database_name", 8)
	lease := fmt.Sprintf("gm.engine.%x", sha256.Sum256([]byte(database)))[:64]
	for _, tc := range []struct {
		name     string
		acquired driver.Value
		err      error
		discard  bool
	}{
		{name: "busy", acquired: int64(0)},
		{name: "NULL", discard: true},
		{name: "invalid", acquired: int64(2), discard: true},
		{name: "query error", err: wantErr, discard: true},
	} {
		t.Run(tc.name, func(t *testing.T) {
			mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherEqual)
			mock.ExpectQuery("SELECT DATABASE()").WithoutArgs().WillReturnRows(sqlmock.NewRows([]string{"database"}).AddRow(database))
			query := mock.ExpectQuery("SELECT GET_LOCK(?, 0)").WithArgs(lease)
			if tc.err != nil {
				query.WillReturnError(tc.err)
			} else {
				query.WillReturnRows(sqlmock.NewRows([]string{"acquired"}).AddRow(tc.acquired)).RowsWillBeClosed()
			}
			if tc.discard {
				mock.ExpectClose() // ErrBadConn must discard the pinned connection.
			}
			var admissions, preparations atomic.Int32
			err := runMatchScheduler(context.Background(), func() { admissions.Add(1) }, func() { preparations.Add(1) })
			if err == nil || (tc.err != nil && !errors.Is(err, tc.err)) {
				t.Fatalf("unexpected acquisition error: %v", err)
			}
			if admissions.Load() != 0 || preparations.Load() != 0 {
				t.Fatal("lanes started without a valid lease")
			}
			if got := db.Stats().OpenConnections; tc.discard && got != 0 {
				t.Fatalf("uncertain lease connection retained: %d", got)
			}
		})
	}
}

func TestRunMatchSchedulerCancellationVerifiesRelease(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	loadStarted, heartbeatStarted := make(chan struct{}), make(chan struct{})
	var loadOnce, heartbeatOnce sync.Once
	matcher := sqlmock.QueryMatcherFunc(func(expected, actual string) error {
		if err := sqlmock.QueryMatcherEqual.Match(expected, actual); err != nil {
			return err
		}
		if strings.Contains(actual, "AS deadline") {
			loadOnce.Do(func() { close(loadStarted) })
		}
		if strings.Contains(actual, "IS_USED_LOCK") {
			heartbeatOnce.Do(func() { close(heartbeatStarted) })
		}
		return nil
	})
	mock := newMatchSchedulerMock(t, matcher)
	database := "scheduler_test"
	lease := fmt.Sprintf("gm.engine.%x", sha256.Sum256([]byte(database)))[:64]
	mock.ExpectQuery("SELECT DATABASE()").WithoutArgs().WillReturnRows(sqlmock.NewRows([]string{"database"}).AddRow(database))
	mock.ExpectQuery("SELECT GET_LOCK(?, 0)").WithArgs(lease).
		WillReturnRows(sqlmock.NewRows([]string{"acquired"}).AddRow(1)).RowsWillBeClosed()
	// Independent lanes have no defined query order. Hold both queries until
	// cancellation so neither loop can race ahead into another polling cycle.
	mock.MatchExpectationsInOrder(false)
	mock.ExpectQuery(matchSchedulerDueSQL).WithoutArgs().WillDelayFor(time.Hour).
		WillReturnRows(sqlmock.NewRows([]string{"id", "deadline"}))
	mock.ExpectQuery("SELECT COALESCE(IS_USED_LOCK(?) = CONNECTION_ID(), 0)").WithArgs(lease).
		WillDelayFor(time.Hour).WillReturnRows(sqlmock.NewRows([]string{"owned"}).AddRow(1))
	mock.ExpectQuery("SELECT RELEASE_LOCK(?)").WithArgs(lease).
		WillReturnRows(sqlmock.NewRows([]string{"released"}).AddRow(1)).RowsWillBeClosed()
	t.Setenv("GM_MATCH_TICK_WORKERS", "1")
	var result error
	done := make(chan struct{})
	go func() { defer close(done); result = runMatchScheduler(ctx, func() {}, func() {}) }()
	waitMatchScheduler(t, loadStarted)
	waitMatchScheduler(t, heartbeatStarted)
	cancel()
	waitMatchScheduler(t, done)
	if !errors.Is(result, context.Canceled) {
		t.Fatalf("Run returned %v, want cancellation after successful release", result)
	}
	if stats := db.Stats(); stats.InUse != 0 {
		t.Fatalf("connections not drained: %+v", stats)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
