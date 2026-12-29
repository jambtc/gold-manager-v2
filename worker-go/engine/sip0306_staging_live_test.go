package engine

import (
	"math"
	"testing"
)

// Scene defects measured on a live local match on 2026-12-29 (issue #125): corners in front of
// the goal instead of on a flag, the corner crowd outside the penalty area, and midfield
// challengers stopping 7.3m from the ball.

const pitchLengthM, pitchWidthM = 105.0, 68.0

func TestSetPieceBallDepth_CornerOnTheByline(t *testing.T) {
	if got := (1 - setPieceBallDepth("home", "corner")) * pitchLengthM; got > 1 {
		t.Fatalf("home corner must sit within 1m of the byline, got %.2fm", got)
	}
	if got := setPieceBallDepth("away", "corner") * pitchLengthM; got > 1 {
		t.Fatalf("away corner must sit within 1m of its byline, got %.2fm", got)
	}
}

func TestCornerFlagY_OnAFlagAndBothFlagsOverAMatch(t *testing.T) {
	seen := map[bool]bool{}
	for minute := 1; minute <= 90; minute++ {
		y := cornerFlagY(21107, minute)
		fromLine := math.Min(y, 1-y) * pitchWidthM
		if fromLine > 1 {
			t.Fatalf("minute %d: corner ball %.2fm from the touchline, want inside the 1m arc", minute, fromLine)
		}
		seen[y < 0.5] = true
	}
	if !seen[true] || !seen[false] {
		t.Fatalf("both corner flags should be used over a match, got %v", seen)
	}
	if cornerFlagY(42, 30) != cornerFlagY(42, 30) {
		t.Fatal("the flag must be stable for the same fixture and minute")
	}
}

func TestApplyCornerScrum_CrowdInsideThePenaltyAreaAndKeeperOnTheLine(t *testing.T) {
	for _, attacking := range []string{"home", "away"} {
		defending := oppositeSide(attacking)
		attackingSlots := []SlotPos{{PlayerID: 11, Zone: 1011}, {PlayerID: 12, Zone: 1032}}
		defendingSlots := []SlotPos{{PlayerID: 21, Zone: 1052}, {PlayerID: 22, Zone: 1054}}
		frame := MatchFrame{Players: []PlayerPos{
			{ID: 11, Side: attacking, X: 0.5, Y: 0.3},
			{ID: 12, Side: attacking, X: 0.5, Y: 0.7},
			{ID: 21, Side: defending, X: 0.5, Y: 0.4},
			{ID: 22, Side: defending, X: 0.5, Y: 0.6},
			{ID: 1, Side: defending, GK: true, X: 0.5, Y: 0.5},
		}}
		applyCornerScrum(&frame, attacking, attackingSlots, defendingSlots)
		goalX := 0.0
		if defending == "away" {
			goalX = 1
		}
		fromGoal := func(p PlayerPos) float64 { return math.Abs(p.X-goalX) * pitchLengthM }
		inBox := func(p PlayerPos) bool {
			return fromGoal(p) <= 16.5 && math.Abs(p.Y-0.5)*pitchWidthM <= 20.16
		}
		for _, p := range frame.Players {
			if !inBox(p) {
				t.Fatalf("%s corner: player %d at %.1fm from goal, %.1fm off centre: outside the penalty area", attacking, p.ID, fromGoal(p), math.Abs(p.Y-0.5)*pitchWidthM)
			}
		}
		if !(fromGoal(frame.Players[0]) > fromGoal(frame.Players[2])) {
			t.Fatalf("%s corner: attackers should stand further out than the defenders", attacking)
		}
		if gk := frame.Players[4]; fromGoal(gk) > 2.5 || gk.Y != 0.5 {
			t.Fatalf("%s corner: keeper should wait on the goal line, got %.1fm out, y=%.2f", attacking, fromGoal(gk), gk.Y)
		}
	}
}

func TestApplyMidfieldDuelChallenge_PicksTheDefenderWhoCanReachTheBall(t *testing.T) {
	// Home attacks with the ball at 0.47: the nearest away player is a forward whose band ends at
	// x=0.4 (7.3m short), the midfielder further away can actually reach the ball.
	away := []SlotPos{{PlayerID: 11, Zone: 1011}, {PlayerID: 12, Zone: 1032}}
	frame := MatchFrame{
		BallX: 0.47, BallY: 0.5,
		Players: []PlayerPos{
			{ID: 1, Side: "home", X: 0.47, Y: 0.5},
			{ID: 11, Side: "away", X: 0.40, Y: 0.5},
			{ID: 12, Side: "away", X: 0.60, Y: 0.5},
		},
	}
	applyMidfieldDuelChallenge(&frame, "home", nil, away)
	if frame.Players[1].X != 0.40 || frame.Players[1].Y != 0.5 {
		t.Fatalf("the forward who cannot reach the ball must stay put, got x=%.3f", frame.Players[1].X)
	}
	mf := frame.Players[2]
	if low, high := lineBounds(midfieldLine, "away"); mf.X < low || mf.X > high {
		t.Fatalf("challenger must stay inside its midfield band, got x=%.3f", mf.X)
	}
	got := math.Hypot((mf.X-0.47)*pitchLengthM, (mf.Y-0.5)*pitchWidthM)
	if got > 2 || got == 0 {
		t.Fatalf("challenger should meet the carrier on the ball, just short of it, got %.1fm", got)
	}
	if frame.Players[0].X != 0.47 {
		t.Fatal("the ball carrier must never be moved")
	}
}
