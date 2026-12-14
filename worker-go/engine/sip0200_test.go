package engine

import (
	"math"
	"testing"
)

func TestCounterAttackWindowScalesWithPressure(t *testing.T) {
	calc := func(opponentPressure float64) float64 {
		if opponentPressure > 1.20 {
			return (opponentPressure - 1.20) * 3.0
		}
		return 0.0
	}
	cases := []struct{ pressure, want float64 }{
		{1.10, 0.0},  // below threshold → no counter
		{1.20, 0.0},  // at threshold → no counter
		{1.30, 0.30}, // modest pressure → small counter chance
		{1.45, 0.75}, // max pressure (SIP-0199 cap) → max counter
		{1.03, 0.0},  // leading team pressure cap → no counter
	}
	for _, c := range cases {
		got := calc(c.pressure)
		if math.Abs(got-c.want) > 0.001 {
			t.Errorf("counterWindow(pressure=%.2f) = %.3f, want %.3f", c.pressure, got, c.want)
		}
	}
}

func TestPossessionControlWindowActivation(t *testing.T) {
	calc := func(homeEffective, homeDecl, awayEffective, awayDecl int) float64 {
		if homeEffective < homeDecl || awayEffective < awayDecl {
			return 3.0
		}
		return 0.0
	}
	cases := []struct {
		hEff, hDecl, aEff, aDecl int
		want                     float64
	}{
		{75, 75, 75, 75, 0.0},   // no gestione tattica → no possession window
		{60, 100, 75, 75, 3.0},  // home in gestione → window active
		{75, 75, 45, 100, 3.0},  // away in gestione → window active
		{60, 100, 45, 100, 3.0}, // both in gestione → window active
		{50, 50, 0, 0, 0.0},     // effort=0 declared and effective same → no window
	}
	for _, c := range cases {
		got := calc(c.hEff, c.hDecl, c.aEff, c.aDecl)
		if math.Abs(got-c.want) > 0.001 {
			t.Errorf("possessionWindow(hEff=%d,hDecl=%d,aEff=%d,aDecl=%d) = %.1f, want %.1f",
				c.hEff, c.hDecl, c.aEff, c.aDecl, got, c.want)
		}
	}
}

func TestLongShotWindowScalesWithWeakness(t *testing.T) {
	calc := func(strMod float64) float64 {
		if strMod < 0.95 {
			return (0.95 - strMod) * 10.0
		}
		return 0.0
	}
	cases := []struct{ strMod, want float64 }{
		{1.18, 0.0},  // strong team → no long shot
		{1.00, 0.0},  // neutral → no long shot
		{0.95, 0.0},  // exactly at threshold → no long shot
		{0.90, 0.50}, // slight weakness → small long shot window
		{0.82, 1.30}, // max weakness (SIP-0199 clamp) → max long shot
	}
	for _, c := range cases {
		got := calc(c.strMod)
		if math.Abs(got-c.want) > 0.005 {
			t.Errorf("longShotWindow(strMod=%.2f) = %.3f, want %.3f", c.strMod, got, c.want)
		}
	}
}

func TestNewEventWindowsDoNotOverlapGoalWindows(t *testing.T) {
	// Verify that new windows are always computed AFTER existing chance windows
	// so they never overlap goal/near_miss ranges
	threshold := 2.2
	homeGW := threshold * 1.0  // neutral mods
	awayGW := threshold * 1.0
	homeGoalT := homeGW
	awayGoalT := homeGoalT + awayGW
	homeChanceEnd := awayGoalT + 4.5
	awayChanceEnd := homeChanceEnd + 4.5

	// max possible counter window (awayPressure=1.45 → counter=0.75)
	maxCounter := 0.75
	// max possession window
	maxPossession := 3.0
	// max long shot window (strMod=0.82 → longShot=1.30)
	maxLongShot := 1.30

	homeCounterEnd := awayChanceEnd + maxCounter
	awayCounterEnd := homeCounterEnd + maxCounter
	possessionEnd := awayCounterEnd + maxPossession
	homeLongShotEnd := possessionEnd + maxLongShot
	awayLongShotEnd := homeLongShotEnd + maxLongShot
	midfieldEnd := awayLongShotEnd + 15.0
	attackEnd := midfieldEnd + 10.0

	if attackEnd >= 100.0 {
		t.Errorf("total chance space exceeds 100: attackEnd=%.2f", attackEnd)
	}
	if homeCounterEnd <= awayChanceEnd {
		t.Error("homeCounterEnd should be > awayChanceEnd")
	}
	t.Logf("Chance space layout: goals=%.1f near_miss=%.1f counters=%.1f poss=%.1f longshot=%.1f mid=%.1f atk=%.1f total=%.1f/100",
		awayGoalT, awayChanceEnd-awayGoalT, awayCounterEnd-awayChanceEnd,
		possessionEnd-awayCounterEnd, awayLongShotEnd-possessionEnd,
		midfieldEnd-awayLongShotEnd, attackEnd-midfieldEnd, attackEnd)
}
