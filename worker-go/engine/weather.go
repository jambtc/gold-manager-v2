package engine

import "database/sql"

// SIP-0315 phase 1: the weather is stored match data (fixture.weather), decided
// by the PHP side before kickoff. The engine only reads it; phase 1 has no effect
// on the simulation, it only drives the pre-match narration.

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
