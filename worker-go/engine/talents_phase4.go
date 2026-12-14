package engine

// SIP-0208 Phase 4 completes action talents on shots and set pieces. No passive
// team-wide talents live here: leadership/resistenza/tenacia/disciplina are
// character concepts and were removed from the canonical talent catalog.

func shotTalentPowers(atk, def tickStrength, gkHeightMod float64) (baseShot, shot, baseGK, gk float64) {
	baseShot = atk.ShotPow * clampFloat(gkHeightMod, 0.92, 1.12)
	shot = baseShot * (1.0 + float64(atk.Finalizzazione)*0.04 + float64(atk.Freddezza)*0.02)
	baseGK = def.GKPow
	gk = baseGK * (1.0 + float64(def.Riflessi)*0.04)
	return
}

// decisiveShotTalent compares actual result with single-talent counterfactuals.
func decisiveShotTalent(scored bool, atkRoll, gkRoll, baseShot, shot, baseGK, gk float64, atk, def tickStrength) string {
	if scored {
		withoutFinishing := baseShot * (1.0 + float64(atk.Freddezza)*0.02)
		withoutComposure := baseShot * (1.0 + float64(atk.Finalizzazione)*0.04)
		if atk.Finalizzazione > 0 && atkRoll*withoutFinishing <= gkRoll*gk {
			return "finalizzazione"
		}
		if atk.Freddezza > 0 && atkRoll*withoutComposure <= gkRoll*gk {
			return "freddezza"
		}
		return ""
	}
	if def.Riflessi > 0 && atkRoll*shot > gkRoll*baseGK {
		return "riflessi"
	}
	return ""
}

// Free-kick cumulative thresholds: goal, save, miss/clear follow afterward.
func freeKickTalentThresholds(gkReflex, takerComposure, takerSetPiece int) (goalThr, saveThr float64) {
	goalThr = clampFloat(0.20+float64(takerSetPiece)*0.025+float64(takerComposure)*0.01-float64(gkReflex)*0.015, 0.12, 0.34)
	saveThr = clampFloat(goalThr+0.26+float64(gkReflex)*0.02, goalThr+0.18, 0.66)
	return
}

func cornerTalentGoalThreshold(attHeading, defHeading, takerSetPiece int) float64 {
	delivery := float64(takerSetPiece) * 0.012
	return clampFloat(headingCornerGoalThreshold(attHeading, defHeading)+delivery, 0.08, 0.28)
}
