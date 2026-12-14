package engine

import (
	"math/rand"
	"testing"
)

// SIP-0208 Phase 3: the duel resolvers actually surface the talent credit end to end.
// Statistical checks (rand + anti-spam) so we assert presence/absence, not exact counts.

func TestResolveAttackDuelSurfacesDribblingCredit(t *testing.T) {
	neutral := teamTactics{}
	// Evenly matched base so the +9% dribbling can be the deciding margin.
	base := tickStrength{MidScore: 50, AttScore: 50, DefScore: 50, ShotPow: 50, GKPow: 50, CrBonus: 50}
	atk := base
	atk.Dribbling = 3
	def := base

	credited, plain := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 4000; i++ {
		if _, c := resolveAttackDuel(rng, atk, def, neutral, neutral, 1.0, 1.0, 50, 50, false); c == "dribbling" {
			credited++
		}
		// A duel with no dribbling talent must never credit dribbling.
		if _, c := resolveAttackDuel(rng, base, def, neutral, neutral, 1.0, 1.0, 50, 50, false); c == "dribbling" {
			plain++
		}
	}
	if credited == 0 {
		t.Fatal("expected some dribbling credits over 4000 evenly-matched duels")
	}
	if plain != 0 {
		t.Fatalf("dribbling credited %d times without the talent; want 0", plain)
	}
}

func TestResolveLongBallBypassSurfacesVelocitaCredit(t *testing.T) {
	homeTac := teamTactics{TrainedTactic: "lancio_lungo", TrainedLevel: 100}
	awayTac := teamTactics{}

	credited, plain := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 6000; i++ {
		if side, c := resolveLongBallBypass(rng, homeTac, awayTac, 3, 0); side == "home" && c == "velocita" {
			credited++
		}
		// Same tactic, no velocita → never a speed-break credit.
		if _, c := resolveLongBallBypass(rng, homeTac, awayTac, 0, 0); c == "velocita" {
			plain++
		}
	}
	if credited == 0 {
		t.Fatal("expected some velocita speed-break credits over 6000 long-ball ticks")
	}
	if plain != 0 {
		t.Fatalf("velocita credited %d times without the talent; want 0", plain)
	}
}

func TestResolveAttackDuelSurfacesColpoCredit(t *testing.T) {
	neutral := teamTactics{}
	// Cross-oriented base: CrBonus (50) >= AttScore (50) → open-play aerial bonus applies.
	base := tickStrength{MidScore: 50, AttScore: 50, DefScore: 50, ShotPow: 50, GKPow: 50, CrBonus: 50}
	header := base
	header.Colpo = 3 // dominant in the air, no dribbling so colpo is the only attacking talent
	def := base

	credited, plain, notCross := 0, 0, 0
	// Not cross-oriented: finishing stronger than crossing → no aerial bonus, no colpo credit.
	notCrossAtk := tickStrength{MidScore: 50, AttScore: 60, DefScore: 50, ShotPow: 50, GKPow: 50, CrBonus: 50}
	notCrossAtk.Colpo = 3
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 4000; i++ {
		if _, c := resolveAttackDuel(rng, header, def, neutral, neutral, 1.0, 1.0, 50, 50, false); c == "colpo_di_testa" {
			credited++
		}
		if _, c := resolveAttackDuel(rng, base, def, neutral, neutral, 1.0, 1.0, 50, 50, false); c == "colpo_di_testa" {
			plain++
		}
		if _, c := resolveAttackDuel(rng, notCrossAtk, def, neutral, neutral, 1.0, 1.0, 50, 50, false); c == "colpo_di_testa" {
			notCross++
		}
	}
	if credited == 0 {
		t.Fatal("expected some colpo_di_testa credits for a cross-oriented aerial dominator")
	}
	if plain != 0 {
		t.Fatalf("colpo credited %d times without the talent; want 0", plain)
	}
	if notCross != 0 {
		t.Fatalf("colpo credited %d times on a non-cross attack; want 0 (aerial gate)", notCross)
	}
}

func TestResolveAttackDuelSurfacesVisioneCredit(t *testing.T) {
	neutral := teamTactics{}
	base := tickStrength{MidScore: 50, AttScore: 50, DefScore: 50, ShotPow: 50, GKPow: 50, CrBonus: 50}
	playmaker := base
	playmaker.Visione = 3 // no dribbling/colpo/creativita → visione is the only attacking talent
	def := base

	credited, plain := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 6000; i++ {
		if _, c := resolveAttackDuel(rng, playmaker, def, neutral, neutral, 1.0, 1.0, 50, 50, false); c == "visione" {
			credited++
		}
		if _, c := resolveAttackDuel(rng, base, def, neutral, neutral, 1.0, 1.0, 50, 50, false); c == "visione" {
			plain++
		}
	}
	if credited == 0 {
		t.Fatal("expected some visione credits for an elite playmaker on even duels")
	}
	if plain != 0 {
		t.Fatalf("visione credited %d times without the talent; want 0", plain)
	}
}

func TestResolveAttackDuelSurfacesCreativitaCredit(t *testing.T) {
	neutral := teamTactics{}
	base := tickStrength{MidScore: 50, AttScore: 50, DefScore: 50, ShotPow: 50, GKPow: 50, CrBonus: 50}
	creator := base
	creator.Creativita = 3

	credited, plain := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 6000; i++ {
		if _, c := resolveAttackDuel(rng, creator, base, neutral, neutral, 1.0, 1.0, 50, 50, false); c == "creativita" {
			credited++
		}
		if _, c := resolveAttackDuel(rng, base, base, neutral, neutral, 1.0, 1.0, 50, 50, false); c == "creativita" {
			plain++
		}
	}
	if credited == 0 {
		t.Fatal("expected some creativita credits for an elite creator on even duels")
	}
	if plain != 0 {
		t.Fatalf("creativita credited %d times without the talent; want 0", plain)
	}
}

// Calibration evidence: a max-level dribbler lifts the attack-duel win rate on an evenly
// matched duel by a perceptible but non-dominant amount (roughly +2%..+12%).
func TestDribblingWinRateLiftPerceptibleNotDominant(t *testing.T) {
	neutral := teamTactics{}
	base := tickStrength{MidScore: 50, AttScore: 50, DefScore: 50, ShotPow: 50, GKPow: 50, CrBonus: 50}
	atk3 := base
	atk3.Dribbling = 3

	const n = 60000
	win0, win3 := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < n; i++ {
		if w, _ := resolveAttackDuel(rng, base, base, neutral, neutral, 1.0, 1.0, 50, 50, false); w {
			win0++
		}
		if w, _ := resolveAttackDuel(rng, atk3, base, neutral, neutral, 1.0, 1.0, 50, 50, false); w {
			win3++
		}
	}
	lift := float64(win3-win0) / float64(n)
	if lift < 0.02 {
		t.Fatalf("dribbling lift %.3f too small (imperceptible)", lift)
	}
	if lift > 0.12 {
		t.Fatalf("dribbling lift %.3f too dominant", lift)
	}
	t.Logf("level-3 dribbling attack-duel win-rate lift: %.1f%%", lift*100)
}
