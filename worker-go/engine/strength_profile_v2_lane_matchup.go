package engine

import "fmt"

type strengthV2LaneDuel struct {
	DefendingLane        string  `json:"defending_lane"`
	Attacking            float64 `json:"attacking"`
	Defending            float64 `json:"defending"`
	Ratio                float64 `json:"ratio"`
	SelectionProbability float64 `json:"selection_probability,omitempty"`
}

type strengthV2LaneMatchup struct {
	Version string                        `json:"version"`
	Mirror  map[string]string             `json:"mirror"`
	Mid     map[string]strengthV2LaneDuel `json:"mid"`
	Attack  map[string]strengthV2LaneDuel `json:"attack"`
}

func evaluateStrengthV2LaneMatchup(attacker, defender strengthProfileV2) strengthV2LaneMatchup {
	return evaluateStrengthV2LaneMatchupWithFocus(attacker, defender, "", 0)
}

func evaluateStrengthV2LaneMatchupWithFocus(attacker, defender strengthProfileV2, focusTactic string, focusLevel float64) strengthV2LaneMatchup {
	mirror := map[string]string{"l": "r", "c": "c", "r": "l"}
	return strengthV2LaneMatchup{
		Version: strengthProfileV2Config.Version,
		Mirror:  mirror,
		Mid:     strengthV2CompareLaneBand(attacker.Mid, defender.Mid, mirror, true, strengthV2LaneSelectionWeights(focusTactic, focusLevel)),
		Attack:  strengthV2CompareLaneBand(attacker.Att, defender.Def, mirror, false, nil),
	}
}

func strengthV2CompareLaneBand(attacking, defending laneStrengthV2, mirror map[string]string, withSelection bool, selectionWeights map[string]float64) map[string]strengthV2LaneDuel {
	lanes := []string{"l", "c", "r"}
	attackingValues := map[string]float64{"l": attacking.L, "c": attacking.C, "r": attacking.R}
	defendingValues := map[string]float64{"l": defending.L, "c": defending.C, "r": defending.R}
	rows := map[string]strengthV2LaneDuel{}
	ratios := map[string]float64{}
	ratioTotal := 0.0

	for _, lane := range lanes {
		defendingLane := mirror[lane]
		attackScore := strengthV2LaneMatchupScore(attackingValues[lane])
		defenceScore := strengthV2LaneMatchupScore(defendingValues[defendingLane])
		ratio := attackScore / defenceScore
		weight := selectionWeights[lane]
		if weight <= 0 {
			weight = 1
		}
		ratios[lane] = ratio * weight
		rows[lane] = strengthV2LaneDuel{
			DefendingLane: defendingLane,
			Attacking:     strengthV2Round(attackScore),
			Defending:     strengthV2Round(defenceScore),
			Ratio:         strengthV2Round(ratio),
		}
		ratioTotal += ratios[lane]
	}

	if !withSelection {
		return rows
	}

	floor := strengthProfileV2Config.LaneSelectionFloor
	capValue := strengthProfileV2Config.LaneSelectionCap
	if err := strengthV2ValidateLaneSelectionBounds(floor, capValue, len(lanes)); err != nil {
		panic(err)
	}
	available := 100.0 - floor*float64(len(lanes))
	if available < 0 {
		available = 0
	}
	allocated := 0.0
	for index, lane := range lanes {
		row := rows[lane]
		probability := floor + available*ratios[lane]/ratioTotal
		if index == len(lanes)-1 {
			probability = 100.0 - allocated
		}
		probability = clampFloat(probability, floor, capValue)
		row.SelectionProbability = strengthV2Round(probability)
		rows[lane] = row
		allocated += probability
	}

	return rows
}

func strengthV2LaneSelectionWeights(focusTactic string, focusLevel float64) map[string]float64 {
	weights := map[string]float64{"l": 1, "c": 1, "r": 1}
	level := clampFloat(focusLevel, 0, 100) / 100.0
	switch focusTactic {
	case "ampiezza_fasce":
		multiplier := 1.0 + level*strengthProfileV2Config.LaneWingFocusWeight/100.0
		weights["l"] = multiplier
		weights["r"] = multiplier
	case "attacco_centrale":
		weights["c"] = 1.0 + level*strengthProfileV2Config.LaneCentralFocusWeight/100.0
	}
	return weights
}

func strengthV2ValidateLaneSelectionBounds(floor, capValue float64, laneCount int) error {
	if laneCount <= 0 || floor < 0 || floor*float64(laneCount) > 100 || capValue < floor || capValue > 100 {
		return fmt.Errorf("invalid StrengthProfile v2 lane selection bounds")
	}
	if capValue < 100-float64(laneCount-1)*floor {
		return fmt.Errorf("StrengthProfile v2 lane selection cap cannot preserve a 100%% total")
	}
	return nil
}

func strengthV2LaneMatchupScore(value float64) float64 {
	return clampFloat(value, 1, 99)
}
