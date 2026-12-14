package engine

import "testing"

func TestDecisiveShotTalent(t *testing.T) {
	atk := tickStrength{Finalizzazione: 3, Freddezza: 0}
	if got := decisiveShotTalent(true, 0.95, 1, 100, 112, 105, 105, atk, tickStrength{}); got != "finalizzazione" {
		t.Fatalf("decisive finishing = %q; want finalizzazione", got)
	}
	def := tickStrength{Riflessi: 3}
	if got := decisiveShotTalent(false, 1, 1, 100, 100, 90, 100.8, tickStrength{}, def); got != "riflessi" {
		t.Fatalf("decisive reflex = %q; want riflessi", got)
	}
	composed := tickStrength{Freddezza: 3}
	if got := decisiveShotTalent(true, 1, 1, 100, 106, 105, 105, composed, tickStrength{}); got != "freddezza" {
		t.Fatalf("decisive composure = %q; want freddezza", got)
	}
}

func TestFreeKickTalentsMoveThresholds(t *testing.T) {
	baseGoal, _ := freeKickTalentThresholds(0, 0, 0)
	setPieceGoal, _ := freeKickTalentThresholds(0, 0, 3)
	reflexGoal, reflexSave := freeKickTalentThresholds(3, 0, 0)
	if setPieceGoal <= baseGoal {
		t.Fatalf("set-piece talent did not raise goal chance: %.3f <= %.3f", setPieceGoal, baseGoal)
	}
	if reflexGoal >= baseGoal || reflexSave-reflexGoal <= 0.26 {
		t.Fatalf("reflex talent did not improve save window: goal=%.3f save=%.3f", reflexGoal, reflexSave)
	}
}

func TestCornerTalentsMoveGoalThreshold(t *testing.T) {
	base := cornerTalentGoalThreshold(0, 0, 0)
	if got := cornerTalentGoalThreshold(3, 0, 3); got <= base {
		t.Fatalf("heading + set-piece did not raise corner goal chance: %.3f <= %.3f", got, base)
	}
	if got := cornerTalentGoalThreshold(0, 3, 0); got >= base {
		t.Fatalf("defensive heading did not lower corner goal chance: %.3f >= %.3f", got, base)
	}
}

func TestCanonicalActionTalentCatalog(t *testing.T) {
	want := map[string]bool{
		"creativita": true, "dribbling": true, "velocita": true, "visione": true,
		"marcatura": true, "riflessi": true, "finalizzazione": true, "freddezza": true,
		"calci_piazzati": true, "colpo_di_testa": true,
	}
	if len(canonicalActionTalents) != len(want) {
		t.Fatalf("canonical talents = %d; want %d", len(canonicalActionTalents), len(want))
	}
	for _, code := range canonicalActionTalents {
		if !want[code] {
			t.Fatalf("unexpected canonical talent %q", code)
		}
	}
	for _, legacy := range []string{"leadership", "resistenza", "tenacia", "disciplina"} {
		if want[legacy] {
			t.Fatalf("legacy character code %q must not be a talent", legacy)
		}
	}
}

func TestTalentZoneRelevance(t *testing.T) {
	cases := []struct {
		code string
		zone int
		want bool
	}{
		{"riflessi", 10, true}, {"riflessi", 92, false},
		{"marcatura", 32, true}, {"marcatura", 82, false},
		{"finalizzazione", 92, true}, {"finalizzazione", 32, false},
		{"velocita", 52, true}, {"calci_piazzati", 82, true},
		{"colpo_di_testa", 10, false},
		// Stored display cell 1004 is top-center attack, while 1060 is deep defence.
		{"finalizzazione", 1004, true}, {"finalizzazione", 1060, false},
	}
	for _, tc := range cases {
		if got := talentZoneRelevant(tc.code, tc.zone); got != tc.want {
			t.Errorf("talentZoneRelevant(%q,%d) = %v; want %v", tc.code, tc.zone, got, tc.want)
		}
	}
}
