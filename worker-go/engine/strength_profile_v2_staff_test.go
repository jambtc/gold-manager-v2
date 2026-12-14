package engine

import (
	"encoding/json"
	"math"
	"os"
	"testing"
)

type strengthV2StaffGoldenFixture struct {
	Tolerance float64                     `json:"tolerance"`
	Cases     []strengthV2StaffGoldenCase `json:"cases"`
}

type strengthV2StaffGoldenCase struct {
	Name     string                 `json:"name"`
	Staff    []strengthV2StaffRow   `json:"staff"`
	Expected strengthV2StaffProfile `json:"expected"`
}

func TestStrengthV2StaffProfileSharedGoldenCases(t *testing.T) {
	data, err := os.ReadFile(strengthV2ResourcePath(t, "staff-match-profile-v1-golden.json"))
	if err != nil {
		t.Fatal(err)
	}
	fixture := strengthV2StaffGoldenFixture{}
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatal(err)
	}
	for _, testCase := range fixture.Cases {
		t.Run(testCase.Name, func(t *testing.T) {
			actual := strengthV2StaffProfileFromRows(testCase.Staff)
			assertStrengthV2StaffProfileEqual(t, testCase.Expected, actual, fixture.Tolerance)
		})
	}
}

func assertStrengthV2StaffProfileEqual(t *testing.T, expected, actual strengthV2StaffProfile, tolerance float64) {
	t.Helper()
	if expected.CoachStyle != actual.CoachStyle {
		t.Errorf("coach style = %s, want %s", actual.CoachStyle, expected.CoachStyle)
	}
	if math.Abs(expected.CoachEfficiency-actual.CoachEfficiency) > tolerance {
		t.Errorf("coach efficiency = %.6f, want %.6f", actual.CoachEfficiency, expected.CoachEfficiency)
	}
	for _, department := range []string{"GK", "DF", "MF", "FW"} {
		if math.Abs(expected.TechnicalPercent[department]-actual.TechnicalPercent[department]) > tolerance {
			t.Errorf("technical %s = %.6f, want %.6f", department, actual.TechnicalPercent[department], expected.TechnicalPercent[department])
		}
		if math.Abs(expected.Gate[department]-actual.Gate[department]) > tolerance {
			t.Errorf("gate %s = %.6f, want %.6f", department, actual.Gate[department], expected.Gate[department])
		}
	}
}

func TestStaffTechnicalProfileMapsToOneEngineDepartmentOnly(t *testing.T) {
	staff := strengthV2StaffProfile{TechnicalPercent: map[string]float64{
		"GK": 2, "DF": 3, "MF": 4, "FW": 5,
	}}
	actual := applyTechnicalStaffToTickStrength(tickStrength{
		GKPow: 100, DefScore: 100, MidScore: 100, AttScore: 100, ShotPow: 100, CrBonus: 100,
	}, staff)
	if actual.GKPow != 102 || actual.DefScore != 103 || actual.MidScore != 104 {
		t.Fatalf("unexpected defensive/mid profile: %+v", actual)
	}
	if actual.AttScore != 105 || actual.ShotPow != 105 || actual.CrBonus != 105 {
		t.Fatalf("unexpected attack profile: %+v", actual)
	}
}

func TestStaffCoachGateDefaultsNeutralAndUsesCanonicalValue(t *testing.T) {
	if got := staffGateMultiplier(strengthV2StaffProfile{}, "MF"); got != 1 {
		t.Fatalf("empty gate = %.6f, want 1", got)
	}
	staff := strengthV2StaffProfile{Gate: map[string]float64{"DF": 1.05, "MF": 1, "FW": 0.97}}
	if staffGateMultiplier(staff, "DF") != 1.05 || staffGateMultiplier(staff, "FW") != 0.97 {
		t.Fatalf("unexpected gates: %+v", staff.Gate)
	}
}
