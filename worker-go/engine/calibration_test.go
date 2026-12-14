package engine

import (
	"reflect"
	"testing"
)

func TestBatchCalibrationRequiresAtLeastOneHundredMatches(t *testing.T) {
	config := DefaultBatchCalibrationConfig()
	config.Matches = 99
	if _, err := RunBatchCalibration(config); err == nil {
		t.Fatal("expected validation error for fewer than 100 matches")
	}
}

func TestBatchCalibrationIsDeterministicForSameSeed(t *testing.T) {
	config := DefaultBatchCalibrationConfig()
	config.Matches = 100
	config.Seed = 215

	first, err := RunBatchCalibration(config)
	if err != nil {
		t.Fatal(err)
	}
	second, err := RunBatchCalibration(config)
	if err != nil {
		t.Fatal(err)
	}
	if !reflect.DeepEqual(first, second) {
		t.Fatal("same seed and configuration must produce identical results")
	}
}

func TestBatchCalibrationAccountsForEveryMatchAndLane(t *testing.T) {
	config := DefaultBatchCalibrationConfig()
	config.Matches = 500
	config.Seed = 5215

	result, err := RunBatchCalibration(config)
	if err != nil {
		t.Fatal(err)
	}
	if result.HomeWins+result.Draws+result.AwayWins != config.Matches {
		t.Fatalf("result accounting mismatch: %+v", result)
	}
	lanes := result.LaneSelections["l"] + result.LaneSelections["c"] + result.LaneSelections["r"]
	if lanes == 0 {
		t.Fatal("expected production lane resolver to select lanes")
	}
	for _, lane := range []string{"l", "c", "r"} {
		if result.LanePercent[lane] < 25 || result.LanePercent[lane] > 42 {
			t.Fatalf("balanced lane %s outside expected range: %.2f", lane, result.LanePercent[lane])
		}
	}
}

func TestBatchCalibrationReflectsLargeStrengthGap(t *testing.T) {
	config := DefaultBatchCalibrationConfig()
	config.Matches = 1000
	config.Seed = 15215
	config.HomeStrength = 70
	config.AwayStrength = 45

	result, err := RunBatchCalibration(config)
	if err != nil {
		t.Fatal(err)
	}
	if result.HomeWins <= result.AwayWins {
		t.Fatalf("stronger home side should win more often: home=%d away=%d", result.HomeWins, result.AwayWins)
	}
}

func TestSIP0206CalibrationStaysInsideGameplayTargets(t *testing.T) {
	config := DefaultBatchCalibrationConfig()
	config.Matches = 1000
	config.Seed = 2061000
	config.Threshold = 2.2

	result, err := RunBatchCalibration(config)
	if err != nil {
		t.Fatal(err)
	}
	if result.AverageGoals < 2.4 || result.AverageGoals > 3.1 {
		t.Fatalf("average goals outside SIP-0206 target: %.3f", result.AverageGoals)
	}
	if result.NilNilPercent < 5 || result.NilNilPercent > 15 {
		t.Fatalf("0-0 rate outside SIP-0206 target: %.2f%%", result.NilNilPercent)
	}
	if result.DrawPercent < 15 || result.DrawPercent > 35 {
		t.Fatalf("draw rate outside stable band: %.2f%%", result.DrawPercent)
	}
	if result.SixPlusPercent > 10 || result.MarginFivePercent > 5 {
		t.Fatalf(
			"systemic extremes detected: six-plus=%.2f%% margin-five=%.2f%%",
			result.SixPlusPercent,
			result.MarginFivePercent,
		)
	}
}

func TestSIP0206EightPointStrengthGapIsStrongButNotDeterministic(t *testing.T) {
	config := DefaultBatchCalibrationConfig()
	config.Matches = 1000
	config.Seed = 206855
	config.Threshold = 2.2
	config.HomeStrength = 63
	config.AwayStrength = 55

	result, err := RunBatchCalibration(config)
	if err != nil {
		t.Fatal(err)
	}
	if result.HomeWinPercent < 50 || result.HomeWinPercent > 80 {
		t.Fatalf("+8 team advantage outside expected band: %.2f%% wins", result.HomeWinPercent)
	}
	if result.AwayWinPercent < 5 {
		t.Fatalf("+8 strength gap became deterministic: weaker wins %.2f%%", result.AwayWinPercent)
	}
}

func TestBatchCalibrationThresholdChangesActionVolume(t *testing.T) {
	low := DefaultBatchCalibrationConfig()
	low.Matches = 1000
	low.Seed = 25215
	low.Threshold = 1.5

	high := low
	high.Threshold = 3.0
	lowResult, err := RunBatchCalibration(low)
	if err != nil {
		t.Fatal(err)
	}
	highResult, err := RunBatchCalibration(high)
	if err != nil {
		t.Fatal(err)
	}
	if highResult.ActionTicks <= lowResult.ActionTicks {
		t.Fatalf("higher threshold must increase action volume: low=%d high=%d", lowResult.ActionTicks, highResult.ActionTicks)
	}
}

func TestBatchCalibrationReportsLaneFocusPerSide(t *testing.T) {
	config := DefaultBatchCalibrationConfig()
	config.Matches = 1000
	config.Seed = 215100
	config.HomeStrength = 60
	config.AwayStrength = 60
	config.HomeTactic = "ampiezza_fasce"
	config.HomeTacticLevel = 100
	config.AwayTactic = "attacco_centrale"
	config.AwayTacticLevel = 100

	result, err := RunBatchCalibration(config)
	if err != nil {
		t.Fatal(err)
	}

	homeWide := result.HomeLanePercent["l"] + result.HomeLanePercent["r"]
	awayWide := result.AwayLanePercent["l"] + result.AwayLanePercent["r"]
	if homeWide <= awayWide+1.5 {
		t.Fatalf("wing focus must favour wide lanes: home=%.1f%% away=%.1f%%", homeWide, awayWide)
	}
	if result.AwayLanePercent["c"] <= result.HomeLanePercent["c"]+1.5 {
		t.Fatalf(
			"central focus must favour central lane: away=%.1f%% home=%.1f%%",
			result.AwayLanePercent["c"],
			result.HomeLanePercent["c"],
		)
	}
}

func TestDecisiveFriendlyBatchRunsOneThousandCompleteLifecycles(t *testing.T) {
	config := DefaultBatchCalibrationConfig()
	config.Matches = 1000
	config.Seed = 249120
	config.Decisive = true

	result, err := RunBatchCalibration(config)
	if err != nil {
		t.Fatal(err)
	}
	if result.RegulationDecisions == 0 || result.ExtraTimeDecisions == 0 || result.Shootouts == 0 {
		t.Fatalf("expected decisions in every phase: %+v", result)
	}
	if result.HomeWins+result.AwayWins != 1000 || result.Draws != 0 || result.PhaseErrors != 0 {
		t.Fatalf("decisive lifecycle accounting failed: %+v", result)
	}
}
