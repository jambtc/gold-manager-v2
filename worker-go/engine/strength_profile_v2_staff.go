package engine

import (
	"fmt"
	"strings"
)

type strengthV2StaffRow struct {
	Role         string  `db:"role" json:"role"`
	Efficiency   float64 `db:"efficiency" json:"efficiency"`
	PlayingStyle string  `db:"playing_style" json:"playing_style"`
}

type strengthV2StaffProfile struct {
	TechnicalPercent map[string]float64 `json:"technical_percent"`
	CoachStyle       string             `json:"coach_style"`
	CoachEfficiency  float64            `json:"coach_efficiency"`
	Gate             map[string]float64 `json:"gate"`
}

func (e *MatchEngine) loadStrengthV2StaffProfile(fixtureID int, side string) (strengthV2StaffProfile, error) {
	teamColumn := "f.home_team_id"
	if side == "away" {
		teamColumn = "f.away_team_id"
	}
	rows := []strengthV2StaffRow{}
	query := fmt.Sprintf(`
		SELECT s.role, s.efficiency, COALESCE(s.playing_style, '') AS playing_style
		FROM fixture f
		JOIN staff s ON s.team_id = %s
		WHERE f.id = ?
	`, teamColumn)
	if err := e.DB.Select(&rows, query, fixtureID); err != nil {
		return strengthV2StaffProfile{}, err
	}
	return strengthV2StaffProfileFromRows(rows), nil
}

func strengthV2StaffProfileFromRows(rows []strengthV2StaffRow) strengthV2StaffProfile {
	departments := []string{"GK", "DF", "MF", "FW"}
	technical := map[string]float64{"GK": 0, "DF": 0, "MF": 0, "FW": 0}
	coachStyle := "balanced"
	coachEfficiency := 0.0

	for _, row := range rows {
		role := strings.TrimSpace(row.Role)
		efficiency := clampFloat(row.Efficiency, 0, 100)
		for department, coefficient := range strengthProfileV2Config.StaffTechnicalCoefficients[role] {
			technical[department] += efficiency * coefficient
		}

		if role != "head_coach" || efficiency <= coachEfficiency {
			continue
		}
		style := strings.TrimSpace(row.PlayingStyle)
		if _, ok := strengthProfileV2Config.StaffStyleGate[style]; !ok {
			style = "balanced"
		}
		coachStyle = style
		coachEfficiency = efficiency
	}

	for _, department := range departments {
		technical[department] = strengthV2Round(clampFloat(
			technical[department],
			0,
			strengthProfileV2Config.StaffTechnicalCap,
		))
	}

	gate := map[string]float64{}
	targets := strengthProfileV2Config.StaffStyleGate[coachStyle]
	ratio := coachEfficiency / 100.0
	for _, department := range departments {
		target := targets[department]
		gate[department] = strengthV2Round(1.0 + (target-1.0)*ratio)
	}

	return strengthV2StaffProfile{
		TechnicalPercent: technical,
		CoachStyle:       coachStyle,
		CoachEfficiency:  strengthV2Round(coachEfficiency),
		Gate:             gate,
	}
}

func normalizeStrengthV2StaffProfile(profile strengthV2StaffProfile) strengthV2StaffProfile {
	normalized := strengthV2StaffProfileFromRows(nil)
	for _, department := range []string{"GK", "DF", "MF", "FW"} {
		normalized.TechnicalPercent[department] = strengthV2Round(clampFloat(
			profile.TechnicalPercent[department],
			0,
			strengthProfileV2Config.StaffTechnicalCap,
		))
		if value, ok := profile.Gate[department]; ok {
			normalized.Gate[department] = strengthV2Round(clampFloat(value, 0.5, 1.5))
		} else {
			normalized.Gate[department] = 1
		}
	}
	if _, ok := strengthProfileV2Config.StaffStyleGate[profile.CoachStyle]; ok {
		normalized.CoachStyle = profile.CoachStyle
	}
	normalized.CoachEfficiency = strengthV2Round(clampFloat(profile.CoachEfficiency, 0, 100))
	return normalized
}

func staffTechnicalMultiplier(profile strengthV2StaffProfile, department string) float64 {
	return 1.0 + clampFloat(profile.TechnicalPercent[department], 0, strengthProfileV2Config.StaffTechnicalCap)/100.0
}

func staffGateMultiplier(profile strengthV2StaffProfile, department string) float64 {
	if value, ok := profile.Gate[department]; ok {
		return clampFloat(value, 0.5, 1.5)
	}
	return 1.0
}

func applyTechnicalStaffToTickStrength(strength tickStrength, profile strengthV2StaffProfile) tickStrength {
	strength.GKPow *= staffTechnicalMultiplier(profile, "GK")
	strength.DefScore *= staffTechnicalMultiplier(profile, "DF")
	strength.MidScore *= staffTechnicalMultiplier(profile, "MF")
	strength.AttScore *= staffTechnicalMultiplier(profile, "FW")
	strength.ShotPow *= staffTechnicalMultiplier(profile, "FW")
	strength.CrBonus *= staffTechnicalMultiplier(profile, "FW")
	return strength
}
