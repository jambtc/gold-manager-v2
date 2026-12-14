package engine

import (
	"encoding/json"
	"testing"
)

func TestPhaseStatsSeparateAmbientBypassAndResolvedDuels(t *testing.T) {
	for _, tc := range []struct {
		phase  phaseOutcome
		winner string
		attack string
	}{
		{phaseOutcome{}, "", ""},
		{phaseOutcome{MidWinner: "home", AttackSide: "home"}, "home", "home"},
		{phaseOutcome{MidWinner: "away", AttackSide: "away"}, "away", "away"},
		{phaseOutcome{MidWinner: "home_long_ball", AttackSide: "home"}, "", "home"},
	} {
		var data struct {
			Stats struct {
				Version int    `json:"version"`
				Winner  string `json:"midfield_winner"`
				Attack  string `json:"attack_side"`
			} `json:"match_stats"`
		}
		if err := json.Unmarshal([]byte(withPhaseStats(`{"description":"test"}`, tc.phase)), &data); err != nil {
			t.Fatal(err)
		}
		if data.Stats.Version != 1 || data.Stats.Winner != tc.winner || data.Stats.Attack != tc.attack {
			t.Fatalf("wrong phase stats: %+v", data)
		}
	}
	for _, invalid := range []string{"", "null", "invalid"} {
		if got := withPhaseStats(invalid, phaseOutcome{}); got != invalid {
			t.Fatalf("changed invalid payload: %s", got)
		}
	}
}
