package engine

import (
	"math"
	"testing"
)

func TestCappedTalentBonus(t *testing.T) {
	if got := cappedTalentBonus(0, 0.03, 0.09); got != 0 {
		t.Fatalf("level 0 bonus = %v; want 0", got)
	}
	if got := cappedTalentBonus(1, 0.03, 0.09); math.Abs(got-0.03) > 1e-9 {
		t.Fatalf("level 1 bonus = %v; want 0.03", got)
	}
	if got := cappedTalentBonus(3, 0.03, 0.09); math.Abs(got-0.09) > 1e-9 {
		t.Fatalf("level 3 bonus = %v; want 0.09", got)
	}
	// Cap enforced: a hypothetical level 5 cannot exceed the cap.
	if got := cappedTalentBonus(5, 0.03, 0.09); got != 0.09 {
		t.Fatalf("level 5 bonus = %v; want capped 0.09", got)
	}
}

func TestDuelWinProbSymmetryAndMonotonic(t *testing.T) {
	if got := duelWinProb(100, 100); math.Abs(got-0.5) > 1e-9 {
		t.Fatalf("equal forces win prob = %v; want 0.5", got)
	}
	if duelWinProb(120, 100) <= 0.5 {
		t.Fatal("stronger attacker should win more than half the time")
	}
	if duelWinProb(100, 120) >= 0.5 {
		t.Fatal("weaker attacker should win less than half the time")
	}
	// Complementary: P(a beats b) + P(b beats a) == 1.
	if s := duelWinProb(130, 90) + duelWinProb(90, 130); math.Abs(s-1) > 1e-9 {
		t.Fatalf("win probs not complementary: %v", s)
	}
}

func TestAttackDuelDecisiveTalent(t *testing.T) {
	margin := 0.04

	// Dribbling: attacker won; +9% lifted the odds by ~0.041 (>= margin) → credited.
	if got := attackDuelDecisiveTalent(true, 3, 0, 109, 100, 100, 100, margin); got != "dribbling" {
		t.Fatalf("decisive dribbling = %q; want dribbling", got)
	}
	// Won but the talent barely moved the odds → not credited.
	if got := attackDuelDecisiveTalent(true, 1, 0, 101, 100, 100, 100, margin); got != "" {
		t.Fatalf("marginal dribbling = %q; want empty", got)
	}
	// No talent → never credited.
	if got := attackDuelDecisiveTalent(true, 0, 0, 100, 100, 100, 100, margin); got != "" {
		t.Fatalf("no talent = %q; want empty", got)
	}
	// Marcatura: attacker lost; without marking he would likely have won → credited.
	if got := attackDuelDecisiveTalent(false, 0, 3, 100, 100, 109, 100, margin); got != "marcatura" {
		t.Fatalf("decisive marcatura = %q; want marcatura", got)
	}
	// Attacker lost but marking was not the reason (no marking talent) → empty.
	if got := attackDuelDecisiveTalent(false, 0, 0, 100, 100, 100, 100, margin); got != "" {
		t.Fatalf("loss without marking = %q; want empty", got)
	}
}

func TestOpenPlayHeadingBonus(t *testing.T) {
	p := defaultTalentParams()
	// Cross-oriented (crBonus >= attScore), net +3 → capped 0.09.
	if got := openPlayHeadingBonus(3, 0, 60, 50, p); math.Abs(got-0.09) > 1e-9 {
		t.Fatalf("cross-oriented net3 heading = %v; want 0.09", got)
	}
	// Net +1 → 0.03.
	if got := openPlayHeadingBonus(1, 0, 60, 50, p); math.Abs(got-0.03) > 1e-9 {
		t.Fatalf("net1 heading = %v; want 0.03", got)
	}
	// Not cross-oriented (crBonus < attScore) → no aerial bonus.
	if got := openPlayHeadingBonus(3, 0, 40, 50, p); got != 0 {
		t.Fatalf("non-cross heading = %v; want 0", got)
	}
	// Defender heads better (net <= 0) → no bonus.
	if got := openPlayHeadingBonus(1, 2, 60, 50, p); got != 0 {
		t.Fatalf("net<=0 heading = %v; want 0", got)
	}
}
