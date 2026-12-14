package engine

import (
	"math"
	"math/rand"
	"testing"
)

func TestPressureAsymmetricCap(t *testing.T) {
	cases := []struct {
		self, opp int
		wantCap   float64
	}{
		{0, 2, 1.45}, // losing 2+ → 1.45
		{0, 3, 1.45}, // losing 3+ → 1.45
		{1, 3, 1.45}, // losing 2 → 1.45
		{1, 2, 1.30}, // losing 1 → 1.30
		{2, 3, 1.30}, // losing 1 → 1.30
		{0, 1, 1.30}, // losing 1 → 1.30
		{0, 0, 1.18}, // draw → 1.18
		{1, 0, 1.08}, // winning 1 → 1.08
		{2, 0, 1.03}, // winning 2+ → 1.03
		{5, 1, 1.03}, // winning 4 → 1.03
	}
	for _, c := range cases {
		got := pressureAsymmetricCap(c.self, c.opp)
		if math.Abs(got-c.wantCap) > 0.001 {
			t.Errorf("pressureAsymmetricCap(%d,%d) = %.3f, want %.3f", c.self, c.opp, got, c.wantCap)
		}
	}
}

func TestFreshnessGoalMod(t *testing.T) {
	cases := []struct {
		freshness int
		want      float64
		tolerance float64
	}{
		{100, 1.04, 0.001},
		{50, 0.96, 0.001},  // exact boundary
		{49, 0.957, 0.005}, // just into medium band
		{30, 0.90, 0.001},  // exact lower boundary
		{29, 0.90, 0.001},  // cliff floor
		{0, 0.90, 0.001},   // cliff floor
		{15, 0.90, 0.001},  // cliff floor
		{75, 1.00, 0.005},  // mid-high
	}
	for _, c := range cases {
		got := freshnessGoalMod(c.freshness)
		if math.Abs(got-c.want) > c.tolerance {
			t.Errorf("freshnessGoalMod(%d) = %.4f, want %.4f (±%.4f)", c.freshness, got, c.want, c.tolerance)
		}
	}
}

func TestEffectiveEffortConservation(t *testing.T) {
	cases := []struct{ effort, lead, want int }{
		{100, 4, 45},   // 4 goal lead → cap 45
		{100, 3, 60},   // 3 goal lead → cap 60
		{50, 3, 50},    // effort already below cap → unchanged
		{100, 2, 100},  // only 2 goal lead → no cap
		{100, 0, 100},  // draw → no cap
		{100, -1, 100}, // losing → no cap
		{45, 4, 45},    // exactly at cap 45
		{44, 4, 44},    // below cap 45 → unchanged
		{150, 0, 100},  // clamp declared effort
		{-10, 0, 0},    // clamp declared effort
	}
	for _, c := range cases {
		got := effectiveEffort(c.effort, c.lead)
		if got != c.want {
			t.Errorf("effectiveEffort(effort=%d, lead=%d) = %d, want %d", c.effort, c.lead, got, c.want)
		}
	}
}

func TestStrengthGoalModClamp(t *testing.T) {
	cases := []struct{ att, def, want float64 }{
		{60, 50, 1.06},
		{50, 60, 0.94},
		{90, 50, 1.18}, // clamped at 1.18
		{20, 80, 0.82}, // clamped at 0.82
		{50, 50, 1.00}, // equal
	}
	for _, c := range cases {
		got := strengthGoalMod(c.att, c.def)
		if math.Abs(got-c.want) > 0.005 {
			t.Errorf("strengthGoalMod(att=%.0f,def=%.0f) = %.4f, want %.4f", c.att, c.def, got, c.want)
		}
	}
}

func TestEventPaceMod(t *testing.T) {
	cases := []struct {
		eff  int
		want float64
	}{
		{0, 0.90},
		{45, 0.99},
		{60, 1.02},
		{100, 1.10},
		{50, 1.00},
	}
	for _, c := range cases {
		got := eventPaceMod(c.eff)
		if math.Abs(got-c.want) > 0.005 {
			t.Errorf("eventPaceMod(%d) = %.4f, want %.4f", c.eff, got, c.want)
		}
	}
}

func TestNormalizedZoneRoleSupportsCurrentLegacyAndStoredDisplay(t *testing.T) {
	cases := []struct {
		zone int
		want string
	}{
		{10, "GK"},   // current GK
		{64, "GK"},   // display GK
		{1009, "FW"}, // stored display legacy row 2 => current attacking row 9
		{1032, "MF"}, // stored display legacy row 5 => current midfield row 6
		{1051, "DF"}, // stored display legacy row 8 => current defensive row 3
		{92, "FW"},   // current row 9
		{62, "MF"},   // current row 6
		{32, "DF"},   // current row 3
	}
	for _, c := range cases {
		got := normalizedZoneRole(c.zone)
		if got != c.want {
			t.Errorf("normalizedZoneRole(%d) = %s, want %s", c.zone, got, c.want)
		}
	}
}

func TestRoleFitForZoneHardPenalizesGoalkeeperOutfield(t *testing.T) {
	if got := roleFitForZone("GK", "FW"); math.Abs(got-0.18) > 0.001 {
		t.Errorf("roleFitForZone(GK, FW) = %.3f, want 0.180", got)
	}
	if got := roleFitForZone("DF", "DF"); math.Abs(got-1.0) > 0.001 {
		t.Errorf("roleFitForZone(DF, DF) = %.3f, want 1.000", got)
	}
}

func TestReadinessMod(t *testing.T) {
	if got := readinessMod(100, 100, 100); math.Abs(got-1.0) > 0.001 {
		t.Errorf("readinessMod(100,100,100) = %.3f, want 1.000", got)
	}
	if got := readinessMod(0, 0, 0); got >= 1.0 || got <= 0.50 {
		t.Errorf("readinessMod(0,0,0) = %.3f, want between 0.50 and 1.00", got)
	}
}

func TestScorerRoleDistributionBoundaries(t *testing.T) {
	cases := []struct {
		roll int
		want string
	}{
		{0, "FW"}, {59, "FW"},
		{60, "MF"}, {89, "MF"},
		{90, "DF"}, {99, "DF"},
	}
	for _, tc := range cases {
		if got := scorerRoleFromRoll(tc.roll); got != tc.want {
			t.Errorf("scorerRoleFromRoll(%d) = %s, want %s", tc.roll, got, tc.want)
		}
	}
}

func TestPickLineupPlayerExcludingNeverReturnsTakerOrGoalkeeper(t *testing.T) {
	players := []lineupPlayer{
		{ID: 10, Name: "Corner Taker", Position: "MF"},
		{ID: 11, Name: "Header Target", Position: "DF"},
	}
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 50; i++ {
		id, name := pickLineupPlayerExcluding(rng, players, 10)
		if id != 11 || name != "Header Target" {
			t.Fatalf("picked id=%d name=%q, want only non-taker target", id, name)
		}
	}
}

func TestSip0199SyntheticBatch100(t *testing.T) {
	t.Setenv("GM_GOAL_THRESHOLD", "2.2")
	base := goalThresholdFromEnv()
	rng := rand.New(rand.NewSource(199))

	totalGoals := 0
	nilNil := 0
	blowouts := 0
	maxGoals := 0

	for match := 0; match < 100; match++ {
		home, away := 0, 0
		homeAtt := 45.0 + rng.Float64()*25.0
		homeDef := 45.0 + rng.Float64()*25.0
		awayAtt := 45.0 + rng.Float64()*25.0
		awayDef := 45.0 + rng.Float64()*25.0
		homeFresh := 55 + rng.Intn(41)
		awayFresh := 55 + rng.Intn(41)
		homeEffort := []int{25, 50, 75, 100}[rng.Intn(4)]
		awayEffort := []int{25, 50, 75, 100}[rng.Intn(4)]

		for minute := 1; minute <= 90; minute++ {
			homeLead := home - away
			awayLead := away - home
			homeEff := effectiveEffort(homeEffort, homeLead)
			awayEff := effectiveEffort(awayEffort, awayLead)

			homeWindow := base *
				effortGoalMod(homeEff) *
				eventPaceMod(homeEff) *
				strengthGoalMod(homeAtt, awayDef) *
				freshnessGoalMod(homeFresh)
			awayWindow := base *
				effortGoalMod(awayEff) *
				eventPaceMod(awayEff) *
				strengthGoalMod(awayAtt, homeDef) *
				freshnessGoalMod(awayFresh)

			chance := rng.Float64() * 100.0
			switch {
			case chance < homeWindow:
				home++
			case chance < homeWindow+awayWindow:
				away++
			}

			if minute%10 == 0 {
				homeFresh = max(20, homeFresh-1)
				awayFresh = max(20, awayFresh-1)
			}
		}

		goals := home + away
		totalGoals += goals
		if goals == 0 {
			nilNil++
		}
		if goals > maxGoals {
			maxGoals = goals
		}
		if math.Abs(float64(home-away)) >= 5 {
			blowouts++
		}
	}

	avgGoals := float64(totalGoals) / 100.0
	t.Logf("SIP-0199 synthetic batch 100: avg=%.2f 0-0=%d%% blowouts=%d%% maxGoals=%d",
		avgGoals, nilNil, blowouts, maxGoals)

	if avgGoals < 2.0 || avgGoals > 7.0 {
		t.Errorf("avg goals/match = %.2f; want [2.0, 7.0]", avgGoals)
	}
	if nilNil > 12 {
		t.Errorf("0-0 rate = %d%%; want <= 12%%", nilNil)
	}
	if blowouts > 12 {
		t.Errorf("blowout rate = %d%%; want <= 12%%", blowouts)
	}
	if maxGoals > 12 {
		t.Errorf("max goals = %d; want <= 12", maxGoals)
	}
}
