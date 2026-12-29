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

// Away widths are team-relative (mirrored), the ball's is absolute: worldY puts both on the pitch.
func worldY(p PlayerPos) float64 { return teamWidth(p.Side, p.Y) }

func TestAnchorPlayerToBall_AwayTakerStandsOnTheBallNotTheOppositeFlag(t *testing.T) {
	frame := MatchFrame{BallX: 0.005, BallY: 0.01, Players: []PlayerPos{{ID: 7, Side: "away", X: 0.5, Y: 0.5}}}
	anchorPlayerToBall(&frame, "away", 7)
	if got := worldY(frame.Players[0]); math.Abs(got-0.01) > 1e-9 {
		t.Fatalf("away taker should stand at the ball's flag (y=0.01 on the pitch), got %.3f", got)
	}
}

func TestApplyManMarking_AwayMarkerFollowsHisManOnTheSameFlank(t *testing.T) {
	frame := MatchFrame{Players: []PlayerPos{
		{ID: 9, Side: "home", X: 0.6, Y: 0.2},  // home winger on the y=0.2 flank
		{ID: 21, Side: "away", X: 0.7, Y: 0.5}, // away marker, team-relative width
	}}
	applyManMarking(&frame, "away", []SlotPos{{PlayerID: 21, Zone: 1052}}, map[int]int{21: 9})
	marker, marked := frame.Players[1], frame.Players[0]
	before := math.Abs(0.5 - 0.2)
	if got := math.Abs(worldY(marker) - worldY(marked)); got >= before {
		t.Fatalf("the marker must close in on his man's flank: width gap %.3f, was %.3f", got, before)
	}
}

func TestApplyMidfieldDuelChallenge_AwayChallengerMeetsTheBallOnItsFlank(t *testing.T) {
	away := []SlotPos{{PlayerID: 12, Zone: 1032}}
	frame := MatchFrame{
		BallX: 0.5, BallY: 0.8,
		Players: []PlayerPos{
			{ID: 1, Side: "home", X: 0.5, Y: 0.8},
			{ID: 12, Side: "away", X: 0.55, Y: 0.5},
		},
	}
	applyMidfieldDuelChallenge(&frame, "home", nil, away)
	c := frame.Players[1]
	if got := math.Hypot((c.X-0.5)*pitchLengthM, (worldY(c)-0.8)*pitchWidthM); got > 2 {
		t.Fatalf("away challenger should meet the ball on the pitch, got %.1fm (world y %.2f)", got, worldY(c))
	}
}

func TestApplyFreekickWall_AwayWallStandsInLineWithTheBall(t *testing.T) {
	// home takes a free kick off-centre; the away wall must line up in front of the ball on the pitch
	frame := MatchFrame{BallX: 0.78, BallY: 0.3, Players: []PlayerPos{
		{ID: 21, Side: "away", X: 0.9, Y: 0.5},
		{ID: 22, Side: "away", X: 0.9, Y: 0.4},
		{ID: 23, Side: "away", X: 0.9, Y: 0.6},
	}}
	slots := []SlotPos{{PlayerID: 21, Zone: 1052}, {PlayerID: 22, Zone: 1054}, {PlayerID: 23, Zone: 1055}}
	applyFreekickWall(&frame, "away", slots)
	for _, p := range frame.Players {
		if math.Abs(worldY(p)-0.3) > 0.05 {
			t.Fatalf("wall player %d should stand in line with the ball (y 0.3 on the pitch), got %.2f", p.ID, worldY(p))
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
