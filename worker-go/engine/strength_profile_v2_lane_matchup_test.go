package engine

import (
	"encoding/json"
	"math"
	"os"
	"testing"
)

type strengthV2LaneMatchupGoldenFixture struct {
	Tolerance float64                           `json:"tolerance"`
	Cases     []strengthV2LaneMatchupGoldenCase `json:"cases"`
}

type strengthV2LaneMatchupGoldenCase struct {
	Name        string                `json:"name"`
	Attacker    strengthProfileV2     `json:"attacker"`
	Defender    strengthProfileV2     `json:"defender"`
	FocusTactic string                `json:"focus_tactic"`
	FocusLevel  float64               `json:"focus_level"`
	Expected    strengthV2LaneMatchup `json:"expected"`
}

func TestStrengthV2LaneMatchupSharedGoldenCases(t *testing.T) {
	data, err := os.ReadFile(strengthV2ResourcePath(t, "lane-matchup-v2-golden.json"))
	if err != nil {
		t.Fatal(err)
	}
	fixture := strengthV2LaneMatchupGoldenFixture{}
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatal(err)
	}

	for _, testCase := range fixture.Cases {
		t.Run(testCase.Name, func(t *testing.T) {
			actual := evaluateStrengthV2LaneMatchupWithFocus(
				testCase.Attacker,
				testCase.Defender,
				testCase.FocusTactic,
				testCase.FocusLevel,
			)
			assertStrengthV2LaneMatchupEqual(t, testCase.Expected, actual, fixture.Tolerance)
		})
	}
}

func TestStrengthV2LaneSelectionProbabilitiesStayBounded(t *testing.T) {
	matchup := evaluateStrengthV2LaneMatchup(
		strengthProfileV2{Mid: laneStrengthV2{L: 99, C: 1, R: 1}},
		strengthProfileV2{Mid: laneStrengthV2{L: 99, C: 1, R: 1}},
	)
	total := 0.0
	for _, lane := range []string{"l", "c", "r"} {
		probability := matchup.Mid[lane].SelectionProbability
		if probability < 20 || probability > 60 {
			t.Fatalf("%s probability %.6f outside [20,60]", lane, probability)
		}
		total += probability
	}
	if math.Abs(total-100) > 0.000001 {
		t.Fatalf("probability sum %.6f, want 100", total)
	}
}

func TestStrengthV2LaneSelectionContractCanPreserveExactTotal(t *testing.T) {
	if err := strengthV2ValidateLaneSelectionBounds(
		strengthProfileV2Config.LaneSelectionFloor,
		strengthProfileV2Config.LaneSelectionCap,
		3,
	); err != nil {
		t.Fatal(err)
	}
}

func TestPopulateStrengthV2LaneMatchupDiagnosticsRequiresBothProfiles(t *testing.T) {
	diagnostic := matchDiagnostic{}
	populateStrengthV2LaneMatchupDiagnostics(&diagnostic)
	if diagnostic.HomeLaneMatchupV2 != nil || diagnostic.AwayLaneMatchupV2 != nil {
		t.Fatal("lane matchups populated without strength profiles")
	}

	home := strengthProfileV2{Mid: laneStrengthV2{L: 60, C: 30, R: 10}}
	diagnostic.HomeStrengthV2 = &home
	populateStrengthV2LaneMatchupDiagnostics(&diagnostic)
	if diagnostic.HomeLaneMatchupV2 != nil || diagnostic.AwayLaneMatchupV2 != nil {
		t.Fatal("lane matchups populated with only one strength profile")
	}
}

func TestPopulateStrengthV2LaneMatchupDiagnosticsBuildsBothDirections(t *testing.T) {
	home := strengthProfileV2{Mid: laneStrengthV2{L: 60, C: 30, R: 10}}
	away := strengthProfileV2{Mid: laneStrengthV2{L: 20, C: 30, R: 40}}
	diagnostic := matchDiagnostic{HomeStrengthV2: &home, AwayStrengthV2: &away}

	populateStrengthV2LaneMatchupDiagnostics(&diagnostic)

	if diagnostic.HomeLaneMatchupV2 == nil || diagnostic.AwayLaneMatchupV2 == nil {
		t.Fatal("expected both directional lane matchups")
	}
	if diagnostic.HomeLaneMatchupV2.Mid["l"].DefendingLane != "r" {
		t.Fatal("home left lane must face away right lane")
	}
	if diagnostic.AwayLaneMatchupV2.Mid["r"].DefendingLane != "l" {
		t.Fatal("away right lane must face home left lane")
	}
}

func assertStrengthV2LaneMatchupEqual(t *testing.T, expected, actual strengthV2LaneMatchup, tolerance float64) {
	t.Helper()
	if expected.Version != actual.Version {
		t.Fatalf("version = %s, want %s", actual.Version, expected.Version)
	}
	for _, lane := range []string{"l", "c", "r"} {
		if expected.Mirror[lane] != actual.Mirror[lane] {
			t.Errorf("mirror.%s = %s, want %s", lane, actual.Mirror[lane], expected.Mirror[lane])
		}
		assertStrengthV2LaneDuelEqual(t, "mid."+lane, expected.Mid[lane], actual.Mid[lane], tolerance)
		assertStrengthV2LaneDuelEqual(t, "attack."+lane, expected.Attack[lane], actual.Attack[lane], tolerance)
	}
}

func assertStrengthV2LaneDuelEqual(t *testing.T, name string, expected, actual strengthV2LaneDuel, tolerance float64) {
	t.Helper()
	if expected.DefendingLane != actual.DefendingLane {
		t.Errorf("%s.defending_lane = %s, want %s", name, actual.DefendingLane, expected.DefendingLane)
	}
	values := [][2]float64{
		{expected.Attacking, actual.Attacking},
		{expected.Defending, actual.Defending},
		{expected.Ratio, actual.Ratio},
		{expected.SelectionProbability, actual.SelectionProbability},
	}
	for _, pair := range values {
		if math.Abs(pair[0]-pair[1]) > tolerance {
			t.Errorf("%s value = %.6f, want %.6f", name, pair[1], pair[0])
		}
	}
}
