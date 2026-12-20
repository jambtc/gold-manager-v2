package engine

import "testing"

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
