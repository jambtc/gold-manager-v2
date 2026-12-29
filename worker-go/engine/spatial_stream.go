package engine

import (
	"encoding/json"
	"time"
)

// SIP-0306 Phase 2 -- per-fixture animation driver, run independently of the logical tick
// dispatcher (worker-go/match_scheduler.go wires this on its own interval, default 4 Hz). It
// advances the Phase 1 spatial layer (spatial.go) toward whatever target the most recent logical
// tick set and broadcasts a lightweight "positions" snapshot over the SAME per-fixture SSE hub
// already used for the "state"/"event" messages (worker-go/stream/hub.go) -- no new transport, no
// new endpoint, no frontend change required to ship this: web/bundles/fixture/live.js already
// ignores any payload.type it does not recognize (normalizeStreamEvent returns null for anything
// but "event"), so this is safe to run in production ahead of Phase 3 (client interpolation),
// which is what will actually read "positions" messages.
//
// Scoped to spectated fixtures only (e.Hub.Keys(), the same "only users actually connected"
// pattern SIP-0291 already uses for notifications) per SIP-0306's own stated risk: computing this
// for every live fixture regardless of audience would waste CPU on matches nobody is watching.

// updateSpatialTarget records fixtureID's latest SIP-0259 frame as the Phase 1 spatial layer's
// new chase target, creating that fixture's SpatialState on first use. Called once per logical
// tick (match.go), never from the animation driver itself.
// A frame carrying a tactic ball route (positions_tactic_staging.go) has the ball played through
// it first; a brand-new state starts AT the frame, so it has no route to play.
func (e *MatchEngine) updateSpatialTarget(fixtureID int, frame MatchFrame) {
	if existing, ok := e.spatial.Load(fixtureID); ok {
		state := existing.(*SpatialState)
		state.SetTarget(frame)
		state.SetBallPath(frame.ballPath)
		return
	}
	e.spatial.Store(fixtureID, NewSpatialState(frame))
}

// resetSpatial (#125) cuts fixtureID's spatial layer straight to frame, with nothing left to
// chase: a restart from the centre spot is a cut, not a run. Without it the animation driver kept
// streaming the players' walk toward the goal frame for the whole next tick, right after the
// client had already jumped to the kick-off (MatchFrame.CentreRestart on the "state" message).
func (e *MatchEngine) resetSpatial(fixtureID int, frame MatchFrame) {
	e.spatial.Store(fixtureID, NewSpatialState(frame))
}

// updateSpatialTargetSequence is updateSpatialTarget's staged-hand-off sibling (SIP-0306 Phase 4
// bugfix, 2026-12-20): frames[0] becomes the immediate chase target, the rest are queued to be
// chased afterward, in order, once the animation loop's own Step calls settle on each one -- used
// for a goal's assist-then-shooter pass, so the ball visibly passes through the assister before
// reaching the shooter, instead of jumping straight there. Same "creates on first use" behaviour
// as updateSpatialTarget.
func (e *MatchEngine) updateSpatialTargetSequence(fixtureID int, frames []MatchFrame, holdSeconds float64) {
	if existing, ok := e.spatial.Load(fixtureID); ok {
		state := existing.(*SpatialState)
		state.SetTargetSequence(frames, holdSeconds)
		if len(frames) > 0 {
			// The route leads into the FIRST staged frame (e.g. the assister); the later frames are
			// the hand-off itself and replay no route of their own.
			state.SetBallPath(frames[0].ballPath)
		}
		return
	}
	if len(frames) == 0 {
		return
	}
	state := NewSpatialState(frames[0])
	state.SetTargetSequence(frames, holdSeconds)
	e.spatial.Store(fixtureID, state)
}

// InitialSnapshot (SIP-0306 section 4, "Riconnessione e coerenza"): the message a brand-new
// subscriber should receive immediately on connect, wired as stream.Hub's onSubscribe hook
// (main.go) -- so a page opened mid-match, or a reconnect, is not left on a stale/default pitch
// for up to one logical tick (today 5s) waiting for the next broadcast. false when there is
// nothing to send yet (no logical tick has reached this fixture since the worker last started,
// or the fixture isn't live at all) -- the regular tick/animation broadcasts take over from
// there exactly as before. Only the spatial "positions" layer is covered here: the rest of a
// freshly opened page (score, minute, cronaca so far) is already rendered server-side before the
// stream even connects.
func (e *MatchEngine) InitialSnapshot(fixtureID int) (string, bool) {
	v, ok := e.spatial.Load(fixtureID)
	if !ok {
		return "", false
	}
	raw, err := json.Marshal(streamPayload{
		"type":      "positions",
		"positions": v.(*SpatialState).Frame(),
	})
	if err != nil {
		return "", false
	}
	return string(raw), true
}

// AnimateSpectatedFixtures advances one animation step (dt) for every fixture that currently has
// at least one connected spectator AND has already received a logical tick (updateSpatialTarget)
// to chase. Fixtures with spectators but no target yet (e.g. a viewer connected before kickoff)
// are silently skipped, not errors: there's nothing to animate until the first tick arrives.
// Already-settled fixtures (SpatialState.Settled) are skipped too, so a match sitting on a dead
// ball between ticks does not keep pushing identical snapshots.
func (e *MatchEngine) AnimateSpectatedFixtures(dt time.Duration) {
	// nil-safe: runMatchScheduler's own tests call it as a background lane before any fixture
	// has made the global matchEngine real, and production never calls this with e == nil.
	if e == nil || e.Hub == nil || dt <= 0 {
		return
	}
	seconds := dt.Seconds()
	for _, fixtureID := range e.Hub.Keys() {
		v, ok := e.spatial.Load(fixtureID)
		if !ok {
			continue
		}
		state := v.(*SpatialState)
		if state.Settled() {
			continue
		}
		state.Step(seconds)
		e.broadcast(fixtureID, streamPayload{
			"type":      "positions",
			"positions": state.Frame(),
		})
	}
}
