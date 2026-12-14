package engine

// SIP-0105: Set piece sequence validation.
//
// Tests that set piece probability distributions are coherent:
//   penalty:  ~74% goal, ~16% save, ~10% miss
//   freekick: ~20% goal, ~26% save, ~30% near_miss, ~24% cleared
//   corner:   ~16% goal, ~24% save, ~32% near_miss, ~28% cleared
//
// These mirror the probabilities in resolvePendingSetPiece (match.go).

import (
	"math/rand"
	"testing"
)

type setPieceOutcome struct {
	goal     int
	save     int
	nearMiss int
	cleared  int
	miss     int // penalty miss
}

// resolveSetPieceOutcomePure is a pure (DB-free) replica of the probability
// switch in resolvePendingSetPiece, for testing distribution only.
func resolveSetPieceOutcomePure(pieceType string, rng *rand.Rand) string {
	roll := rng.Float64()
	switch pieceType {
	case "penalty":
		switch {
		case roll < 0.74:
			return "goal"
		case roll < 0.90:
			return "gk_save"
		default:
			return "penalty_miss"
		}
	case "freekick":
		switch {
		case roll < 0.20:
			return "goal"
		case roll < 0.46:
			return "gk_save"
		case roll < 0.76:
			return "near_miss"
		default:
			return "attack_attempt" // cleared
		}
	case "corner":
		switch {
		case roll < 0.16:
			return "goal"
		case roll < 0.40:
			return "gk_save"
		case roll < 0.72:
			return "near_miss"
		default:
			return "attack_attempt" // cleared
		}
	}
	return "unknown"
}

func runSetPieceDistribution(pieceType string, n int, rng *rand.Rand) map[string]float64 {
	counts := map[string]int{}
	for i := 0; i < n; i++ {
		out := resolveSetPieceOutcomePure(pieceType, rng)
		counts[out]++
	}
	dist := map[string]float64{}
	for k, v := range counts {
		dist[k] = float64(v) * 100.0 / float64(n)
	}
	return dist
}

func TestSetPiecePenaltyDistribution(t *testing.T) {
	rng := rand.New(rand.NewSource(101))
	dist := runSetPieceDistribution("penalty", 10000, rng)

	goalPct := dist["goal"]
	savePct := dist["gk_save"]
	missPct := dist["penalty_miss"]

	t.Logf("Penalty: goal=%.1f%% save=%.1f%% miss=%.1f%%", goalPct, savePct, missPct)

	if goalPct < 68.0 || goalPct > 80.0 {
		t.Errorf("penalty goal rate = %.1f%%; want [68%%, 80%%] (target ~74%%)", goalPct)
	}
	if savePct < 10.0 || savePct > 22.0 {
		t.Errorf("penalty save rate = %.1f%%; want [10%%, 22%%] (target ~16%%)", savePct)
	}
	if missPct < 4.0 || missPct > 16.0 {
		t.Errorf("penalty miss rate = %.1f%%; want [4%%, 16%%] (target ~10%%)", missPct)
	}
	// Goal must be the most frequent outcome
	if goalPct < savePct || goalPct < missPct {
		t.Errorf("penalty: goal (%.1f%%) should be more frequent than save (%.1f%%) and miss (%.1f%%)", goalPct, savePct, missPct)
	}
}

func TestSetPieceFreekickDistribution(t *testing.T) {
	rng := rand.New(rand.NewSource(202))
	dist := runSetPieceDistribution("freekick", 10000, rng)

	goalPct := dist["goal"]
	savePct := dist["gk_save"]
	nearMissPct := dist["near_miss"]

	t.Logf("Freekick: goal=%.1f%% save=%.1f%% near_miss=%.1f%% cleared=%.1f%%",
		goalPct, savePct, nearMissPct, dist["attack_attempt"])

	if goalPct < 14.0 || goalPct > 26.0 {
		t.Errorf("freekick goal rate = %.1f%%; want [14%%, 26%%] (target ~20%%)", goalPct)
	}
	if savePct < 20.0 || savePct > 32.0 {
		t.Errorf("freekick save rate = %.1f%%; want [20%%, 32%%] (target ~26%%)", savePct)
	}
	if nearMissPct < 24.0 || nearMissPct > 36.0 {
		t.Errorf("freekick near_miss rate = %.1f%%; want [24%%, 36%%] (target ~30%%)", nearMissPct)
	}
	// Goal must never be the most frequent outcome for a freekick
	if goalPct > nearMissPct {
		t.Errorf("freekick: goal (%.1f%%) should not exceed near_miss (%.1f%%)", goalPct, nearMissPct)
	}
}

func TestSetPieceCornerDistribution(t *testing.T) {
	rng := rand.New(rand.NewSource(303))
	dist := runSetPieceDistribution("corner", 10000, rng)

	goalPct := dist["goal"]
	savePct := dist["gk_save"]
	nearMissPct := dist["near_miss"]
	clearedPct := dist["attack_attempt"]

	t.Logf("Corner: goal=%.1f%% save=%.1f%% near_miss=%.1f%% cleared=%.1f%%",
		goalPct, savePct, nearMissPct, clearedPct)

	if goalPct < 10.0 || goalPct > 22.0 {
		t.Errorf("corner goal rate = %.1f%%; want [10%%, 22%%] (target ~16%%)", goalPct)
	}
	if savePct < 18.0 || savePct > 30.0 {
		t.Errorf("corner save rate = %.1f%%; want [18%%, 30%%] (target ~24%%)", savePct)
	}
	if nearMissPct < 26.0 || nearMissPct > 38.0 {
		t.Errorf("corner near_miss rate = %.1f%%; want [26%%, 38%%] (target ~32%%)", nearMissPct)
	}
	// Corner should NOT produce a goal more often than near_miss
	if goalPct >= nearMissPct {
		t.Errorf("corner: goal (%.1f%%) should be less frequent than near_miss (%.1f%%)", goalPct, nearMissPct)
	}
}

func TestSetPieceOutcomesAreCoherent(t *testing.T) {
	// All set piece types must produce a defined outcome (no "unknown")
	rng := rand.New(rand.NewSource(999))
	for _, pieceType := range []string{"penalty", "freekick", "corner"} {
		for i := 0; i < 1000; i++ {
			out := resolveSetPieceOutcomePure(pieceType, rng)
			if out == "unknown" {
				t.Errorf("resolveSetPieceOutcome(%q) returned unknown on iteration %d", pieceType, i)
			}
		}
	}
}

func TestSetPiecePenaltyGoalIsAlwaysPossible(t *testing.T) {
	// With a fixed roll below 0.74, penalty must return goal
	rng := rand.New(rand.NewSource(0))
	found := false
	for i := 0; i < 1000; i++ {
		if resolveSetPieceOutcomePure("penalty", rng) == "goal" {
			found = true
			break
		}
	}
	if !found {
		t.Error("penalty goal never produced in 1000 trials")
	}
}
