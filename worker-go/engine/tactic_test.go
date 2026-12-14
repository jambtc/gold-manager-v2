package engine

import (
	"math"
	"testing"
)

func absDiff(a, b float64) float64 { return math.Abs(a - b) }

func TestMidMultForTactic(t *testing.T) {
	tests := []struct {
		name string
		tac  teamTactics
		want float64
	}{
		{"none", teamTactics{}, 1.0},
		{"pressing80", teamTactics{TrainedTactic: "pressing", TrainedLevel: 80}, 1.0 + 0.80*0.08},
		{"possesso100", teamTactics{TrainedTactic: "possesso", TrainedLevel: 100}, 1.10},
		{"attackTacticNoMidBonus", teamTactics{TrainedTactic: "contropiede", TrainedLevel: 100}, 1.0},
	}
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			if got := midMultForTactic(tt.tac); absDiff(got, tt.want) > 0.001 {
				t.Fatalf("midMultForTactic() = %.4f; want %.4f", got, tt.want)
			}
		})
	}
}

func TestAttackMultForTactic(t *testing.T) {
	tests := []struct {
		name string
		tac  teamTactics
		want float64
	}{
		{"none", teamTactics{}, 1.0},
		{"contropiede", teamTactics{TrainedTactic: "contropiede", TrainedLevel: 100}, 1.075},
		{"palla_bassa", teamTactics{TrainedTactic: "palla_bassa", TrainedLevel: 100}, 1.05},
		{"lancio_lungo", teamTactics{TrainedTactic: "lancio_lungo", TrainedLevel: 100}, 1.10},
		// SIP-0215: ampiezza_fasce / attacco_centrale no longer add attack force here —
		// they weight lane selection instead, so the generic multiplier is now neutral.
		{"ampiezza_fasce", teamTactics{TrainedTactic: "ampiezza_fasce", TrainedLevel: 100}, 1.0},
		{"attacco_centrale", teamTactics{TrainedTactic: "attacco_centrale", TrainedLevel: 100}, 1.0},
		{"midTacticNoAttackBonus", teamTactics{TrainedTactic: "possesso", TrainedLevel: 100}, 1.0},
	}
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			if got := attackMultForTactic(tt.tac); absDiff(got, tt.want) > 0.001 {
				t.Fatalf("attackMultForTactic() = %.4f; want %.4f", got, tt.want)
			}
		})
	}
}

func TestDefMultForTactic(t *testing.T) {
	if got := defMultForTactic(teamTactics{}); got != 1.0 {
		t.Fatalf("neutral def mult = %.4f; want 1.0", got)
	}
	if got := defMultForTactic(teamTactics{TrainedTactic: "catenaccio", TrainedLevel: 80}); absDiff(got, 1.0+0.80*0.12) > 0.001 {
		t.Fatalf("catenaccio def mult = %.4f; want %.4f", got, 1.0+0.80*0.12)
	}
	if got := defMultForTactic(teamTactics{TrainedTactic: "catenaccio", TrainedLevel: 100, ManMarking: true}); absDiff(got, 1.12) > 0.001 {
		t.Fatalf("catenaccio def mult must not double-count marking = %.4f; want 1.12", got)
	}
}

func TestMarkingTrainingMultiplier(t *testing.T) {
	tests := []struct {
		name string
		tac  teamTactics
		lane string
		want float64
	}{
		{"untrained man neutral", teamTactics{ManMarking: true}, "c", 1.0},
		{"trained man central", teamTactics{ManMarking: true, ManMarkingLevel: 100}, "c", 1.10},
		{"trained man wide tradeoff", teamTactics{ManMarking: true, ManMarkingLevel: 100}, "l", 0.96},
		{"trained zone central", teamTactics{ZoneMarkingLevel: 100}, "c", 1.02},
		{"trained zone wide", teamTactics{ZoneMarkingLevel: 100}, "r", 1.06},
		{"half-trained zone wide", teamTactics{ZoneMarkingLevel: 50}, "r", 1.03},
	}
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			if got := markingTrainingMultiplier(tt.tac, tt.lane); absDiff(got, tt.want) > 0.001 {
				t.Fatalf("markingTrainingMultiplier() = %.4f; want %.4f", got, tt.want)
			}
		})
	}
}

func TestNoConflictPenalty_SingleActiveTactic(t *testing.T) {
	pressing := midMultForTactic(teamTactics{TrainedTactic: "pressing", TrainedLevel: 80})
	catenaccio := defMultForTactic(teamTactics{TrainedTactic: "catenaccio", TrainedLevel: 80})
	if pressing <= 1.0 {
		t.Fatalf("pressing should keep its own active bonus")
	}
	if catenaccio <= 1.0 {
		t.Fatalf("catenaccio should keep its own active bonus")
	}
}
