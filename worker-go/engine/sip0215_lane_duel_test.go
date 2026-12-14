package engine

import (
	"math/rand"
	"testing"
)

// SIP-0215: lane selection + per-lane attack duel wired into the 3-phase engine.

func TestLaneValueV2(t *testing.T) {
	band := laneStrengthV2{L: 10, C: 20, R: 30}
	if laneValueV2(band, "l") != 10 || laneValueV2(band, "r") != 30 || laneValueV2(band, "c") != 20 {
		t.Fatalf("laneValueV2 mapping wrong: %+v", band)
	}
	if laneValueV2(band, "x") != 20 { // unknown → center
		t.Fatalf("unknown lane must fall back to center")
	}
}

func matchupWithMidProbabilities(l, c, r float64) strengthV2LaneMatchup {
	return strengthV2LaneMatchup{
		Mid: map[string]strengthV2LaneDuel{
			"l": {SelectionProbability: l},
			"c": {SelectionProbability: c},
			"r": {SelectionProbability: r},
		},
	}
}

func TestSelectAttackLane_DeterministicWhenSingleLane(t *testing.T) {
	rng := rand.New(rand.NewSource(1))
	left := matchupWithMidProbabilities(100, 0, 0)
	right := matchupWithMidProbabilities(0, 0, 100)
	for i := 0; i < 200; i++ {
		if selectAttackLane(rng, left) != "l" {
			t.Fatalf("100%% left must always pick l")
		}
		if selectAttackLane(rng, right) != "r" {
			t.Fatalf("100%% right must always pick r")
		}
	}
}

func TestSelectAttackLane_FollowsDistribution(t *testing.T) {
	rng := rand.New(rand.NewSource(42))
	m := matchupWithMidProbabilities(20, 60, 20)
	counts := map[string]int{}
	const n = 20000
	for i := 0; i < n; i++ {
		counts[selectAttackLane(rng, m)]++
	}
	// center should dominate (~60%), sides ~20% each — allow generous tolerance.
	if counts["c"] < counts["l"] || counts["c"] < counts["r"] {
		t.Fatalf("center should be picked most: %+v", counts)
	}
	cShare := float64(counts["c"]) / float64(n)
	if cShare < 0.50 || cShare > 0.70 {
		t.Fatalf("center share %.2f out of expected ~0.60", cShare)
	}
}

func laneDuel(att, def float64) strengthV2LaneDuel {
	return strengthV2LaneDuel{DefendingLane: "c", Attacking: att, Defending: def}
}

func laneWinRate(t *testing.T, duelData strengthV2LaneDuel, defMid float64, atk, def tickStrength, atkTac, defTac teamTactics, backfire bool) float64 {
	rng := rand.New(rand.NewSource(7))
	wins := 0
	const n = 4000
	for i := 0; i < n; i++ {
		if w, _ := resolveLaneAttackDuel(rng, duelData, defMid, atkTac, defTac, atk, def, 1.0, 1.0, 50, 50, backfire); w {
			wins++
		}
	}
	return float64(wins) / float64(n)
}

func TestResolveLaneAttackDuel_StrongLaneWins(t *testing.T) {
	strong := laneWinRate(t, laneDuel(90, 20), 0, tickStrength{}, tickStrength{}, teamTactics{}, teamTactics{}, false)
	weak := laneWinRate(t, laneDuel(20, 90), 0, tickStrength{}, tickStrength{}, teamTactics{}, teamTactics{}, false)
	if strong < 0.75 {
		t.Fatalf("dominant attack lane should win often, got %.2f", strong)
	}
	if weak > 0.25 {
		t.Fatalf("dominated attack lane should rarely win, got %.2f", weak)
	}
}

func TestResolveLaneAttackDuel_MarcaturaStrengthensDefence(t *testing.T) {
	base := laneWinRate(t, laneDuel(55, 50), 0, tickStrength{}, tickStrength{}, teamTactics{}, teamTactics{}, false)
	withMark := laneWinRate(t, laneDuel(55, 50), 0, tickStrength{}, tickStrength{Marcatura: 3}, teamTactics{}, teamTactics{}, false)
	if withMark >= base {
		t.Fatalf("marcatura should lower attack win rate: base %.2f vs %.2f", base, withMark)
	}
}

func TestResolveLaneAttackDuel_OffsideBackfireHelpsAttack(t *testing.T) {
	base := laneWinRate(t, laneDuel(50, 50), 0, tickStrength{}, tickStrength{}, teamTactics{}, teamTactics{}, false)
	withBackfire := laneWinRate(t, laneDuel(50, 50), 0, tickStrength{}, tickStrength{}, teamTactics{}, teamTactics{}, true)
	if withBackfire <= base {
		t.Fatalf("offside backfire should raise attack win rate: base %.2f vs %.2f", base, withBackfire)
	}
}
