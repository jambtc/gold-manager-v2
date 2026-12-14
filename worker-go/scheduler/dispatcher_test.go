package scheduler

import (
	"context"
	"errors"
	"fmt"
	"sort"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

type fakeClock struct {
	mu     sync.Mutex
	now    time.Time
	timers map[*fakeTimer]time.Time
	armed  chan struct{}
}
type fakeTimer struct {
	clock *fakeClock
	ch    chan time.Time
}

func newClock() *fakeClock {
	return &fakeClock{now: time.Unix(10000, 0), timers: make(map[*fakeTimer]time.Time), armed: make(chan struct{}, 1)}
}
func (c *fakeClock) Now() time.Time { c.mu.Lock(); defer c.mu.Unlock(); return c.now }
func (c *fakeClock) NewTimer(d time.Duration) Timer {
	c.mu.Lock()
	defer c.mu.Unlock()
	t := &fakeTimer{c, make(chan time.Time, 1)}
	if d <= 0 {
		t.ch <- c.now
	} else {
		c.timers[t] = c.now.Add(d)
	}
	select {
	case c.armed <- struct{}{}:
	default:
	}
	return t
}

// Wait for the scheduler to finish processing the preceding event before
// advancing time again. Callback entry alone is not a quiescence barrier.
func (c *fakeClock) waitIdle(t *testing.T) {
	t.Helper()
	for {
		c.mu.Lock()
		idle := len(c.timers) > 0
		c.mu.Unlock()
		if idle {
			return
		}
		receive(t, c.armed)
	}
}
func (t *fakeTimer) C() <-chan time.Time { return t.ch }
func (t *fakeTimer) Stop() bool {
	t.clock.mu.Lock()
	defer t.clock.mu.Unlock()
	_, ok := t.clock.timers[t]
	delete(t.clock.timers, t)
	return ok
}
func (c *fakeClock) advance(d time.Duration) {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.now = c.now.Add(d)
	for t, at := range c.timers {
		if !at.After(c.now) {
			delete(c.timers, t)
			t.ch <- c.now
		}
	}
}
func receive[T any](t *testing.T, ch <-chan T) T {
	t.Helper()
	select {
	case v := <-ch:
		return v
	case <-time.After(5 * time.Second):
		t.Fatal("timed out waiting for scheduler")
		var zero T
		return zero
	}
}
func start(t *testing.T, d *Dispatcher) (context.CancelFunc, <-chan error) {
	t.Helper()
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- d.Run(ctx) }()
	t.Cleanup(cancel)
	return cancel, done
}
func stop(t *testing.T, cancel context.CancelFunc, done <-chan error) {
	t.Helper()
	cancel()
	if err := receive(t, done); !errors.Is(err, context.Canceled) {
		t.Fatalf("Run: %v", err)
	}
}
func mustNew(t *testing.T, cfg Config, load LoadDue, tick Tick, observe Observe) *Dispatcher {
	t.Helper()
	d, err := New(cfg, load, tick, observe)
	if err != nil {
		t.Fatal(err)
	}
	return d
}

func TestLoadMatrix(t *testing.T) {
	for _, n := range []int{8, 64, 128, 256} {
		for workers := 1; workers <= 4; workers++ {
			t.Run(fmt.Sprintf("fixtures=%d/workers=%d", n, workers), func(t *testing.T) {
				clock := newClock()
				fixtures := make([]Fixture, n)
				for i := range fixtures {
					fixtures[i] = Fixture{n - i, clock.Now().Add(-time.Duration(i%3) * time.Second)}
				}
				want := append([]Fixture(nil), fixtures...)
				sort.Slice(want, func(i, j int) bool {
					if want[i].Deadline.Equal(want[j].Deadline) {
						return want[i].ID < want[j].ID
					}
					return want[i].Deadline.Before(want[j].Deadline)
				})
				events := make(chan Event, n*2)
				var active atomic.Int32
				var mu sync.Mutex
				seen := make(map[int]bool)
				tick := func(_ context.Context, f Fixture) error {
					if got := active.Add(1); got > int32(workers) {
						t.Errorf("active %d > workers %d", got, workers)
					}
					mu.Lock()
					if seen[f.ID] {
						t.Errorf("fixture %d repeated within round", f.ID)
					}
					seen[f.ID] = true
					mu.Unlock()
					active.Add(-1)
					return nil
				}
				d := mustNew(t, Config{Clock: clock, Workers: workers}, func(context.Context, time.Time) ([]Fixture, error) { return fixtures, nil }, tick, func(e Event) { events <- e })
				cancel, done := start(t, d)
				for round := 0; round < 2; round++ {
					if round > 0 {
						clock.waitIdle(t)
						mu.Lock()
						clear(seen)
						mu.Unlock()
						clock.advance(5 * time.Second)
					}
					for i := 0; i < n; i++ {
						e := receive(t, events)
						if e.Outcome != Executed {
							t.Fatalf("outcome %s", e.Outcome)
						}
						if workers == 1 && e.Fixture != want[i] {
							t.Fatalf("position %d: got %+v want %+v", i, e.Fixture, want[i])
						}
					}
				}
				// Entire due round drains at the same fake instant, without cadence sleep.
				if clock.Now() != time.Unix(10005, 0) {
					t.Fatal("unexpected clock advance")
				}
				stop(t, cancel, done)
			})
		}
	}
}

func TestRefreshPending(t *testing.T) {
	clock := newClock()
	base := clock.Now()
	var mu sync.Mutex
	fixtures := []Fixture{{1, base.Add(-time.Second)}, {2, base}, {3, base}}
	started := make(chan Fixture, 8)
	release := make(chan struct{})
	defer close(release)
	events := make(chan Event, 8)
	d := mustNew(t, Config{Clock: clock}, func(context.Context, time.Time) ([]Fixture, error) {
		mu.Lock()
		defer mu.Unlock()
		return append([]Fixture(nil), fixtures...), nil
	}, func(ctx context.Context, f Fixture) error {
		started <- f
		if f.ID == 1 {
			select {
			case <-release:
			case <-ctx.Done():
				return ctx.Err()
			}
		}
		return nil
	}, func(e Event) { events <- e })
	cancel, done := start(t, d)
	if f := receive(t, started); f.ID != 1 {
		t.Fatal(f)
	}
	// While saturated: remove 2, move 3 into the future, admit 4 and 5.
	mu.Lock()
	fixtures = []Fixture{{1, base}, {3, base.Add(time.Hour)}, {5, base}, {4, base}}
	mu.Unlock()
	clock.waitIdle(t)
	clock.advance(time.Second)
	clock.waitIdle(t)
	release <- struct{}{}
	receive(t, events)
	for _, id := range []int{4, 5} {
		if f := receive(t, started); f.ID != id {
			t.Fatalf("got %d want %d", f.ID, id)
		}
		receive(t, events)
	}
	stop(t, cancel, done)
}

func TestNoSleepAfterRound(t *testing.T) {
	clock := newClock()
	events := make(chan Event, 2)
	var loads atomic.Int32
	d := mustNew(t, Config{Clock: clock, PollInterval: time.Hour}, func(_ context.Context, now time.Time) ([]Fixture, error) {
		id := int(loads.Add(1))
		if id > 2 {
			return nil, nil
		}
		return []Fixture{{id, now}}, nil
	}, func(context.Context, Fixture) error { return nil }, func(e Event) { events <- e })
	cancel, done := start(t, d)
	for _, id := range []int{1, 2} {
		if e := receive(t, events); e.Fixture.ID != id {
			t.Fatal(e)
		}
	}
	if clock.Now() != time.Unix(10000, 0) {
		t.Fatal("clock advanced")
	}
	stop(t, cancel, done)
}

func TestFairRoundUnderOverload(t *testing.T) {
	clock := newClock()
	base := clock.Now()
	fixtures := []Fixture{{3, base}, {1, base.Add(-time.Hour)}, {2, base}}
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	var order []int
	d := mustNew(t, Config{Clock: clock}, func(context.Context, time.Time) ([]Fixture, error) { return fixtures, nil }, func(context.Context, Fixture) error {
		// Each tick takes longer than spacing. An oldest-deadline-only queue
		// would repeatedly choose fixture 1 and starve the other fixtures.
		clock.advance(6 * time.Second)
		return nil
	}, func(e Event) {
		order = append(order, e.Fixture.ID)
		if len(order) == 6 {
			cancel()
		}
	})
	if err := d.Run(ctx); !errors.Is(err, context.Canceled) {
		t.Fatal(err)
	}
	if fmt.Sprint(order) != "[1 2 3 1 2 3]" {
		t.Fatalf("unfair rounds: %v", order)
	}
}

func TestCancellationDuringLoad(t *testing.T) {
	entered := make(chan struct{})
	events := make(chan Event, 1)
	d := mustNew(t, Config{}, func(ctx context.Context, _ time.Time) ([]Fixture, error) {
		close(entered)
		<-ctx.Done()
		return nil, ctx.Err()
	}, func(context.Context, Fixture) error { t.Error("tick after canceled load"); return nil }, func(e Event) { events <- e })
	cancel, done := start(t, d)
	receive(t, entered)
	stop(t, cancel, done)
	if e := receive(t, events); e.Outcome != LoadFailed || !errors.Is(e.Err, context.Canceled) {
		t.Fatal(e)
	}
}

func TestOneInFlightWithSpareWorkers(t *testing.T) {
	clock := newClock()
	started := make(chan struct{}, 8)
	d := mustNew(t, Config{Clock: clock, Workers: 4}, func(_ context.Context, now time.Time) ([]Fixture, error) { return []Fixture{{1, now}}, nil }, func(ctx context.Context, _ Fixture) error {
		started <- struct{}{}
		<-ctx.Done()
		return ctx.Err()
	}, nil)
	cancel, done := start(t, d)
	receive(t, started)
	for i := 0; i < 3; i++ {
		clock.waitIdle(t)
		clock.advance(10 * time.Second)
		clock.waitIdle(t)
	}
	select {
	case <-started:
		t.Fatal("same fixture dispatched to a spare worker")
	default:
	}
	stop(t, cancel, done)
}

func TestCatchUpSpacingAndOutcomes(t *testing.T) {
	clock := newClock()
	deadline := clock.Now().Add(-time.Hour)
	events := make(chan Event, 10)
	wrapped := fmt.Errorf("lock: %w", ErrBusy)
	errs := []error{nil, wrapped, fmt.Errorf("future: %w", ErrNotDue), errors.New("tick failure"), nil}
	wants := []Outcome{Executed, Busy, NotDue, Failed, Executed}
	var calls atomic.Int32
	d := mustNew(t, Config{Clock: clock, PollInterval: time.Second}, func(context.Context, time.Time) ([]Fixture, error) { return []Fixture{{1, deadline}}, nil }, func(context.Context, Fixture) error {
		i := int(calls.Add(1)) - 1
		if i >= len(errs) {
			t.Error("unbounded catch-up")
			return nil
		}
		return errs[i]
	}, func(e Event) { events <- e })
	cancel, done := start(t, d)
	for i, want := range wants {
		if i > 0 {
			clock.waitIdle(t)
			clock.advance(4 * time.Second)
			clock.waitIdle(t)
			if got := calls.Load(); got != int32(i) {
				t.Fatalf("tick before minimum spacing: %d", got)
			}
			clock.advance(time.Second)
		}
		e := receive(t, events)
		if e.Outcome != want || e.Fixture.Deadline != deadline || e.Err != errs[i] {
			t.Fatalf("event %+v want %s, %v", e, want, errs[i])
		}
		if e.FinishedAt != time.Unix(10000+int64(i)*5, 0) {
			t.Fatalf("spacing violated: %+v", e)
		}
	}
	stop(t, cancel, done)
}

func TestSaturationCancellationAndDrain(t *testing.T) {
	for workers := 1; workers <= 4; workers++ {
		t.Run(fmt.Sprint(workers), func(t *testing.T) {
			clock := newClock()
			fixtures := make([]Fixture, 256)
			for i := range fixtures {
				fixtures[i] = Fixture{i + 1, clock.Now()}
			}
			started := make(chan int, 256)
			canceled := make(chan int, 4)
			release := make(chan struct{})
			defer close(release)
			loads := make(chan struct{}, 16)
			events := make(chan Event, 256)
			d := mustNew(t, Config{Workers: workers, Clock: clock}, func(context.Context, time.Time) ([]Fixture, error) { loads <- struct{}{}; return fixtures, nil }, func(ctx context.Context, f Fixture) error {
				started <- f.ID
				<-ctx.Done()
				canceled <- f.ID
				<-release
				return ctx.Err()
			}, func(e Event) { events <- e })
			cancel, done := start(t, d)
			receive(t, loads)
			ids := make(map[int]bool)
			for i := 0; i < workers; i++ {
				id := receive(t, started)
				if ids[id] {
					t.Fatal("duplicate in flight")
				}
				ids[id] = true
			}
			for i := 0; i < 3; i++ {
				clock.waitIdle(t)
				clock.advance(time.Second)
				receive(t, loads)
			}
			select {
			case id := <-started:
				t.Fatalf("saturated pool started extra fixture %d", id)
			default:
			}
			if err := d.Run(context.Background()); !errors.Is(err, ErrRunning) {
				t.Fatalf("concurrent Run: %v", err)
			}
			cancel()
			for i := 0; i < workers; i++ {
				receive(t, canceled)
			}
			select {
			case err := <-done:
				t.Fatalf("returned before callbacks drained: %v", err)
			default:
			}
			for i := 0; i < workers; i++ {
				release <- struct{}{}
			}
			if err := receive(t, done); !errors.Is(err, context.Canceled) {
				t.Fatal(err)
			}
			for i := 0; i < workers; i++ {
				if e := receive(t, events); e.Outcome != Canceled {
					t.Fatalf("event %+v", e)
				}
			}
			select {
			case id := <-started:
				t.Fatalf("started after cancellation: %d", id)
			default:
			}
		})
	}
}

func TestFutureIdleAndLoadError(t *testing.T) {
	clock := newClock()
	loads := make(chan time.Time, 8)
	events := make(chan Event, 8)
	failure := errors.New("load failure")
	var count atomic.Int32
	var ticks atomic.Int32
	d := mustNew(t, Config{Clock: clock, PollInterval: time.Second}, func(_ context.Context, now time.Time) ([]Fixture, error) {
		loads <- now
		if count.Add(1) == 1 {
			return []Fixture{{1, now}}, failure
		}
		return []Fixture{{1, time.Unix(10003, 0)}}, nil
	}, func(context.Context, Fixture) error { ticks.Add(1); return nil }, func(e Event) { events <- e })
	cancel, done := start(t, d)
	receive(t, loads)
	if e := receive(t, events); e.Outcome != LoadFailed || e.Err != failure {
		t.Fatalf("event %+v", e)
	}
	for i := 0; i < 2; i++ {
		clock.waitIdle(t)
		clock.advance(time.Second)
		receive(t, loads)
	}
	if ticks.Load() != 0 {
		t.Fatal("future fixture executed")
	}
	select {
	case <-loads:
		t.Fatal("busy polling without clock advance")
	default:
	}
	clock.waitIdle(t)
	clock.advance(time.Second)
	if e := receive(t, events); e.Outcome != Executed {
		t.Fatalf("event %+v", e)
	}
	stop(t, cancel, done)
}

func TestValidation(t *testing.T) {
	load := func(context.Context, time.Time) ([]Fixture, error) { return nil, nil }
	tick := func(context.Context, Fixture) error { return nil }
	for _, cfg := range []Config{{Workers: -1}, {Workers: 5}, {PollInterval: -1}, {MinSpacing: -1}} {
		if _, err := New(cfg, load, tick, nil); err == nil {
			t.Fatalf("accepted %+v", cfg)
		}
	}
	if _, err := New(Config{}, nil, tick, nil); err == nil {
		t.Fatal("accepted nil loader")
	}
	if _, err := New(Config{}, load, nil, nil); err == nil {
		t.Fatal("accepted nil tick")
	}
	d := mustNew(t, Config{}, load, tick, nil)
	if d.cfg.Workers != 1 || d.cfg.MinSpacing != 5*time.Second || d.cfg.PollInterval != 250*time.Millisecond {
		t.Fatalf("defaults %+v", d.cfg)
	}
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	if err := d.Run(ctx); !errors.Is(err, context.Canceled) {
		t.Fatal(err)
	}
	// Sequential reuse permitted, never concurrent use.
	if err := d.Run(ctx); !errors.Is(err, context.Canceled) {
		t.Fatal(err)
	}
	for name, fixtures := range map[string][]Fixture{
		"id": {{0, time.Now()}}, "deadline": {{1, time.Time{}}}, "duplicate": {{1, time.Now()}, {1, time.Now()}},
	} {
		t.Run(name, func(t *testing.T) {
			clock := newClock()
			events := make(chan Event, 2)
			d := mustNew(t, Config{Clock: clock}, func(context.Context, time.Time) ([]Fixture, error) { return fixtures, nil }, func(context.Context, Fixture) error { t.Error("invalid snapshot dispatched"); return nil }, func(e Event) { events <- e })
			cancel, done := start(t, d)
			if e := receive(t, events); e.Outcome != LoadFailed {
				t.Fatalf("event %+v", e)
			}
			stop(t, cancel, done)
		})
	}
}
