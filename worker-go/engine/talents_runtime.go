package engine

import (
	"fmt"
	"strings"
)

// talentHolder identifies the real on-pitch player whose talent affects an action.
// The frozen match formation is the source of truth for senior and youth fixtures.
type talentHolder struct {
	PlayerID int
	Name     string
	Position string
	Zone     int
	Level    int
}

var canonicalActionTalents = [...]string{
	"creativita",
	"dribbling",
	"velocita",
	"visione",
	"marcatura",
	"riflessi",
	"finalizzazione",
	"freddezza",
	"calci_piazzati",
	"colpo_di_testa",
}

func talentZoneRelevant(code string, zone int) bool {
	// Formation slots may use the unambiguous stored-display encoding (1001-1063).
	// Decode it before using the shared current-zone normalizer.
	if zone >= 1001 && zone <= 1063 {
		zone -= 1000
		if zone == 64 {
			zone = 10
		} else {
			legacyRow := ((zone - 1) / 7) + 1
			legacyCol := ((zone - 1) % 7) + 1
			row := 11 - legacyRow
			lane := 2
			if legacyCol <= 2 {
				lane = 1
			} else if legacyCol >= 6 {
				lane = 3
			}
			zone = row*10 + lane
		}
	} else {
		zone = normalizeToCurrentZone(zone)
	}
	if zone == 10 {
		return code == "riflessi"
	}
	row := zone / 10
	switch code {
	case "riflessi":
		return false
	case "marcatura":
		return row >= 2 && row <= 7
	case "creativita", "dribbling", "visione", "finalizzazione", "freddezza":
		return row >= 5 && row <= 10
	case "velocita", "calci_piazzati", "colpo_di_testa":
		return row >= 2 && row <= 10
	default:
		return false
	}
}

// teamTalentHolder returns the strongest relevant holder in the active frozen XI.
// Tie-break: stronger player first, then stable player id.
func (e *MatchEngine) teamTalentHolder(fixtureID int, side, code string) talentHolder {
	return e.teamTalentHolders(fixtureID, side)[code]
}

// teamTalentHolders loads every talent in one query and keeps one real, role-relevant
// holder per code. This runs at most once per side plus once for credited action/tick.
func (e *MatchEngine) teamTalentHolders(fixtureID int, side string) map[string]talentHolder {
	formationCol := "ms.home_formation_id"
	if side == "away" {
		formationCol = "ms.away_formation_id"
	}
	type row struct {
		PlayerID     int    `db:"player_id"`
		Name         string `db:"name"`
		Position     string `db:"position"`
		Zone         int    `db:"zone"`
		GeneralSkill int    `db:"general_skill"`
		Code         string `db:"code"`
		Level        int    `db:"level"`
	}
	rows := []row{}
	query := fmt.Sprintf(`
		SELECT p.id AS player_id, p.name, p.position, fs.zone, p.general_skill, pt.code, pt.level
		FROM match_state ms
		JOIN formation_slot fs ON fs.formation_id = %s
		JOIN player p ON p.id = fs.player_id
		JOIN player_talent pt ON pt.player_id = p.id
		WHERE ms.fixture_id = ?
		  AND %s
		  AND fs.player_id IS NOT NULL
		  AND NOT EXISTS (
		      SELECT 1 FROM match_event me
		      WHERE me.fixture_id = ms.fixture_id
		        AND me.team_side = ?
		        AND me.player_id = p.id
		        AND me.type IN ('red_card','injury')
		  )
		ORDER BY pt.level DESC, p.general_skill DESC, p.id ASC`, formationCol, OnPitchSQL("fs.zone"))
	if err := e.DB.Select(&rows, query, fixtureID, side); err != nil {
		return map[string]talentHolder{}
	}
	holders := make(map[string]talentHolder, len(canonicalActionTalents))
	for _, candidate := range rows {
		code := strings.ToLower(strings.TrimSpace(candidate.Code))
		if candidate.Level <= 0 || !talentZoneRelevant(code, candidate.Zone) {
			continue
		}
		if _, exists := holders[code]; exists {
			continue
		}
		holders[code] = talentHolder{
			PlayerID: candidate.PlayerID,
			Name:     candidate.Name,
			Position: candidate.Position,
			Zone:     candidate.Zone,
			Level:    candidate.Level,
		}
	}
	return holders
}

// teamActionTalents exposes only current action talents. Character-like legacy
// codes intentionally do not affect matches.
func (e *MatchEngine) teamActionTalents(fixtureID int, side string) map[string]int {
	levels := make(map[string]int, len(canonicalActionTalents))
	holders := e.teamTalentHolders(fixtureID, side)
	for _, code := range canonicalActionTalents {
		levels[code] = holders[code].Level
	}
	return levels
}

func (e *MatchEngine) teamHeadingTalentLevel(fixtureID int, side string) int {
	return e.teamTalentHolder(fixtureID, side, "colpo_di_testa").Level
}
