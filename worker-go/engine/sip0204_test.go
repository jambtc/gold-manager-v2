package engine

import (
	"math"
	"testing"
)

func TestStrengthGoalModFullSymmetry(t *testing.T) {
	// Equal teams in every dimension → exactly 1.0
	got := strengthGoalModFull(60, 60, 60, 60)
	if math.Abs(got-1.0) > 0.001 {
		t.Errorf("equal teams: got %.4f, want 1.0000", got)
	}
}

func TestStrengthGoalModFullMidDominanceBeatsAttDominance(t *testing.T) {
	// Team A: high att, weak mid vs Team B: weak att, high mid. Defenses equal.
	// A: att=80, mid=30 vs B's def=50, mid=60  → B defends A
	modA := strengthGoalModFull(80, 30, 50, 60) // A attacks B
	// B: att=50, mid=80 vs A's def=50, mid=30  → A defends B
	modB := strengthGoalModFull(50, 80, 50, 30) // B attacks A

	if modB <= modA {
		t.Errorf("mid dominance should outperform att dominance: modB=%.4f modA=%.4f", modB, modA)
	}
}

func TestStrengthGoalModFullClampHigh(t *testing.T) {
	// Extreme advantage in both mid and att → clamped at 1.30
	got := strengthGoalModFull(99, 99, 1, 1)
	if math.Abs(got-1.30) > 0.001 {
		t.Errorf("extreme advantage: got %.4f, want 1.30", got)
	}
}

func TestStrengthGoalModFullClampLow(t *testing.T) {
	// Extreme disadvantage → clamped at 0.70
	got := strengthGoalModFull(1, 1, 99, 99)
	if math.Abs(got-0.70) > 0.001 {
		t.Errorf("extreme disadvantage: got %.4f, want 0.70", got)
	}
}

func TestStrengthGoalModFullEqualMidAttDefDelta(t *testing.T) {
	// Mid equal, only att vs def differs → same direction as strengthGoalMod
	got := strengthGoalModFull(70, 50, 50, 50)
	wantAttMod := strengthGoalMod(70, 50) // 1.12
	// midWeight = 0.50 → result = 0.50*2 * 1.12 = 1.12
	want := 0.50 * 2.0 * wantAttMod
	if math.Abs(got-want) > 0.005 {
		t.Errorf("equal mid: got %.4f, want %.4f", got, want)
	}
}

func TestStrengthGoalModFullMidGapBoostsScorer(t *testing.T) {
	// Identical att/def (both 60) but home has +30 mid advantage
	// midWeight = 0.50 + 30*0.003 = 0.59; attMod = 1.0; result = 1.18
	got := strengthGoalModFull(60, 80, 60, 50)
	want := clampFloat(0.50+30.0*0.003, 0.35, 0.65) * 2.0 * strengthGoalMod(60, 60)
	if math.Abs(got-want) > 0.005 {
		t.Errorf("mid +30 gap: got %.4f, want %.4f", got, want)
	}
}

func TestStrengthGoalModFullUsesExistingAttDefFormula(t *testing.T) {
	// Both mid equal → reduces to 2 * 0.50 * strengthGoalMod(att, def) = strengthGoalMod(att, def)
	cases := []struct{ att, def float64 }{
		{60, 50},
		{50, 60},
		{90, 50},
		{20, 80},
	}
	for _, c := range cases {
		got  := strengthGoalModFull(c.att, 50, c.def, 50) // equal mid
		want := strengthGoalMod(c.att, c.def)
		if math.Abs(got-want) > 0.005 {
			t.Errorf("equal mid att=%.0f def=%.0f: full=%.4f legacy=%.4f", c.att, c.def, got, want)
		}
	}
}
