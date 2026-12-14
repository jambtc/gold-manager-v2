package engine

import (
	"database/sql/driver"
	"encoding/json"
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

// SIP-0215: the exact StrengthProfile v2 is frozen at kickoff so a finished match always shows
// the badge the engine really used, even after readiness/skills/staff change.
//
// The first version of this test matched the UPDATE with sqlmock.AnyArg(), which proved the
// query ran but not that the JSON written was the right profile — an empty or wrong payload
// would have passed. These verify the CONTENT, the no-overwrite COALESCE, and the exact JSON
// keys the PHP UI reads (the Go half of the cross-language contract).

// profileJSONArg matches a bound argument only when it is the JSON of the expected profile.
type profileJSONArg struct {
	wantGK, wantOverall, wantAttOverall float64
}

func (a profileJSONArg) Match(v driver.Value) bool {
	s, ok := v.(string)
	if !ok {
		return false
	}
	var p strengthProfileV2
	if err := json.Unmarshal([]byte(s), &p); err != nil {
		return false
	}
	return p.GK == a.wantGK && p.Overall == a.wantOverall && p.Att.Overall == a.wantAttOverall
}

func kickoffTestProfiles() (strengthProfileV2, strengthProfileV2) {
	home := strengthProfileV2{
		Version: "2.2.0", Mode: "live", Starters: 11, GK: 61,
		Def:  laneStrengthV2{L: 51, C: 53, R: 52, Overall: 52},
		Mid:  laneStrengthV2{L: 47, C: 49, R: 48, Overall: 48},
		Att:  laneStrengthV2{L: 55, C: 59, R: 57, Overall: 57},
		Shot: 64, Cross: 51, Overall: 53,
	}
	away := strengthProfileV2{
		Version: "2.2.0", Mode: "live", Starters: 11, GK: 55,
		Def: laneStrengthV2{Overall: 49}, Mid: laneStrengthV2{Overall: 50},
		Att: laneStrengthV2{Overall: 51}, Shot: 56, Cross: 48, Overall: 50,
	}
	return home, away
}

func TestWriteKickoffStrengthProfilesSerializesTheExactProfile(t *testing.T) {
	engine, mock, cleanup := newMockEngine(t)
	defer cleanup()
	home, away := kickoffTestProfiles()

	// Not AnyArg: the bound JSON must decode back to exactly these profiles, in this order.
	mock.ExpectExec("UPDATE match_state").
		WithArgs(
			profileJSONArg{wantGK: 61, wantOverall: 53, wantAttOverall: 57},
			profileJSONArg{wantGK: 55, wantOverall: 50, wantAttOverall: 51},
			215,
		).
		WillReturnResult(sqlmock.NewResult(0, 1))

	if err := engine.writeKickoffStrengthProfiles(215, home, away); err != nil {
		t.Fatalf("write kickoff profiles: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestWriteKickoffStrengthProfilesUsesCoalesceSoItNeverOverwrites(t *testing.T) {
	engine, mock, cleanup := newMockEngine(t)
	defer cleanup()
	home, away := kickoffTestProfiles()

	// The query must COALESCE onto the existing column, so a re-run at any later tick cannot
	// replace the frozen value with a recomputed one.
	mock.ExpectExec(regexp.QuoteMeta("home_strength_profile = COALESCE(home_strength_profile, ?)")).
		WithArgs(sqlmock.AnyArg(), sqlmock.AnyArg(), 7).
		WillReturnResult(sqlmock.NewResult(0, 1))

	if err := engine.writeKickoffStrengthProfiles(7, home, away); err != nil {
		t.Fatalf("write: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

// The JSON keys are a contract with the PHP UI (FormationStrengthHelper::fromEngineProfileV2).
// If a struct tag is renamed here, the badge on a Go-run match would read wrong in PHP with no
// failure anywhere — so pin the exact shape. Mirrored by the PHP side in
// tests/Unit/Components/KickoffProfileCrossLanguageTest.php.
func TestKickoffProfileJSONKeysMatchThePhpContract(t *testing.T) {
	home, _ := kickoffTestProfiles()
	raw, err := json.Marshal(home)
	if err != nil {
		t.Fatalf("marshal: %v", err)
	}

	var generic map[string]json.RawMessage
	if err := json.Unmarshal(raw, &generic); err != nil {
		t.Fatalf("unmarshal: %v", err)
	}
	for _, key := range []string{"version", "mode", "starters", "gk", "def", "mid", "att", "shot", "cross", "overall"} {
		if _, ok := generic[key]; !ok {
			t.Errorf("top-level key %q missing from the kickoff profile JSON", key)
		}
	}

	// The lane sub-objects the PHP reads as ['def']['overall'] etc. must carry l/c/r/overall.
	var lanes struct {
		Def map[string]json.RawMessage `json:"def"`
	}
	if err := json.Unmarshal(raw, &lanes); err != nil {
		t.Fatalf("unmarshal lanes: %v", err)
	}
	for _, key := range []string{"l", "c", "r", "overall"} {
		if _, ok := lanes.Def[key]; !ok {
			t.Errorf("lane key %q missing from def", key)
		}
	}
}
