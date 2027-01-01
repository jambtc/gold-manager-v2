package engine

import "strings"

// #158: tactic_change commentary is chosen by what actually changes, so the line never says
// "they sit deep" while the team goes ultra offensive. The subtypes match commentary_template.subtype.
const (
	tacticSubtypeAttack      = "attack"
	tacticSubtypeDefend      = "defend"
	tacticSubtypeMarkingMan  = "marking_man"
	tacticSubtypeMarkingZone = "marking_zone"
	tacticSubtypeOffsideOn   = "offside_on"
	tacticSubtypeOffsideOff  = "offside_off"
)

// tacticRank orders the tactics from the most defensive to the most offensive.
var tacticRank = map[string]int{
	"ultra_defensive": -3,
	"very_defensive":  -2,
	"defensive":       -1,
	"balanced":        0,
	"offensive":       1,
	"very_offensive":  2,
	"ultra_offensive": 3,
}

// tacticChangeSubtype names the main change from prev to next: the attacking direction first,
// then marking, then the offside trap. "" means a generic line (only the trained tactic changed,
// or a tactic name the ranking does not know).
func tacticChangeSubtype(prev, next cpuTacticDecision) string {
	if prev.Tactic != next.Tactic {
		p, okPrev := tacticRank[prev.Tactic]
		n, okNext := tacticRank[next.Tactic]
		switch {
		case !okPrev || !okNext:
			return ""
		case n > p:
			return tacticSubtypeAttack
		case n < p:
			return tacticSubtypeDefend
		}
	}
	if prev.Marking != next.Marking {
		switch next.Marking {
		case "man":
			return tacticSubtypeMarkingMan
		case "zone":
			return tacticSubtypeMarkingZone
		}
	}
	if (prev.OffsideTrap > 0) != (next.OffsideTrap > 0) {
		if next.OffsideTrap > 0 {
			return tacticSubtypeOffsideOn
		}
		return tacticSubtypeOffsideOff
	}
	return ""
}

// templateDoesNotNameCoach keeps the lines written without a coach, for teams that have none:
// "Mossa tattica di L'allenatore" reads wrong in the middle of a sentence.
func templateDoesNotNameCoach(text string) bool {
	return !strings.Contains(text, "{coach}")
}

// filterTemplateRows keeps the rows whose text passes keep; a nil keep keeps them all.
func filterTemplateRows(rows []commentaryTemplateRow, keep func(text string) bool) []commentaryTemplateRow {
	if keep == nil {
		return rows
	}
	out := make([]commentaryTemplateRow, 0, len(rows))
	for _, row := range rows {
		if keep(row.Text) {
			out = append(out, row)
		}
	}
	return out
}

// tacticInPlayForTeam reads the tactic of the formation a team is playing with in a fixture,
// before a command changes it.
func (e *MatchEngine) tacticInPlayForTeam(fixtureID, teamID int) (cpuTacticDecision, error) {
	var current cpuTacticDecision
	err := e.DB.Get(&current, `
		SELECT COALESCE(f.tactic, '') AS tactic, COALESCE(f.marking, '') AS marking,
		       COALESCE(f.offside_trap, 0) AS offside_trap, COALESCE(f.trained_tactic, '') AS trained_tactic
		FROM match_state ms JOIN formation f ON f.id IN (ms.home_formation_id, ms.away_formation_id)
		WHERE ms.fixture_id = ? AND f.team_id = ?
		LIMIT 1`, fixtureID, teamID)
	return current, err
}
