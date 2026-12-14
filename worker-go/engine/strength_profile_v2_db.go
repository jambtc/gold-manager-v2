package engine

import (
	"database/sql"
	"encoding/json"
	"fmt"
	"math"
	"strings"
)

type strengthV2PlayerRow struct {
	PlayerID  int     `db:"player_id"`
	Position  string  `db:"position"`
	Foot      string  `db:"foot"`
	SkillPo   float64 `db:"skill_po"`
	SkillDf   float64 `db:"skill_df"`
	SkillCn   float64 `db:"skill_cn"`
	SkillPa   float64 `db:"skill_pa"`
	SkillRg   float64 `db:"skill_rg"`
	SkillTc   float64 `db:"skill_tc"`
	SkillTr   float64 `db:"skill_tr"`
	SkillCr   float64 `db:"skill_cr"`
	Form      float64 `db:"form"`
	Freshness float64 `db:"freshness"`
	Condition float64 `db:"condition"`
	Age       int     `db:"age"`
	SlotZone  int     `db:"slot_zone"`
}

type strengthV2QuadrantExpRow struct {
	PlayerID       int    `db:"player_id"`
	Quadrant       string `db:"quadrant"`
	OfficialCredit int    `db:"official_credits"`
	FriendlyCredit int    `db:"friendly_credits"`
}

type strengthV2CellExpRow struct {
	PlayerID       int `db:"player_id"`
	Zone           int `db:"zone"`
	OfficialCredit int `db:"official_credits"`
	FriendlyCredit int `db:"friendly_credits"`
}

type strengthV2Experience struct {
	Quadrants map[int]map[string]float64
	Cells     map[int]map[int]float64
}

func (e *MatchEngine) populateStrengthV2Diagnostics(
	fixtureID int,
	homeFreshnessSpent int,
	awayFreshnessSpent int,
	diagnostic *matchDiagnostic,
) {
	home, err := e.strengthProfileV2ForSide(fixtureID, "home", homeFreshnessSpent, true)
	if err != nil {
		diagnostic.HomeStrengthV2Err = err.Error()
	} else {
		diagnostic.HomeStrengthV2 = &home
	}

	away, err := e.strengthProfileV2ForSide(fixtureID, "away", awayFreshnessSpent, true)
	if err != nil {
		diagnostic.AwayStrengthV2Err = err.Error()
	} else {
		diagnostic.AwayStrengthV2 = &away
	}

	populateStrengthV2LaneMatchupDiagnostics(diagnostic)
}

func populateStrengthV2LaneMatchupDiagnostics(diagnostic *matchDiagnostic) {
	if diagnostic == nil || diagnostic.HomeStrengthV2 == nil || diagnostic.AwayStrengthV2 == nil {
		return
	}

	home := evaluateStrengthV2LaneMatchup(*diagnostic.HomeStrengthV2, *diagnostic.AwayStrengthV2)
	away := evaluateStrengthV2LaneMatchup(*diagnostic.AwayStrengthV2, *diagnostic.HomeStrengthV2)
	diagnostic.HomeLaneMatchupV2 = &home
	diagnostic.AwayLaneMatchupV2 = &away
}

func (e *MatchEngine) strengthProfileV2ForSide(
	fixtureID int,
	side string,
	freshnessSpentHundredths int,
	live bool,
) (strengthProfileV2, error) {
	version, departmentDepth, laneDepth, err := e.kickoffStrengthDepth(fixtureID, side)
	if err != nil {
		return strengthProfileV2{}, err
	}
	rows, err := e.loadStrengthV2PlayerRows(fixtureID, side)
	if err != nil {
		return strengthProfileV2{}, err
	}
	if len(rows) == 0 {
		return evaluateStrengthProfileV2WithDepth(nil, live, "balanced", version, departmentDepth, laneDepth), nil
	}

	playerIDs := make([]int, 0, len(rows))
	seen := make(map[int]bool, len(rows))
	for _, row := range rows {
		if row.PlayerID > 0 && !seen[row.PlayerID] {
			seen[row.PlayerID] = true
			playerIDs = append(playerIDs, row.PlayerID)
		}
	}
	experience, err := e.loadStrengthV2Experience(playerIDs)
	if err != nil {
		return strengthProfileV2{}, err
	}
	staff, err := e.loadStrengthV2StaffProfile(fixtureID, side)
	if err != nil {
		return strengthProfileV2{}, err
	}

	spent := float64(freshnessSpentHundredths) / 100.0
	slots, err := strengthV2SlotsFromRows(rows, experience, spent)
	if err != nil {
		return strengthProfileV2{}, err
	}
	// SIP-0215: the match style comes from the fixture's snapshot, like every other tactic.
	// It trades one department for another, so it must reach the profile the gates score with.
	return evaluateStrengthProfileV2WithDepth(
		slots, live, e.loadFormationStyle(fixtureID, side), version, departmentDepth, laneDepth, staff,
	), nil
}

func (e *MatchEngine) kickoffStrengthDepth(fixtureID int, side string) (
	string, map[string]strengthV2DepthParams, map[string]strengthV2DepthParams, error,
) {
	column := "home_strength_profile"
	if side == "away" {
		column = "away_strength_profile"
	}
	var raw sql.NullString
	if err := e.DB.Get(&raw, "SELECT "+column+" FROM match_state WHERE fixture_id = ?", fixtureID); err != nil {
		return "", nil, nil, err
	}
	return strengthDepthForKickoffProfile(raw.String)
}

func strengthDepthForKickoffProfile(raw string) (
	string, map[string]strengthV2DepthParams, map[string]strengthV2DepthParams, error,
) {
	version := strengthProfileV2Config.Version
	if raw != "" {
		var snapshot struct {
			Version string `json:"version"`
		}
		if err := json.Unmarshal([]byte(raw), &snapshot); err != nil {
			return "", nil, nil, fmt.Errorf("invalid kickoff strength profile: %w", err)
		}
		if snapshot.Version == "" {
			return "", nil, nil, fmt.Errorf("kickoff strength profile has no version")
		}
		version = snapshot.Version
	}
	switch version {
	case strengthProfileV2Config.Version:
		return version, strengthProfileV2Config.DepthFactorDepartment, strengthProfileV2Config.DepthFactorLane, nil
	case "2.2.0":
		return version, nil, nil, nil
	default:
		return "", nil, nil, fmt.Errorf("unsupported kickoff strength profile version %q", version)
	}
}

// loadFormationStyle reads the match style from the fixture's snapshot. An unknown or empty
// style resolves to neutral in strengthV2StyleFit, so a missing row cannot skew a match.
func (e *MatchEngine) loadFormationStyle(fixtureID int, side string) string {
	formationCol := "ms.home_formation_id"
	if side == "away" {
		formationCol = "ms.away_formation_id"
	}
	var style string
	if err := e.DB.Get(&style, fmt.Sprintf(
		`SELECT COALESCE(f.tactic, 'balanced')
		 FROM match_state ms JOIN formation f ON f.id = %s
		 WHERE ms.fixture_id = ?`, formationCol), fixtureID); err != nil {
		return "balanced"
	}
	return style
}

func (e *MatchEngine) loadStrengthV2PlayerRows(fixtureID int, side string) ([]strengthV2PlayerRow, error) {
	query := strengthV2PlayerQuery(side)
	rows := []strengthV2PlayerRow{}
	if err := e.DB.Select(&rows, query, fixtureID, fixtureID, side); err != nil {
		return nil, err
	}
	return rows, nil
}

func strengthV2PlayerQuery(side string) string {
	formationCol := "ms.home_formation_id"
	if side == "away" {
		formationCol = "ms.away_formation_id"
	}
	return fmt.Sprintf(`
		SELECT p.id AS player_id, p.position, COALESCE(p.foot, '') AS foot,
		       p.skill_po, p.skill_df, p.skill_cn, p.skill_pa, p.skill_rg,
		       p.skill_tc, p.skill_tr, p.skill_cr,
		       p.form, p.freshness, p.`+"`condition`"+`, p.age, fs.zone AS slot_zone
		FROM match_state ms
		JOIN formation_slot fs ON fs.formation_id = %s
		JOIN player p ON p.id = fs.player_id
		WHERE ms.fixture_id = ?
		  AND %s
		  AND fs.player_id IS NOT NULL
		  AND NOT EXISTS (
		      SELECT 1 FROM match_event me
		      WHERE me.fixture_id = ?
		        AND me.team_side = ?
		        AND me.player_id = fs.player_id
		        AND me.type IN ('red_card','injury')
		  )
	`, formationCol, OnPitchSQL("fs.zone"))
}

func (e *MatchEngine) loadStrengthV2Experience(playerIDs []int) (strengthV2Experience, error) {
	experience := strengthV2Experience{
		Quadrants: map[int]map[string]float64{},
		Cells:     map[int]map[int]float64{},
	}
	if len(playerIDs) == 0 {
		return experience, nil
	}

	placeholders := strings.TrimSuffix(strings.Repeat("?,", len(playerIDs)), ",")
	args := make([]interface{}, len(playerIDs))
	for i, playerID := range playerIDs {
		args[i] = playerID
	}

	quadrantRows := []strengthV2QuadrantExpRow{}
	if err := e.DB.Select(
		&quadrantRows,
		"SELECT player_id, quadrant, official_credits, friendly_credits FROM player_quadrant_exp WHERE player_id IN ("+placeholders+")",
		args...,
	); err != nil {
		return experience, err
	}
	for _, row := range quadrantRows {
		if experience.Quadrants[row.PlayerID] == nil {
			experience.Quadrants[row.PlayerID] = map[string]float64{}
		}
		experience.Quadrants[row.PlayerID][row.Quadrant] = strengthV2CreditBonus(
			row.OfficialCredit,
			row.FriendlyCredit,
			10.0,
			140.0,
		)
	}

	cellRows := []strengthV2CellExpRow{}
	if err := e.DB.Select(
		&cellRows,
		"SELECT player_id, zone, official_credits, friendly_credits FROM player_cell_exp WHERE player_id IN ("+placeholders+")",
		args...,
	); err != nil {
		return experience, err
	}
	for _, row := range cellRows {
		if experience.Cells[row.PlayerID] == nil {
			experience.Cells[row.PlayerID] = map[int]float64{}
		}
		experience.Cells[row.PlayerID][row.Zone] = strengthV2CreditBonus(
			row.OfficialCredit,
			row.FriendlyCredit,
			3.0,
			90.0,
		)
	}

	return experience, nil
}

func strengthV2SlotsFromRows(
	rows []strengthV2PlayerRow,
	experience strengthV2Experience,
	freshnessSpent float64,
) ([]strengthV2Slot, error) {
	slots := make([]strengthV2Slot, 0, len(rows))
	for _, row := range rows {
		foot := strings.ToUpper(strings.TrimSpace(row.Foot))
		if foot != "L" && foot != "R" && foot != "LR" {
			return nil, fmt.Errorf("player %d has invalid foot %q", row.PlayerID, row.Foot)
		}
		expectedRole := normalizedZoneRole(row.SlotZone)
		lane := normalizedZoneLane(row.SlotZone)
		displayZone := normalizedDisplayZone(row.SlotZone)
		quadrant := strengthV2Quadrant(expectedRole, lane)
		quadrantBonus := experience.Quadrants[row.PlayerID][quadrant]
		cellBonus := experience.Cells[row.PlayerID][displayZone]
		slots = append(slots, strengthV2Slot{
			PlayerRole:   row.Position,
			ExpectedRole: expectedRole,
			Lane:         lane,
			Foot:         foot,
			Skills: map[string]float64{
				"po": row.SkillPo, "df": row.SkillDf, "cn": row.SkillCn, "pa": row.SkillPa,
				"rg": row.SkillRg, "cr": row.SkillCr, "tc": row.SkillTc, "tr": row.SkillTr,
			},
			Form:          row.Form,
			Freshness:     clampFloat(row.Freshness-freshnessSpent*matchFreshnessAgeMultiplier(row.Age), 0, 100),
			Condition:     row.Condition,
			QuadrantBonus: quadrantBonus,
			CellBonus:     cellBonus,
		})
	}
	return slots, nil
}

func normalizedZoneLane(zone int) string {
	forceDisplay := false
	if zone >= 1001 && zone <= 1063 {
		zone -= 1000
		forceDisplay = true
	}
	if !forceDisplay && (zone == 10 || zone == 64) {
		return "C"
	}
	if !forceDisplay {
		row, lane := zone/10, zone%10
		if row >= 2 && row <= 10 && lane >= 1 && lane <= 3 {
			return map[int]string{1: "L", 2: "C", 3: "R"}[lane]
		}
	}
	if zone >= 1 && zone <= 63 {
		column := ((zone - 1) % 7) + 1
		if column <= 2 {
			return "L"
		}
		if column >= 6 {
			return "R"
		}
	}
	return "C"
}

func normalizedDisplayZone(zone int) int {
	if zone >= 1001 && zone <= 1063 {
		return zone - 1000
	}
	if zone == 10 || zone == 64 {
		return 64
	}
	row, lane := zone/10, zone%10
	if row >= 2 && row <= 10 && lane >= 1 && lane <= 3 {
		displayRow := 11 - row
		column := map[int]int{1: 2, 2: 4, 3: 6}[lane]
		return ((displayRow - 1) * 7) + column
	}
	if zone >= 1 && zone <= 63 {
		return zone
	}
	return 32
}

func strengthV2Quadrant(expectedRole, lane string) string {
	if expectedRole == "GK" {
		return "gk"
	}
	band := map[string]string{"DF": "def", "MF": "mid", "FW": "att"}[expectedRole]
	return band + "_" + strings.ToLower(lane)
}

func strengthV2CreditBonus(official, friendly int, cap, scale float64) float64 {
	raw := float64(official*2 + friendly)
	return math.Min(cap, cap*(1-math.Exp(-raw/scale)))
}
