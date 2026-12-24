package engine

import (
	"math"
	"testing"
)

// SIP-0315 phase 2: the pitch condition scales the trained tactic, never base strength.

var sip0315Tactics = []string{"pressing", "contropiede", "possesso", "palla_bassa", "lancio_lungo", "catenaccio", "fuorigioco", "ampiezza_fasce", "attacco_centrale", ""}

func TestWeatherTacticTable(t *testing.T) {
	// Mirrors the SIP-0315 table (and components/MatchWeather.php): favoured 1.5, penalised 0.5.
	want := map[string]map[string]float64{
		"sunny": {"possesso": 1.5, "palla_bassa": 1.5, "ampiezza_fasce": 1.5, "pressing": 0.5},
		"rain":  {"pressing": 1.5, "possesso": 0.5, "palla_bassa": 0.5, "contropiede": 0.5},
		"windy": {"palla_bassa": 1.5, "attacco_centrale": 1.5, "lancio_lungo": 0.25},
		"fog":   {"pressing": 1.5, "attacco_centrale": 1.5, "lancio_lungo": 0.5},
		"cold":  {"catenaccio": 1.5, "palla_bassa": 1.5, "contropiede": 0.5, "pressing": 0.5},
	}
	for _, code := range append(sip0315WeatherCodes, "", "bogus") {
		for _, tactic := range sip0315Tactics {
			expected, ok := want[code][tactic]
			if !ok {
				expected = 1
			}
			if got := weatherTacticMultiplier(code, tactic, false); got != expected {
				t.Errorf("%s/%s: got %.3f want %.3f", code, tactic, got, expected)
			}
		}
	}
}

func TestOvercastIsNeutral(t *testing.T) {
	for _, tactic := range sip0315Tactics {
		if m := weatherTacticMultiplier("overcast", tactic, true); m != 1 {
			t.Fatalf("overcast/%s = %.3f", tactic, m)
		}
	}
	if weatherOffsideTrapMultiplier("overcast") != 1 || weatherLongShotMultiplier("overcast") != 1 {
		t.Fatal("overcast must not touch the trap or the long shots")
	}
}

func TestHeatedPitchHalvesOnlyColdAndRainPenalties(t *testing.T) {
	cases := []struct {
		code, tactic string
		want         float64
	}{
		{"rain", "possesso", 0.75},
		{"rain", "contropiede", 0.75},
		{"cold", "pressing", 0.75},
		{"cold", "contropiede", 0.75},
		{"rain", "pressing", 1.5},   // a bonus is not touched
		{"cold", "catenaccio", 1.5}, // a bonus is not touched
		{"sunny", "pressing", 0.5},  // not a cold/rain penalty
		{"windy", "lancio_lungo", 0.25},
		{"fog", "lancio_lungo", 0.5},
	}
	for _, c := range cases {
		if got := weatherTacticMultiplier(c.code, c.tactic, true); got != c.want {
			t.Errorf("heated %s/%s: got %.3f want %.3f", c.code, c.tactic, got, c.want)
		}
	}
}

func TestTrapAndLongShotMultipliers(t *testing.T) {
	if weatherOffsideTrapMultiplier("fog") != 0.5 {
		t.Fatal("fog makes the offside line harder to hold")
	}
	if weatherLongShotMultiplier("rain") != 1.25 || weatherLongShotMultiplier("windy") != 0.75 {
		t.Fatal("rain helps long shots, wind hurts them")
	}
	for _, code := range []string{"sunny", "cold", "fog"} {
		if weatherLongShotMultiplier(code) != 1 {
			t.Fatalf("%s must not touch long shots", code)
		}
	}
}

func TestApplyWeatherToTacticsScalesLevels(t *testing.T) {
	tac := teamTactics{TrainedTactic: "lancio_lungo", TrainedLevel: 80, Fuorigioco: 60}
	tm, trap := applyWeatherToTactics(&tac, "fog", false)
	if tm != 0.5 || trap != 0.5 || tac.TrainedLevel != 40 || tac.Fuorigioco != 30 {
		t.Fatalf("fog: mult=%.2f trap=%.2f level=%.1f trapLevel=%.1f", tm, trap, tac.TrainedLevel, tac.Fuorigioco)
	}
	none := teamTactics{TrainedLevel: 0, Fuorigioco: 50}
	applyWeatherToTactics(&none, "sunny", false)
	if none.TrainedLevel != 0 || none.Fuorigioco != 50 {
		t.Fatal("no trained tactic: nothing to scale")
	}
}

// The shift a weather can cause on a department stays inside the SIP ceiling of 8%.
func TestWeatherShiftOnDepartmentsIsCapped(t *testing.T) {
	for _, code := range sip0315WeatherCodes {
		for _, tactic := range sip0315Tactics {
			base := teamTactics{TrainedTactic: tactic, TrainedLevel: 100}
			scaled := base
			applyWeatherToTactics(&scaled, code, false)
			for name, f := range map[string]func(teamTactics) float64{"mid": midMultForTactic, "att": attackMultForTactic, "def": defMultForTactic} {
				if d := math.Abs(f(scaled) - f(base)); d > 0.08+1e-9 {
					t.Errorf("%s/%s %s shift %.4f > 0.08", code, tactic, name, d)
				}
			}
		}
	}
}

func weatherBatch(t *testing.T, home, away, weather string) BatchCalibrationResult {
	t.Helper()
	cfg := DefaultBatchCalibrationConfig()
	cfg.Matches = 2000
	cfg.Seed = 42
	cfg.HomeTactic, cfg.HomeTacticLevel = home, 100
	cfg.AwayTactic, cfg.AwayTacticLevel = away, 100
	cfg.Weather = weather
	res, err := RunBatchCalibration(cfg)
	if err != nil {
		t.Fatal(err)
	}
	return res
}

func TestSameTacticStaysLevelInAnyWeather(t *testing.T) {
	neutral := weatherBatch(t, "pressing", "pressing", "")
	for _, code := range sip0315WeatherCodes {
		got := weatherBatch(t, "pressing", "pressing", code)
		if got.HomeGoals != neutral.HomeGoals || got.AwayGoals != neutral.AwayGoals || got.HomeWins != neutral.HomeWins {
			t.Errorf("%s: %d-%d (%d wins) vs neutral %d-%d (%d wins)", code, got.HomeGoals, got.AwayGoals, got.HomeWins, neutral.HomeGoals, neutral.AwayGoals, neutral.HomeWins)
		}
	}
}

func TestWeatherFavoursTheRightTactic(t *testing.T) {
	sunny := weatherBatch(t, "possesso", "pressing", "sunny")
	rain := weatherBatch(t, "possesso", "pressing", "rain")
	if sunny.HomeWins <= rain.HomeWins || sunny.AwayWins >= rain.AwayWins {
		t.Fatalf("possesso must do better in the sun than in the rain: sunny %d/%d rain %d/%d (home/away wins)", sunny.HomeWins, sunny.AwayWins, rain.HomeWins, rain.AwayWins)
	}
	calm := weatherBatch(t, "lancio_lungo", "", "")
	windy := weatherBatch(t, "lancio_lungo", "", "windy")
	if windy.HomeGoals >= calm.HomeGoals {
		t.Fatalf("long balls must lose bite in the wind: windy %d calm %d home goals", windy.HomeGoals, calm.HomeGoals)
	}
}

func TestWeatherKeepsGoalCalibrationInRange(t *testing.T) {
	for _, code := range sip0315WeatherCodes {
		res := weatherBatch(t, "possesso", "pressing", code)
		if res.AverageGoals < 2.0 || res.AverageGoals > 4.5 || res.NilNilPercent < 4 || res.NilNilPercent > 12 {
			t.Errorf("%s: avg goals %.2f, 0-0 %.1f%% out of the SIP-0090 range", code, res.AverageGoals, res.NilNilPercent)
		}
	}
}

func TestHomeHasHeatedPitchMariaDB(t *testing.T) {
	db := localTickTestDB(t)
	db.SetMaxOpenConns(1)
	for _, query := range []string{
		"CREATE TEMPORARY TABLE fixture (id INT PRIMARY KEY, home_team_id INT) ENGINE=InnoDB",
		"CREATE TEMPORARY TABLE club_infrastructure (team_id INT, type VARCHAR(40), level INT, failure_active TINYINT) ENGINE=InnoDB",
		"INSERT INTO fixture VALUES (1, 10), (2, 20), (3, 30), (4, 40)",
		"INSERT INTO club_infrastructure VALUES (10, 'heated_pitch', 2, 0), (20, 'heated_pitch', 0, 0), (30, 'heated_pitch', 3, 1), (40, 'roof_upgrade', 5, 0)",
	} {
		if _, err := db.Exec(query); err != nil {
			t.Fatal(err)
		}
	}
	e := &MatchEngine{DB: db}
	for id, want := range map[int]bool{1: true, 2: false, 3: false, 4: false, 5: false} {
		if got := e.homeHasHeatedPitch(id); got != want {
			t.Errorf("fixture %d: got %v want %v", id, got, want)
		}
	}
}
