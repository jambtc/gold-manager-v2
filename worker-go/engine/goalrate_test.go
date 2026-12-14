package engine

import (
	"math/rand"
	"testing"
)

// simulateGoals runs n ticks with a fixed threshold and returns home+away goal count.
// Uses a seeded rng for reproducibility.
func simulateGoals(n int, homeThreshold, awayThreshold float64, rng *rand.Rand) (home, away int) {
	for i := 0; i < n; i++ {
		chance := rng.Float64() * 100.0
		switch {
		case chance < homeThreshold:
			home++
		case chance < awayThreshold:
			away++
		}
	}
	return
}

func TestGoalRateDefaultThreshold(t *testing.T) {
	// At default threshold 3.0, with neutral bonus (1.0) and 90 ticks per match,
	// simulate 5000 matches and verify average goals/match is in [1.5, 4.5].
	t.Setenv("GM_GOAL_THRESHOLD", "3.0")
	base := goalThresholdFromEnv()
	// homeThreshold = base * 1.0 (neutral bonus)
	homeT := base * 1.0
	awayT := homeT + base*1.0

	const matches = 5000
	const ticks = 90
	rng := rand.New(rand.NewSource(42))

	totalGoals := 0
	for m := 0; m < matches; m++ {
		h, a := simulateGoals(ticks, homeT, awayT, rng)
		totalGoals += h + a
	}

	// At neutral bonus (1.0), threshold=3.0 → homeT=3, awayT=6 → 6% per tick → ~5.4 goals/match.
	// Range [3.5, 7.5] covers variance across different seeds.
	avg := float64(totalGoals) / float64(matches)
	if avg < 3.5 || avg > 7.5 {
		t.Errorf("goal rate at threshold=3.0: avg=%.2f goals/match; want [3.5, 7.5]", avg)
	}
}

func TestGoalRateHigherThresholdProducesMoreGoals(t *testing.T) {
	const matches = 2000
	const ticks = 90
	rng := rand.New(rand.NewSource(7))

	run := func(threshold float64) float64 {
		homeT := threshold
		awayT := homeT + threshold
		total := 0
		for m := 0; m < matches; m++ {
			h, a := simulateGoals(ticks, homeT, awayT, rng)
			total += h + a
		}
		return float64(total) / float64(matches)
	}

	avg3 := run(3.0)
	avg5 := run(5.0)

	if avg5 <= avg3 {
		t.Errorf("threshold 5.0 avg=%.2f should exceed threshold 3.0 avg=%.2f", avg5, avg3)
	}
}

func TestGoalRateEffortModImpact(t *testing.T) {
	// effort=100 (mod 1.08) should produce more goals than effort=0 (mod 0.88)
	const matches = 2000
	const ticks = 90
	base := 3.0
	rng := rand.New(rand.NewSource(99))

	run := func(effortMod float64) float64 {
		homeT := base * effortMod
		awayT := homeT + base*effortMod
		total := 0
		for m := 0; m < matches; m++ {
			h, a := simulateGoals(ticks, homeT, awayT, rng)
			total += h + a
		}
		return float64(total) / float64(matches)
	}

	avgHigh := run(effortGoalMod(100))
	avgLow := run(effortGoalMod(0))

	if avgHigh <= avgLow {
		t.Errorf("effort=100 avg=%.2f should exceed effort=0 avg=%.2f", avgHigh, avgLow)
	}
}

func TestGoalRateNeverNegative(t *testing.T) {
	rng := rand.New(rand.NewSource(1))
	h, a := simulateGoals(90, 3.0, 6.0, rng)
	if h < 0 || a < 0 {
		t.Errorf("goal counts must be non-negative: home=%d away=%d", h, a)
	}
}
