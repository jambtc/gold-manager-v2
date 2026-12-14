package engine

import (
	"os"
	"path/filepath"
	"testing"
)

func TestSyntheticFormationSlotsProducesRequestedCounts(t *testing.T) {
	slots := syntheticFormationSlots(map[string]int{"GK": 1, "DF": 4, "MF": 3, "FW": 3}, 60)
	if len(slots) != 11 {
		t.Fatalf("got %d slots, want 11", len(slots))
	}
	counts := map[string]int{}
	lanes := map[string]int{}
	for _, s := range slots {
		counts[s.ExpectedRole]++
		if s.ExpectedRole != "GK" {
			lanes[s.Lane]++
		}
		if s.PlayerRole != s.ExpectedRole {
			t.Fatalf("synthetic slot should have matching player/expected role, got %+v", s)
		}
		if (s.Lane == "L" && s.Foot != "L") || (s.Lane != "L" && s.Foot != "R") {
			t.Fatalf("foot should follow lane convention, got lane=%s foot=%s", s.Lane, s.Foot)
		}
	}
	want := map[string]int{"GK": 1, "DF": 4, "MF": 3, "FW": 3}
	for role, n := range want {
		if counts[role] != n {
			t.Fatalf("role %s: got %d, want %d (counts=%+v)", role, counts[role], n, counts)
		}
	}
	if lanes["L"] == 0 || lanes["R"] == 0 {
		t.Fatalf("outfield slots should spread across lanes, got %+v", lanes)
	}
}

// TestSyntheticFormationSlotsFeedsRealDepthFactorThroughBatchCalibration is the harness-extension
// wiring proof for SIP-0269 step 4: with the old flat calibrationStrengthProfile, 3 MF vs 5 MF at
// equal quality could never differ (every department got the same scalar, and no occupants were
// ever counted). With HomeSlots/AwaySlots populated, RunBatchCalibration must route through
// evaluateStrengthProfileV2WithStyle and actually see the depth factor.
//
// Isolation: each side is ONLY its midfielders (no GK/DF/FW slots at all) — mirrors
// TestDepthFactorGivesFiveMidfieldersAnAdvantageOverThreeAtEqualQuality in
// strength_profile_v2_test.go, which already proves Mid.Overall(5)>Mid.Overall(3) at the evaluator
// level with DF/Att left at the identical empty-department fallback on both sides. Using the same
// trick here means the two sides differ ONLY in Mid.Overall (everything else — GK/Def/Att/Shot/
// Cross — is the same empty-fallback value on both sides), so any goal-rate gap is attributable to
// the depth factor alone, not to a confound from also varying another department's headcount.
func TestSyntheticFormationSlotsFeedsRealDepthFactorThroughBatchCalibration(t *testing.T) {
	three := map[string]int{"MF": 3}
	five := map[string]int{"MF": 5}

	cfg := DefaultBatchCalibrationConfig()
	cfg.Matches = 400
	cfg.Seed = 20260930
	cfg.HomeSlots = syntheticFormationSlots(five, 60)
	cfg.AwaySlots = syntheticFormationSlots(three, 60)

	result, err := RunBatchCalibration(cfg)
	if err != nil {
		t.Fatalf("RunBatchCalibration: %v", err)
	}
	if result.HomeLaneSelections["l"]+result.HomeLaneSelections["c"]+result.HomeLaneSelections["r"] == 0 {
		t.Fatalf("expected some home lane selections, got none: %+v", result)
	}
	if result.AverageHomeGoals <= result.AverageAwayGoals {
		t.Fatalf("5 MF side should out-produce the 3 MF side at equal per-slot quality (home=%.3f away=%.3f)",
			result.AverageHomeGoals, result.AverageAwayGoals)
	}
}

func TestLoadCalibrationRostersReadsNamedSlots(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "rosters.json")
	const fixture = `{
		"version": "1.0.0",
		"rosters": {
			"sample": {
				"fixture_id": 9999,
				"slots": [
					{"player_role":"GK","expected_role":"GK","lane":"C","foot":"R",
					 "skills":{"po":70,"df":50,"cn":50,"pa":50,"rg":50,"cr":50,"tc":50,"tr":50},
					 "form":95,"freshness":90,"condition":100},
					{"player_role":"MF","expected_role":"MF","lane":"L","foot":"L",
					 "skills":{"po":50,"df":55,"cn":60,"pa":62,"rg":58,"cr":50,"tc":50,"tr":50},
					 "form":100,"freshness":100,"condition":100}
				]
			}
		}
	}`
	if err := os.WriteFile(path, []byte(fixture), 0o600); err != nil {
		t.Fatalf("write fixture: %v", err)
	}

	rosters, err := loadCalibrationRosters(path)
	if err != nil {
		t.Fatalf("loadCalibrationRosters: %v", err)
	}
	slots, ok := rosters["sample"]
	if !ok {
		t.Fatalf("roster %q not found in %+v", "sample", rosters)
	}
	if len(slots) != 2 {
		t.Fatalf("got %d slots, want 2", len(slots))
	}
	if slots[0].ExpectedRole != "GK" || slots[0].Skills["po"] != 70 {
		t.Fatalf("unexpected first slot: %+v", slots[0])
	}
	if slots[1].ExpectedRole != "MF" || slots[1].Lane != "L" || slots[1].Skills["cn"] != 60 {
		t.Fatalf("unexpected second slot: %+v", slots[1])
	}
}

func TestLoadCalibrationRostersMissingFileErrors(t *testing.T) {
	if _, err := loadCalibrationRosters("/nonexistent/path.json"); err == nil {
		t.Fatal("expected an error for a missing file")
	}
}
