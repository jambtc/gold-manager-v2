package engine

import (
	"math"
	"testing"
)

// SIP-0306 Phase 4: offside communicated in the chronicle + defensive-line push-up staging.

func TestTrapPushSideForTick_NoPushWhenGateNotSprung(t *testing.T) {
	for _, state := range []string{"", "something-else"} {
		if got := trapPushSideForTick("home", state); got != "" {
			t.Errorf("offsideState=%q: want no push, got %q", state, got)
		}
	}
}

func TestTrapPushSideForTick_PushesDefendingSideOnSuccessOrBackfire(t *testing.T) {
	for _, state := range []string{"success", "backfire"} {
		if got := trapPushSideForTick("home", state); got != "away" {
			t.Errorf("attackSide=home offsideState=%q: want away to push, got %q", state, got)
		}
		if got := trapPushSideForTick("away", state); got != "home" {
			t.Errorf("attackSide=away offsideState=%q: want home to push, got %q", state, got)
		}
	}
}

func TestTrapPushSideForTick_NoPushWithoutARealAttackSide(t *testing.T) {
	// Ambient ticks can carry an empty/unexpected attackSide; there is no defending side to push.
	if got := trapPushSideForTick("", "success"); got != "" {
		t.Errorf("empty attackSide: want no push, got %q", got)
	}
}

func TestIsRealOffsideBlock(t *testing.T) {
	if !isRealOffsideBlock("success") {
		t.Error("OffsideState=success must be a real block")
	}
	// The ambient/ambientRoll path can also set branch=="attack_attempt" but leaves
	// phase.OffsideState at its zero value ("") -- must NOT be narrated as an offside call.
	for _, state := range []string{"", "backfire"} {
		if isRealOffsideBlock(state) {
			t.Errorf("OffsideState=%q must not be treated as a real block", state)
		}
	}
}

func TestIsOffsideTrapFailNarratable(t *testing.T) {
	cases := []struct {
		offsideState, eventType string
		want                     bool
	}{
		{"backfire", "goal", true},
		{"backfire", "near_miss", true},
		{"backfire", "gk_save", false},
		{"success", "goal", false},
		{"", "goal", false},
	}
	for _, c := range cases {
		if got := isOffsideTrapFailNarratable(c.offsideState, c.eventType); got != c.want {
			t.Errorf("isOffsideTrapFailNarratable(%q,%q) = %v, want %v", c.offsideState, c.eventType, got, c.want)
		}
	}
}

// ── SynthesizeFrame trap push ─────────────────────────────────────────────────

func TestSynthesizeFrameTrapPushShiftsOnlyDefendingBackLine(t *testing.T) {
	home := []SlotPos{{PlayerID: 1, Zone: 1064}, {PlayerID: 2, Zone: 1055}, {PlayerID: 3, Zone: 1025}}
	away := []SlotPos{{PlayerID: 11, Zone: 1064}, {PlayerID: 12, Zone: 1055}, {PlayerID: 13, Zone: 1025}}

	byID := func(f MatchFrame, id int) PlayerPos {
		for _, p := range f.Players {
			if p.ID == id {
				return p
			}
		}
		t.Fatalf("player %d not found", id)
		return PlayerPos{}
	}

	baseline := SynthesizeFrame(1, "home", 0.5, "", home, away, "")
	pushed := SynthesizeFrame(1, "home", 0.5, "", home, away, "away")

	// away is the trapPushSide: its defender (id 12, display row 8, a defenseLine zone) must move
	// forward (toward x=1, since away defends x=1 and attacks x=0 -- forward for away is lower x).
	if !(byID(pushed, 12).X < byID(baseline, 12).X) {
		t.Fatalf("away defender should push forward: baseline x=%.3f pushed x=%.3f",
			byID(baseline, 12).X, byID(pushed, 12).X)
	}
	// The midfielder (not on the defenseLine) must NOT be affected by the push.
	if byID(pushed, 13).X != byID(baseline, 13).X {
		t.Fatalf("away midfielder should be unaffected by the defensive push: baseline=%.3f pushed=%.3f",
			byID(baseline, 13).X, byID(pushed, 13).X)
	}
	// The attacking side (home) must never be affected by a push meant for the defending side.
	if byID(pushed, 2).X != byID(baseline, 2).X {
		t.Fatalf("home defender should be unaffected by away's trap push: baseline=%.3f pushed=%.3f",
			byID(baseline, 2).X, byID(pushed, 2).X)
	}
}

func TestSynthesizeFrameTrapPushHomeSideDirection(t *testing.T) {
	home := []SlotPos{{PlayerID: 1, Zone: 1064}, {PlayerID: 2, Zone: 1055}}
	away := []SlotPos{{PlayerID: 11, Zone: 1064}, {PlayerID: 12, Zone: 1055}}

	byID := func(f MatchFrame, id int) PlayerPos {
		for _, p := range f.Players {
			if p.ID == id {
				return p
			}
		}
		t.Fatalf("player %d not found", id)
		return PlayerPos{}
	}

	baseline := SynthesizeFrame(1, "away", 0.5, "", home, away, "")
	pushed := SynthesizeFrame(1, "away", 0.5, "", home, away, "home")

	// home defends x≈0 and attacks toward x=1: pushing up means a HIGHER x.
	if !(byID(pushed, 2).X > byID(baseline, 2).X) {
		t.Fatalf("home defender should push forward (higher x): baseline=%.3f pushed=%.3f",
			byID(baseline, 2).X, byID(pushed, 2).X)
	}
}

// ── SIP-0306 Phase 4 part 2: freekick/penalty staging ─────────────────────────

func TestSetPieceBallDepth_PenaltyDeeperThanFreekick(t *testing.T) {
	if got := setPieceBallDepth("home", "penalty_awarded"); got <= setPieceBallDepth("home", "freekick") {
		t.Fatalf("penalty should sit deeper than a free kick: penalty=%.3f freekick=%.3f", got, setPieceBallDepth("home", "freekick"))
	}
}

func TestSetPieceBallDepth_FlipsForAwaySide(t *testing.T) {
	for _, kind := range []string{"freekick", "penalty_awarded"} {
		homeDepth := setPieceBallDepth("home", kind)
		awayDepth := setPieceBallDepth("away", kind)
		if math.Abs((homeDepth+awayDepth)-1) > 1e-9 {
			t.Errorf("kind=%s: home/away depths should mirror around 0.5, got home=%.3f away=%.3f", kind, homeDepth, awayDepth)
		}
	}
}

func TestAnchorPlayerToBall_MovesOnlyTheNamedPlayer(t *testing.T) {
	frame := MatchFrame{
		BallX: 0.81, BallY: 0.5,
		Players: []PlayerPos{
			{ID: 7, Side: "home", X: 0.5, Y: 0.5},
			{ID: 8, Side: "home", X: 0.3, Y: 0.4},
		},
	}
	anchorPlayerToBall(&frame, "home", 7)
	if frame.Players[0].X != 0.81 || frame.Players[0].Y != 0.5 {
		t.Fatalf("taker should be moved onto the ball spot, got x=%.3f y=%.3f", frame.Players[0].X, frame.Players[0].Y)
	}
	if frame.Players[1].X != 0.3 || frame.Players[1].Y != 0.4 {
		t.Fatalf("other player must be untouched, got x=%.3f y=%.3f", frame.Players[1].X, frame.Players[1].Y)
	}
}

func TestAnchorPlayerToBall_NoOpWhenPlayerIDMissingOrNotFound(t *testing.T) {
	frame := MatchFrame{BallX: 0.9, BallY: 0.5, Players: []PlayerPos{{ID: 7, Side: "home", X: 0.5, Y: 0.5}}}
	anchorPlayerToBall(&frame, "home", 0)
	if frame.Players[0].X != 0.5 {
		t.Fatalf("id<=0 must be a no-op, got x=%.3f", frame.Players[0].X)
	}
	anchorPlayerToBall(&frame, "away", 7) // right id, wrong side
	if frame.Players[0].X != 0.5 {
		t.Fatalf("side mismatch must be a no-op, got x=%.3f", frame.Players[0].X)
	}
}

func TestApplyFreekickWall_LinesUpDefenseLineOnlyOnDefendingSide(t *testing.T) {
	defendingSlots := []SlotPos{
		{PlayerID: 21, Zone: 1055}, // defenseLine
		{PlayerID: 22, Zone: 1056}, // defenseLine
		{PlayerID: 23, Zone: 1025}, // midfieldLine -- must stay untouched
		{PlayerID: 24, Zone: 1057}, // defenseLine, 3rd and last wall slot
		{PlayerID: 25, Zone: 1058}, // defenseLine, 4th -- wall caps at 3, must stay untouched
	}
	frame := MatchFrame{
		BallX: 0.78, BallY: 0.5,
		Players: []PlayerPos{
			{ID: 21, Side: "away", X: 0.9, Y: 0.5},
			{ID: 22, Side: "away", X: 0.91, Y: 0.6},
			{ID: 23, Side: "away", X: 0.6, Y: 0.5},
			{ID: 24, Side: "away", X: 0.92, Y: 0.4},
			{ID: 25, Side: "away", X: 0.93, Y: 0.45},
		},
	}
	applyFreekickWall(&frame, "away", defendingSlots)

	// away defends x=1: the wall must sit BETWEEN the ball (0.78) and the goal (1), so above 0.78.
	for _, id := range []int{21, 22, 24} {
		var p PlayerPos
		for _, pp := range frame.Players {
			if pp.ID == id {
				p = pp
			}
		}
		if !(p.X > frame.BallX) {
			t.Errorf("wall player %d should sit between the ball and away's own goal (x>%.3f), got x=%.3f", id, frame.BallX, p.X)
		}
	}
	// the midfielder must never be pulled into the wall.
	for _, pp := range frame.Players {
		if pp.ID == 23 && pp.X != 0.6 {
			t.Fatalf("midfielder must be untouched by the wall, got x=%.3f", pp.X)
		}
		if pp.ID == 25 && pp.X != 0.93 {
			t.Fatalf("4th defenseLine player must stay out of a 3-player wall, got x=%.3f", pp.X)
		}
	}
}

func TestApplyFreekickWall_SidesBetweenBallAndHomeGoal(t *testing.T) {
	defendingSlots := []SlotPos{{PlayerID: 2, Zone: 1055}}
	frame := MatchFrame{
		BallX: 0.22, BallY: 0.5,
		Players: []PlayerPos{{ID: 2, Side: "home", X: 0.1, Y: 0.5}},
	}
	applyFreekickWall(&frame, "home", defendingSlots)
	// home defends x=0: the wall must sit between the ball (0.22) and the goal (0), so below 0.22.
	if !(frame.Players[0].X < frame.BallX) {
		t.Fatalf("wall player should sit between the ball and home's own goal (x<%.3f), got x=%.3f", frame.BallX, frame.Players[0].X)
	}
}

func TestSetPieceBallDepth_CornerDeepestOfAll(t *testing.T) {
	corner := setPieceBallDepth("home", "corner")
	penalty := setPieceBallDepth("home", "penalty_awarded")
	freekick := setPieceBallDepth("home", "freekick")
	if !(corner > penalty && penalty > freekick) {
		t.Fatalf("expected corner > penalty > freekick, got corner=%.3f penalty=%.3f freekick=%.3f", corner, penalty, freekick)
	}
}

func TestApplyCornerScrum_AttackersCrowdTheBoxAwayFromDefenseLine(t *testing.T) {
	// away attacks (takes the corner) toward home's goal (x=0); home defends.
	attackingSlots := []SlotPos{{PlayerID: 11, Zone: 1008}, {PlayerID: 12, Zone: 1055}} // FW line, then defenseLine (must be skipped)
	defendingSlots := []SlotPos{{PlayerID: 2, Zone: 1055}, {PlayerID: 3, Zone: 1025}}    // defenseLine, then midfieldLine (must be skipped)
	frame := MatchFrame{
		Players: []PlayerPos{
			{ID: 11, Side: "away", X: 0.5, Y: 0.5},
			{ID: 12, Side: "away", X: 0.9, Y: 0.4},
			{ID: 2, Side: "home", X: 0.1, Y: 0.5},
			{ID: 3, Side: "home", X: 0.5, Y: 0.4},
		},
	}
	applyCornerScrum(&frame, "away", attackingSlots, defendingSlots)

	byID := func(id int) PlayerPos {
		for _, p := range frame.Players {
			if p.ID == id {
				return p
			}
		}
		t.Fatalf("player %d not found", id)
		return PlayerPos{}
	}
	// home defends x=0: both groups must crowd near the goal, attackers slightly further out.
	if !(byID(2).X < 0.3) {
		t.Fatalf("defender should tighten up near its own goal, got x=%.3f", byID(2).X)
	}
	if !(byID(11).X > byID(2).X) {
		t.Fatalf("attacker should sit further from the goal than the defender: attacker=%.3f defender=%.3f", byID(11).X, byID(2).X)
	}
	// the away defenseLine slot (12) and the home midfieldLine slot (3) must be left untouched.
	if byID(12).X != 0.9 {
		t.Fatalf("attacking side's own defenseLine player must stay out of the scrum, got x=%.3f", byID(12).X)
	}
	if byID(3).X != 0.5 {
		t.Fatalf("defending side's midfielder must stay out of the scrum, got x=%.3f", byID(3).X)
	}
}

func TestApplyManMarking_PullsMarkerTowardAssignedOpponentOnly(t *testing.T) {
	slots := []SlotPos{{PlayerID: 2, Zone: 1055}, {PlayerID: 3, Zone: 1025}}
	frame := MatchFrame{
		Players: []PlayerPos{
			{ID: 2, Side: "home", X: 0.2, Y: 0.3}, // marker, assigned to away id 99
			{ID: 3, Side: "home", X: 0.5, Y: 0.4}, // unassigned -- must stay put
			{ID: 99, Side: "away", X: 0.8, Y: 0.9}, // the marked opponent
		},
	}
	applyManMarking(&frame, "home", slots, map[int]int{2: 99})

	byID := func(id int) PlayerPos {
		for _, p := range frame.Players {
			if p.ID == id {
				return p
			}
		}
		t.Fatalf("player %d not found", id)
		return PlayerPos{}
	}
	marker := byID(2)
	// pulled toward the opponent (higher X, higher Y than its 0.2/0.3 start) but clamped inside
	// its own defenseLine band (lineBounds(defenseLine,"home") = 0.1..0.3), so not all the way.
	if !(marker.X > 0.2 && marker.X <= 0.3) {
		t.Fatalf("marker should be pulled toward the opponent but clamped to its own line band, got x=%.3f", marker.X)
	}
	// The away opponent's width is team-relative: 0.9 is y=0.1 on the pitch, so the home marker
	// moves down from 0.3 toward it (#125: the old expectation sent him to the opposite flank).
	if !(marker.Y < 0.3) {
		t.Fatalf("marker should be pulled toward the opponent's flank (y=0.1 on the pitch), got y=%.3f", marker.Y)
	}
	if byID(3).X != 0.5 || byID(3).Y != 0.4 {
		t.Fatalf("unassigned player must be untouched, got x=%.3f y=%.3f", byID(3).X, byID(3).Y)
	}
}

func TestApplyManMarking_NoOpWhenMarkedOpponentNotOnPitch(t *testing.T) {
	slots := []SlotPos{{PlayerID: 2, Zone: 1055}}
	frame := MatchFrame{Players: []PlayerPos{{ID: 2, Side: "home", X: 0.2, Y: 0.3}}}
	applyManMarking(&frame, "home", slots, map[int]int{2: 99}) // 99 not in frame.Players
	if frame.Players[0].X != 0.2 || frame.Players[0].Y != 0.3 {
		t.Fatalf("must be a no-op when the marked opponent isn't in the frame, got x=%.3f y=%.3f", frame.Players[0].X, frame.Players[0].Y)
	}
}

func TestApplyManMarking_NoOpOnEmptyMarkings(t *testing.T) {
	frame := MatchFrame{Players: []PlayerPos{{ID: 2, Side: "home", X: 0.2, Y: 0.3}}}
	applyManMarking(&frame, "home", nil, nil)
	if frame.Players[0].X != 0.2 {
		t.Fatalf("nil markings must be a no-op, got x=%.3f", frame.Players[0].X)
	}
}

// ── SIP-0306 Phase 4 part 4: midfield duel challenge ─────────────────────────

func TestApplyMidfieldDuelChallenge_PullsNearestDefenderTowardTheBall(t *testing.T) {
	home := []SlotPos{{PlayerID: 1, Zone: 1025}}  // midfieldLine
	away := []SlotPos{{PlayerID: 11, Zone: 1025}, {PlayerID: 12, Zone: 1057}} // midfieldLine, defenseLine
	frame := MatchFrame{
		BallX: 0.5, BallY: 0.5,
		Players: []PlayerPos{
			{ID: 1, Side: "home", X: 0.5, Y: 0.5}, // the attacker the ball is already anchored to
			{ID: 11, Side: "away", X: 0.52, Y: 0.48}, // nearest away outfield player -- must move
			{ID: 12, Side: "away", X: 0.9, Y: 0.9},   // far away -- must stay put
		},
	}
	applyMidfieldDuelChallenge(&frame, "home", home, away)

	byID := func(id int) PlayerPos {
		for _, p := range frame.Players {
			if p.ID == id {
				return p
			}
		}
		t.Fatalf("player %d not found", id)
		return PlayerPos{}
	}
	// the nearest defender must have moved closer to the ball than its starting spot.
	start := math.Hypot(0.52-0.5, 0.48-0.5)
	gotDist := math.Hypot(byID(11).X-0.5, byID(11).Y-0.5)
	if !(gotDist < start) {
		t.Fatalf("nearest defender should move closer to the ball: start dist=%.4f got dist=%.4f", start, gotDist)
	}
	// but not exactly on top of it (a standoff is kept so the two bodies read as distinct).
	if gotDist == 0 {
		t.Fatalf("challenger should stop just short of the ball, not exactly on it")
	}
	// the far-away defender must never be touched.
	if byID(12).X != 0.9 || byID(12).Y != 0.9 {
		t.Fatalf("far defender must be untouched, got x=%.3f y=%.3f", byID(12).X, byID(12).Y)
	}
	// the attacker (home, who already has the ball) must never be touched by this function.
	if byID(1).X != 0.5 || byID(1).Y != 0.5 {
		t.Fatalf("attacker must be untouched, got x=%.3f y=%.3f", byID(1).X, byID(1).Y)
	}
}

func TestApplyMidfieldDuelChallenge_ClampsInsideDefenderOwnLineBand(t *testing.T) {
	home := []SlotPos{{PlayerID: 1, Zone: 1025}}
	away := []SlotPos{{PlayerID: 11, Zone: 1057}} // defenseLine -- away band is lineBounds(defenseLine,"away")
	// away's own defenseLine band is 1-0.3..1-0.1 = 0.7..0.9 (lineBounds flips for "away").
	frame := MatchFrame{
		BallX: 0.5, BallY: 0.5,
		Players: []PlayerPos{
			{ID: 1, Side: "home", X: 0.5, Y: 0.5},
			{ID: 11, Side: "away", X: 0.72, Y: 0.5},
		},
	}
	applyMidfieldDuelChallenge(&frame, "home", home, away)
	got := frame.Players[1].X
	if !(got >= 0.7 && got <= 0.9) {
		t.Fatalf("challenger must stay clamped inside its own defenseLine band (0.7..0.9), got x=%.3f", got)
	}
}

func TestApplyMidfieldDuelChallenge_NoOpWhenNoDefendingOutfieldPlayer(t *testing.T) {
	frame := MatchFrame{
		BallX: 0.5, BallY: 0.5,
		Players: []PlayerPos{
			{ID: 1, Side: "home", X: 0.5, Y: 0.5},
			{ID: 11, Side: "away", GK: true, X: 0.9, Y: 0.5}, // only a GK on the defending side
		},
	}
	applyMidfieldDuelChallenge(&frame, "home", nil, nil)
	if frame.Players[1].X != 0.9 {
		t.Fatalf("GK must never be pulled into a midfield duel, got x=%.3f", frame.Players[1].X)
	}
}

// ── SIP-0306 Phase 4 part 5: talent breakthrough ───────────────────────────

func TestApplyTalentBreakthrough_PushesHomeForward(t *testing.T) {
	frame := MatchFrame{Players: []PlayerPos{{ID: 7, Side: "home", X: 0.5, Y: 0.5}}}
	applyTalentBreakthrough(&frame, "home", 7)
	if !(frame.Players[0].X > 0.5) {
		t.Fatalf("home attacker should push forward (higher x), got x=%.3f", frame.Players[0].X)
	}
}

func TestApplyTalentBreakthrough_PushesAwayForward(t *testing.T) {
	frame := MatchFrame{Players: []PlayerPos{{ID: 7, Side: "away", X: 0.5, Y: 0.5}}}
	applyTalentBreakthrough(&frame, "away", 7)
	if !(frame.Players[0].X < 0.5) {
		t.Fatalf("away attacker should push forward (lower x), got x=%.3f", frame.Players[0].X)
	}
}

func TestApplyTalentBreakthrough_NoOpWhenPlayerIDMissingOrNotFound(t *testing.T) {
	frame := MatchFrame{Players: []PlayerPos{{ID: 7, Side: "home", X: 0.5, Y: 0.5}}}
	applyTalentBreakthrough(&frame, "home", 0)
	if frame.Players[0].X != 0.5 {
		t.Fatalf("id<=0 must be a no-op, got x=%.3f", frame.Players[0].X)
	}
	applyTalentBreakthrough(&frame, "away", 7) // right id, wrong side
	if frame.Players[0].X != 0.5 {
		t.Fatalf("side mismatch must be a no-op, got x=%.3f", frame.Players[0].X)
	}
}

func TestApplyTalentBreakthrough_ClampsAtPitchEdge(t *testing.T) {
	frame := MatchFrame{Players: []PlayerPos{{ID: 7, Side: "home", X: 0.97, Y: 0.5}}}
	applyTalentBreakthrough(&frame, "home", 7)
	if frame.Players[0].X > 0.98 {
		t.Fatalf("must stay clamped inside the pitch, got x=%.3f", frame.Players[0].X)
	}
}

// ── Bugfix 2026-12-20, reported live: penalty staging and shot-from-the-box ─

func TestApplyPenaltyClearArea_ClearsDefendersAndPlantsGoalkeeperOnTheLine(t *testing.T) {
	frame := MatchFrame{
		Players: []PlayerPos{
			{ID: 1, Side: "away", GK: true, X: 0.90, Y: 0.6}, // defending GK, off its line
			{ID: 2, Side: "away", X: 0.95, Y: 0.4},            // defender inside the box
			{ID: 3, Side: "away", X: 0.5, Y: 0.4},              // already outside, must stay put
			{ID: 9, Side: "home", X: 0.895, Y: 0.5},            // the taker, must be left alone
		},
	}
	applyPenaltyClearArea(&frame, "away", 9)

	byID := func(id int) PlayerPos {
		for _, p := range frame.Players {
			if p.ID == id {
				return p
			}
		}
		t.Fatalf("player %d not found", id)
		return PlayerPos{}
	}
	const boxEdge = 16.5 / 105.0
	if gk := byID(1); gk.X != 0.98 || gk.Y != 0.5 {
		t.Fatalf("defending goalkeeper must be planted on the line, centred, got x=%.3f y=%.3f", gk.X, gk.Y)
	}
	if d := byID(2); d.X > 1-boxEdge {
		t.Fatalf("defender inside the box must be pushed to its edge, got x=%.3f", d.X)
	}
	if d := byID(3); d.X != 0.5 {
		t.Fatalf("defender already outside the box must be untouched, got x=%.3f", d.X)
	}
	if taker := byID(9); taker.X != 0.895 || taker.Y != 0.5 {
		t.Fatalf("the taker must never be moved by this function, got x=%.3f y=%.3f", taker.X, taker.Y)
	}
}

func TestApplyPenaltyClearArea_HomeSideMirrored(t *testing.T) {
	frame := MatchFrame{
		Players: []PlayerPos{
			{ID: 1, Side: "home", GK: true, X: 0.10, Y: 0.4},
			{ID: 2, Side: "home", X: 0.05, Y: 0.6},
		},
	}
	applyPenaltyClearArea(&frame, "home", 0)
	if frame.Players[0].X != 0.02 || frame.Players[0].Y != 0.5 {
		t.Fatalf("home goalkeeper must be planted on its own line, centred, got x=%.3f y=%.3f", frame.Players[0].X, frame.Players[0].Y)
	}
	const boxEdge = 16.5 / 105.0
	if frame.Players[1].X < boxEdge {
		t.Fatalf("home defender inside the box must be pushed out to the edge, got x=%.3f", frame.Players[1].X)
	}
}

func TestApplyShooterRun_MovesPlayerAndBallIntoTheBox(t *testing.T) {
	// A defender's own formation depth (lineBounds(defenseLine,"home") = 0.1..0.3) is nowhere near
	// the box -- this is exactly the "can't shoot from defense" case reported live.
	frame := MatchFrame{
		BallX: 0.2, BallY: 0.2,
		Players: []PlayerPos{{ID: 4, Side: "home", X: 0.18, Y: 0.2}},
	}
	applyShooterRun(&frame, "home", 4, "c")
	const boxEdge = 16.5 / 105.0
	if frame.Players[0].X < 1-boxEdge {
		t.Fatalf("shooter must be moved inside the opponent's box, got x=%.3f", frame.Players[0].X)
	}
	if frame.BallX != frame.Players[0].X || frame.BallY != frame.Players[0].Y {
		t.Fatalf("ball must be anchored to the shooter's new position, player=(%.3f,%.3f) ball=(%.3f,%.3f)",
			frame.Players[0].X, frame.Players[0].Y, frame.BallX, frame.BallY)
	}
}

func TestApplyShooterRun_AwaySideMirrored(t *testing.T) {
	frame := MatchFrame{Players: []PlayerPos{{ID: 4, Side: "away", X: 0.8, Y: 0.5}}}
	applyShooterRun(&frame, "away", 4, "c")
	const boxEdge = 16.5 / 105.0
	if frame.Players[0].X > boxEdge {
		t.Fatalf("away shooter must be moved inside home's box, got x=%.3f", frame.Players[0].X)
	}
}

func TestApplyShooterRun_NoOpWhenPlayerNotFound(t *testing.T) {
	frame := MatchFrame{
		BallX: 0.5, BallY: 0.5,
		Players: []PlayerPos{{ID: 4, Side: "home", X: 0.2, Y: 0.2}},
	}
	applyShooterRun(&frame, "home", 999, "c")
	if frame.Players[0].X != 0.2 || frame.Players[0].Y != 0.2 {
		t.Fatalf("must not move an unrelated player, got x=%.3f y=%.3f", frame.Players[0].X, frame.Players[0].Y)
	}
}
