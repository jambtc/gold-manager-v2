package engine

import "strings"

// SIP-0306 staging extension: which end each team plays toward, and which goal a penalty
// shootout uses. Both are PURE functions of data the engine already has (fixtureID, and the
// phase already cached per fixture in MatchEngine.clocks) -- no new match_state column, no new
// persisted state, nothing shared with the PHP twin engine (components/MatchEngine.php).
//
// The frame contract does NOT change: x=0 stays the home goal line and x=1 the away goal line for
// the whole match, so every existing consumer (pitch-3d.js shot/goal flights, set-piece stages,
// the 2D ball bar, the replay fallback) keeps working on the same canonical coordinates it was
// written for. Changing ends is a VIEW concern: MatchFrame.EndsSwapped tells the renderer to look
// at the pitch from the opposite end (a 180 degree camera turn), which visually swaps which way
// each team attacks without remapping a single coordinate. Mirroring x server-side instead would
// have sent players toward one goal while the client's own shot animations still flew the ball
// to the other.

// fixtureStartsSwapped decides, deterministically and reproducibly, from which end a fixture's
// first half is viewed: even ids keep the default orientation, odd ids start from the other end.
// Uses the low bit (not %2) so a negative id can never produce -1 and silently read as "false".
func fixtureStartsSwapped(fixtureID int) bool {
	return fixtureID&1 == 1
}

// endsSwappedForPhase reports whether the frame for this phase is viewed from the end opposite to
// the fixture's starting one. Teams change ends at half time and again at the extra-time
// interval; extra time starts again from the fixture's starting orientation (a fresh "first
// half", like the new toss of real football), and its second half swaps once more. Intervals keep
// the orientation of the period that just ended; the shootout (and the final whistle) keep the
// last played period's orientation, so the goal the shootout uses (shootoutGoalSide) can land at
// either end of the screen instead of always facing the camera. Unknown/empty phase (e.g. no
// tick cached yet after a worker restart) falls back to the starting orientation.
func endsSwappedForPhase(fixtureID int, phase string) bool {
	start := fixtureStartsSwapped(fixtureID)
	switch strings.ToUpper(phase) {
	case "SECOND_HALF", "EXTRA_TIME_WAIT", "EXTRA_TIME_SECOND", "SHOOTOUT_WAIT", "SHOOTOUT", "FINISHED":
		return !start
	default: // NOT_STARTED, FIRST_HALF, HALF_TIME, EXTRA_TIME(_FIRST), EXTRA_TIME_HALF_TIME/_BREAK, ""
		return start
	}
}

// fixturePhase reads the phase the tick loop already cached for this fixture (cacheClock runs
// before any position frame is built on every tick path). In-memory only, never a DB read.
func (e *MatchEngine) fixturePhase(fixtureID int) string {
	if e == nil {
		return ""
	}
	if v, ok := e.clocks.Load(fixtureID); ok {
		if clock, ok := v.(matchClock); ok {
			return clock.Phase
		}
	}
	return ""
}

// endsSwapped is endsSwappedForPhase for the fixture's current cached phase.
func (e *MatchEngine) endsSwapped(fixtureID int) bool {
	return endsSwappedForPhase(fixtureID, e.fixturePhase(fixtureID))
}

// shootoutGoalSide picks which goal a penalty shootout uses: "home" = the goal on the x=0 line,
// "away" = the one on x=1. One choice for the whole series (it depends on the fixture only, not
// on the kick), random-looking across fixtures but reproducible for a given one. A splitmix64
// finaliser is used instead of fixtureID%2 so the shootout end is not simply tied to the starting
// orientation (fixtureStartsSwapped) or the kickoff side (kickoffSideForFixture), which both use
// the id's parity. Never touches math/rand: the match RNG sequence stays exactly as before.
func shootoutGoalSide(fixtureID int) string {
	h := uint64(int64(fixtureID)) + 0x9E3779B97F4A7C15
	h = (h ^ (h >> 30)) * 0xBF58476D1CE4E5B9
	h = (h ^ (h >> 27)) * 0x94D049BB133111EB
	h ^= h >> 31
	if h&1 == 0 {
		return "away"
	}
	return "home"
}

// shootoutFrame stages one shootout kick: everybody not involved waits in the centre circle, the
// taker stands over the penalty spot of the goal chosen by shootoutGoalSide, the defending
// goalkeeper is on that goal line, the taker's own goalkeeper waits at the edge of the box.
// Pure builder, ready for the shootout tick to hand to updateSpatialTarget. NOT WIRED yet: the
// shootout tick lives in match.go, whose changes need a mirrored PHP engine change to pass the
// parity pre-push hook -- see the PR description. keeperID <= 0 falls back to the defending side's
// goalkeeper found in the frame.
func shootoutFrame(fixtureID, minute int, takerSide string, takerID, keeperID int, home, away []SlotPos) MatchFrame {
	frame := SynthesizeFrame(minute, "", 0.5, "c", home, away, "")
	goal := shootoutGoalSide(fixtureID)
	spotX := 11.0 / 105.0 // Law 14: 11m from the goal line
	lineX := 0.02
	edgeX := 16.5 / 105.0
	if goal == "away" {
		spotX, lineX, edgeX = 1-spotX, 0.98, 1-edgeX
	}
	frame.BallX, frame.BallY = spotX, 0.5
	frame.EndsSwapped = endsSwappedForPhase(fixtureID, "SHOOTOUT")
	keeperSide := oppositeSide(takerSide)

	// Centre circle: two short arcs of players, one per team, either side of the halfway line.
	waiting := map[string]int{"home": 0, "away": 0}
	for i := range frame.Players {
		p := &frame.Players[i]
		if p.GK {
			continue
		}
		n := waiting[p.Side]
		waiting[p.Side]++
		x := 0.47
		if p.Side == "away" {
			x = 0.53
		}
		p.X = x
		p.Y = clampFloat(0.38+float64(n%6)*0.048, 0.02, 0.98)
	}
	for i := range frame.Players {
		p := &frame.Players[i]
		switch {
		case p.Side == takerSide && p.ID == takerID && takerID > 0:
			p.X, p.Y = spotX, 0.5
		case p.Side == keeperSide && p.GK && (keeperID <= 0 || p.ID == keeperID):
			p.X, p.Y = lineX, 0.5
		case p.Side == keeperSide && p.ID == keeperID && keeperID > 0:
			p.X, p.Y = lineX, 0.5 // an outfield player forced in goal (keeper sent off)
		case p.Side == takerSide && p.GK:
			p.X, p.Y = edgeX, 0.2
		}
	}
	return frame
}

// shootoutPositionFrame is shootoutFrame with the fixture's frozen XI loaded the same way every
// other staged frame loads it.
func (e *MatchEngine) shootoutPositionFrame(fixtureID, minute int, takerSide string, takerID, keeperID int, homeFormID, awayFormID *int) MatchFrame {
	home, away := e.lineupFor(fixtureID, intOr0(homeFormID), intOr0(awayFormID))
	return shootoutFrame(fixtureID, minute, takerSide, takerID, keeperID, home, away)
}
