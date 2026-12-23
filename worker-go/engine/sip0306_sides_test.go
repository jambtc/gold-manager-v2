package engine

import (
	"encoding/json"
	"strings"
	"testing"

	"gold-manager-worker/models"
)

// SIP-0306 staging extension: changing ends (half time / extra-time interval) and the shootout goal.

func TestFixtureStartsSwapped_ParityIsDeterministicIncludingNegativeIDs(t *testing.T) {
	cases := map[int]bool{0: false, 1: true, 2: false, 41: true, 42: false, -3: true, -4: false}
	for id, want := range cases {
		if got := fixtureStartsSwapped(id); got != want {
			t.Errorf("fixture %d: want startsSwapped=%v, got %v", id, want, got)
		}
		if fixtureStartsSwapped(id) != fixtureStartsSwapped(id) {
			t.Errorf("fixture %d: not reproducible", id)
		}
	}
}

func TestEndsSwappedForPhase_TeamsChangeEndsEachPeriod(t *testing.T) {
	for _, id := range []int{41, 42} {
		first := endsSwappedForPhase(id, "FIRST_HALF")
		if first != fixtureStartsSwapped(id) {
			t.Fatalf("fixture %d: first half must use the starting orientation", id)
		}
		if endsSwappedForPhase(id, "SECOND_HALF") == first {
			t.Errorf("fixture %d: second half must swap ends", id)
		}
		etFirst := endsSwappedForPhase(id, "EXTRA_TIME")
		if etFirst != first || endsSwappedForPhase(id, "EXTRA_TIME_FIRST") != first {
			t.Errorf("fixture %d: extra time first half restarts from the starting orientation", id)
		}
		if endsSwappedForPhase(id, "EXTRA_TIME_SECOND") == etFirst {
			t.Errorf("fixture %d: extra time second half must swap ends again", id)
		}
		// Intervals keep the period that just ended; shootout/full time keep the last one played.
		if endsSwappedForPhase(id, "NOT_STARTED") != first || endsSwappedForPhase(id, "HALF_TIME") != first {
			t.Errorf("fixture %d: pre-match and half time keep the first-half orientation", id)
		}
		if endsSwappedForPhase(id, "EXTRA_TIME_WAIT") != endsSwappedForPhase(id, "SECOND_HALF") {
			t.Errorf("fixture %d: the wait before extra time keeps the second-half orientation", id)
		}
		if endsSwappedForPhase(id, "EXTRA_TIME_HALF_TIME") != etFirst || endsSwappedForPhase(id, "EXTRA_TIME_BREAK") != etFirst {
			t.Errorf("fixture %d: the extra-time interval keeps the extra-time first-half orientation", id)
		}
		for _, phase := range []string{"SHOOTOUT_WAIT", "SHOOTOUT", "FINISHED"} {
			if endsSwappedForPhase(id, phase) != endsSwappedForPhase(id, "EXTRA_TIME_SECOND") {
				t.Errorf("fixture %d: %s keeps the last played period's orientation", id, phase)
			}
		}
		if endsSwappedForPhase(id, "second_half") != endsSwappedForPhase(id, "SECOND_HALF") {
			t.Errorf("fixture %d: phase match must be case-insensitive", id)
		}
		if endsSwappedForPhase(id, "") != first {
			t.Errorf("fixture %d: unknown phase falls back to the starting orientation", id)
		}
	}
}

func TestEngineEndsSwapped_ReadsTheCachedPhaseOnly(t *testing.T) {
	e := &MatchEngine{}
	if e.endsSwapped(42) != endsSwappedForPhase(42, "") {
		t.Fatal("no cached clock: starting orientation expected")
	}
	e.cacheClock(models.MatchState{FixtureID: 42, Phase: "FIRST_HALF", CurrentMinute: 30})
	if e.endsSwapped(42) {
		t.Fatal("even fixture, first half: default orientation expected")
	}
	e.cacheClock(models.MatchState{FixtureID: 42, Phase: "SECOND_HALF", CurrentMinute: 46})
	if !e.endsSwapped(42) {
		t.Fatal("even fixture, second half: ends must be swapped")
	}
	if e.endsSwapped(44) { // even and uncached: default orientation, whatever 42 is doing
		t.Fatal("another fixture's cached phase must never leak into this one")
	}
	var nilEngine *MatchEngine
	if nilEngine.fixturePhase(42) != "" {
		t.Fatal("nil engine must be safe and report no phase")
	}
}

func TestShootoutGoalSide_DeterministicAndVariesAcrossFixtures(t *testing.T) {
	counts := map[string]int{}
	differsFromParity := false
	for id := 1; id <= 400; id++ {
		got := shootoutGoalSide(id)
		if got != "home" && got != "away" {
			t.Fatalf("fixture %d: unexpected goal side %q", id, got)
		}
		if shootoutGoalSide(id) != got {
			t.Fatalf("fixture %d: not reproducible", id)
		}
		counts[got]++
		if (got == "home") != fixtureStartsSwapped(id) {
			differsFromParity = true
		}
	}
	// Roughly balanced, never one-sided.
	if counts["home"] < 120 || counts["away"] < 120 {
		t.Fatalf("shootout goal should vary across fixtures, got %v", counts)
	}
	if !differsFromParity {
		t.Fatal("shootout goal must not simply mirror the fixture id parity")
	}
}

func stagingLineup(base int) []SlotPos {
	// 4-3-3 on the display grid: GK, back four on row 8, three midfielders on row 5, three
	// forwards on row 2 (zone = 1000 + (row-1)*7 + col).
	zones := []int{1064, 1050, 1052, 1054, 1056, 1030, 1032, 1034, 1009, 1011, 1013}
	out := make([]SlotPos, len(zones))
	for i, z := range zones {
		out[i] = SlotPos{PlayerID: base + i, Zone: z}
	}
	return out
}

func playerByID(t *testing.T, f MatchFrame, side string, id int) PlayerPos {
	t.Helper()
	for _, p := range f.Players {
		if p.ID == id && p.Side == side {
			return p
		}
	}
	t.Fatalf("player %s/%d not found", side, id)
	return PlayerPos{}
}

func fixtureWithShootoutGoal(t *testing.T, goal string) int {
	t.Helper()
	for id := 1; id < 1000; id++ {
		if shootoutGoalSide(id) == goal {
			return id
		}
	}
	t.Fatalf("no fixture with shootout goal %s", goal)
	return 0
}

func TestShootoutFrame_StagesTakerKeeperAndWaitingPlayers(t *testing.T) {
	home, away := stagingLineup(1), stagingLineup(21)
	for _, goal := range []string{"home", "away"} {
		id := fixtureWithShootoutGoal(t, goal)
		frame := shootoutFrame(id, 120, "home", 10, 0, home, away)
		spot, line := 11.0/105.0, 0.02
		if goal == "away" {
			spot, line = 1-spot, 0.98
		}
		if !approxEqual(frame.BallX, spot, 1e-9) || frame.BallY != 0.5 {
			t.Fatalf("goal %s: ball must sit on the penalty spot, got (%.3f,%.3f)", goal, frame.BallX, frame.BallY)
		}
		if taker := playerByID(t, frame, "home", 10); !approxEqual(taker.X, spot, 1e-9) || taker.Y != 0.5 {
			t.Fatalf("goal %s: taker must stand on the spot, got (%.3f,%.3f)", goal, taker.X, taker.Y)
		}
		if keeper := playerByID(t, frame, "away", 21); keeper.X != line {
			t.Fatalf("goal %s: defending keeper must be on that goal line, got x=%.3f", goal, keeper.X)
		}
		for _, p := range frame.Players {
			if p.GK || (p.Side == "home" && p.ID == 10) {
				continue
			}
			if absf(p.X-0.5) > 0.05 {
				t.Fatalf("goal %s: %s/%d should wait in the centre circle, got x=%.3f", goal, p.Side, p.ID, p.X)
			}
		}
		if frame.EndsSwapped != endsSwappedForPhase(id, "SHOOTOUT") {
			t.Fatalf("goal %s: shootout frame must carry the shootout orientation", goal)
		}
	}
}

func TestMatchFrameJSON_EndsSwappedOmittedWhenFalseAndBallPathNeverSerialized(t *testing.T) {
	frame := sampleFrame(10, 0.2, 0.3, 0.7, 0.6, 0.5, 0.5)
	frame.ballPath = []ballWaypoint{{X: 0.3, Y: 0.4}}
	raw, _ := json.Marshal(frame)
	if strings.Contains(string(raw), "ends_swapped") {
		t.Fatalf("ends_swapped must be omitted when false (older clients see no change): %s", raw)
	}
	if strings.Contains(strings.ToLower(string(raw)), "path") {
		t.Fatalf("the tactic ball route must never be serialized: %s", raw)
	}
	frame.EndsSwapped = true
	raw, _ = json.Marshal(frame)
	if !strings.Contains(string(raw), `"ends_swapped":true`) {
		t.Fatalf("ends_swapped must be serialized when true: %s", raw)
	}
}

func TestSpatialStateEchoesEndsSwapped(t *testing.T) {
	frame := sampleFrame(10, 0.2, 0.3, 0.7, 0.6, 0.5, 0.5)
	frame.EndsSwapped = true
	s := NewSpatialState(frame)
	if !s.Frame().EndsSwapped {
		t.Fatal("a new state must echo the frame's orientation")
	}
	frame.EndsSwapped = false
	s.SetTarget(frame)
	if s.Frame().EndsSwapped {
		t.Fatal("SetTarget must update the echoed orientation")
	}
}
