package engine

import (
	"encoding/json"
	"testing"
	"time"

	"gold-manager-worker/stream"
)

func TestUpdateSpatialTargetCreatesStateOnFirstCall(t *testing.T) {
	e := &MatchEngine{}
	frame := sampleFrame(10, 0.2, 0.3, 0.7, 0.6, 0.5, 0.5)
	e.updateSpatialTarget(42, frame)

	v, ok := e.spatial.Load(42)
	if !ok {
		t.Fatal("expected a SpatialState to be stored for fixture 42")
	}
	got := v.(*SpatialState).Frame()
	if got.BallX != frame.BallX || got.BallY != frame.BallY {
		t.Fatalf("new state should start exactly at the given frame, got ball (%v,%v) want (%v,%v)", got.BallX, got.BallY, frame.BallX, frame.BallY)
	}
}

func TestUpdateSpatialTargetReusesExistingStateOnSecondCall(t *testing.T) {
	e := &MatchEngine{}
	first := sampleFrame(10, 0.2, 0.3, 0.7, 0.6, 0.5, 0.5)
	e.updateSpatialTarget(42, first)
	v, _ := e.spatial.Load(42)
	before := v.(*SpatialState)

	second := sampleFrame(11, 0.25, 0.35, 0.75, 0.65, 0.55, 0.55)
	e.updateSpatialTarget(42, second)
	v, _ = e.spatial.Load(42)
	after := v.(*SpatialState)

	if before != after {
		t.Fatal("second call should update the existing SpatialState in place, not replace it")
	}
	if after.Settled() {
		t.Fatal("state should no longer be settled: the second frame moved the targets")
	}
}

func TestAnimateSpectatedFixturesSkipsFixtureWithNoClients(t *testing.T) {
	e := &MatchEngine{Hub: stream.NewHub()}
	e.updateSpatialTarget(42, sampleFrame(10, 0.2, 0.3, 0.7, 0.6, 0.5, 0.5))
	// No AddClient call: fixture 42 has no spectators, so Hub.Keys() must not include it.
	e.AnimateSpectatedFixtures(250 * time.Millisecond)

	v, _ := e.spatial.Load(42)
	if !v.(*SpatialState).Settled() {
		t.Fatal("state should be untouched (still exactly at its own target) when nobody is watching")
	}
}

func TestAnimateSpectatedFixturesSkipsFixtureWithNoTargetYet(t *testing.T) {
	e := &MatchEngine{Hub: stream.NewHub()}
	ch := e.Hub.AddClient(42)
	defer e.Hub.RemoveClient(42, ch)

	// No updateSpatialTarget call: a spectator connected before the first logical tick.
	e.AnimateSpectatedFixtures(250 * time.Millisecond)

	select {
	case msg := <-ch:
		t.Fatalf("expected no broadcast with no target yet, got: %s", msg)
	default:
	}
}

func TestAnimateSpectatedFixturesSkipsAlreadySettledFixture(t *testing.T) {
	e := &MatchEngine{Hub: stream.NewHub()}
	ch := e.Hub.AddClient(42)
	defer e.Hub.RemoveClient(42, ch)
	e.updateSpatialTarget(42, sampleFrame(10, 0.2, 0.3, 0.7, 0.6, 0.5, 0.5))

	// Freshly created SpatialState starts exactly at its target (NewSpatialState): already settled.
	e.AnimateSpectatedFixtures(250 * time.Millisecond)

	select {
	case msg := <-ch:
		t.Fatalf("expected no broadcast for an already-settled fixture, got: %s", msg)
	default:
	}
}

func TestAnimateSpectatedFixturesBroadcastsPositionsForMovingFixture(t *testing.T) {
	e := &MatchEngine{Hub: stream.NewHub()}
	ch := e.Hub.AddClient(42)
	defer e.Hub.RemoveClient(42, ch)
	e.updateSpatialTarget(42, sampleFrame(10, 0.2, 0.3, 0.7, 0.6, 0.5, 0.5))
	// A second, different frame gives every mover somewhere left to go.
	e.updateSpatialTarget(42, sampleFrame(10, 0.4, 0.5, 0.9, 0.8, 0.7, 0.7))

	e.AnimateSpectatedFixtures(250 * time.Millisecond)

	select {
	case msg := <-ch:
		var payload map[string]interface{}
		if err := json.Unmarshal([]byte(msg), &payload); err != nil {
			t.Fatalf("broadcast payload is not valid JSON: %v", err)
		}
		if payload["type"] != "positions" {
			t.Fatalf("want type=positions, got %v", payload["type"])
		}
		if _, ok := payload["positions"]; !ok {
			t.Fatal("want a positions field in the broadcast payload")
		}
	case <-time.After(time.Second):
		t.Fatal("expected a broadcast for a fixture with spectators, a target and room to move")
	}
}

func TestAnimateSpectatedFixturesNoopWithNilEngine(t *testing.T) {
	// runMatchScheduler's own tests run this as a background lane before the global matchEngine
	// is ever set to a real value; must not panic on a nil receiver.
	var e *MatchEngine
	e.AnimateSpectatedFixtures(250 * time.Millisecond)
}

func TestAnimateSpectatedFixturesNoopWithNilHub(t *testing.T) {
	e := &MatchEngine{}
	// Must not panic when Hub is nil (e.g. an engine built without SSE wiring in some tests).
	e.AnimateSpectatedFixtures(250 * time.Millisecond)
}

func TestAnimateSpectatedFixturesNoopWithNonPositiveDt(t *testing.T) {
	e := &MatchEngine{Hub: stream.NewHub()}
	ch := e.Hub.AddClient(42)
	defer e.Hub.RemoveClient(42, ch)
	e.updateSpatialTarget(42, sampleFrame(10, 0.2, 0.3, 0.7, 0.6, 0.5, 0.5))
	e.updateSpatialTarget(42, sampleFrame(10, 0.4, 0.5, 0.9, 0.8, 0.7, 0.7))

	e.AnimateSpectatedFixtures(0)

	select {
	case msg := <-ch:
		t.Fatalf("expected no broadcast with dt<=0, got: %s", msg)
	default:
	}
}

// SIP-0306 section 4 ("Riconnessione e coerenza"): InitialSnapshot is what a brand-new
// subscriber is sent immediately on connect (wired as stream.Hub's onSubscribe in main.go).

func TestInitialSnapshotFalseWhenFixtureHasNoSpatialStateYet(t *testing.T) {
	e := &MatchEngine{}
	if _, ok := e.InitialSnapshot(42); ok {
		t.Fatal("expected false when no logical tick has reached this fixture yet")
	}
}

func TestInitialSnapshotReturnsCurrentPositionsFrame(t *testing.T) {
	e := &MatchEngine{}
	e.updateSpatialTarget(42, sampleFrame(10, 0.2, 0.3, 0.7, 0.6, 0.5, 0.5))

	msg, ok := e.InitialSnapshot(42)
	if !ok {
		t.Fatal("expected true once the fixture has a spatial target")
	}
	var payload map[string]interface{}
	if err := json.Unmarshal([]byte(msg), &payload); err != nil {
		t.Fatalf("not valid JSON: %v (%s)", err, msg)
	}
	if payload["type"] != "positions" {
		t.Fatalf("want type=positions, got %v", payload["type"])
	}
	positions, ok := payload["positions"].(map[string]interface{})
	if !ok {
		t.Fatalf("want a positions object, got %v", payload["positions"])
	}
	if positions["ball_x"] != 0.5 || positions["ball_y"] != 0.5 {
		t.Fatalf("expected the ball at the stored frame's position, got %v", positions)
	}
}

// #125: a kick-off restart is a cut; the animated stream must start from it, not keep walking the
// players toward the previous tick's goal frame.
func TestResetSpatialCutsStraightToTheRestartFrame(t *testing.T) {
	e := &MatchEngine{}
	e.updateSpatialTarget(7, sampleFrame(40, 0.1, 0.5, 0.9, 0.5, 0.5, 0.5))
	e.updateSpatialTarget(7, sampleFrame(40, 0.1, 0.5, 0.95, 0.5, 0.97, 0.5)) // goal frame: still chasing it
	restart := sampleFrame(41, 0.05, 0.5, 0.6, 0.5, 0.5, 0.5)
	restart.CentreRestart = true
	e.resetSpatial(7, restart)
	v, ok := e.spatial.Load(7)
	if !ok {
		t.Fatal("spatial state missing after reset")
	}
	state := v.(*SpatialState)
	if !state.Settled() {
		t.Fatal("after a restart there must be nothing left to chase")
	}
	f := state.Frame()
	if f.BallX != 0.5 || f.Minute != 41 || f.Players[2].X != 0.6 {
		t.Fatalf("want the restart frame itself, got ball %v minute %v away keeper x %v", f.BallX, f.Minute, f.Players[2].X)
	}
}

func TestInitialSnapshotIndependentPerFixture(t *testing.T) {
	e := &MatchEngine{}
	e.updateSpatialTarget(42, sampleFrame(10, 0.2, 0.3, 0.7, 0.6, 0.5, 0.5))
	if _, ok := e.InitialSnapshot(99); ok {
		t.Fatal("must not leak another fixture's snapshot")
	}
}
