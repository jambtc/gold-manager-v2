package main

import (
	"context"
	"crypto/sha256"
	"database/sql"
	"database/sql/driver"
	"errors"
	"fmt"
	"log"
	"sync"
	"time"

	"gold-manager-worker/engine"
	"gold-manager-worker/scheduler"
)

// Reserve connections for admission, preparation, leader heartbeat, SSE and
// orchestrator. A tick can retain its lock connection plus transactional reads.
func matchDBConnections(workers int) int {
	if workers < 1 {
		workers = 1
	}
	if workers > 4 {
		workers = 4
	}
	return 17 + 3*workers
}

// Fail before admission/orchestrator side effects when an old schema is still
// deployed. This probe neither migrates nor initializes match state.
func requireTimelineSchema(ctx context.Context) error {
	ctx, cancel := context.WithTimeout(ctx, 3*time.Second)
	defer cancel()
	rows, err := db.QueryxContext(ctx, "SELECT tick_sequence, next_tick_at, pending_tick_effects FROM match_state LIMIT 0")
	if err != nil {
		return err
	}
	return rows.Close()
}

// Each admission/preparation loop is serial and independent from tick duration.
func runPeriodic(ctx context.Context, interval time.Duration, work func()) {
	ticker := time.NewTicker(interval)
	defer ticker.Stop()
	for {
		if ctx.Err() != nil {
			return
		}
		work()
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}

func loadDueFixtures(ctx context.Context, _ time.Time) ([]scheduler.Fixture, error) {
	ctx, cancel := context.WithTimeout(ctx, 3*time.Second)
	defer cancel()
	var rows []struct {
		ID       int   `db:"id"`
		Deadline int64 `db:"deadline"`
	}
	err := db.SelectContext(ctx, &rows, `
		SELECT f.id, COALESCE(ms.next_tick_at, f.started_at, f.match_date) AS deadline
		FROM fixture f JOIN competition c ON c.id = f.competition_id
		LEFT JOIN match_state ms ON ms.fixture_id = f.id
		WHERE f.status = 1 AND c.type <> 'youth' AND f.match_date <= UNIX_TIMESTAMP()
		AND (ms.next_tick_at IS NULL OR ms.next_tick_at <= UNIX_TIMESTAMP())
		ORDER BY deadline, f.id`)
	if err != nil {
		return nil, err
	}
	fixtures := make([]scheduler.Fixture, 0, len(rows))
	for _, row := range rows {
		fixtures = append(fixtures, scheduler.Fixture{ID: row.ID, Deadline: time.Unix(row.Deadline, 0)})
	}
	return fixtures, nil
}

func newMatchDispatcher(workers int) (*scheduler.Dispatcher, error) {
	return scheduler.New(scheduler.Config{
		Workers: workers, PollInterval: 250 * time.Millisecond,
		// Nominal pacing belongs to DB deadlines. Bound overdue catch-up so
		// substitution/shot animations retain at least 2.5 seconds per frame.
		MinSpacing: 2500 * time.Millisecond,
	}, loadDueFixtures, func(ctx context.Context, fixture scheduler.Fixture) error {
		if err := ctx.Err(); err != nil {
			return err
		}
		started := time.Now()
		err := matchEngine.RunScheduledTick(fixture.ID)
		log.Printf("[match_scheduler] fixture_id=%d tick_ms=%d deadline_lag_ms=%d success=%t",
			fixture.ID, time.Since(started).Milliseconds(), started.Sub(fixture.Deadline).Milliseconds(), err == nil)
		switch {
		case errors.Is(err, engine.ErrMatchTickBusy):
			return scheduler.ErrBusy
		case errors.Is(err, engine.ErrMatchTickNotDue):
			return scheduler.ErrNotDue
		default:
			return err
		}
	}, func(event scheduler.Event) {
		if event.Outcome == scheduler.Failed || event.Outcome == scheduler.LoadFailed {
			log.Printf("[match_scheduler] outcome=%s fixture_id=%d error=%v", event.Outcome, event.Fixture.ID, event.Err)
		}
	})
}

// A process-local cache cannot be safely alternated across independent engines.
// Keep one scheduler leader per database and heartbeat its pinned DB connection.
func runMatchScheduler(ctx context.Context, admit, prewarm func()) (resultErr error) {
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	var database string
	if err := db.GetContext(ctx, &database, "SELECT DATABASE()"); err != nil {
		return err
	}
	leaseName := fmt.Sprintf("gm.engine.%x", sha256.Sum256([]byte(database)))[:64]
	conn, err := db.Connx(ctx)
	if err != nil {
		return err
	}
	defer conn.Close()
	discard := func() { _ = conn.Raw(func(interface{}) error { return driver.ErrBadConn }) }
	var acquired sql.NullInt64
	if err := conn.GetContext(ctx, &acquired, "SELECT GET_LOCK(?, 0)", leaseName); err != nil {
		discard()
		return err
	}
	if !acquired.Valid || (acquired.Int64 != 0 && acquired.Int64 != 1) {
		discard()
		return errors.New("invalid match scheduler lease response")
	}
	if acquired.Int64 != 1 {
		return fmt.Errorf("another match engine owns database %s", database)
	}
	defer func() {
		releaseCtx, stop := context.WithTimeout(context.Background(), 3*time.Second)
		defer stop()
		var released sql.NullInt64
		err := conn.GetContext(releaseCtx, &released, "SELECT RELEASE_LOCK(?)", leaseName)
		if err == nil && (!released.Valid || released.Int64 != 1) {
			err = errors.New("match scheduler lease ownership lost")
		}
		if err != nil {
			discard()
			resultErr = errors.Join(resultErr, err)
		}
	}()
	var lanes sync.WaitGroup
	lanes.Add(4)
	go func() { defer lanes.Done(); runPeriodic(ctx, time.Second, admit) }()
	go func() { defer lanes.Done(); runPeriodic(ctx, 5*time.Second, prewarm) }()
	// SIP-0306 Phase 2: animate spectated fixtures between logical ticks. Decoupled from
	// MinSpacing (newMatchDispatcher above) on purpose: the logical tick cadence (event
	// resolution) stays exactly as it was; this lane only chases the Phase 1 spatial layer
	// (engine.SpatialState) toward whatever target the last logical tick set, and only for
	// fixtures that currently have at least one connected spectator (e.Hub.Keys(), the same
	// "only users actually connected" scoping SIP-0291 already uses for notifications).
	go func() {
		defer lanes.Done()
		spatialTick := time.Duration(envIntBounded("GM_SPATIAL_TICK_MS", 250, 100, 1000)) * time.Millisecond
		runPeriodic(ctx, spatialTick, func() { matchEngine.AnimateSpectatedFixtures(spatialTick) })
	}()
	go func() {
		defer lanes.Done()
		runPeriodic(ctx, 10*time.Second, func() {
			checkCtx, stop := context.WithTimeout(ctx, 3*time.Second)
			defer stop()
			var owned int
			if err := conn.GetContext(checkCtx, &owned, "SELECT COALESCE(IS_USED_LOCK(?) = CONNECTION_ID(), 0)", leaseName); err != nil || owned != 1 {
				log.Printf("[match_scheduler] leader lease lost; stopping dispatch")
				cancel()
			}
		})
	}()
	workers := envIntBounded("GM_MATCH_TICK_WORKERS", 1, 1, 4)
	log.Printf("[match_scheduler] workers=%d db_connections=%d reserve=17 legacy_admission_cap=ignored", workers, db.Stats().MaxOpenConnections)
	dispatcher, err := newMatchDispatcher(workers)
	if err == nil {
		err = dispatcher.Run(ctx)
	}
	cancel()
	lanes.Wait()
	return err
}

var prewarmCursor int

func processPreMatchPreparation() {
	var rows []struct {
		ID   int   `db:"id"`
		Date int64 `db:"match_date"`
	}
	if err := db.Select(&rows, `SELECT f.id, f.match_date FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		WHERE f.status = 0 AND c.type <> 'youth' AND f.match_date > UNIX_TIMESTAMP()
		AND f.match_date <= UNIX_TIMESTAMP() + 900 AND f.id > ? ORDER BY f.id LIMIT 256`, prewarmCursor); err != nil {
		log.Printf("[match_prewarm] query failed: %v", err)
		return
	}
	if len(rows) == 0 {
		prewarmCursor = 0
		return
	}
	for _, row := range rows {
		emitPreMatchMilestone(row.ID, row.Date-time.Now().Unix())
		prewarmCursor = row.ID
	}
}
