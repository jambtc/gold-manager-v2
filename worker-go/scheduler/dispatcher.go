// Package scheduler provides a bounded, in-process SIP286 tick dispatcher.
// It does not claim fixtures, persist deadlines, or provide cross-process locks.
package scheduler

import (
	"context"
	"errors"
	"fmt"
	"sort"
	"sync"
	"sync/atomic"
	"time"
)

var (
	ErrBusy    = errors.New("fixture busy")
	ErrNotDue  = errors.New("fixture not due")
	ErrRunning = errors.New("dispatcher already running")
)

// Fixture is an authoritative deadline snapshot, not permission to run a tick.
// Tick must recheck eligibility and acquire the application's shared lock.
type Fixture struct {
	ID       int
	Deadline time.Time
}

// LoadDue returns a complete snapshot (not a truncated page) of due fixtures.
// The dispatcher defensively filters future deadlines and rejects invalid IDs,
// zero deadlines and duplicate IDs. On error no new work is dispatched until
// a successful reload. Callbacks must honor context and return promptly.
type LoadDue func(context.Context, time.Time) ([]Fixture, error)

// Tick executes at most one tick, preserving event order and gameplay steps.
// nil means committed; wrapped ErrBusy/ErrNotDue mean no tick was consumed.
// Persisted deadlines are exclusively the callback's responsibility.
type Tick func(context.Context, Fixture) error

type Outcome string

const (
	Executed   Outcome = "executed"
	Busy       Outcome = "busy"
	NotDue     Outcome = "not_due"
	Failed     Outcome = "error"
	Canceled   Outcome = "canceled"
	LoadFailed Outcome = "load_error"
)

type Event struct {
	Fixture    Fixture // Zero for LoadFailed.
	Outcome    Outcome
	Err        error
	FinishedAt time.Time
}

// Observe runs serially on the dispatcher goroutine, including during drain.
// It must return promptly; it must not call Run on this dispatcher.
type Observe func(Event)

type Timer interface {
	C() <-chan time.Time
	Stop() bool
}

// Clock must support concurrent calls by dispatcher and workers.
type Clock interface {
	Now() time.Time
	NewTimer(time.Duration) Timer
}

type wallClock struct{}
type wallTimer struct{ *time.Timer }

func (wallClock) Now() time.Time                 { return time.Now() }
func (wallClock) NewTimer(d time.Duration) Timer { return wallTimer{time.NewTimer(d)} }
func (t wallTimer) C() <-chan time.Time          { return t.Timer.C }

type Config struct {
	Workers      int           // Zero defaults to 1; otherwise 1..4.
	PollInterval time.Duration // Zero defaults to 250ms.
	MinSpacing   time.Duration // Zero defaults to 5s; measured from completion.
	Clock        Clock         // Nil uses wall time.
}

type Dispatcher struct {
	cfg     Config
	load    LoadDue
	tick    Tick
	observe Observe
	running atomic.Bool
}

func New(cfg Config, load LoadDue, tick Tick, observe Observe) (*Dispatcher, error) {
	if cfg.Workers == 0 {
		cfg.Workers = 1
	}
	if cfg.PollInterval == 0 {
		cfg.PollInterval = 250 * time.Millisecond
	}
	if cfg.MinSpacing == 0 {
		cfg.MinSpacing = 5 * time.Second
	}
	if cfg.Workers < 1 || cfg.Workers > 4 || cfg.PollInterval < 0 || cfg.MinSpacing < 0 {
		return nil, errors.New("invalid scheduler configuration")
	}
	if load == nil || tick == nil {
		return nil, errors.New("load and tick callbacks required")
	}
	if cfg.Clock == nil {
		cfg.Clock = wallClock{}
	}
	return &Dispatcher{cfg: cfg, load: load, tick: tick, observe: observe}, nil
}

func (d *Dispatcher) emit(e Event) {
	if d.observe != nil {
		d.observe(e)
	}
}

func outcome(err error) Outcome {
	switch {
	case err == nil:
		return Executed
	case errors.Is(err, context.Canceled), errors.Is(err, context.DeadlineExceeded):
		return Canceled
	case errors.Is(err, ErrBusy):
		return Busy
	case errors.Is(err, ErrNotDue):
		return NotDue
	default:
		return Failed
	}
}

// Run blocks until cancellation and drains all accepted work before returning
// ctx.Err(). Cancellation stops admission, cancels callbacks, skips queued work,
// and waits for running callbacks. Callbacks ignoring context can block drain.
// Exactly Workers goroutines are created; accepted jobs (queued + running) never
// exceed Workers. In-flight exclusion is local to this Dispatcher, not global.
//
// Each round visits a fixture at most once, ordered by deadline then ID among
// eligible fixtures. Reloads refresh pending snapshots without reintroducing
// already visited fixtures until that round empties. Completion immediately
// frees capacity: there is no post-round cadence sleep. Catch-up is capped at
// one tick per fixture per MinSpacing after completion, including failed/busy
// attempts. No persisted deadline is advanced or gameplay step skipped here.
// Cooldowns are in-memory only; restart safety belongs to callback/parent audit.
func (d *Dispatcher) Run(ctx context.Context) error {
	if !d.running.CompareAndSwap(false, true) {
		return ErrRunning
	}
	defer d.running.Store(false)
	jobs := make(chan Fixture, d.cfg.Workers)
	results := make(chan Event, d.cfg.Workers)
	var wg sync.WaitGroup
	for i := 0; i < d.cfg.Workers; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for f := range jobs {
				err := ctx.Err()
				if err == nil {
					err = d.tick(ctx, f)
				}
				results <- Event{f, outcome(err), err, d.cfg.Clock.Now()}
			}
		}()
	}
	pending := make(map[int]Fixture)
	visited := make(map[int]bool)
	inflight := make(map[int]bool)
	eligibleAt := make(map[int]time.Time)
	nextPoll := d.cfg.Clock.Now()
	reload := true
	defer func() {
		close(jobs)
		wg.Wait() // Results capacity covers every outstanding job.
		for len(inflight) > 0 {
			e := <-results
			delete(inflight, e.Fixture.ID)
			d.emit(e)
		}
	}()
	for {
		if err := ctx.Err(); err != nil {
			return err
		}
		now := d.cfg.Clock.Now()
		if reload || !now.Before(nextPoll) {
			fixtures, err := d.load(ctx, now)
			fresh := make(map[int]Fixture, len(fixtures))
			if err == nil {
				for _, f := range fixtures {
					if f.ID <= 0 || f.Deadline.IsZero() {
						err = fmt.Errorf("invalid fixture deadline snapshot")
						break
					}
					if _, exists := fresh[f.ID]; exists {
						err = fmt.Errorf("duplicate fixture ID %d", f.ID)
						break
					}
					fresh[f.ID] = f
				}
			}
			now = d.cfg.Clock.Now()
			nextPoll = now.Add(d.cfg.PollInterval)
			reload = false
			if err != nil {
				clear(pending)
				d.emit(Event{Outcome: LoadFailed, Err: err, FinishedAt: now})
			} else {
				for id := range pending {
					if f, ok := fresh[id]; !ok || f.Deadline.After(now) {
						delete(pending, id)
					}
				}
				if len(pending) == 0 {
					clear(visited)
				}
				for id, f := range fresh {
					if !visited[id] && !inflight[id] && !f.Deadline.After(now) {
						pending[id] = f
					}
				}
				for id, at := range eligibleAt {
					if _, ok := fresh[id]; !ok && !inflight[id] && !now.Before(at) {
						delete(eligibleAt, id)
					}
				}
			}
		}
		if err := ctx.Err(); err != nil {
			return err
		}
		ready := make([]Fixture, 0, len(pending))
		for id, f := range pending {
			if !inflight[id] && !now.Before(eligibleAt[id]) {
				ready = append(ready, f)
			}
		}
		sort.Slice(ready, func(i, j int) bool {
			if ready[i].Deadline.Equal(ready[j].Deadline) {
				return ready[i].ID < ready[j].ID
			}
			return ready[i].Deadline.Before(ready[j].Deadline)
		})
		for _, f := range ready {
			if len(inflight) == d.cfg.Workers || ctx.Err() != nil {
				break
			}
			inflight[f.ID] = true
			visited[f.ID] = true
			delete(pending, f.ID)
			jobs <- f // Capacity and outstanding-job bound guarantee no blocking.
		}
		wake := nextPoll
		if len(inflight) < d.cfg.Workers {
			for id := range pending {
				if at := eligibleAt[id]; at.After(now) && at.Before(wake) {
					wake = at
				}
			}
		}
		timer := d.cfg.Clock.NewTimer(wake.Sub(d.cfg.Clock.Now()))
		select {
		case <-ctx.Done():
			timer.Stop()
			return ctx.Err()
		case e := <-results:
			timer.Stop()
			delete(inflight, e.Fixture.ID)
			eligibleAt[e.Fixture.ID] = e.FinishedAt.Add(d.cfg.MinSpacing)
			d.emit(e)
			if len(pending) == 0 {
				reload = true
			}
		case <-timer.C():
		}
	}
}
