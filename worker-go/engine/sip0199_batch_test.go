package engine

// SIP-0199 batch simulation — verifica stabilità con i nuovi modificatori.
//
// Usa threshold=2.2 (valore reale da .env GM_GOAL_THRESHOLD=2.2).
// Simula 1000 match sintetici con att/def separati per squadra.
// Confronta distribuzione OLD (senza SIP-0199) vs NEW (con SIP-0199).
//
// Run: go test ./engine/... -run TestSIP0199 -v

import (
	"fmt"
	"math/rand"
	"testing"
)

type matchResult199 struct {
	home int
	away int
}

// simulateMatchOld: vecchio motore senza SIP-0199 (pressure cap fisso 1.95).
func simulateMatchOld(rng *rand.Rand, threshold float64) matchResult199 {
	homeScore, awayScore := 0, 0
	homeDangerous, awayDangerous := 0, 0

	for tick := 1; tick <= 90; tick++ {
		// pressure cumulativa, cap fisso 1.95
		homeRaw := 1.0 + float64(homeDangerous)*0.08
		awayRaw := 1.0 + float64(awayDangerous)*0.08
		if tick >= 60 {
			homeRaw += float64(tick-59) * 0.004
			awayRaw += float64(tick-59) * 0.004
		}
		homePressure := clampFloat(homeRaw, 1.0, 1.95)
		awayPressure := clampFloat(awayRaw, 1.0, 1.95)

		homeGW := threshold * 1.0 * homePressure // effort e tactic mod neutri
		awayGW := threshold * 1.0 * awayPressure
		homeGoalT := homeGW
		awayGoalT := homeGW + awayGW
		homeChanceEnd := awayGoalT + 4.5
		awayChanceEnd := homeChanceEnd + 4.5

		chance := rng.Float64() * 100.0
		switch {
		case chance < homeGoalT:
			homeScore++
		case chance < awayGoalT:
			awayScore++
		case chance < homeChanceEnd:
			homeDangerous++
		case chance < awayChanceEnd:
			awayDangerous++
		}
	}
	return matchResult199{homeScore, awayScore}
}

// simulateMatchSIP0199: nuovo motore con tutti i modificatori SIP-0199.
func simulateMatchSIP0199(rng *rand.Rand, threshold float64) matchResult199 {
	// parametri sintetici realistici
	homeAtt := 40.0 + rng.Float64()*30.0 // skill attaccanti home: 40-70
	homeDef := 40.0 + rng.Float64()*30.0 // skill difensori home: 40-70
	awayAtt := 40.0 + rng.Float64()*30.0
	awayDef := 40.0 + rng.Float64()*30.0

	homeFreshStart := 65 + rng.Intn(30) // freshness a inizio: 65-95
	awayFreshStart := 65 + rng.Intn(30)
	homeEffortDecl := []int{0, 25, 50, 75, 100}[rng.Intn(5)]
	awayEffortDecl := []int{0, 25, 50, 75, 100}[rng.Intn(5)]

	homeScore, awayScore := 0, 0
	homeFreshSpent := 0.0
	awayFreshSpent := 0.0
	homeDangerous, awayDangerous := 0, 0

	freshDrainPerTick := func(effort int) float64 {
		switch effort {
		case 0:
			return 0.12
		case 25:
			return 0.22
		case 75:
			return 0.48
		case 100:
			return 0.62
		default:
			return 0.36
		}
	}

	for tick := 1; tick <= 90; tick++ {
		homeAvgFresh := int(float64(homeFreshStart) - homeFreshSpent)
		if homeAvgFresh < 1 {
			homeAvgFresh = 1
		}
		awayAvgFresh := int(float64(awayFreshStart) - awayFreshSpent)
		if awayAvgFresh < 1 {
			awayAvgFresh = 1
		}

		// effectiveEffort (Gestione Tattica)
		homeEff := homeEffortDecl
		awayEff := awayEffortDecl
		if homeLead := homeScore - awayScore; homeLead >= 4 {
			if homeEff > 45 {
				homeEff = 45
			}
		} else if homeLead := homeScore - awayScore; homeLead >= 3 {
			if homeEff > 60 {
				homeEff = 60
			}
		}
		if awayLead := awayScore - homeScore; awayLead >= 4 {
			if awayEff > 45 {
				awayEff = 45
			}
		} else if awayLead := awayScore - homeScore; awayLead >= 3 {
			if awayEff > 60 {
				awayEff = 60
			}
		}

		homeFreshSpent += freshDrainPerTick(homeEff)
		awayFreshSpent += freshDrainPerTick(awayEff)

		// modificatori SIP-0199
		homeFreshMod := freshnessGoalMod(homeAvgFresh)
		awayFreshMod := freshnessGoalMod(awayAvgFresh)

		// att home vs def away, att away vs def home
		homeStrMod := clampFloat(1+(homeAtt-awayDef)*0.006, 0.82, 1.18)
		awayStrMod := clampFloat(1+(awayAtt-homeDef)*0.006, 0.82, 1.18)

		// pressure asimmetrica
		homeRaw := 1.0 + float64(homeDangerous)*0.08
		awayRaw := 1.0 + float64(awayDangerous)*0.08
		if tick >= 60 {
			homeRaw += float64(tick-59) * 0.004
			awayRaw += float64(tick-59) * 0.004
		}
		homePressure := clampFloat(homeRaw, 1.0, pressureAsymmetricCap(homeScore, awayScore))
		awayPressure := clampFloat(awayRaw, 1.0, pressureAsymmetricCap(awayScore, homeScore))

		homeEffMod := effortGoalMod(homeEff)
		awayEffMod := effortGoalMod(awayEff)

		homeGW := clampFloat(threshold*homeEffMod*homePressure*homeStrMod*homeFreshMod, 0, threshold*1.60)
		awayGW := clampFloat(threshold*awayEffMod*awayPressure*awayStrMod*awayFreshMod, 0, threshold*1.60)

		homeEventPaceMod := clampFloat(0.90+float64(homeEff)/100*0.20, 0.90, 1.10)
		awayEventPaceMod := clampFloat(0.90+float64(awayEff)/100*0.20, 0.90, 1.10)

		homeGoalT := homeGW
		awayGoalT := homeGW + awayGW
		homeChanceEnd := awayGoalT + 4.5*homeEventPaceMod
		awayChanceEnd := homeChanceEnd + 4.5*awayEventPaceMod

		chance := rng.Float64() * 100.0
		switch {
		case chance < homeGoalT:
			homeScore++
		case chance < awayGoalT:
			awayScore++
		case chance < homeChanceEnd:
			homeDangerous++
		case chance < awayChanceEnd:
			awayDangerous++
		}
	}
	return matchResult199{homeScore, awayScore}
}

type batchStats struct {
	avg          float64
	nilNilPct    float64
	sixPlusPct   float64
	fivePlusDiff float64
	blowout4Pct  float64
}

func runBatch(rng *rand.Rand, n int, threshold float64, fn func(*rand.Rand, float64) matchResult199) batchStats {
	totalGoals, nilNil, sixPlus, fivePlusDiff, blowout4 := 0, 0, 0, 0, 0
	for m := 0; m < n; m++ {
		r := fn(rng, threshold)
		total := r.home + r.away
		diff := r.home - r.away
		if diff < 0 {
			diff = -diff
		}
		totalGoals += total
		if total == 0 {
			nilNil++
		}
		if total >= 6 {
			sixPlus++
		}
		if diff >= 5 {
			fivePlusDiff++
		}
		if diff >= 4 {
			blowout4++
		}
	}
	f := float64(n)
	return batchStats{
		avg:          float64(totalGoals) / f,
		nilNilPct:    float64(nilNil) * 100 / f,
		sixPlusPct:   float64(sixPlus) * 100 / f,
		fivePlusDiff: float64(fivePlusDiff) * 100 / f,
		blowout4Pct:  float64(blowout4) * 100 / f,
	}
}

func TestSIP0199BatchSimulation(t *testing.T) {
	const matches = 1000
	// usa threshold=2.2, il valore reale da .env
	t.Setenv("GM_GOAL_THRESHOLD", "2.2")
	threshold := goalThresholdFromEnv()

	oldStats := runBatch(rand.New(rand.NewSource(199)), matches, threshold, simulateMatchOld)
	newStats := runBatch(rand.New(rand.NewSource(199)), matches, threshold, simulateMatchSIP0199)

	t.Logf("\n=== SIP-0199 Batch %d match  (threshold=%.1f) ===", matches, threshold)
	t.Logf("%-28s  %8s  %8s  %s", "Metrica", "OLD", "NEW", "Target SIP-0199")
	t.Logf("%-28s  %8.2f  %8.2f  %s", "Avg gol/partita", oldStats.avg, newStats.avg, "2.4–3.4 (real engine)")
	t.Logf("%-28s  %7.1f%%  %7.1f%%  %s", "0-0 rate", oldStats.nilNilPct, newStats.nilNilPct, "4%–12% (real engine)")
	t.Logf("%-28s  %7.1f%%  %7.1f%%  %s", "Match 6+ gol", oldStats.sixPlusPct, newStats.sixPlusPct, "<10%")
	t.Logf("%-28s  %7.1f%%  %7.1f%%  %s", "Scarto 5+ gol", oldStats.fivePlusDiff, newStats.fivePlusDiff, "<3%")
	t.Logf("%-28s  %7.1f%%  %7.1f%%  %s", "Blowout scarto 4+", oldStats.blowout4Pct, newStats.blowout4Pct, "miglioramento atteso")

	// assert: NEW non deve peggiorare i blowout rispetto a OLD
	if newStats.sixPlusPct > oldStats.sixPlusPct+5.0 {
		t.Errorf("REGRESS: match 6+ gol peggiora: old=%.1f%% new=%.1f%%", oldStats.sixPlusPct, newStats.sixPlusPct)
	}
	if newStats.blowout4Pct > oldStats.blowout4Pct+3.0 {
		t.Errorf("REGRESS: blowout 4+ peggiora: old=%.1f%% new=%.1f%%", oldStats.blowout4Pct, newStats.blowout4Pct)
	}
	if newStats.fivePlusDiff > oldStats.fivePlusDiff+2.0 {
		t.Errorf("REGRESS: scarto 5+ peggiora: old=%.1f%% new=%.1f%%", oldStats.fivePlusDiff, newStats.fivePlusDiff)
	}
}

// TestSIP0199GestazioneTatticaEffect — squadra avanti 3-0 al 45' segna meno nel 2° tempo.
func TestSIP0199GestazioneTatticaEffect(t *testing.T) {
	t.Setenv("GM_GOAL_THRESHOLD", "2.2")
	threshold := goalThresholdFromEnv()
	rng := rand.New(rand.NewSource(303))

	const matches = 500
	totalExtraGoals := 0

	for m := 0; m < matches; m++ {
		homeScore, awayScore := 3, 0
		homeFreshSpent := 20.0

		for tick := 46; tick <= 90; tick++ {
			homeAvgFresh := int(75.0 - homeFreshSpent)
			if homeAvgFresh < 1 {
				homeAvgFresh = 1
			}
			homeEff := 75
			if lead := homeScore - awayScore; lead >= 4 && homeEff > 45 {
				homeEff = 45
			} else if lead := homeScore - awayScore; lead >= 3 && homeEff > 60 {
				homeEff = 60
			}
			homeFreshSpent += 0.48

			homeFreshMod := freshnessGoalMod(homeAvgFresh)
			homePressure := clampFloat(1.0, 1.0, pressureAsymmetricCap(homeScore, awayScore))
			homeEffMod := effortGoalMod(homeEff)
			homeGW := clampFloat(threshold*homeEffMod*homePressure*homeFreshMod, 0, threshold*1.60)
			awayGW := threshold * 1.0 // away neutro

			chance := rng.Float64() * 100.0
			if chance < homeGW {
				homeScore++
			} else if chance < homeGW+awayGW {
				awayScore++
			}
		}
		totalExtraGoals += (homeScore - 3)
	}

	avgExtra := float64(totalExtraGoals) / float64(matches)
	t.Logf("Gestione Tattica: home avanti 3-0 → avg gol extra 2° tempo: %.2f (su %d match)", avgExtra, matches)

	if avgExtra > 2.5 {
		t.Errorf("FAIL: la squadra in vantaggio segna troppi gol extra: %.2f; want <= 2.5", avgExtra)
	}
}

// TestSIP0199StaminaCliffEffect — freshness <30 penalizza concretamente.
func TestSIP0199StaminaCliffEffect(t *testing.T) {
	modHigh := freshnessGoalMod(80)
	modLow := freshnessGoalMod(20)
	ratio := modHigh / modLow
	t.Logf("StaminaCliff: mod(80)=%.3f  mod(20)=%.3f  ratio=%.3f", modHigh, modLow, ratio)
	if ratio < 1.10 || ratio > 1.14 {
		t.Errorf("FAIL cliff ratio = %.3f; want [1.10, 1.14] after reduced freshness incidence", ratio)
	}
}

// TestSIP0199PressureNoCascade — pressure non esplode per chi è avanti.
func TestSIP0199PressureNoCascade(t *testing.T) {
	dangerous := 10
	bonus := 1.0 + float64(dangerous)*0.08 + float64(31)*0.004
	leading := clampFloat(bonus, 1.0, pressureAsymmetricCap(3, 0))
	losing := clampFloat(bonus, 1.0, pressureAsymmetricCap(0, 3))
	gap := losing / leading

	t.Logf("Pressure (10 events, min90): raw=%.3f  leading=%.3f  losing=%.3f  gap=%.2fx",
		bonus, leading, losing, gap)

	if leading > 1.03+0.001 {
		t.Errorf("FAIL leading cap = %.3f; want <= 1.03", leading)
	}
	if losing > 1.45+0.001 {
		t.Errorf("FAIL losing cap = %.3f; want <= 1.45", losing)
	}
	if gap < 1.30 {
		t.Errorf("FAIL pressure gap = %.2fx; want >= 1.30", gap)
	}
	t.Log(fmt.Sprintf("PressureNoCascade OK: gap=%.2fx", gap))
}
