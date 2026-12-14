package engine

import "encoding/json"

// Persist resolver outcomes, never infer won duels from ambient commentary.
func withPhaseStats(detail string, phase phaseOutcome) string {
	var payload map[string]interface{}
	if json.Unmarshal([]byte(detail), &payload) != nil || payload == nil {
		return detail
	}
	winner := ""
	if phase.MidWinner == "home" || phase.MidWinner == "away" {
		winner = phase.MidWinner
	}
	payload["match_stats"] = map[string]interface{}{
		"version": 1, "midfield_winner": winner, "attack_side": phase.AttackSide,
	}
	raw, err := json.Marshal(payload)
	if err != nil {
		return detail
	}
	return string(raw)
}
