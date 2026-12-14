package engine

import (
	"crypto/sha256"
	"encoding/json"
	"fmt"
	"math"
	"os"
	"path/filepath"
	"runtime"
	"testing"
)

type strengthV2GoldenFixture struct {
	Tolerance float64                `json:"tolerance"`
	Cases     []strengthV2GoldenCase `json:"cases"`
}

type strengthV2GoldenCase struct {
	Name     string                 `json:"name"`
	Live     bool                   `json:"live"`
	Slots    []strengthV2GoldenSlot `json:"slots"`
	Expected strengthProfileV2      `json:"expected"`
}

type strengthV2GoldenSlot struct {
	PlayerRole    string             `json:"player_role"`
	ExpectedRole  string             `json:"expected_role"`
	Lane          string             `json:"lane"`
	Foot          string             `json:"foot"`
	Skills        map[string]float64 `json:"skills"`
	Form          float64            `json:"form"`
	Freshness     float64            `json:"freshness"`
	Condition     float64            `json:"condition"`
	QuadrantBonus float64            `json:"quadrant_bonus"`
	CellBonus     float64            `json:"cell_bonus"`
}

func TestStrengthProfileV2ContractGeneratedConfigIsCurrent(t *testing.T) {
	_, file, _, ok := runtime.Caller(0)
	if !ok {
		t.Fatal("cannot resolve test path")
	}
	path := filepath.Join(filepath.Dir(file), "..", "..", "resources", "strength", "strength-profile-v2.json")
	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	got := fmt.Sprintf("%x", sha256.Sum256(data))
	if got != strengthProfileV2ContractSHA256 {
		t.Fatalf("generated config is stale: run php scripts/generate-strength-profile-v2-go.php")
	}
}

func TestStrengthProfileV2SharedGoldenCases(t *testing.T) {
	data, err := os.ReadFile(strengthV2ResourcePath(t, "strength-profile-v2-golden.json"))
	if err != nil {
		t.Fatal(err)
	}
	fixture := strengthV2GoldenFixture{}
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatal(err)
	}
	for _, testCase := range fixture.Cases {
		t.Run(testCase.Name, func(t *testing.T) {
			slots := make([]strengthV2Slot, 0, len(testCase.Slots))
			for _, slot := range testCase.Slots {
				slots = append(slots, strengthV2Slot{
					PlayerRole: slot.PlayerRole, ExpectedRole: slot.ExpectedRole,
					Lane: slot.Lane, Foot: slot.Foot, Skills: slot.Skills,
					Form: slot.Form, Freshness: slot.Freshness, Condition: slot.Condition,
					QuadrantBonus: slot.QuadrantBonus, CellBonus: slot.CellBonus,
				})
			}
			actual := evaluateStrengthProfileV2(slots, testCase.Live)
			assertStrengthProfileV2Equal(t, testCase.Expected, actual, fixture.Tolerance)
		})
	}
}

func TestStrengthProfileV2BalancedEleven(t *testing.T) {
	slots := []strengthV2Slot{
		strengthV2TestSlot("GK", "GK", "C"),
		strengthV2TestSlot("DF", "DF", "L"),
		strengthV2TestSlot("DF", "DF", "C"),
		strengthV2TestSlot("DF", "DF", "C"),
		strengthV2TestSlot("DF", "DF", "R"),
		strengthV2TestSlot("MF", "MF", "L"),
		strengthV2TestSlot("MF", "MF", "C"),
		strengthV2TestSlot("MF", "MF", "C"),
		strengthV2TestSlot("MF", "MF", "R"),
		strengthV2TestSlot("FW", "FW", "C"),
		strengthV2TestSlot("FW", "FW", "C"),
	}
	profile := evaluateStrengthProfileV2(slots, true)
	if profile.Version != "2.3.0" || profile.Starters != 11 || profile.Overall != 50.179625 {
		t.Fatalf("unexpected profile: %+v", profile)
	}
	// SIP-0215: the wide midfielders now carry the lateral role affinity (x0.97), so Mid
	// drops while Def (neutral out wide) and Att (both forwards central) stay put.
	// SIP-0269: this XI's counts (4 DF, 4 MF, 2 FW; 1/2/1 per lane) sit exactly at the depth
	// factor's reference points, so F(n)=1 everywhere and these numbers are unchanged by it.
	if profile.GK != 50 || profile.Def.Overall != 50.75 || profile.Mid.Overall != 49.9775 || profile.Att.Overall != 50 {
		t.Fatalf("unexpected departments: %+v", profile)
	}
	if profile.Shot != 50 || profile.Cross != 49.985 || profile.Att.L != 35 || profile.Att.R != 35 {
		t.Fatalf("unexpected action components: %+v", profile)
	}
}

func TestStrengthProfileV2ReadinessFootAndExperience(t *testing.T) {
	// SIP-0269: a single FW (n=1) is below the FW depth reference (r_FW=2); the factor
	// (1/2)^0.13 ~= 0.913913 scales the pre-SIP-0269 30.375 down to 27.75763.
	low := strengthV2TestSlot("FW", "FW", "C")
	low.Form, low.Freshness, low.Condition = 0, 0, 0
	if got := evaluateStrengthProfileV2([]strengthV2Slot{low}, true).Att.Overall; got != 27.75763 {
		t.Fatalf("low readiness = %.6f, want 27.75763", got)
	}

	matching := strengthV2TestSlot("DF", "DF", "L")
	matching.Foot = "L"
	wrong := matching
	wrong.Foot = "R"
	experienced := matching
	experienced.QuadrantBonus = 10
	experienced.CellBonus = 3

	matchingScore := evaluateStrengthProfileV2([]strengthV2Slot{matching}, false).Def.Overall
	wrongScore := evaluateStrengthProfileV2([]strengthV2Slot{wrong}, false).Def.Overall
	experiencedScore := evaluateStrengthProfileV2([]strengthV2Slot{experienced}, false).Def.Overall
	// SIP-0269: a single DF (n=1) is far below r_DF=4; (1/4)^0.14 ~= 0.8236 clamps to the
	// configured floor 0.90, so matching/wrong/their difference all scale by exactly 0.90
	// versus the pre-SIP-0269 51.5/49/3.25.
	if math.Abs(matchingScore-46.35) > 1e-9 || math.Abs(wrongScore-44.1) > 1e-9 || math.Abs((experiencedScore-matchingScore)-2.925) > 1e-9 {
		t.Fatalf("lane/experience mismatch: matching=%.3f wrong=%.3f experienced=%.3f", matchingScore, wrongScore, experiencedScore)
	}
}

func TestStrengthProfileV2TechnicalStaffDoesNotApplyCoachGate(t *testing.T) {
	staff := strengthV2StaffProfile{
		TechnicalPercent: map[string]float64{"GK": 0, "DF": 4, "MF": 0, "FW": 0},
		CoachStyle:       "defensive",
		CoachEfficiency:  100,
		Gate:             map[string]float64{"GK": 1, "DF": 1.05, "MF": 1, "FW": 0.97},
	}
	profile := evaluateStrengthProfileV2([]strengthV2Slot{strengthV2TestSlot("DF", "DF", "L")}, false, staff)
	// SIP-0269: single-DF n=1 clamps to the same 0.90 depth floor as above (53.56 * 0.90).
	if profile.Def.Overall != 48.204 {
		t.Fatalf("def = %.6f, want 48.204", profile.Def.Overall)
	}
	if profile.Staff.TechnicalPercent["DF"] != 4 || profile.Staff.Gate["DF"] != 1.05 || profile.Staff.CoachStyle != "defensive" {
		t.Fatalf("unexpected staff metadata: %+v", profile.Staff)
	}
}

func TestTickStrengthUsesOnlyStrengthProfileV2Components(t *testing.T) {
	profile := strengthProfileV2{
		GK:      61.4,
		Def:     laneStrengthV2{Overall: 52.2},
		Mid:     laneStrengthV2{Overall: 48.2},
		Att:     laneStrengthV2{Overall: 57.2},
		Shot:    63.6,
		Cross:   51.4,
		Overall: 53.4,
	}

	got := tickStrengthFromStrengthProfileV2(profile)
	if got.GKPow != profile.GK ||
		got.DefScore != profile.Def.Overall ||
		got.MidScore != profile.Mid.Overall ||
		got.AttScore != profile.Att.Overall ||
		got.ShotPow != profile.Shot ||
		got.CrBonus != profile.Cross {
		t.Fatalf("tick strength diverged from v2 profile: %#v", got)
	}
}

// TestDepthFactorGivesFiveMidfieldersAnAdvantageOverThreeAtEqualQuality is SIP-0269's core
// property, mirrored from the PHP test of the same name: at equal per-slot quality, five
// midfielders outscore three in the department (and central-lane) effective value, with a
// limited (not runaway) advantage, confined to MF (def/att stay at the same empty fallback).
func TestDepthFactorGivesFiveMidfieldersAnAdvantageOverThreeAtEqualQuality(t *testing.T) {
	mf := func(lane, foot string) strengthV2Slot {
		return strengthV2Slot{
			PlayerRole: "MF", ExpectedRole: "MF", Lane: lane, Foot: foot,
			Skills: map[string]float64{
				"po": 50, "df": 50, "cn": 50, "pa": 50, "rg": 50, "cr": 50, "tc": 50, "tr": 50,
			},
			Form: 100, Freshness: 100, Condition: 100,
		}
	}
	three := evaluateStrengthProfileV2([]strengthV2Slot{mf("L", "L"), mf("C", "R"), mf("R", "R")}, true)
	five := evaluateStrengthProfileV2([]strengthV2Slot{
		mf("L", "L"), mf("C", "R"), mf("C", "R"), mf("C", "R"), mf("R", "R"),
	}, true)

	if !(five.Mid.Overall > three.Mid.Overall) {
		t.Fatalf("five MF (%.6f) should outscore three MF (%.6f)", five.Mid.Overall, three.Mid.Overall)
	}
	ratio := five.Mid.Overall / three.Mid.Overall
	if ratio >= 1.15 {
		t.Fatalf("five-vs-three MF advantage should stay limited, got ratio %.6f", ratio)
	}
	if three.Def.Overall != five.Def.Overall || three.Att.Overall != five.Att.Overall {
		t.Fatalf("def/att should be unaffected: three=%+v five=%+v", three, five)
	}
}

// TestDepthFactorIsNeutralAtItsReferenceCount checks F(reference)=1 exactly (SIP-0269): r_DF=4 in
// the current contract, so exactly 4 defenders must leave quality untouched.
func TestDepthFactorIsNeutralAtItsReferenceCount(t *testing.T) {
	df := func(lane, foot string) strengthV2Slot {
		return strengthV2Slot{
			PlayerRole: "DF", ExpectedRole: "DF", Lane: lane, Foot: foot,
			Skills: map[string]float64{
				"po": 50, "df": 50, "cn": 50, "pa": 50, "rg": 50, "cr": 50, "tc": 50, "tr": 50,
			},
			Form: 100, Freshness: 100, Condition: 100,
		}
	}
	profile := evaluateStrengthProfileV2([]strengthV2Slot{
		df("L", "L"), df("C", "R"), df("C", "R"), df("R", "R"),
	}, true)
	if profile.Depth.Def.Factor != 1.0 {
		t.Fatalf("depth factor at reference count = %.6f, want 1.0", profile.Depth.Def.Factor)
	}
	if profile.Depth.Def.Quality != profile.Depth.Def.Effective {
		t.Fatalf("quality (%.6f) should equal effective (%.6f) when factor is 1.0", profile.Depth.Def.Quality, profile.Depth.Def.Effective)
	}
}

// TestDepthFactorNeverAppliesToGoalkeeperOrShotCross: GK is explicitly out of scope for the depth
// factor, and shot/cross (drawn from per-slot MF/FW scores via max()/average(), not the department
// aggregate) cannot change just because more identical players occupy that department.
func TestDepthFactorNeverAppliesToGoalkeeperOrShotCross(t *testing.T) {
	fw := func() strengthV2Slot {
		return strengthV2Slot{
			PlayerRole: "FW", ExpectedRole: "FW", Lane: "C", Foot: "R",
			Skills: map[string]float64{
				"po": 50, "df": 50, "cn": 50, "pa": 50, "rg": 50, "cr": 50, "tc": 50, "tr": 50,
			},
			Form: 100, Freshness: 100, Condition: 100,
		}
	}
	one := evaluateStrengthProfileV2([]strengthV2Slot{fw()}, true)
	three := evaluateStrengthProfileV2([]strengthV2Slot{fw(), fw(), fw()}, true)

	if one.Shot != three.Shot || one.Cross != three.Cross {
		t.Fatalf("shot/cross must not depend on department headcount: one=%.6f/%.6f three=%.6f/%.6f",
			one.Shot, one.Cross, three.Shot, three.Cross)
	}
}

func strengthV2TestSlot(playerRole, expectedRole, lane string) strengthV2Slot {
	foot := "R"
	if lane == "L" {
		foot = "L"
	}
	return strengthV2Slot{
		PlayerRole:   playerRole,
		ExpectedRole: expectedRole,
		Lane:         lane,
		Foot:         foot,
		Skills: map[string]float64{
			"po": 50, "df": 50, "cn": 50, "pa": 50,
			"rg": 50, "cr": 50, "tc": 50, "tr": 50,
		},
		Form: 100, Freshness: 100, Condition: 100,
	}
}

func strengthV2ResourcePath(t *testing.T, name string) string {
	t.Helper()
	_, file, _, ok := runtime.Caller(0)
	if !ok {
		t.Fatal("cannot resolve test path")
	}
	return filepath.Join(filepath.Dir(file), "..", "..", "resources", "strength", name)
}

func assertStrengthProfileV2Equal(t *testing.T, expected, actual strengthProfileV2, tolerance float64) {
	t.Helper()
	if expected.Version != actual.Version || expected.Mode != actual.Mode || expected.Starters != actual.Starters {
		t.Fatalf("metadata mismatch: got=%+v want=%+v", actual, expected)
	}
	values := map[string][2]float64{
		"gk":    {expected.GK, actual.GK},
		"def.l": {expected.Def.L, actual.Def.L}, "def.c": {expected.Def.C, actual.Def.C},
		"def.r": {expected.Def.R, actual.Def.R}, "def.overall": {expected.Def.Overall, actual.Def.Overall},
		"mid.l": {expected.Mid.L, actual.Mid.L}, "mid.c": {expected.Mid.C, actual.Mid.C},
		"mid.r": {expected.Mid.R, actual.Mid.R}, "mid.overall": {expected.Mid.Overall, actual.Mid.Overall},
		"att.l": {expected.Att.L, actual.Att.L}, "att.c": {expected.Att.C, actual.Att.C},
		"att.r": {expected.Att.R, actual.Att.R}, "att.overall": {expected.Att.Overall, actual.Att.Overall},
		"shot": {expected.Shot, actual.Shot}, "cross": {expected.Cross, actual.Cross},
		"overall": {expected.Overall, actual.Overall},
	}
	for name, pair := range values {
		if math.Abs(pair[0]-pair[1]) > tolerance {
			t.Errorf("%s = %.6f, want %.6f", name, pair[1], pair[0])
		}
	}
}
