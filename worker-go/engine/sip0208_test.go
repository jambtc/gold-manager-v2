package engine

import (
	"math/rand"
	"testing"
)

// SIP-0208: talents as a match factor. Phase 1 — penalty thresholds.

func TestSIP0208_Penalty_NeutralBaseline(t *testing.T) {
	goalThr, saveThr := penaltyTalentThresholds(0, 0, 0)
	if absDiff(goalThr, 0.74) > 0.001 {
		t.Errorf("neutral goal threshold = %.3f; want 0.74", goalThr)
	}
	if absDiff(saveThr, 0.90) > 0.001 {
		t.Errorf("neutral save threshold = %.3f; want 0.90", saveThr)
	}
}

func TestSIP0208_Penalty_GkReflexesRaiseSaveChance(t *testing.T) {
	baseGoal, baseSave := penaltyTalentThresholds(0, 0, 0)
	reflexGoal, reflexSave := penaltyTalentThresholds(3, 0, 0)
	// Reflexes lower the goal chance and widen the save band.
	if reflexGoal >= baseGoal {
		t.Errorf("reflexes should lower goal chance: base=%.3f reflex=%.3f", baseGoal, reflexGoal)
	}
	baseSaveBand := baseSave - baseGoal
	reflexSaveBand := reflexSave - reflexGoal
	if reflexSaveBand <= baseSaveBand {
		t.Errorf("reflexes should widen save band: base=%.3f reflex=%.3f", baseSaveBand, reflexSaveBand)
	}
}

func TestSIP0208_Penalty_TakerTalentsRaiseGoalChance(t *testing.T) {
	baseGoal, _ := penaltyTalentThresholds(0, 0, 0)
	composureGoal, _ := penaltyTalentThresholds(0, 3, 0)
	setPieceGoal, _ := penaltyTalentThresholds(0, 0, 3)
	if composureGoal <= baseGoal {
		t.Errorf("composure should raise goal chance: base=%.3f composure=%.3f", baseGoal, composureGoal)
	}
	if setPieceGoal <= baseGoal {
		t.Errorf("set-piece should raise goal chance: base=%.3f setpiece=%.3f", baseGoal, setPieceGoal)
	}
}

func TestSIP0208_Penalty_ThresholdsClamped(t *testing.T) {
	// Extreme talents stay within sane bounds and ordering (goal < save).
	goalThr, saveThr := penaltyTalentThresholds(3, 3, 3)
	if goalThr < 0.58 || goalThr > 0.86 {
		t.Errorf("goal threshold %.3f outside clamp [0.58,0.86]", goalThr)
	}
	if saveThr > 0.97 || saveThr <= goalThr {
		t.Errorf("save threshold %.3f invalid (must be ≤0.97 and > goal %.3f)", saveThr, goalThr)
	}
}

// ── open-play talent effects (Phase 2) ────────────────────────────────────────

func TestSIP0208_Finalizzazione_RaisesConversion(t *testing.T) {
	atk := tickStrength{ShotPow: 55}
	def := tickStrength{GKPow: 55}
	plain, talented := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 6000; i++ {
		if s, _, _ := resolveShotDuel(rng, atk, def, 1.0); s {
			plain++
		}
		atkT := tickStrength{ShotPow: 55, Finalizzazione: 3}
		if s, _, _ := resolveShotDuel(rng, atkT, def, 1.0); s {
			talented++
		}
	}
	if talented <= plain {
		t.Errorf("finalizzazione should raise conversion: plain=%d talented=%d", plain, talented)
	}
}

func TestSIP0208_Riflessi_RaisesSaves(t *testing.T) {
	atk := tickStrength{ShotPow: 55}
	weakGk := tickStrength{GKPow: 55}
	reflexGk := tickStrength{GKPow: 55, Riflessi: 3}
	weakGoals, reflexGoals := 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 6000; i++ {
		if s, _, _ := resolveShotDuel(rng, atk, weakGk, 1.0); s {
			weakGoals++
		}
		if s, _, _ := resolveShotDuel(rng, atk, reflexGk, 1.0); s {
			reflexGoals++
		}
	}
	if reflexGoals >= weakGoals {
		t.Errorf("reflexes should concede fewer goals: weak=%d reflex=%d", weakGoals, reflexGoals)
	}
}

func TestSIP0208_Dribbling_And_Marcatura_InAttackDuel(t *testing.T) {
	base := tickStrength{AttScore: 55, CrBonus: 50}
	def := tickStrength{DefScore: 55, MidScore: 50}
	neutral := teamTactics{}
	plain, dribble, marked := 0, 0, 0
	rng := rand.New(rand.NewSource(1))
	for i := 0; i < 6000; i++ {
		if w, _ := resolveAttackDuel(rng, base, def, neutral, neutral, 1.0, 1.0, 50, 50, false); w {
			plain++
		}
		dribbler := tickStrength{AttScore: 55, CrBonus: 50, Dribbling: 3}
		if w, _ := resolveAttackDuel(rng, dribbler, def, neutral, neutral, 1.0, 1.0, 50, 50, false); w {
			dribble++
		}
		marker := tickStrength{DefScore: 55, MidScore: 50, Marcatura: 3}
		if w, _ := resolveAttackDuel(rng, base, marker, neutral, neutral, 1.0, 1.0, 50, 50, false); w {
			marked++
		}
	}
	if dribble <= plain {
		t.Errorf("dribbling should beat the defence more: plain=%d dribble=%d", plain, dribble)
	}
	if marked >= plain {
		t.Errorf("marcatura should reduce attack success: plain=%d marked=%d", plain, marked)
	}
}
