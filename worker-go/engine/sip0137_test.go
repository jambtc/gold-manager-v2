package engine

import (
	"math"
	"math/rand"
	"testing"

	"gold-manager-worker/models"
)

// ── possession percentage calculation ────────────────────────────────────────

func TestPossessionPct_EqualTicks(t *testing.T) {
	state := models.MatchState{HomePossessionTicks: 30, AwayPossessionTicks: 30}
	home, away := possessionPct(state)
	if home != 50 || away != 50 {
		t.Errorf("equal ticks: want 50/50, got %d/%d", home, away)
	}
}

func TestPossessionPct_ZeroTicks_Fallback(t *testing.T) {
	state := models.MatchState{HomePossessionTicks: 0, AwayPossessionTicks: 0}
	home, away := possessionPct(state)
	if home != 50 || away != 50 {
		t.Errorf("zero ticks fallback: want 50/50, got %d/%d", home, away)
	}
}

func TestPossessionPct_SumsTo100(t *testing.T) {
	cases := [][2]int{{10, 90}, {1, 99}, {55, 45}, {33, 67}, {17, 83}}
	for _, c := range cases {
		state := models.MatchState{HomePossessionTicks: c[0], AwayPossessionTicks: c[1]}
		home, away := possessionPct(state)
		if home+away != 100 {
			t.Errorf("ticks %d/%d: home+away=%d+%d=%d, want 100", c[0], c[1], home, away, home+away)
		}
	}
}

func TestPossessionPct_DominantHome(t *testing.T) {
	state := models.MatchState{HomePossessionTicks: 80, AwayPossessionTicks: 20}
	home, away := possessionPct(state)
	if home <= 70 {
		t.Errorf("dominant home: want home>70, got %d/%d", home, away)
	}
}

func TestPossessionPct_DominantAway(t *testing.T) {
	state := models.MatchState{HomePossessionTicks: 10, AwayPossessionTicks: 90}
	home, away := possessionPct(state)
	if away <= 70 {
		t.Errorf("dominant away: want away>70, got %d/%d", home, away)
	}
}

// ── possession tick increment ─────────────────────────────────────────────────

func TestPossessionTickIncrement_HomeAttack(t *testing.T) {
	state := models.MatchState{}
	neutralTactics := teamTactics{}
	rng := rand.New(rand.NewSource(1))

	// Simulate 100 home-attack ticks with zero bonus
	for i := 0; i < 100; i++ {
		applyPossessionTick(rng, &state, "home", neutralTactics, neutralTactics)
	}
	if state.HomePossessionTicks < 100 {
		t.Errorf("home ticks: want >= 100, got %d", state.HomePossessionTicks)
	}
	if state.AwayPossessionTicks != 0 {
		t.Errorf("away ticks should be 0, got %d", state.AwayPossessionTicks)
	}
}

func TestPossessionTickIncrement_AwayAttack(t *testing.T) {
	state := models.MatchState{}
	neutralTactics := teamTactics{}
	rng := rand.New(rand.NewSource(1))

	for i := 0; i < 100; i++ {
		applyPossessionTick(rng, &state, "away", neutralTactics, neutralTactics)
	}
	if state.AwayPossessionTicks < 100 {
		t.Errorf("away ticks: want >= 100, got %d", state.AwayPossessionTicks)
	}
	if state.HomePossessionTicks != 0 {
		t.Errorf("home ticks should be 0, got %d", state.HomePossessionTicks)
	}
}

func TestPossessionTickIncrement_PossessoBonusIncreasesHomeTicks(t *testing.T) {
	stateNoBonus := models.MatchState{}
	stateWithBonus := models.MatchState{}
	noBonus := teamTactics{}
	withBonus := teamTactics{TrainedTactic: "possesso", TrainedLevel: 100}

	// Run 500 home-attack ticks each and verify bonus >= no-bonus by statistical
	// expectation over the large sample.
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 500; i++ {
		applyPossessionTick(rng, &stateNoBonus, "home", noBonus, noBonus)
		applyPossessionTick(rng, &stateWithBonus, "home", withBonus, withBonus)
	}
	if stateWithBonus.HomePossessionTicks <= stateNoBonus.HomePossessionTicks {
		t.Errorf("possesso bonus should increase home ticks: %d vs %d",
			stateWithBonus.HomePossessionTicks, stateNoBonus.HomePossessionTicks)
	}
}

// ── freshness tick cost ───────────────────────────────────────────────────────

func TestFreshnessTickCost_Effort100_Targets56pts(t *testing.T) {
	cost := freshnessTickCostHundredths(100)
	total := cost * 90 // 90 ticks = 90 minutes
	pts := float64(total) / 100.0
	if pts < 50 || pts > 60 {
		t.Errorf("effort100 total over 90 ticks = %.1f pts, want 50–60", pts)
	}
}

func TestFreshnessTickCost_Effort0_Targets11pts(t *testing.T) {
	cost := freshnessTickCostHundredths(0)
	total := cost * 90
	pts := float64(total) / 100.0
	if pts < 9 || pts > 13 {
		t.Errorf("effort0 total over 90 ticks = %.1f pts, want 9–13", pts)
	}
}

func TestFreshnessTickCost_ScalesWithEffort(t *testing.T) {
	if freshnessTickCostHundredths(0) >= freshnessTickCostHundredths(50) {
		t.Error("effort0 cost should be less than effort50")
	}
	if freshnessTickCostHundredths(50) >= freshnessTickCostHundredths(100) {
		t.Error("effort50 cost should be less than effort100")
	}
}

func TestMatchFreshnessAgeMultiplier(t *testing.T) {
	clearFreshnessAgeEnv(t)
	tests := []struct {
		age  int
		want float64
	}{
		{15, 0.90},
		{21, 0.90},
		{22, 1.00},
		{28, 1.00},
		{29, 1.07},
		{32, 1.07},
		{33, 1.15},
		{42, 1.15},
	}
	for _, tt := range tests {
		if got := matchFreshnessAgeMultiplier(tt.age); got != tt.want {
			t.Errorf("age %d multiplier = %.2f, want %.2f", tt.age, got, tt.want)
		}
	}
}

func TestMatchFreshnessAgeMultiplierFromEnv(t *testing.T) {
	t.Setenv("GM_FRESHNESS_AGE_YOUNG_MAX", "19")
	t.Setenv("GM_FRESHNESS_AGE_PRIME_MAX", "25")
	t.Setenv("GM_FRESHNESS_AGE_VETERAN_MAX", "30")
	t.Setenv("GM_FRESHNESS_AGE_YOUNG_MULT", "0.80")
	t.Setenv("GM_FRESHNESS_AGE_PRIME_MULT", "0.95")
	t.Setenv("GM_FRESHNESS_AGE_VETERAN_MULT", "1.10")
	t.Setenv("GM_FRESHNESS_AGE_OLDER_MULT", "1.25")

	tests := []struct {
		age  int
		want float64
	}{
		{19, 0.80},
		{20, 0.95},
		{30, 1.10},
		{31, 1.25},
	}
	for _, tt := range tests {
		if got := matchFreshnessAgeMultiplier(tt.age); got != tt.want {
			t.Errorf("age %d multiplier = %.2f, want %.2f", tt.age, got, tt.want)
		}
	}
}

func TestMatchFreshnessAgeMultiplierInvalidEnvFallsBack(t *testing.T) {
	t.Setenv("GM_FRESHNESS_AGE_YOUNG_MAX", "30")
	t.Setenv("GM_FRESHNESS_AGE_PRIME_MAX", "20")
	t.Setenv("GM_FRESHNESS_AGE_VETERAN_MAX", "10")
	t.Setenv("GM_FRESHNESS_AGE_YOUNG_MULT", "1.20")
	t.Setenv("GM_FRESHNESS_AGE_PRIME_MULT", "0.80")
	t.Setenv("GM_FRESHNESS_AGE_VETERAN_MULT", "0.70")
	t.Setenv("GM_FRESHNESS_AGE_OLDER_MULT", "0.60")

	tests := []struct {
		age  int
		want float64
	}{
		{18, 0.90},
		{25, 1.00},
		{30, 1.07},
		{36, 1.15},
	}
	for _, tt := range tests {
		if got := matchFreshnessAgeMultiplier(tt.age); got != tt.want {
			t.Errorf("age %d multiplier = %.2f, want %.2f", tt.age, got, tt.want)
		}
	}
}

func clearFreshnessAgeEnv(t *testing.T) {
	t.Helper()
	for _, key := range []string{
		"GM_FRESHNESS_AGE_YOUNG_MAX",
		"GM_FRESHNESS_AGE_PRIME_MAX",
		"GM_FRESHNESS_AGE_VETERAN_MAX",
		"GM_FRESHNESS_AGE_YOUNG_MULT",
		"GM_FRESHNESS_AGE_PRIME_MULT",
		"GM_FRESHNESS_AGE_VETERAN_MULT",
		"GM_FRESHNESS_AGE_OLDER_MULT",
	} {
		t.Setenv(key, "")
	}
}

func TestApplyFreshnessTick_AccumulatesBothSides(t *testing.T) {
	state := models.MatchState{}
	applyFreshnessTick(&state, 100, 50)
	if state.HomeFreshnessSpent != freshnessTickCostHundredths(100) {
		t.Errorf("home spent = %d, want %d", state.HomeFreshnessSpent, freshnessTickCostHundredths(100))
	}
	if state.AwayFreshnessSpent != freshnessTickCostHundredths(50) {
		t.Errorf("away spent = %d, want %d", state.AwayFreshnessSpent, freshnessTickCostHundredths(50))
	}
}

func TestApplyFreshnessTick_Accumulates90Ticks(t *testing.T) {
	state := models.MatchState{}
	for i := 0; i < 90; i++ {
		applyFreshnessTick(&state, 100, 100)
	}
	pts := float64(state.HomeFreshnessSpent) / 100.0
	if pts < 50 || pts > 60 {
		t.Errorf("after 90 ticks at effort100: %.1f pts, want 50–60", pts)
	}
}

// ── half-time recovery ────────────────────────────────────────────────────────

func TestHalfTimeFreshnessRecovery_NoCoach(t *testing.T) {
	// efficiency=0 → 300 hundredths = 3 pts
	rec := 300 + 0*3
	if rec != 300 {
		t.Errorf("no coach recovery = %d, want 300", rec)
	}
}

func TestHalfTimeFreshnessRecovery_MaxCoach(t *testing.T) {
	// efficiency=100 → 600 hundredths = 6 pts
	rec := 300 + 100*3
	if rec != 600 {
		t.Errorf("max coach recovery = %d, want 600", rec)
	}
}

func TestHalfTimeFreshnessRecovery_ReducesSpent(t *testing.T) {
	state := models.MatchState{HomeFreshnessSpent: 1400, AwayFreshnessSpent: 1400}
	recovery := 300 + 50*3 // efficiency=50 → 450 hundredths
	state.HomeFreshnessSpent = max(0, state.HomeFreshnessSpent-recovery)
	state.AwayFreshnessSpent = max(0, state.AwayFreshnessSpent-recovery)
	if state.HomeFreshnessSpent != 950 {
		t.Errorf("home spent after recovery = %d, want 950", state.HomeFreshnessSpent)
	}
}

func TestHalfTimeFreshnessRecovery_ClampToZero(t *testing.T) {
	state := models.MatchState{HomeFreshnessSpent: 100}
	recovery := 600
	state.HomeFreshnessSpent = max(0, state.HomeFreshnessSpent-recovery)
	if state.HomeFreshnessSpent != 0 {
		t.Errorf("spent clamped to %d, want 0", state.HomeFreshnessSpent)
	}
}

// ── avgFreshness helper (pure math, no DB) ────────────────────────────────────

func TestAvgFreshnessRounding(t *testing.T) {
	cases := []struct {
		vals []float64
		want int
	}{
		{[]float64{70, 80, 90}, 80},
		{[]float64{71, 72, 73}, 72},
		{[]float64{50}, 50},
		{[]float64{49.5, 50.5}, 50},
	}
	for _, c := range cases {
		sum := 0.0
		for _, v := range c.vals {
			sum += v
		}
		got := int(math.Round(sum / float64(len(c.vals))))
		if got != c.want {
			t.Errorf("avg(%v)=%d, want %d", c.vals, got, c.want)
		}
	}
}

// ── possession bonus clamp ────────────────────────────────────────────────────

func TestPossessionBonusClamp(t *testing.T) {
	// TrainedLevel=100 → bonus = 1.0*0.30 = 0.30 (clamped max)
	tac := teamTactics{TrainedTactic: "possesso", TrainedLevel: 100}
	bonus := clampFloat(tac.TrainedLevel/100.0*0.30, 0, 0.3)
	if bonus != 0.3 {
		t.Errorf("max bonus = %.3f, want 0.30", bonus)
	}

	// No trained tactic → zero bonus
	zero := teamTactics{}
	bonus = clampFloat(zero.TrainedLevel/100.0*0.30, 0, 0.3)
	if bonus != 0.0 {
		t.Errorf("zero bonus = %.3f, want 0.00", bonus)
	}
}
