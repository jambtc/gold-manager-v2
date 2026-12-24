package engine

import "testing"

var sip0315WeatherCodes = []string{"sunny", "overcast", "windy", "rain", "fog", "cold"}

func TestNormalizeWeatherCodeKeepsKnownCodes(t *testing.T) {
	for _, code := range sip0315WeatherCodes {
		if got := NormalizeWeatherCode(code); got != code {
			t.Fatalf("NormalizeWeatherCode(%q) = %q, want unchanged", code, got)
		}
	}
}

func TestNormalizeWeatherCodeFallsBackToNeutral(t *testing.T) {
	// Old localized words and garbage never reach the narration as codes.
	for _, code := range []string{"", "rainy", "gusty", "piovoso", "SUNNY", "snow"} {
		if got := NormalizeWeatherCode(code); got != NeutralWeatherCode {
			t.Fatalf("NormalizeWeatherCode(%q) = %q, want %q", code, got, NeutralWeatherCode)
		}
	}
}

func TestEveryWeatherCodeIsLocalizedInBothLanguages(t *testing.T) {
	for _, lang := range []string{"en-US", "it-IT"} {
		if n := len(getLocale(lang).Weather); n != len(sip0315WeatherCodes) {
			t.Fatalf("%s: %d weather entries, want %d", lang, n, len(sip0315WeatherCodes))
		}
		for _, code := range sip0315WeatherCodes {
			label, field := weatherLabelField(lang, code)
			if label == "" || field == "" {
				t.Fatalf("%s/%s: empty label %q or field %q", lang, code, label, field)
			}
		}
	}
}

func TestWeatherLabelFieldFollowsTheFixtureLanguage(t *testing.T) {
	en, _ := weatherLabelField("en-US", "rain")
	it, itField := weatherLabelField("it-IT", "rain")
	if en != "rainy" || it != "piovoso" || itField != "terreno pesante e scivoloso" {
		t.Fatalf("rain: en=%q it=%q field=%q", en, it, itField)
	}
}

func TestWeatherLabelFieldUnknownCodeUsesNeutral(t *testing.T) {
	label, field := weatherLabelField("en-US", "bogus")
	wantLabel, wantField := weatherLabelField("en-US", NeutralWeatherCode)
	if label != wantLabel || field != wantField {
		t.Fatalf("unknown code: got %q/%q want %q/%q", label, field, wantLabel, wantField)
	}
}

func TestFixtureWeatherCodeReadsStoredCodeWithoutWriting(t *testing.T) {
	db := localTickTestDB(t)
	db.SetMaxOpenConns(1)
	for _, query := range []string{
		"CREATE TEMPORARY TABLE fixture (id INT PRIMARY KEY, weather VARCHAR(16) NULL) ENGINE=InnoDB",
		"INSERT INTO fixture VALUES (1, 'rain'), (2, NULL), (3, 'piovoso')",
	} {
		if _, err := db.Exec(query); err != nil {
			t.Fatal(err)
		}
	}
	e := &MatchEngine{DB: db}
	for id, want := range map[int]string{1: "rain", 2: NeutralWeatherCode, 3: NeutralWeatherCode, 4: NeutralWeatherCode} {
		if got := e.fixtureWeatherCode(id); got != want {
			t.Fatalf("fixture %d: got %q want %q", id, got, want)
		}
	}
	var stillNull int
	if err := db.Get(&stillNull, "SELECT COUNT(*) FROM fixture WHERE id = 2 AND weather IS NULL"); err != nil || stillNull != 1 {
		t.Fatalf("the engine must not assign weather (count=%d err=%v)", stillNull, err)
	}
}
