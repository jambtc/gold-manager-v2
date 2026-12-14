package engine

import (
	"database/sql/driver"
	"math"
	"strings"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

func TestKickoffStrengthDepthKeepsLiveVersion(t *testing.T) {
	for _, tc := range []struct {
		name, side, payload, version string
		legacy                       bool
	}{
		{name: "new kickoff", side: "home", version: "2.3.0"},
		{name: "old home", side: "home", payload: `{"version":"2.2.0"}`, version: "2.2.0", legacy: true},
		{name: "current away", side: "away", payload: `{"version":"2.3.0"}`, version: "2.3.0"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			engine, mock, cleanup := newMockEngine(t)
			defer cleanup()
			column := tc.side + "_strength_profile"
			var value driver.Value
			if tc.payload != "" {
				value = tc.payload
			}
			mock.ExpectQuery("SELECT " + column + " FROM match_state").
				WithArgs(269).
				WillReturnRows(sqlmock.NewRows([]string{column}).AddRow(value))
			version, dept, lane, err := engine.kickoffStrengthDepth(269, tc.side)
			if err != nil {
				t.Fatal(err)
			}
			if version != tc.version || (len(dept) == 0) != tc.legacy || (len(lane) == 0) != tc.legacy {
				t.Fatalf("version=%q dept=%v lane=%v", version, dept, lane)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestKickoffStrengthDepthRejectsUnknownVersion(t *testing.T) {
	engine, mock, cleanup := newMockEngine(t)
	defer cleanup()
	mock.ExpectQuery("SELECT home_strength_profile FROM match_state").
		WithArgs(269).
		WillReturnRows(sqlmock.NewRows([]string{"home_strength_profile"}).AddRow(`{"version":"9.0.0"}`))
	if _, _, _, err := engine.kickoffStrengthDepth(269, "home"); err == nil {
		t.Fatal("unsupported version must not silently use the current strength contract")
	}
}

func TestRunTickRejectsUnknownKickoffVersionBeforeSideEffects(t *testing.T) {
	engine, mock, cleanup := newMockEngine(t)
	defer cleanup()
	expectTickLock(mock, 269)
	mock.ExpectQuery("SELECT \\* FROM match_state WHERE fixture_id").
		WithArgs(269).
		WillReturnRows(sqlmock.NewRows([]string{
			"fixture_id", "phase", "home_strength_profile", "away_strength_profile",
		}).AddRow(269, "FIRST_HALF", `{"version":"9.0.0"}`, nil))
	expectTickUnlock(mock, 269)
	if err := engine.RunTick(269); err == nil || !strings.Contains(err.Error(), "unsupported kickoff strength profile") {
		t.Fatalf("unexpected tick result: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestLegacyKickoffProfileDoesNotGainDepthDuringLive(t *testing.T) {
	slots := make([]strengthV2Slot, 5)
	for i := range slots {
		slots[i] = strengthV2Slot{
			PlayerRole: "MF", ExpectedRole: "MF", Lane: "C", Foot: "R",
			Skills: map[string]float64{"po": 50, "df": 50, "cn": 50, "pa": 50, "rg": 50, "cr": 50, "tc": 50, "tr": 50},
			Form:   100, Freshness: 100, Condition: 100,
		}
	}
	legacy := evaluateStrengthProfileV2WithDepth(slots, true, "balanced", "2.2.0", nil, nil)
	current := evaluateStrengthProfileV2WithStyle(slots, true, "balanced")
	if legacy.Mid.Overall != legacy.Depth.Mid.Quality || legacy.Mid.C != legacy.Depth.Mid.Lanes.C.Quality {
		t.Fatalf("legacy profile gained depth: %+v", legacy.Mid)
	}
	if current.Mid.Overall <= legacy.Mid.Overall || current.Mid.C <= legacy.Mid.C {
		t.Fatalf("current depth not applied: old=%+v current=%+v", legacy.Mid, current.Mid)
	}
	if legacy.Shot != current.Shot || legacy.Cross != current.Cross {
		t.Fatal("depth must not alter shot/cross")
	}
}

func TestStrengthV2SlotsFromRowsNormalizesStoredDisplayAndLiveFreshness(t *testing.T) {
	rows := []strengthV2PlayerRow{{
		PlayerID: 77, Position: "DF", Foot: "L", SlotZone: 1044,
		SkillPo: 50, SkillDf: 50, SkillCn: 50, SkillPa: 50,
		SkillRg: 50, SkillCr: 50, SkillTc: 50, SkillTr: 50,
		Age: 20, Form: 100, Freshness: 80, Condition: 100,
	}}
	experience := strengthV2Experience{
		Quadrants: map[int]map[string]float64{77: {"def_l": 10}},
		Cells:     map[int]map[int]float64{77: {44: 3}},
	}

	slots, err := strengthV2SlotsFromRows(rows, experience, 5)
	if err != nil {
		t.Fatal(err)
	}
	if len(slots) != 1 {
		t.Fatalf("slots = %d, want 1", len(slots))
	}
	slot := slots[0]
	if slot.ExpectedRole != "DF" || slot.Lane != "L" || slot.Freshness != 75.5 {
		t.Fatalf("unexpected normalized slot: %+v", slot)
	}
	if slot.QuadrantBonus != 10 || slot.CellBonus != 3 {
		t.Fatalf("experience missing: %+v", slot)
	}

	profile := evaluateStrengthProfileV2(slots, false)
	// Lane L has exactly 1 occupant, matching its own depth reference (r=1): factor=1, unaffected.
	if profile.Def.L != 54.75 {
		t.Fatalf("unexpected lane L: %+v", profile)
	}
	// SIP-0269: department n=1 is far below r_DF=4; (1/4)^0.14 ~= 0.8236 clamps to the floor 0.90,
	// so the department effective value (54.75 * 0.90) now differs from the single lane's own.
	if profile.Def.Overall != 49.275 {
		t.Fatalf("unexpected department overall: %+v", profile)
	}
}

func TestStrengthV2SlotsFromRowsRejectsUnknownFoot(t *testing.T) {
	rows := []strengthV2PlayerRow{{PlayerID: 88, Position: "DF", Foot: "", SlotZone: 1044}}
	_, err := strengthV2SlotsFromRows(rows, strengthV2Experience{}, 0)
	if err == nil || !strings.Contains(err.Error(), "player 88 has invalid foot") {
		t.Fatalf("unexpected error: %v", err)
	}
}

func TestStrengthV2ZoneLaneUsesTwoThreeTwoDisplayMapping(t *testing.T) {
	cases := map[int]string{
		1001: "L", 1002: "L",
		1003: "C", 1004: "C", 1005: "C",
		1006: "R", 1007: "R",
		21: "L", 22: "C", 23: "R",
		10: "C", 64: "C",
	}
	for zone, expected := range cases {
		if actual := normalizedZoneLane(zone); actual != expected {
			t.Errorf("zone %d lane = %s, want %s", zone, actual, expected)
		}
	}
}

func TestStrengthV2CreditBonusMatchesPHPFormula(t *testing.T) {
	want := 10.0 * (1 - math.Exp(-201.0/140.0))
	if got := strengthV2CreditBonus(100, 1, 10, 140); math.Abs(got-want) > 0.000001 {
		t.Fatalf("bonus = %.9f, want %.9f", got, want)
	}
}

func TestStrengthV2PlayerQueryUsesSnapshotWithoutYouthFilter(t *testing.T) {
	for _, side := range []string{"home", "away"} {
		query := strengthV2PlayerQuery(side)
		if strings.Contains(query, "is_youth") {
			t.Fatalf("%s query must trust snapshot formation, got youth filter", side)
		}
		wantColumn := "ms." + side + "_formation_id"
		if !strings.Contains(query, wantColumn) {
			t.Fatalf("%s query missing %s", side, wantColumn)
		}
	}
}
