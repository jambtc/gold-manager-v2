package engine

import (
	"math"
	"math/rand"
	"os"
	"strconv"
)

// SIP-0208 Phase 3: duel-phase talents (dribbling, marcatura, velocita, colpo_di_testa in
// open play). The outcome bonuses are capped so talents flavour the result without dominating
// department skills, and a deterministic "decisive" test drives dedicated chronicle events
// only when the talent actually flipped the duel.

type talentParams struct {
	DribblingPerLevel   float64
	DribblingCap        float64
	MarkingPerLevel     float64
	MarkingCap          float64
	SpeedBreakPerLevel  float64
	SpeedBreakCap       float64
	HeadingOpenPerLevel float64
	HeadingOpenCap      float64
	// A duel talent is credited only when it shifted the win probability by at least this much.
	DecisiveMargin float64
	// Creation talents (creativita/visione) are subtler flair effects, so their chronicle
	// events use a smaller shift threshold.
	CreationDecisiveMargin float64
}

// defaultTalentParams are the calibrated Phase 3 values: level 3 gives at most ~9% on the
// attack/defence duel and ~4.5% extra bypass, i.e. perceptible but below a department edge.
func defaultTalentParams() talentParams {
	return talentParams{
		DribblingPerLevel:      0.03,
		DribblingCap:           0.09,
		MarkingPerLevel:        0.03,
		MarkingCap:             0.09,
		SpeedBreakPerLevel:     0.015,
		SpeedBreakCap:          0.045,
		HeadingOpenPerLevel:    0.03,
		HeadingOpenCap:         0.09,
		DecisiveMargin:         0.04,
		CreationDecisiveMargin: 0.02,
	}
}

// activeTalentParams applies optional env overrides (calibration without a redeploy).
func activeTalentParams() talentParams {
	p := defaultTalentParams()
	envFloat := func(key string, dst *float64) {
		if v := os.Getenv(key); v != "" {
			if f, err := strconv.ParseFloat(v, 64); err == nil && f >= 0 {
				*dst = f
			}
		}
	}
	envFloat("GM_TALENT_DRIBBLING_PER_LEVEL", &p.DribblingPerLevel)
	envFloat("GM_TALENT_DRIBBLING_CAP", &p.DribblingCap)
	envFloat("GM_TALENT_MARKING_PER_LEVEL", &p.MarkingPerLevel)
	envFloat("GM_TALENT_MARKING_CAP", &p.MarkingCap)
	envFloat("GM_TALENT_SPEED_PER_LEVEL", &p.SpeedBreakPerLevel)
	envFloat("GM_TALENT_SPEED_CAP", &p.SpeedBreakCap)
	envFloat("GM_TALENT_HEADING_PER_LEVEL", &p.HeadingOpenPerLevel)
	envFloat("GM_TALENT_HEADING_CAP", &p.HeadingOpenCap)
	envFloat("GM_TALENT_DECISIVE_MARGIN", &p.DecisiveMargin)
	envFloat("GM_TALENT_CREATION_MARGIN", &p.CreationDecisiveMargin)
	return p
}

// cappedTalentBonus is the multiplicative bonus (e.g. 0.06 = +6%) for a talent level.
func cappedTalentBonus(level int, perLevel, capValue float64) float64 {
	if level <= 0 {
		return 0
	}
	return math.Min(float64(level)*perLevel, capValue)
}

// duelWinProb is the closed-form probability that duel(a, b) returns true, i.e.
// P(rand*a > rand*b) for independent U(0,1) draws. Used to measure how much a talent moved
// the odds, without re-rolling the actual duel.
func duelWinProb(a, b float64) float64 {
	a = math.Max(1, a)
	b = math.Max(1, b)
	if a >= b {
		return 1 - b/(2*a)
	}
	return a / (2 * b)
}

// attackDuelDecisiveTalent reports which duel talent (if any) actually decided the outcome:
// dribbling when the attacker won and would likely have lost without it; marcatura when the
// attacker lost and would likely have won without it. Deterministic → unit-testable.
func attackDuelDecisiveTalent(won bool, dribLevel, markLevel int, atkForce, atkForceNoDrib, defForce, defForceNoMark, decisiveMargin float64) string {
	if won && dribLevel > 0 {
		if duelWinProb(atkForce, defForce)-duelWinProb(atkForceNoDrib, defForce) >= decisiveMargin {
			return "dribbling"
		}
	}
	if !won && markLevel > 0 {
		if duelWinProb(atkForce, defForceNoMark)-duelWinProb(atkForce, defForce) >= decisiveMargin {
			return "marcatura"
		}
	}
	return ""
}

// talentAntiSpamRoll gates chronicle events so the talent line does not appear on every
// decisive action — probability grows with level but stays below certainty.
func talentAntiSpamRoll(level int) bool {
	return rand.Float64() < clampFloat(0.30+0.15*float64(level), 0, 0.85)
}

// openPlayHeadingBonus is the aerial bonus a cross-oriented attack (crossing at least as
// strong as its finishing) gets from a net colpo_di_testa advantage. Corners keep their own
// headingCornerGoalThreshold — this path is open play only. SIP-0208 Phase 3.
func openPlayHeadingBonus(atkColpo, defColpo int, crBonus, attScore float64, p talentParams) float64 {
	net := atkColpo - defColpo
	if net <= 0 || crBonus < attScore {
		return 0
	}
	return cappedTalentBonus(net, p.HeadingOpenPerLevel, p.HeadingOpenCap)
}

// attackDuelCredit decides which duel talent (if any) to credit in the chronicle, combining
// the deterministic decisive test with the level-scaled anti-spam roll. Precedence on a win:
// dribbling, then colpo_di_testa; on a loss: marcatura. The *No* forces are the counterfactual
// attacker/defender forces with that single talent removed.
func attackDuelCredit(won bool, dribLevel, markLevel, colpoNet, visLevel, creaLevel int, headingBonus, atkForce, atkNoDrib, atkNoColpo, atkNoVis, atkNoCrea, defForce, defNoMark float64, p talentParams) string {
	if won {
		if dribLevel > 0 && duelWinProb(atkForce, defForce)-duelWinProb(atkNoDrib, defForce) >= p.DecisiveMargin && talentAntiSpamRoll(dribLevel) {
			return "dribbling"
		}
		if colpoNet > 0 && headingBonus > 0 && duelWinProb(atkForce, defForce)-duelWinProb(atkNoColpo, defForce) >= p.DecisiveMargin && talentAntiSpamRoll(colpoNet) {
			return "colpo_di_testa"
		}
		// SIP-0208 Phase 4: creation talents — the illuminating pass / invention.
		if visLevel > 0 && duelWinProb(atkForce, defForce)-duelWinProb(atkNoVis, defForce) >= p.CreationDecisiveMargin && talentAntiSpamRoll(visLevel) {
			return "visione"
		}
		if creaLevel > 0 && duelWinProb(atkForce, defForce)-duelWinProb(atkNoCrea, defForce) >= p.CreationDecisiveMargin && talentAntiSpamRoll(creaLevel) {
			return "creativita"
		}
		return ""
	}
	if markLevel > 0 && duelWinProb(atkForce, defNoMark)-duelWinProb(atkForce, defForce) >= p.DecisiveMargin && talentAntiSpamRoll(markLevel) {
		return "marcatura"
	}
	return ""
}
