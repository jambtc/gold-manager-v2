package engine

import "testing"

// SIP-0266: quiet "none" ticks are converted to a light build-up action so the live feed never
// goes dead. The conversion is cosmetic and must never touch a real action branch.
func TestFillQuietBranch(t *testing.T) {
	// "none" becomes a light action, split between midfield duel and possession control.
	if got := fillQuietBranch("none", 0.10); got != "midfield_duel" {
		t.Fatalf("low roll: want midfield_duel, got %q", got)
	}
	if got := fillQuietBranch("none", 0.90); got != "possession_control" {
		t.Fatalf("high roll: want possession_control, got %q", got)
	}
	// A "none" tick is NEVER left as-is (no dead minute).
	for _, roll := range []float64{0, 0.2, 0.549, 0.55, 0.8, 0.999} {
		if got := fillQuietBranch("none", roll); got == "none" || got == "" {
			t.Fatalf("roll %.3f: none was not filled (got %q)", roll, got)
		}
	}
	// Real action branches are returned unchanged regardless of the roll.
	for _, b := range []string{"goal_home", "goal_away", "attack_attempt", "midfield_duel", "possession_control", "counter_attack_home"} {
		if got := fillQuietBranch(b, 0.1); got != b {
			t.Fatalf("branch %q must be unchanged, got %q", b, got)
		}
	}
}

// SIP-0265/0266: build-up ticks carry no real lane; an ambient lane keeps the ball off the centre.
func TestLaneOrAmbient(t *testing.T) {
	// A real lane is always preserved, whatever the roll.
	for _, l := range []string{"l", "c", "r"} {
		if got := laneOrAmbient(l, 0.99); got != l {
			t.Fatalf("real lane %q must be kept, got %q", l, got)
		}
	}
	// An empty lane maps to a valid ambient lane; flanks are reachable (not always centre).
	if laneOrAmbient("", 0.10) != "l" {
		t.Fatalf("low roll should give left")
	}
	if laneOrAmbient("", 0.45) != "r" {
		t.Fatalf("mid roll should give right")
	}
	if laneOrAmbient("", 0.80) != "c" {
		t.Fatalf("high roll should give centre")
	}
}
