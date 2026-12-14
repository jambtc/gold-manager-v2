package engine

import (
	"testing"
)

// SIP-0201: Effort Dinamico nel Tempo
// Formula: progress = min(1, (minute-60)/30); decay = progress * (1-freshness/100) * 0.50
// effectiveEffort = round(eff * (1 - decay)), floor 30.

func TestApplyEffortDecayNoDecayBefore60(t *testing.T) {
	cases := []struct{ minute, freshness, effort, want int }{
		{1, 80, 100, 100},
		{30, 50, 75, 75},
		{60, 10, 100, 100}, // exactly 60 → no decay
		{59, 0, 100, 100},  // 59' with 0% fresh → still no decay
	}
	for _, c := range cases {
		got := applyEffortDecay(c.effort, c.minute, c.freshness)
		if got != c.want {
			t.Errorf("applyEffortDecay(eff=%d, min=%d, fresh=%d) = %d, want %d",
				c.effort, c.minute, c.freshness, got, c.want)
		}
	}
}

func TestApplyEffortDecayFreshTeamMinimalImpact(t *testing.T) {
	// High freshness → very little decay even at minute 90
	got := applyEffortDecay(100, 90, 90)
	// decay = 1.0 * (1-0.90) * 0.50 = 0.05 → 95
	if got < 93 || got > 97 {
		t.Errorf("fresh team at 90': applyEffortDecay(100, 90, 90) = %d, want 93-97", got)
	}
}

func TestApplyEffortDecayAt80MinFresh40(t *testing.T) {
	// SIP-0201 example: ~79 (formula gives ~80 with calibrated coefficients)
	got := applyEffortDecay(100, 80, 40)
	// progress = (80-60)/30 = 0.667; fatigue = 0.60; decay = 0.667*0.60*0.50 = 0.20
	// effectiveEffort = round(100 * 0.80) = 80
	if got < 75 || got > 85 {
		t.Errorf("applyEffortDecay(100, 80, 40) = %d, want 75-85 (SIP-0201 example ~79)", got)
	}
}

func TestApplyEffortDecayFloor30(t *testing.T) {
	// Very exhausted team (fresh=0) at minute 90: decay=0.50 → eff=30 capped by floor
	got := applyEffortDecay(30, 90, 0)
	// round(30 * 0.50) = 15, clamped to 30
	if got != 30 {
		t.Errorf("applyEffortDecay(30, 90, 0) = %d, want 30 (floor)", got)
	}
}

func TestApplyEffortDecayMonotoneWithFatigue(t *testing.T) {
	// More fatigue (lower freshness) → more decay → lower effective effort
	prev := applyEffortDecay(100, 80, 100) // fresh team
	for fresh := 90; fresh >= 0; fresh -= 10 {
		cur := applyEffortDecay(100, 80, fresh)
		if cur > prev {
			t.Errorf("decay not monotone: fresh=%d gives eff=%d > prev=%d", fresh, cur, prev)
		}
		prev = cur
	}
}

func TestApplyEffortDecayGestazioneTatticaInteraction(t *testing.T) {
	// SIP-0199 cap first (lead=3 → eff capped at 60), then SIP-0201 decay
	declaredEffort := 100
	lead := 3
	minute := 80
	freshness := 40

	// Step 1: SIP-0199 gestione tattica
	afterGestione := effectiveEffort(declaredEffort, lead) // → 60
	if afterGestione != 60 {
		t.Fatalf("expected gestione tattica to cap at 60, got %d", afterGestione)
	}

	// Step 2: SIP-0201 decay
	final := applyEffortDecay(afterGestione, minute, freshness)
	// round(60 * 0.80) = 48
	if final < 40 || final > 56 {
		t.Errorf("combined gestione+decay: got %d, want 40-56", final)
	}
	if final > afterGestione {
		t.Errorf("decay must not increase effort: got %d > %d", final, afterGestione)
	}
}
