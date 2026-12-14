package engine

import "encoding/json"

// PHP owns the palette algorithm. Go freezes only raw crest colors and its version.
func (e *MatchEngine) freezeKitSnapshot(fixtureID int) error {
	var hl, hr, al, ar string
	err := e.DB.QueryRow(`SELECT COALESCE(h.color_left,''), COALESCE(h.color_right,''),
		COALESCE(a.color_left,''), COALESCE(a.color_right,'') FROM fixture f
		JOIN team h ON h.id = f.home_team_id JOIN team a ON a.id = f.away_team_id WHERE f.id = ?`, fixtureID).Scan(&hl, &hr, &al, &ar)
	if err != nil {
		return err
	}
	snapshot, err := json.Marshal(map[string]interface{}{"resolver_version": 2, "home": []string{hl, hr}, "away": []string{al, ar}})
	if err != nil {
		return err
	}
	_, err = e.DB.Exec("UPDATE match_state SET kit_snapshot = ? WHERE fixture_id = ? AND kit_snapshot IS NULL", string(snapshot), fixtureID)
	return err
}
