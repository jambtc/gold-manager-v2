package engine

import (
	"math"
	"testing"
)

func approxEqual(a, b, eps float64) bool { return math.Abs(a-b) <= eps }

func TestMoverStepBoundedByMaxSpeedWhenFarFromTarget(t *testing.T) {
	m := mover{X: 0, Y: 0, TargetX: 1, TargetY: 0} // far beyond arrivalRadius
	m.step(0.25, OutfieldMaxSpeed)
	want := OutfieldMaxSpeed * 0.25
	if !approxEqual(m.X, want, 1e-9) {
		t.Fatalf("X = %v, want %v (maxSpeed*dt, no easing this far out)", m.X, want)
	}
	if m.Y != 0 {
		t.Fatalf("Y moved off-axis: %v", m.Y)
	}
}

func TestMoverStepNeverOvershootsEvenWithHugeDt(t *testing.T) {
	m := mover{X: 0, Y: 0, TargetX: 0.02, TargetY: 0}
	m.step(100, OutfieldMaxSpeed) // absurdly large dt must still land exactly on target
	if m.X != 0.02 || m.Y != 0 {
		t.Fatalf("overshot target: got (%v,%v)", m.X, m.Y)
	}
}

func TestMoverStepEasesInsideArrivalRadius(t *testing.T) {
	dist := arrivalRadius / 2
	m := mover{X: 0, Y: 0, TargetX: dist, TargetY: 0}
	dt := 0.01 // small enough that full speed would also not overshoot, isolating the easing factor
	m.step(dt, OutfieldMaxSpeed)
	easedSpeed := OutfieldMaxSpeed * (dist / arrivalRadius)
	want := easedSpeed * dt
	if !approxEqual(m.X, want, 1e-9) {
		t.Fatalf("X = %v, want %v (eased speed inside arrival radius)", m.X, want)
	}
	fullSpeedWould := OutfieldMaxSpeed * dt
	if m.X >= fullSpeedWould {
		t.Fatalf("did not ease: moved %v, full-speed step would have been %v", m.X, fullSpeedWould)
	}
}

func TestMoverStepNoopOnNonPositiveDt(t *testing.T) {
	m := mover{X: 0.1, Y: 0.2, TargetX: 0.9, TargetY: 0.9}
	m.step(0, OutfieldMaxSpeed)
	m.step(-1, OutfieldMaxSpeed)
	if m.X != 0.1 || m.Y != 0.2 {
		t.Fatalf("non-positive dt moved the mover: (%v,%v)", m.X, m.Y)
	}
}

func TestMoverStepZeroMaxSpeedFreezesRatherThanTeleports(t *testing.T) {
	m := mover{X: 0.1, Y: 0.2, TargetX: 0.9, TargetY: 0.9}
	m.step(1, 0)
	if m.X != 0.1 || m.Y != 0.2 {
		t.Fatalf("zero maxSpeed must freeze, not move: (%v,%v)", m.X, m.Y)
	}
}

func sampleFrame(minute int, homeX, homeY, awayX, awayY, ballX, ballY float64) MatchFrame {
	return MatchFrame{
		Version: PositionFrameVersion,
		Minute:  minute,
		BallX:   ballX,
		BallY:   ballY,
		Players: []PlayerPos{
			{ID: 1, Side: "home", GK: true, X: homeX, Y: homeY},
			{ID: 2, Side: "home", X: homeX + 0.1, Y: homeY},
			{ID: 1, Side: "away", GK: true, X: awayX, Y: awayY}, // same numeric ID as home GK, other side
			{ID: 3, Side: "away", X: awayX - 0.1, Y: awayY},
		},
	}
}

func TestNewSpatialStateStartsExactlyAtFrameNoMotionNeeded(t *testing.T) {
	frame := sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5)
	s := NewSpatialState(frame)
	if !s.Settled() {
		t.Fatal("a freshly built state must already be settled at its own frame")
	}
	got := s.Frame()
	if got.BallX != frame.BallX || got.BallY != frame.BallY || len(got.Players) != len(frame.Players) {
		t.Fatalf("Frame() does not echo the initializing frame: %+v", got)
	}
}

// TestSpatialStateDistanceToTargetStrictlyDecreasesEveryStep is the literal SIP-0306 bug fix:
// today's pitch-3d.js easing moves once toward a target and then idles for ~4s once it arrives,
// because nothing feeds it a new target in between. Here, after SetTarget points somewhere far
// away, every single 250ms Step must strictly reduce the remaining distance — continuous
// motion, never a plateau while still chasing. Checking the distance-to-target (not a fixed
// pixel epsilon on one axis) stays meaningful all the way into the asymptotic easing tail,
// where individual coordinate deltas legitimately shrink toward (but never hit) float noise.
func TestSpatialStateDistanceToTargetStrictlyDecreasesEveryStep(t *testing.T) {
	start := sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5)
	s := NewSpatialState(start)
	target := sampleFrame(11, 0.5, 0.5, 0.5, 0.5, 0.5, 0.5) // outfield home player must cross ~0.4
	s.SetTarget(target)

	const dt = 0.25
	remaining := func() float64 {
		p := s.Frame().Players[1] // home outfield player (index 1 in sampleFrame's order)
		return math.Hypot(target.Players[1].X-p.X, target.Players[1].Y-p.Y)
	}
	prev := remaining()
	steps := 0
	// Loop on THIS player's own remaining distance, not the whole state's Settled(): other
	// movers (e.g. the slower goalkeepers) may still be converging after this one has already
	// snapped exactly onto its target, and that correctly produces zero further movement here.
	for prev > 0 && steps < 200 {
		s.Step(dt)
		cur := remaining()
		if cur >= prev {
			t.Fatalf("distance to target did not decrease at step %d (prev=%v cur=%v) — this is the SIP-0306 stutter bug", steps, prev, cur)
		}
		prev = cur
		steps++
	}
	if steps == 0 {
		t.Fatal("never actually needed to move — test target too close, strengthen it")
	}
	if prev != 0 {
		t.Fatalf("did not fully arrive within 200 steps (50s simulated) — speed cap or easing misconfigured")
	}
}

func TestSpatialStateNeverExceedsSpeedCapPerStep(t *testing.T) {
	start := sampleFrame(10, 0, 0.5, 1, 0.5, 0, 0.5)
	s := NewSpatialState(start)
	s.SetTarget(sampleFrame(11, 1, 0.5, 0, 0.5, 1, 0.5)) // every mover must cross the whole pitch
	const dt = 0.25
	for step := 0; step < 400 && !s.Settled(); step++ {
		before := s.Frame()
		s.Step(dt)
		after := s.Frame()
		for i := range after.Players {
			speedCap := OutfieldMaxSpeed
			if after.Players[i].GK {
				speedCap = GoalkeeperMaxSpeed
			}
			moved := math.Hypot(after.Players[i].X-before.Players[i].X, after.Players[i].Y-before.Players[i].Y)
			if moved > speedCap*dt+1e-9 {
				t.Fatalf("player %d/%s moved %v in one step, cap allows %v", after.Players[i].ID, after.Players[i].Side, moved, speedCap*dt)
			}
		}
		ballMoved := math.Hypot(after.BallX-before.BallX, after.BallY-before.BallY)
		if ballMoved > BallMaxSpeed*dt+1e-9 {
			t.Fatalf("ball moved %v in one step, cap allows %v", ballMoved, BallMaxSpeed*dt)
		}
	}
}

func TestSpatialStateGoalkeeperSlowerThanOutfieldPlayer(t *testing.T) {
	start := sampleFrame(10, 0, 0.5, 1, 0.5, 0.5, 0.5)
	s := NewSpatialState(start)
	s.SetTarget(sampleFrame(11, 1, 0.5, 0, 0.5, 0.5, 0.5))
	s.Step(0.25)
	f := s.Frame()
	gkMoved := math.Abs(f.Players[0].X - start.Players[0].X)       // home GK
	outfieldMoved := math.Abs(f.Players[1].X - start.Players[1].X) // home outfield
	if gkMoved >= outfieldMoved {
		t.Fatalf("goalkeeper (%v) did not move slower than outfield player (%v)", gkMoved, outfieldMoved)
	}
}

func TestSpatialStateBallFasterThanOutfieldPlayer(t *testing.T) {
	start := sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0, 0.5)
	s := NewSpatialState(start)
	s.SetTarget(sampleFrame(11, 0.9, 0.5, 0.1, 0.5, 1, 0.5))
	s.Step(0.25)
	f := s.Frame()
	ballMoved := math.Abs(f.BallX - start.BallX)
	playerMoved := math.Abs(f.Players[1].X - start.Players[1].X)
	if ballMoved <= playerMoved {
		t.Fatalf("ball (%v) did not outrun the outfield player (%v)", ballMoved, playerMoved)
	}
}

func TestSpatialStateSetTargetAloneDoesNotMoveAnyone(t *testing.T) {
	start := sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5)
	s := NewSpatialState(start)
	s.SetTarget(sampleFrame(11, 0.9, 0.5, 0.1, 0.5, 0.9, 0.5))
	f := s.Frame()
	if f.Players[1].X != start.Players[1].X || f.BallX != start.BallX {
		t.Fatal("SetTarget must not move anything by itself — only Step may")
	}
	if s.Settled() {
		t.Fatal("state must report unsettled once a target differs from the current position")
	}
}

func TestSpatialStateDropsPlayerWhoLeftThePitch(t *testing.T) {
	s := NewSpatialState(sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5))
	gone := MatchFrame{
		Minute: 11, BallX: 0.5, BallY: 0.5,
		Players: []PlayerPos{
			{ID: 1, Side: "home", GK: true, X: 0.1, Y: 0.5},
			// player ID 2/home (red card) and ID 3/away removed; ID1/away kept.
			{ID: 1, Side: "away", GK: true, X: 0.9, Y: 0.5},
		},
	}
	s.SetTarget(gone)
	f := s.Frame()
	if len(f.Players) != 2 {
		t.Fatalf("expected the two departed players dropped, got %d players: %+v", len(f.Players), f.Players)
	}
}

func TestSpatialStateAddsSubstituteAtItsTargetWithoutCrashing(t *testing.T) {
	s := NewSpatialState(sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5))
	withSub := sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5)
	withSub.Players = append(withSub.Players, PlayerPos{ID: 99, Side: "home", X: 0.3, Y: 0.6})
	s.SetTarget(withSub)
	f := s.Frame()
	var found *PlayerPos
	for i := range f.Players {
		if f.Players[i].ID == 99 && f.Players[i].Side == "home" {
			found = &f.Players[i]
		}
	}
	if found == nil {
		t.Fatal("substitute never appeared")
	}
	if found.X != 0.3 || found.Y != 0.6 {
		t.Fatalf("substitute should start at its own target (0.3,0.6), got (%v,%v)", found.X, found.Y)
	}
}

func TestSpatialStateKeysPlayersByIDAndSideNotIDAlone(t *testing.T) {
	// Both sides use player ID 1 for their goalkeeper in sampleFrame; they must track
	// independently, not collide into a single mover.
	s := NewSpatialState(sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5))
	s.SetTarget(sampleFrame(11, 0.2, 0.6, 0.8, 0.4, 0.5, 0.5))
	for steps := 0; steps < 500 && !s.Settled(); steps++ {
		s.Step(0.25) // goalkeepers are the slowest movers; give the easing tail enough room.
	}
	if !s.Settled() {
		t.Fatal("did not settle within 500 steps (125s simulated)")
	}
	f := s.Frame()
	var homeGK, awayGK *PlayerPos
	for i := range f.Players {
		if f.Players[i].ID == 1 && f.Players[i].Side == "home" {
			homeGK = &f.Players[i]
		}
		if f.Players[i].ID == 1 && f.Players[i].Side == "away" {
			awayGK = &f.Players[i]
		}
	}
	if homeGK == nil || awayGK == nil {
		t.Fatal("lost one of the two same-ID goalkeepers")
	}
	if !approxEqual(homeGK.X, 0.2, 1e-6) || !approxEqual(homeGK.Y, 0.6, 1e-6) {
		t.Fatalf("home GK did not reach its own target: (%v,%v)", homeGK.X, homeGK.Y)
	}
	if !approxEqual(awayGK.X, 0.8, 1e-6) || !approxEqual(awayGK.Y, 0.4, 1e-6) {
		t.Fatalf("away GK did not reach its own (different) target: (%v,%v)", awayGK.X, awayGK.Y)
	}
}

// ── SIP-0306 Phase 4 bugfix (2026-12-20): staged waypoint sequence (goal assist → shooter) ──

func TestSetTargetSequenceChasesWaypointsInOrder(t *testing.T) {
	start := sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.2, 0.5) // ball starts at 0.2
	s := NewSpatialState(start)
	waypointA := sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5) // ball to assister
	waypointB := sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.9, 0.5) // ball on to the shooter
	s.SetTargetSequence([]MatchFrame{waypointA, waypointB}, 0)

	// Ball must pass through waypointA (within queueReach, #125) before ever reaching waypointB's depth.
	sawWaypointA := false
	for step := 0; step < 400; step++ {
		s.Step(0.25)
		f := s.Frame()
		if approxEqual(f.BallX, 0.5, queueReach) {
			sawWaypointA = true
		}
		if approxEqual(f.BallX, 0.9, 1e-6) {
			if !sawWaypointA {
				t.Fatal("ball reached the shooter's waypoint without ever settling on the assister's first")
			}
			return
		}
	}
	t.Fatal("never reached the final queued waypoint within 400 steps")
}

func TestSetTargetSequenceHoldDelaysAdvanceUntilElapsed(t *testing.T) {
	start := sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.49, 0.5) // already basically at waypointA
	s := NewSpatialState(start)
	waypointA := sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5)
	waypointB := sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.9, 0.5)
	s.SetTargetSequence([]MatchFrame{waypointA, waypointB}, 1.0) // hold 1s once settled

	s.Step(0.25) // settles on waypointA almost immediately, but the hold has not elapsed
	if approxEqual(s.Frame().BallX, 0.9, 1e-6) {
		t.Fatal("advanced to the next waypoint before the hold elapsed")
	}
	for i := 0; i < 3; i++ {
		s.Step(0.25) // 0.25*3 = 0.75s more, still under the 1s hold
	}
	if approxEqual(s.Frame().BallX, 0.9, 1e-6) {
		t.Fatal("advanced to the next waypoint before the hold fully elapsed")
	}
	s.Step(0.5) // crosses the 1s hold threshold
	for step := 0; step < 200 && !approxEqual(s.Frame().BallX, 0.9, 1e-6); step++ {
		s.Step(0.25)
	}
	if !approxEqual(s.Frame().BallX, 0.9, 1e-6) {
		t.Fatal("never advanced to the queued waypoint after the hold elapsed")
	}
}

// #125: the eased approach makes an exact settle take many seconds (a goalkeeper ~12s for the last
// 3cm); the hand-off must not wait for it, or the goal's shot plays after the kick-off restart.
func TestSetTargetSequenceAdvancesWithoutWaitingForAnExactSettle(t *testing.T) {
	s := NewSpatialState(sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.49, 0.5))
	waypointA := sampleFrame(11, 0.12, 0.5, 0.9, 0.5, 0.5, 0.5) // keeper 2cm off: inside arrivalRadius
	waypointB := sampleFrame(11, 0.12, 0.5, 0.9, 0.5, 0.9, 0.5)
	s.SetTargetSequence([]MatchFrame{waypointA, waypointB}, 0)
	for step := 0; step < 16; step++ { // 4 seconds
		s.Step(0.25)
	}
	if got := s.Frame().BallX; !approxEqual(got, 0.9, 0.02) {
		t.Fatalf("ball should be at the shooter within 4s, got x=%v", got)
	}
}

func TestSetTargetSequencePlayersStopHoldingItBackAfterMaxWait(t *testing.T) {
	s := NewSpatialState(sampleFrame(10, 0.1, 0.5, 0.5, 0.5, 0.5, 0.5))
	// away players must cover 0.4 (~4.7s at sprint speed); the ball is already on its waypoint
	waypointA := sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5)
	waypointB := sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.9, 0.5)
	s.SetTargetSequence([]MatchFrame{waypointA, waypointB}, 0)
	for step := 0; step < 10; step++ { // 2.5 seconds
		s.Step(0.25)
	}
	if got := s.Frame().BallX; got < 0.6 {
		t.Fatalf("after %vs the ball should be heading for the shooter, got x=%v", queuePlayersMaxWaitS, got)
	}
}

func TestSetTargetSequenceKeepsLaterFramesQueued(t *testing.T) {
	s := NewSpatialState(sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.49, 0.5))
	s.SetTargetSequence([]MatchFrame{
		sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5),
		sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.7, 0.5),
		sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.9, 0.5),
	}, 0)
	for step := 0; step < 80; step++ {
		s.Step(0.25)
	}
	if got := s.Frame().BallX; !approxEqual(got, 0.9, 0.01) {
		t.Fatalf("the third staged frame was dropped: ball stopped at x=%v", got)
	}
}

func TestSetTargetSequenceEmptyIsNoOp(t *testing.T) {
	start := sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5)
	s := NewSpatialState(start)
	s.SetTargetSequence(nil, 0)
	if !s.Settled() {
		t.Fatal("an empty sequence must be a no-op, state should remain settled")
	}
}

func TestPlainSetTargetClearsAnyPendingQueue(t *testing.T) {
	// A fresh ordinary logical tick (plain SetTarget) must supersede any waypoints left over from
	// an earlier staged sequence that never finished playing out in time.
	start := sampleFrame(10, 0.1, 0.5, 0.9, 0.5, 0.2, 0.5)
	s := NewSpatialState(start)
	s.SetTargetSequence([]MatchFrame{
		sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5),
		sampleFrame(11, 0.1, 0.5, 0.9, 0.5, 0.9, 0.5),
	}, 0)
	s.SetTarget(sampleFrame(12, 0.1, 0.5, 0.9, 0.5, 0.3, 0.5))
	for step := 0; step < 400 && !s.Settled(); step++ {
		s.Step(0.25)
	}
	if !approxEqual(s.Frame().BallX, 0.3, 1e-6) {
		t.Fatalf("must settle on the new plain target (0.3), got %v -- stale queue leaked through", s.Frame().BallX)
	}
}
