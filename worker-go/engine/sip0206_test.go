package engine

import (
	"math/rand"
	"testing"
)

// SIP-0206: 3-phase duel model integration tests.
// These exercise the resolver functions that replaced the single tacticGoalModifier.

// ── longBallBypassChance ──────────────────────────────────────────────────────

func TestSIP0206_LongBallBypass_OnlyForLancioLungo(t *testing.T) {
	if c := longBallBypassChance(teamTactics{TrainedTactic: "pressing", TrainedLevel: 100}, 0, defaultTalentParams()); c != 0 {
		t.Errorf("non-lancio_lungo tactic should have 0 bypass chance, got %.4f", c)
	}
	if c := longBallBypassChance(teamTactics{}, 0, defaultTalentParams()); c != 0 {
		t.Errorf("no tactic should have 0 bypass chance, got %.4f", c)
	}
}

func TestSIP0206_LongBallBypass_Capped(t *testing.T) {
	// level=100 → 0.04 + 0.12 = 0.16 (the cap); never exceeds 0.16
	c := longBallBypassChance(teamTactics{TrainedTactic: "lancio_lungo", TrainedLevel: 100}, 0, defaultTalentParams())
	if c > 0.16 || c < 0.15 {
		t.Errorf("lancio_lungo=100 bypass chance = %.4f; want ≈0.16 (capped)", c)
	}
	// level scales up from a floor
	low := longBallBypassChance(teamTactics{TrainedTactic: "lancio_lungo", TrainedLevel: 0}, 0, defaultTalentParams())
	if low <= 0 || low > 0.05 {
		t.Errorf("lancio_lungo=0 bypass chance = %.4f; want small positive floor", low)
	}
	if low >= c {
		t.Errorf("bypass chance should grow with level: low=%.4f high=%.4f", low, c)
	}
}

// ── resolveMidDuel ────────────────────────────────────────────────────────────

func TestSIP0206_MidDuel_MidDominanceWinsMoreOften(t *testing.T) {
	strong := tickStrength{MidScore: 80}
	weak := tickStrength{MidScore: 40}
	homeWins := 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 4000; i++ {
		if resolveMidDuel(rng, strong, weak, teamTactics{}, teamTactics{}, 1.0, 1.0, 50, 50) == "home" {
			homeWins++
		}
	}
	if homeWins <= 2600 { // expect clearly > 50%
		t.Errorf("strong midfield should win most duels: %d/4000", homeWins)
	}
}

func TestSIP0206_MidDuel_PressingTacticHelps(t *testing.T) {
	home := tickStrength{MidScore: 55}
	away := tickStrength{MidScore: 55}
	neutral, pressing := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 4000; i++ {
		if resolveMidDuel(rng, home, away, teamTactics{}, teamTactics{}, 1.0, 1.0, 50, 50) == "home" {
			neutral++
		}
		if resolveMidDuel(rng, home, away, teamTactics{TrainedTactic: "pressing", TrainedLevel: 100}, teamTactics{}, 1.0, 1.0, 50, 50) == "home" {
			pressing++
		}
	}
	if pressing <= neutral {
		t.Errorf("pressing tactic should increase mid-duel wins: neutral=%d pressing=%d", neutral, pressing)
	}
}

// ── resolveAttackDuel ─────────────────────────────────────────────────────────

func TestSIP0206_AttackDuel_StrongAttackBeatsWeakDefence(t *testing.T) {
	atk := tickStrength{AttScore: 80, CrBonus: 60}
	def := tickStrength{DefScore: 40, MidScore: 40}
	wins := 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 4000; i++ {
		if w, _ := resolveAttackDuel(rng, atk, def, teamTactics{}, teamTactics{}, 1.0, 1.0, 50, 50, false); w {
			wins++
		}
	}
	if wins <= 2200 {
		t.Errorf("strong attack vs weak defence should succeed often: %d/4000", wins)
	}
}

func TestSIP0206_AttackDuel_CatenaccioReducesSuccess(t *testing.T) {
	atk := tickStrength{AttScore: 60, CrBonus: 55}
	def := tickStrength{DefScore: 58, MidScore: 52}
	noCat, withCat := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 4000; i++ {
		if w, _ := resolveAttackDuel(rng, atk, def, teamTactics{}, teamTactics{}, 1.0, 1.0, 50, 50, false); w {
			noCat++
		}
		if w, _ := resolveAttackDuel(rng, atk, def, teamTactics{}, teamTactics{TrainedTactic: "catenaccio", TrainedLevel: 100}, 1.0, 1.0, 50, 50, false); w {
			withCat++
		}
	}
	if withCat >= noCat {
		t.Errorf("catenaccio should reduce attack success: noCat=%d withCat=%d", noCat, withCat)
	}
}

func TestSIP0206_AttackDuel_OffsideBackfireBoostsAttack(t *testing.T) {
	atk := tickStrength{AttScore: 55, CrBonus: 50}
	def := tickStrength{DefScore: 60, MidScore: 55}
	normal, backfire := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 4000; i++ {
		if w, _ := resolveAttackDuel(rng, atk, def, teamTactics{}, teamTactics{}, 1.0, 1.0, 50, 50, false); w {
			normal++
		}
		if w, _ := resolveAttackDuel(rng, atk, def, teamTactics{}, teamTactics{}, 1.0, 1.0, 50, 50, true); w {
			backfire++
		}
	}
	if backfire <= normal {
		t.Errorf("offside backfire should boost attacker: normal=%d backfire=%d", normal, backfire)
	}
}

// ── resolveShotDuel ───────────────────────────────────────────────────────────

func TestSIP0206_ShotDuel_StrongGKReducesGoals(t *testing.T) {
	atk := tickStrength{ShotPow: 62}
	weakGK := tickStrength{GKPow: 42}
	strongGK := tickStrength{GKPow: 82}
	weakGoals, strongGoals := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 4000; i++ {
		if s, _, _ := resolveShotDuel(rng, atk, weakGK, 1.0); s {
			weakGoals++
		}
		if s, _, _ := resolveShotDuel(rng, atk, strongGK, 1.0); s {
			strongGoals++
		}
	}
	if strongGoals >= weakGoals {
		t.Errorf("strong GK should concede fewer goals: weakGK=%d strongGK=%d", weakGoals, strongGoals)
	}
}

func TestSIP0206_ShotDuel_MissTypeIsSaveOrNearMiss(t *testing.T) {
	atk := tickStrength{ShotPow: 1}
	gk := tickStrength{GKPow: 99}
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 200; i++ {
		scored, missType, _ := resolveShotDuel(rng, atk, gk, 1.0)
		if scored {
			continue
		}
		if missType != "gk_save" && missType != "near_miss" {
			t.Fatalf("unexpected miss type %q", missType)
		}
	}
}

// ── resolveOffsideGate ────────────────────────────────────────────────────────

func TestSIP0206_OffsideGate_InactiveNeverBlocks(t *testing.T) {
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 500; i++ {
		blocked, backfire := resolveOffsideGate(rng, teamTactics{}, teamTactics{Fuorigioco: 100, OffsideTrapActive: false})
		if blocked || backfire {
			t.Fatal("inactive offside trap must never block or backfire")
		}
	}
}

func TestSIP0206_OffsideGate_TrainedCanBlock(t *testing.T) {
	def := teamTactics{Fuorigioco: 100, OffsideTrapActive: true}
	blocks := 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 4000; i++ {
		if b, _ := resolveOffsideGate(rng, teamTactics{}, def); b {
			blocks++
		}
	}
	if blocks == 0 {
		t.Error("well-trained active offside trap should block sometimes")
	}
}

func TestSIP0206_OffsideGate_UntrainedBackfires(t *testing.T) {
	def := teamTactics{Fuorigioco: 10, OffsideTrapActive: true}
	backfires, blocks := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 4000; i++ {
		b, bf := resolveOffsideGate(rng, teamTactics{}, def)
		if b {
			blocks++
		}
		if bf {
			backfires++
		}
	}
	if blocks != 0 {
		t.Errorf("untrained trap (<50) must never block, got %d blocks", blocks)
	}
	if backfires == 0 {
		t.Error("untrained active trap should backfire sometimes")
	}
}

func TestSIP0206_OffsideGate_LongBallReducesBlock(t *testing.T) {
	def := teamTactics{Fuorigioco: 100, OffsideTrapActive: true}
	plain, longBall := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 6000; i++ {
		if b, _ := resolveOffsideGate(rng, teamTactics{}, def); b {
			plain++
		}
		if b, _ := resolveOffsideGate(rng, teamTactics{TrainedTactic: "lancio_lungo", TrainedLevel: 100}, def); b {
			longBall++
		}
	}
	if longBall >= plain {
		t.Errorf("long ball attacker should be caught offside less: plain=%d longBall=%d", plain, longBall)
	}
}

// ── duel fairness ─────────────────────────────────────────────────────────────

func TestSIP0206_Duel_EqualForcesAreFair(t *testing.T) {
	wins := 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 8000; i++ {
		if duel(rng, 50, 50) {
			wins++
		}
	}
	// symmetric: expect roughly 50%, allow generous band
	if wins < 3600 || wins > 4400 {
		t.Errorf("equal-force duel should be ≈50%%, got %d/8000", wins)
	}
}

func TestSIP0206_Duel_ClampsZeroForce(t *testing.T) {
	// zero force must not panic and should almost always lose to a real force
	losses := 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 2000; i++ {
		if !duel(rng, 0, 80) {
			losses++
		}
	}
	if losses < 1800 {
		t.Errorf("zero force should lose almost always: %d/2000 losses", losses)
	}
}

// ── ball-position visualization ───────────────────────────────────────────────

func TestSIP0206_BallPosition_PhaseDepthOrdering(t *testing.T) {
	// Home attacking: deeper phase → higher position toward away goal (100).
	poss := ballPositionForTick("home", "possession_control")
	att := ballPositionForTick("home", "attack_attempt")
	shot := ballPositionForTick("home", "home_critical_save_or_miss")
	goal := ballPositionForTick("home", "goal_home")
	if !(poss < att && att < shot && shot < goal) {
		t.Errorf("home depth ordering wrong: poss=%.0f att=%.0f shot=%.0f goal=%.0f", poss, att, shot, goal)
	}
	if goal < 99 {
		t.Errorf("home goal should reach ~100, got %.0f", goal)
	}
}

func TestSIP0206_BallPosition_AwayMirrorsBelowCentre(t *testing.T) {
	// Away attacking: deeper phase → lower position toward home goal (0).
	poss := ballPositionForTick("away", "possession_control")
	goal := ballPositionForTick("away", "goal_away")
	if goal > 1 {
		t.Errorf("away goal should reach ~0, got %.0f", goal)
	}
	if goal >= poss {
		t.Errorf("away deeper phase should be lower: poss=%.0f goal=%.0f", poss, goal)
	}
}

func TestSIP0206_BallPosition_PossessionBandMatchesSpec(t *testing.T) {
	// Home possession/midfield ticks should sit in the 50-70 band from the spec.
	for _, br := range []string{"possession_control", "midfield_duel", "none"} {
		p := ballPositionForTick("home", br)
		if p < 50 || p > 70 {
			t.Errorf("branch %s: position %.0f outside possession band 50-70", br, p)
		}
	}
}

// ── phase modifier clamps ─────────────────────────────────────────────────────

func TestSIP0206_PhasePressureMod_Clamped(t *testing.T) {
	if phasePressureMod(0.1) != 0.90 {
		t.Errorf("pressure mod floor = %.2f; want 0.90", phasePressureMod(0.1))
	}
	if phasePressureMod(5.0) != 1.15 {
		t.Errorf("pressure mod cap = %.2f; want 1.15", phasePressureMod(5.0))
	}
}

func TestSIP0206_PhaseEffortMod_ScalesWithEffort(t *testing.T) {
	lo := phaseEffortMod(0)
	hi := phaseEffortMod(100)
	if lo >= hi {
		t.Errorf("effort mod should scale up: effort0=%.3f effort100=%.3f", lo, hi)
	}
	if absDiff(lo, 0.92) > 0.001 {
		t.Errorf("effort0 mod = %.3f; want 0.92", lo)
	}
	if absDiff(hi, 1.08) > 0.001 {
		t.Errorf("effort100 mod = %.3f; want 1.08", hi)
	}
}
