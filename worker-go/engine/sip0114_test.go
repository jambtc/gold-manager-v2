package engine

import "testing"

// ── headingCornerGoalThreshold ────────────────────────────────────────────────

func TestHeadingCorner_NoTalent_BaseThreshold(t *testing.T) {
	got := headingCornerGoalThreshold(0, 0)
	if got != 0.16 {
		t.Errorf("no talent: want 0.16, got %.4f", got)
	}
}

func TestHeadingCorner_AttLevel3_Def0_MaxBonus(t *testing.T) {
	got := headingCornerGoalThreshold(3, 0)
	// 0.16 + 3*0.02 = 0.22
	if got != 0.22 {
		t.Errorf("att3/def0: want 0.22, got %.4f", got)
	}
}

func TestHeadingCorner_Att0_DefLevel3_MaxPenalty(t *testing.T) {
	got := headingCornerGoalThreshold(0, 3)
	// 0.16 - 3*0.02 = 0.10
	if got != 0.10 {
		t.Errorf("att0/def3: want 0.10, got %.4f", got)
	}
}

func TestHeadingCorner_ClampHigh(t *testing.T) {
	// Even with extreme values, threshold capped at 0.24
	got := headingCornerGoalThreshold(100, 0)
	if got != 0.24 {
		t.Errorf("clamp high: want 0.24, got %.4f", got)
	}
}

func TestHeadingCorner_ClampLow(t *testing.T) {
	// Even with extreme deficit, threshold floor at 0.08
	got := headingCornerGoalThreshold(0, 100)
	if got != 0.08 {
		t.Errorf("clamp low: want 0.08, got %.4f", got)
	}
}

func TestHeadingCorner_EqualLevels_BaseThreshold(t *testing.T) {
	for _, lvl := range []int{1, 2, 3} {
		got := headingCornerGoalThreshold(lvl, lvl)
		if got != 0.16 {
			t.Errorf("equal level %d: want 0.16, got %.4f", lvl, got)
		}
	}
}

func TestHeadingCorner_AttackAdvantageRaisesThreshold(t *testing.T) {
	base := headingCornerGoalThreshold(0, 0)
	withBonus := headingCornerGoalThreshold(2, 0)
	if withBonus <= base {
		t.Errorf("att advantage should raise threshold: %.4f <= %.4f", withBonus, base)
	}
}

func TestHeadingCorner_DefAdvantageReducesThreshold(t *testing.T) {
	base := headingCornerGoalThreshold(0, 0)
	withPenalty := headingCornerGoalThreshold(0, 2)
	if withPenalty >= base {
		t.Errorf("def advantage should lower threshold: %.4f >= %.4f", withPenalty, base)
	}
}
