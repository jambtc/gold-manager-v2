package engine

import (
	"encoding/json"
	"fmt"
	"os"
)

// SIP-0269 step 4: calibration.go's RunBatchCalibration needs a real []strengthV2Slot to exercise
// the depth factor (calibrationStrengthProfile's flat scalar never counts occupants). This file
// gives it two ways to build one, without duplicating the per-player literal pattern every existing
// golden test already hand-writes (strengthV2TestSlot in strength_profile_v2_test.go):
//   - syntheticFormationSlots: same quality for every slot, only the department/lane counts vary —
//     isolates the depth factor's own effect ("same skill, different distribution").
//   - loadCalibrationRosters: reads real XI snapshots exported once by
//     scripts/strength-depth-baseline.php (same query pattern as the SIP-0269 step-1 baseline),
//     for the "realistic rosters, repeatable seeds" half of step 4.

// calibrationLane cycles outfield slots across the three lanes so a department's occupants aren't
// all stacked on one side — same L/C/R spread convention as strengthV2TestSlot's lane/foot pairing.
var calibrationLanes = []string{"L", "C", "R"}

// syntheticFormationSlots builds a full XI at uniform quality from department counts (e.g.
// {"GK":1,"DF":4,"MF":3,"FW":3}), so two formations can be compared with skill, readiness, tactic
// and staff all equal and only the department/lane distribution differing — SIP-0269 step 4, leg A.
func syntheticFormationSlots(counts map[string]int, quality float64) []strengthV2Slot {
	slots := make([]strengthV2Slot, 0, 11)
	for _, role := range []string{"GK", "DF", "MF", "FW"} {
		n := counts[role]
		for i := 0; i < n; i++ {
			lane := "C"
			if role != "GK" {
				lane = calibrationLanes[i%len(calibrationLanes)]
			}
			foot := "R"
			if lane == "L" {
				foot = "L"
			}
			slots = append(slots, strengthV2Slot{
				PlayerRole:   role,
				ExpectedRole: role,
				Lane:         lane,
				Foot:         foot,
				Skills: map[string]float64{
					"po": quality, "df": quality, "cn": quality, "pa": quality,
					"rg": quality, "cr": quality, "tc": quality, "tr": quality,
				},
				Form: 100, Freshness: 100, Condition: 100,
			})
		}
	}
	return slots
}

// calibrationRosterSlot mirrors strengthV2Slot's shape for JSON (de)serialization — strengthV2Slot
// itself carries no json tags (it's only ever built in-process today), so the export/import contract
// lives here rather than widening that struct's responsibility.
type calibrationRosterSlot struct {
	PlayerRole   string             `json:"player_role"`
	ExpectedRole string             `json:"expected_role"`
	Lane         string             `json:"lane"`
	Foot         string             `json:"foot"`
	Skills       map[string]float64 `json:"skills"`
	Form         float64            `json:"form"`
	Freshness    float64            `json:"freshness"`
	Condition    float64            `json:"condition"`
}

type calibrationRosterFile struct {
	Version string `json:"version"`
	Rosters map[string]struct {
		FixtureID int                     `json:"fixture_id"`
		Slots     []calibrationRosterSlot `json:"slots"`
	} `json:"rosters"`
}

// resolveCalibrationSlots fills in HomeSlots/AwaySlots from the higher-level, cross-package-
// reachable fields (Formation+Quality, or RostersFile+RosterName) when the slots themselves weren't
// already set directly — the one place BatchCalibrationConfig's three input forms (see its own doc
// comment) collapse into the single []strengthV2Slot RunBatchCalibration actually consumes.
func resolveCalibrationSlots(config *BatchCalibrationConfig) error {
	resolve := func(slots []strengthV2Slot, rosterName string, formation map[string]int, quality float64) ([]strengthV2Slot, error) {
		if len(slots) > 0 {
			return slots, nil
		}
		if rosterName != "" {
			rosters, err := loadCalibrationRosters(config.RostersFile)
			if err != nil {
				return nil, err
			}
			found, ok := rosters[rosterName]
			if !ok {
				return nil, fmt.Errorf("roster %q not found in %q", rosterName, config.RostersFile)
			}
			return found, nil
		}
		if len(formation) > 0 {
			return syntheticFormationSlots(formation, quality), nil
		}
		return nil, nil
	}

	homeSlots, err := resolve(config.HomeSlots, config.HomeRosterName, config.HomeFormation, config.HomeFormationQuality)
	if err != nil {
		return fmt.Errorf("home: %w", err)
	}
	awaySlots, err := resolve(config.AwaySlots, config.AwayRosterName, config.AwayFormation, config.AwayFormationQuality)
	if err != nil {
		return fmt.Errorf("away: %w", err)
	}
	config.HomeSlots = homeSlots
	config.AwaySlots = awaySlots
	return nil
}

// loadCalibrationRosters reads a roster-export JSON (see scripts/strength-depth-baseline.php's
// export mode) and returns every named roster as a ready []strengthV2Slot, keyed by name.
func loadCalibrationRosters(path string) (map[string][]strengthV2Slot, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return nil, fmt.Errorf("read calibration rosters %q: %w", path, err)
	}
	var file calibrationRosterFile
	if err := json.Unmarshal(raw, &file); err != nil {
		return nil, fmt.Errorf("parse calibration rosters %q: %w", path, err)
	}
	out := make(map[string][]strengthV2Slot, len(file.Rosters))
	for name, roster := range file.Rosters {
		slots := make([]strengthV2Slot, 0, len(roster.Slots))
		for _, s := range roster.Slots {
			slots = append(slots, strengthV2Slot{
				PlayerRole:   s.PlayerRole,
				ExpectedRole: s.ExpectedRole,
				Lane:         s.Lane,
				Foot:         s.Foot,
				Skills:       s.Skills,
				Form:         s.Form,
				Freshness:    s.Freshness,
				Condition:    s.Condition,
			})
		}
		out[name] = slots
	}
	return out, nil
}
