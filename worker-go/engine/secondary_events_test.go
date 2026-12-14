package engine

import (
	"database/sql/driver"
	"errors"
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

type secondaryTestStep struct {
	name, query string
	args        []driver.Value
	rows        int64
	required    bool
	bounded     bool
}

// Keep ID and RowsAffected errors independent, unlike sqlmock.NewErrorResult.
type secondaryTestResult struct {
	id, rows      int64
	idErr, rowErr error
}

func (r secondaryTestResult) LastInsertId() (int64, error) { return r.id, r.idErr }
func (r secondaryTestResult) RowsAffected() (int64, error) { return r.rows, r.rowErr }

func secondaryTestInput() secondaryEventInput {
	return secondaryEventInput{FixtureID: 42, Minute: 90, PlayerID: 77, Side: "home", Detail: `{"description":"planned"}`}
}

func expectSecondaryLocks(mock sqlmock.Sqlmock, in secondaryEventInput) {
	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT fixture_id FROM match_state WHERE fixture_id = ? FOR UPDATE")).
		WithArgs(in.FixtureID).WillReturnRows(sqlmock.NewRows([]string{"fixture_id"}).AddRow(in.FixtureID))
	mock.ExpectQuery("SELECT " + in.Side + "_team_id FROM fixture WHERE id = \\?").
		WithArgs(in.FixtureID).WillReturnRows(sqlmock.NewRows([]string{"team_id"}).AddRow(33))
}

func secondaryTestSteps(in secondaryEventInput, kind string, clock bool, yellow, ban int) []secondaryTestStep {
	var steps []secondaryTestStep
	switch kind {
	case "yellow_card":
		steps = append(steps, secondaryTestStep{"player", "UPDATE player SET yellow_cards = ?, suspended_matches = suspended_matches + ? WHERE id = ?", []driver.Value{yellow + 1, ban, in.PlayerID}, 1, true, true})
	case "red_card":
		steps = append(steps,
			secondaryTestStep{"player", "UPDATE player SET red_cards = red_cards+1, suspended_matches = GREATEST(suspended_matches,1) WHERE id = ?", []driver.Value{in.PlayerID}, 1, true, true},
			secondaryTestStep{"ejected", "UPDATE match_state SET " + in.Side + "_ejected = 1 WHERE fixture_id = ?", []driver.Value{in.FixtureID}, 0, false, true})
	case "injury":
		steps = append(steps,
			secondaryTestStep{"player", "UPDATE player SET injury_weeks = ?, injury_type = ?, `condition` = 0 WHERE id = ? AND COALESCE(injury_weeks, 0) = 0", []driver.Value{2, "medio", in.PlayerID}, 1, true, true},
			secondaryTestStep{"marking", "DELETE FROM man_marking WHERE marker_id = ? OR marked_id = ?", []driver.Value{in.PlayerID, in.PlayerID}, 2, false, false},
			secondaryTestStep{"slots", `DELETE fs FROM formation_slot fs
				JOIN formation f ON f.id = fs.formation_id
				WHERE fs.player_id = ? AND f.team_id = ?
				AND COALESCE(f.is_active, 0) = 1 AND COALESCE(f.is_snapshot, 0) = 0`, []driver.Value{in.PlayerID, 33}, 0, false, false})
	}
	query := "INSERT INTO match_event (fixture_id, minute, type, team_side, player_id, detail) VALUES (?, ?, ?, ?, ?, ?)"
	if clock {
		query = "INSERT INTO match_event (fixture_id, minute, added_minute, clock_period_end, type, team_side, player_id, detail) VALUES (?, ?,3,90, ?, ?, ?, ?)"
	}
	steps = append(steps, secondaryTestStep{"event", query, []driver.Value{in.FixtureID, in.Minute, kind, in.Side, in.PlayerID, in.Detail}, 1, true, true})
	if clock {
		steps = append(steps, secondaryTestStep{"clock", "UPDATE match_state SET added_minute = ?, clock_period_end = ? WHERE fixture_id = ?", []driver.Value{3, 90, in.FixtureID}, 0, false, true})
	}
	return steps
}

func TestSecondaryEventsCommitAndRollback(t *testing.T) {
	t.Setenv("GM_DISCIPLINE_LATE_BAN_CAP", "5")
	for _, tc := range []struct {
		name, kind, side       string
		yellow, suspended, ban int
	}{
		{"yellow-no-ban", "yellow_card", "home", 5, 3, 0},
		{"yellow-threshold", "yellow_card", "away", 4, 3, 1},
		{"yellow-late-ban", "yellow_card", "home", 21, 2, 4},
		{"yellow-cap", "yellow_card", "home", 30, 2, 5},
		{"red-minimum", "red_card", "home", 4, 0, 1},
		{"red-preserve-ban", "red_card", "away", 4, 3, 3},
		{"injury-home", "injury", "home", 0, 0, 0},
		{"injury-away", "injury", "away", 0, 0, 0},
	} {
		for _, clock := range []bool{false, true} {
			in := secondaryTestInput()
			in.Side = tc.side
			steps := secondaryTestSteps(in, tc.kind, clock, tc.yellow, tc.ban)
			faults := []string{"", "begin", "state", "team", "team-invalid", "player-lock", "commit", "event/id-error", "event/id-zero", "event/id-negative"}
			for _, step := range steps {
				faults = append(faults, step.name+"/exec", step.name+"/rows-error", step.name+"/rows-negative")
				if step.required {
					faults = append(faults, step.name+"/rows-zero")
				}
				if step.bounded {
					faults = append(faults, step.name+"/rows-many")
				}
			}
			for _, fault := range faults {
				name := tc.name + "/legacy/" + fault
				if clock {
					name = tc.name + "/clock/" + fault
				}
				t.Run(name, func(t *testing.T) {
					e, mock, cleanup := newMockEngine(t)
					defer cleanup()
					if clock {
						e.clocks.Store(in.FixtureID, matchClock{Version: 1, Minute: 90, Added: 3, End: 90, Phase: "SECOND_HALF"})
					}
					boom := errors.New("injected " + fault)
					stopped := false
					begin := mock.ExpectBegin()
					if fault == "begin" {
						begin.WillReturnError(boom)
						stopped = true
					}
					for _, read := range []struct {
						stage, query string
						args         []driver.Value
						rows         *sqlmock.Rows
					}{
						{"state", "SELECT fixture_id FROM match_state WHERE fixture_id = ? FOR UPDATE", []driver.Value{42}, sqlmock.NewRows([]string{"fixture_id"}).AddRow(42)},
						{"team", "SELECT " + in.Side + "_team_id FROM fixture WHERE id = ?", []driver.Value{42}, sqlmock.NewRows([]string{"team_id"}).AddRow(33)},
						{"player-lock", "SELECT yellow_cards, suspended_matches FROM player WHERE id = ? AND team_id = ? FOR UPDATE", []driver.Value{77, 33}, sqlmock.NewRows([]string{"yellow_cards", "suspended_matches"}).AddRow(tc.yellow, tc.suspended)},
					} {
						if stopped {
							break
						}
						if read.stage == "player-lock" && tc.kind == "injury" {
							read.query = "SELECT COALESCE(injury_weeks, 0) FROM player WHERE id = ? AND team_id = ? FOR UPDATE"
							read.rows = sqlmock.NewRows([]string{"injury_weeks"}).AddRow(0)
						}
						q := mock.ExpectQuery(regexp.QuoteMeta(read.query)).WithArgs(read.args...)
						if fault == read.stage {
							q.WillReturnError(boom)
							stopped = true
						} else if read.stage == "team" && fault == "team-invalid" {
							q.WillReturnRows(sqlmock.NewRows([]string{"team_id"}).AddRow(0))
							stopped = true
						} else {
							q.WillReturnRows(read.rows)
						}
					}
					for _, step := range steps {
						if stopped {
							break
						}
						x := mock.ExpectExec(regexp.QuoteMeta(step.query)).WithArgs(step.args...)
						result := secondaryTestResult{id: 101, rows: step.rows}
						switch fault {
						case step.name + "/exec":
							x.WillReturnError(boom)
							stopped = true
							continue
						case step.name + "/rows-error":
							result.rowErr, stopped = boom, true
						case step.name + "/rows-negative":
							result.rows, stopped = -1, true
						case step.name + "/rows-zero":
							result.rows, stopped = 0, true
						case step.name + "/rows-many":
							result.rows, stopped = 2, true
						}
						if step.name == "event" && fault == "event/id-error" {
							result.idErr = boom
						}
						if step.name == "event" && fault == "event/id-zero" {
							result.id = 0
						}
						if step.name == "event" && fault == "event/id-negative" {
							result.id = -1
						}
						x.WillReturnResult(result)
						// ID is checked after execMatchEvent's clock update.
						if step.name == "event" && !clock && (fault == "event/id-error" || fault == "event/id-zero" || fault == "event/id-negative") {
							stopped = true
						}
					}
					switch fault {
					case "":
						mock.ExpectCommit()
					case "begin":
					case "commit":
						mock.ExpectCommit().WillReturnError(boom)
					default:
						mock.ExpectRollback()
					}
					var id int64
					var err error
					if tc.kind == "injury" {
						id, err = e.commitInjuryEvent(injuryEventInput{secondaryEventInput: in, Weeks: 2, InjuryType: "medio"})
					} else {
						var result secondaryEventResult
						result, err = e.commitCardEvent(cardEventInput{secondaryEventInput: in, Kind: tc.kind})
						id = result.EventID
						if fault == "" {
							yellow := tc.yellow
							if tc.kind == "yellow_card" {
								yellow++
							}
							if result.YellowCards != yellow || result.DisciplineMatches != tc.ban {
								t.Fatalf("wrong committed counters: %+v", result)
							}
						} else if result != (secondaryEventResult{}) {
							t.Fatalf("failed transaction exposed result: %+v", result)
						}
					}
					if fault == "" && (err != nil || id != 101) {
						t.Fatalf("commit id=%d err=%v", id, err)
					}
					if fault != "" && (err == nil || id != 0) {
						t.Fatalf("failed transaction publishable: id=%d err=%v", id, err)
					}
					if err := mock.ExpectationsWereMet(); err != nil {
						t.Fatal(err)
					}
				})
			}
		}
	}
}

func TestSecondaryInjuryUnavailableSkipsWithoutWrites(t *testing.T) {
	for _, unavailable := range []string{"injured", "missing-or-wrong-team"} {
		t.Run(unavailable, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			in := secondaryTestInput()
			expectSecondaryLocks(mock, in)
			rows := sqlmock.NewRows([]string{"injury_weeks"})
			if unavailable == "injured" {
				rows.AddRow(3)
			}
			mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(injury_weeks, 0) FROM player WHERE id = ? AND team_id = ? FOR UPDATE")).
				WithArgs(77, 33).WillReturnRows(rows)
			mock.ExpectRollback()
			id, err := e.commitInjuryEvent(injuryEventInput{secondaryEventInput: in, Weeks: 2, InjuryType: "medio"})
			if id != 0 || err != nil {
				t.Fatalf("unavailable id=%d err=%v", id, err)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestSecondaryEventsRejectInvalidInputBeforeBegin(t *testing.T) {
	for _, field := range []string{"fixture", "player", "minute", "side", "kind", "weeks-low", "weeks-high", "injury-type"} {
		t.Run(field, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			in := secondaryTestInput()
			kind, weeks, injuryType := "yellow_card", 2, "medio"
			switch field {
			case "fixture":
				in.FixtureID = 0
			case "player":
				in.PlayerID = -1
			case "minute":
				in.Minute = -1
			case "side":
				in.Side = "home_ejected = 0; --"
			case "kind":
				kind = "goal"
			case "weeks-low":
				weeks = 0
			case "weeks-high":
				weeks = 5
			case "injury-type":
				injuryType = ""
			}
			if field != "weeks-low" && field != "weeks-high" && field != "injury-type" {
				result, err := e.commitCardEvent(cardEventInput{secondaryEventInput: in, Kind: kind})
				if err == nil || result != (secondaryEventResult{}) {
					t.Fatalf("invalid card result=%+v err=%v", result, err)
				}
			}
			if field != "kind" {
				id, err := e.commitInjuryEvent(injuryEventInput{secondaryEventInput: in, Weeks: weeks, InjuryType: injuryType})
				if err == nil || id != 0 {
					t.Fatalf("invalid injury id=%d err=%v", id, err)
				}
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}
