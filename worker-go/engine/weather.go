package engine

import "database/sql"

// SIP-0315: the weather is stored match data (fixture.weather), decided by the
// PHP side before kickoff. The engine only reads it. Phase 1: pre-match narration.
// Phase 2: the pitch condition scales how well each side's trained tactic works.
// Keep the tables below in sync with components/MatchWeather.php (youth engine).

// NeutralWeatherCode is used when a fixture reaches the engine without a code.
const NeutralWeatherCode = "overcast"

func isWeatherCode(code string) bool {
	switch code {
	case "sunny", "overcast", "windy", "rain", "fog", "cold":
		return true
	}
	return false
}

// NormalizeWeatherCode returns code when known, otherwise the neutral code.
func NormalizeWeatherCode(code string) string {
	if isWeatherCode(code) {
		return code
	}
	return NeutralWeatherCode
}

// weatherLabelField returns the localized weather word and pitch description.
func weatherLabelField(lang, code string) (string, string) {
	opt := getLocale(lang).Weather[NormalizeWeatherCode(code)]
	return opt.label, opt.field
}

// weatherTacticMultipliers scales the effectiveness of a trained tactic: the training
// level is multiplied before every existing tactic gate reads it, so the weather acts
// only through the tactic (two sides with the same tactic stay level). Absent = 1.
// Favoured x1.5, penalised x0.5, long ball in the wind x0.25. The biggest shift on a
// department is 7.5% (long ball, 10% bonus x 0.75), inside the SIP-0315 ceiling of 8%.
// Calibrated with cmd/batch-sim -weather (numbers in the SIP).
var weatherTacticMultipliers = map[string]map[string]float64{
	"sunny": {"possesso": 1.5, "palla_bassa": 1.5, "ampiezza_fasce": 1.5, "pressing": 0.5},
	"rain":  {"pressing": 1.5, "possesso": 0.5, "palla_bassa": 0.5, "contropiede": 0.5},
	"windy": {"palla_bassa": 1.5, "attacco_centrale": 1.5, "lancio_lungo": 0.25},
	"fog":   {"pressing": 1.5, "attacco_centrale": 1.5, "lancio_lungo": 0.5},
	"cold":  {"catenaccio": 1.5, "palla_bassa": 1.5, "contropiede": 0.5, "pressing": 0.5},
}

// weatherOffsideTrapMultipliers scales the offside-trap level (harder to hold the line).
var weatherOffsideTrapMultipliers = map[string]float64{"fog": 0.5}

// weatherLongShotMultipliers scales the long-shot windows, the same for both sides:
// a wet ball escapes the keeper, wind pushes the shot off target.
var weatherLongShotMultipliers = map[string]float64{"rain": 1.25, "windy": 0.75}

// weatherTacticMultiplier returns the tactic multiplier. A heated pitch halves the
// cold and rain penalties of the side that plays at home on it.
func weatherTacticMultiplier(code, tactic string, heatedPitch bool) float64 {
	m, ok := weatherTacticMultipliers[code][tactic]
	if !ok {
		return 1
	}
	if heatedPitch && m < 1 && (code == "cold" || code == "rain") {
		m = 1 - (1-m)/2
	}
	return m
}

func weatherOffsideTrapMultiplier(code string) float64 {
	if m, ok := weatherOffsideTrapMultipliers[code]; ok {
		return m
	}
	return 1
}

func weatherLongShotMultiplier(code string) float64 {
	if m, ok := weatherLongShotMultipliers[code]; ok {
		return m
	}
	return 1
}

// applyWeatherToTactics scales a side's trained level and trap level in place and
// returns the two multipliers for the tick diagnostics.
func applyWeatherToTactics(t *teamTactics, code string, heatedPitch bool) (tacticMult, trapMult float64) {
	tacticMult = weatherTacticMultiplier(code, t.TrainedTactic, heatedPitch)
	trapMult = weatherOffsideTrapMultiplier(code)
	t.TrainedLevel *= tacticMult
	t.Fuorigioco *= trapMult
	return tacticMult, trapMult
}

// homeHasHeatedPitch reports a built heated pitch that is not in failure. Any error
// (missing table in tests, DB hiccup) means no mitigation.
func (e *MatchEngine) homeHasHeatedPitch(fixtureID int) bool {
	var n int
	err := e.DB.Get(&n, `SELECT COUNT(*) FROM club_infrastructure ci
		JOIN fixture f ON f.home_team_id = ci.team_id
		WHERE f.id = ? AND ci.type = 'heated_pitch' AND ci.level > 0 AND ci.failure_active = 0`, fixtureID)
	return err == nil && n > 0
}

// fixtureWeatherCode reads the stored code. Read only on purpose: the scheduler
// holds the fixture row lock while it builds the pre-match payload, so a write
// from this connection would wait on that lock.
func (e *MatchEngine) fixtureWeatherCode(fixtureID int) string {
	var code sql.NullString
	if err := e.DB.Get(&code, "SELECT weather FROM fixture WHERE id = ?", fixtureID); err != nil || !code.Valid {
		return NeutralWeatherCode
	}
	return NormalizeWeatherCode(code.String)
}
