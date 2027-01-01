package engine

import (
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
	"gold-manager-worker/stream"
)

type atomicConsumerCommand struct {
	team          int
	kind, payload string
}

func expectAtomicConsumerQueue(mock sqlmock.Sqlmock, c atomicConsumerCommand) {
	mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE.* AS payload FROM match_command .* ORDER BY id ASC LIMIT 10").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).AddRow(8, c.team, c.kind, c.payload))
	mock.ExpectQuery("SELECT COALESCE.*language.* FROM fixture").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("it-IT"))
	switch c.kind {
	case "effort_change":
		mock.ExpectQuery("SELECT name FROM team WHERE id").WithArgs(c.team).
			WillReturnRows(sqlmock.NewRows([]string{"name"}).AddRow("Home"))
	case "tactic":
		var tactic atomicTacticCommand
		if json.Unmarshal([]byte(c.payload), &tactic) == nil && tactic.Tactic != "" {
			expectTacticChangeCommentary(mock, 42, c.team, 45, "Coach", "{coach} changes {tactic}.")
		}
	}
}

func expectAtomicConsumerStart(mock sqlmock.Sqlmock, c atomicConsumerCommand) {
	mock.ExpectBegin()
	mock.ExpectQuery("SELECT fixture_id FROM match_state .* FOR UPDATE").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"fixture_id"}).AddRow(42))
	mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE.* AS payload FROM match_command .* FOR UPDATE").WithArgs(42, 8).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).AddRow(8, c.team, c.kind, c.payload))
	mock.ExpectExec("SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectQuery("SELECT home_team_id, away_team_id FROM fixture").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"home_team_id", "away_team_id"}).AddRow(10, 20))
}

func expectAtomicConsumerReject(mock sqlmock.Sqlmock) {
	mock.ExpectExec("ROLLBACK TO SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
	expectAtomicCommandMarker(mock).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()
}

func atomicConsumerClient(t *testing.T, e *MatchEngine) chan string {
	t.Helper()
	t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "false")
	e.Hub = stream.NewHub()
	client := e.Hub.AddClient(42)
	t.Cleanup(func() { e.Hub.RemoveClient(42, client) })
	return client
}

func assertAtomicConsumerSilent(t *testing.T, client chan string) {
	t.Helper()
	select {
	case raw := <-client:
		t.Fatalf("uncommitted/rejected command published: %s", raw)
	default:
	}
}

func TestAtomicConsumerEffortAndTacticRetry(t *testing.T) {
	for _, kind := range []string{"effort_change", "tactic"} {
		for _, stage := range []string{"mutation", "event", "clock", "marker", "commit"} {
			t.Run(kind+"/"+stage, func(t *testing.T) {
				db, mock := atomicCommandDB(t)
				// Any accidental e.DB read in the transaction would need a second connection.
				db.SetMaxOpenConns(1)
				e := &MatchEngine{DB: db}
				e.clocks.Store(42, matchClock{Version: 1, Added: 2, End: 45})
				client := atomicConsumerClient(t, e)
				c := atomicConsumerCommand{team: 20, kind: kind, payload: `{"effort_level":75}`}
				if kind == "tactic" {
					c.payload = `{"tactic":"ultra_defensive","marking":"man","offside_trap":1,"trained_tactic":"catenaccio"}`
				}
				failure := errors.New("retryable DB failure")
				for _, retry := range []bool{false, true} {
					expectAtomicConsumerQueue(mock, c)
					expectAtomicConsumerStart(mock, c)
					if kind == "tactic" {
						mock.ExpectQuery("SELECT COALESCE.*away_formation_id.* FROM match_state").WithArgs(42).
							WillReturnRows(sqlmock.NewRows([]string{"formation_id"}).AddRow(6))
						mock.ExpectQuery("SELECT team_id FROM formation .* FOR UPDATE").WithArgs(6).
							WillReturnRows(sqlmock.NewRows([]string{"team_id"}).AddRow(20))
					}
					var mutation *sqlmock.ExpectedExec
					if kind == "effort_change" {
						mutation = mock.ExpectExec("UPDATE match_state SET away_effort_level").WithArgs(75, 42)
					} else {
						mutation = mock.ExpectExec("UPDATE formation SET tactic").WithArgs("ultra_defensive", "man", 1, "catenaccio", sqlmock.AnyArg(), 6)
					}
					if !retry && stage == "mutation" {
						mutation.WillReturnError(failure)
					} else {
						mutation.WillReturnResult(sqlmock.NewResult(0, 1))
						event := mock.ExpectExec("INSERT INTO match_event .*added_minute, clock_period_end,").WithArgs(42, 45, "away", sqlmock.AnyArg())
						if !retry && stage == "event" {
							event.WillReturnError(failure)
						} else {
							event.WillReturnResult(sqlmock.NewResult(99, 1))
							clock := mock.ExpectExec("UPDATE match_state SET added_minute").WithArgs(2, 45, 42)
							if !retry && stage == "clock" {
								clock.WillReturnError(failure)
							} else {
								clock.WillReturnResult(sqlmock.NewResult(0, 1))
								marker := expectAtomicCommandMarker(mock)
								if !retry && stage == "marker" {
									marker.WillReturnError(failure)
								} else {
									marker.WillReturnResult(sqlmock.NewResult(0, 1))
									commit := mock.ExpectCommit()
									if !retry && stage == "commit" {
										commit.WillReturnError(failure)
									}
								}
							}
						}
					}
					if !retry && stage != "commit" {
						mock.ExpectRollback()
					}
					e.processMatchCommandsAtomic(42, 45)
					if !retry {
						assertAtomicConsumerSilent(t, client)
					}
				}
				select {
				case raw := <-client:
					var event map[string]interface{}
					if err := json.Unmarshal([]byte(raw), &event); err != nil {
						t.Fatal(err)
					}
					if event["team_side"] != "away" || event["id"] != float64(99) {
						t.Fatalf("wrong committed event: %s", raw)
					}
					if kind == "tactic" && (event["event_type"] != "tactic_change" || event["tactic"] != "ultra_defensive" || event["marking"] != "man" || event["offside_trap"] != float64(1) || event["trained_tactic"] != "catenaccio" || event["description"] != "Coach changes ultra_defensive.") {
						t.Fatalf("tactic/template changed: %s", raw)
					}
					if kind == "effort_change" && (event["event_type"] != kind || event["description"] != fmt.Sprintf(getLocale("it-IT").EffortChange, "Home", 75)) {
						t.Fatalf("effort text changed: %s", raw)
					}
				default:
					t.Fatal("committed retry not published")
				}
				assertAtomicConsumerSilent(t, client)
			})
		}
	}
}

func TestAtomicConsumerRejectsForeignTeamAndInvalidCommands(t *testing.T) {
	for _, c := range []atomicConsumerCommand{
		{99, "effort_change", `{"effort_level":75}`},
		{99, "tactic", `{"tactic":"balanced"}`},
		{99, "substitution", `{"out":2,"in":3}`},
		{10, "unknown", `{}`},
		{10, "effort_change", `{}`},
		{10, "effort_change", ``}, // SQL NULL is selected as an empty payload.
		{10, "effort_change", `null`},
		{10, "effort_change", `{"effort_level":101}`},
		{10, "effort_change", `{"effort_level":"75"}`},
		{10, "tactic", `{"marking":"man"}`},
		{10, "tactic", `broken`},
	} {
		t.Run(fmt.Sprintf("%d/%s/%s", c.team, c.kind, c.payload), func(t *testing.T) {
			db, mock := atomicCommandDB(t)
			e := &MatchEngine{DB: db}
			client := atomicConsumerClient(t, e)
			expectAtomicConsumerQueue(mock, c)
			expectAtomicConsumerStart(mock, c)
			expectAtomicConsumerReject(mock)
			e.processMatchCommandsAtomic(42, 45)
			assertAtomicConsumerSilent(t, client)
		})
	}
}

func TestAtomicConsumerTacticRejectsForeignSnapshot(t *testing.T) {
	db, mock := atomicCommandDB(t)
	e := &MatchEngine{DB: db}
	client := atomicConsumerClient(t, e)
	c := atomicConsumerCommand{10, "tactic", `{"tactic":"balanced"}`}
	expectAtomicConsumerQueue(mock, c)
	expectAtomicConsumerStart(mock, c)
	mock.ExpectQuery("SELECT COALESCE.*home_formation_id.* FROM match_state").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"formation_id"}).AddRow(5))
	mock.ExpectQuery("SELECT team_id FROM formation .* FOR UPDATE").WithArgs(5).
		WillReturnRows(sqlmock.NewRows([]string{"team_id"}).AddRow(99))
	expectAtomicConsumerReject(mock)
	e.processMatchCommandsAtomic(42, 45)
	assertAtomicConsumerSilent(t, client)
}

func TestAtomicConsumerLegacySubstitutionAndVersionedDeferral(t *testing.T) {
	for _, clockSource := range []string{"legacy", "cache", "state"} {
		t.Run(clockSource, func(t *testing.T) {
			db, mock := atomicCommandDB(t)
			db.SetMaxOpenConns(1)
			e := &MatchEngine{DB: db}
			client := atomicConsumerClient(t, e)
			if clockSource == "cache" {
				e.clocks.Store(42, matchClock{Version: 1})
			}
			c := atomicConsumerCommand{10, "substitution", `{"out":2,"in":3}`}
			expectAtomicConsumerQueue(mock, c)
			expectAtomicConsumerStart(mock, c)
			if clockSource != "cache" {
				version := 0
				if clockSource == "state" {
					version = 1
				}
				mock.ExpectQuery("SELECT home_formation_id, away_formation_id, home_subs_used, away_subs_used, clock_version FROM match_state").WithArgs(42).
					WillReturnRows(sqlmock.NewRows([]string{"home_formation_id", "away_formation_id", "home_subs_used", "away_subs_used", "clock_version"}).AddRow(5, 6, 0, 0, version))
			}
			if clockSource == "legacy" {
				mock.ExpectQuery("SELECT fs.zone, po.name").WithArgs(3, 5, 2, 10, 10, 42).
					WillReturnRows(sqlmock.NewRows([]string{"zone", "out_name", "out_number", "in_name", "in_number", "position"}).AddRow(35, "Out", 2, "In", 3, "MF"))
				mock.ExpectExec("UPDATE formation_slot SET player_id").WithArgs(3, 5, 2).WillReturnResult(sqlmock.NewResult(0, 1))
				mock.ExpectExec("UPDATE match_state SET home_subs_used = home_subs_used \\+ 1").WithArgs(42).WillReturnResult(sqlmock.NewResult(0, 1))
				mock.ExpectExec("INSERT INTO match_event .*'substitution'").WithArgs(42, 45, "home", 3, sqlmock.AnyArg()).WillReturnResult(sqlmock.NewResult(99, 1))
				expectAtomicCommandMarker(mock).WillReturnResult(sqlmock.NewResult(0, 1))
				mock.ExpectCommit()
			} else {
				mock.ExpectRollback()
			}
			e.processMatchCommandsAtomic(42, 45)
			if clockSource == "legacy" {
				select {
				case raw := <-client:
					var event map[string]interface{}
					if err := json.Unmarshal([]byte(raw), &event); err != nil {
						t.Fatal(err)
					}
					if event["event_type"] != "substitution" || event["description"] != fmt.Sprintf(getLocale("it-IT").Substitution, "Out", "In") {
						t.Fatalf("legacy substitution changed: %s", raw)
					}
				default:
					t.Fatal("legacy substitution not published")
				}
			}
			assertAtomicConsumerSilent(t, client)
		})
	}
}

func TestAtomicConsumerSubstitutionFailuresAndRejections(t *testing.T) {
	for _, stage := range []string{"invalid", "unavailable", "validation", "slot", "counter", "event_id"} {
		t.Run(stage, func(t *testing.T) {
			db, mock := atomicCommandDB(t)
			e := &MatchEngine{DB: db}
			client := atomicConsumerClient(t, e)
			c := atomicConsumerCommand{10, "substitution", `{"out":2,"in":3}`}
			if stage == "invalid" {
				c.payload = `{"out":2,"in":2}`
			}
			failure := errors.New("database failed")
			expectAtomicConsumerQueue(mock, c)
			expectAtomicConsumerStart(mock, c)
			mock.ExpectQuery("SELECT home_formation_id, away_formation_id, home_subs_used, away_subs_used, clock_version FROM match_state").WithArgs(42).
				WillReturnRows(sqlmock.NewRows([]string{"home_formation_id", "away_formation_id", "home_subs_used", "away_subs_used", "clock_version"}).AddRow(5, 6, 0, 0, 0))
			if stage != "invalid" {
				pair := mock.ExpectQuery("SELECT fs.zone, po.name").WithArgs(3, 5, 2, 10, 10, 42)
				switch stage {
				case "unavailable":
					pair.WillReturnError(sql.ErrNoRows)
				case "validation":
					pair.WillReturnError(failure)
				default:
					pair.WillReturnRows(sqlmock.NewRows([]string{"zone", "out_name", "out_number", "in_name", "in_number", "position"}).AddRow(35, "Out", 2, "In", 3, "MF"))
					slot := mock.ExpectExec("UPDATE formation_slot SET player_id").WithArgs(3, 5, 2)
					if stage == "slot" {
						slot.WillReturnResult(sqlmock.NewResult(0, 0))
					} else {
						slot.WillReturnResult(sqlmock.NewResult(0, 1))
						counter := mock.ExpectExec("UPDATE match_state SET home_subs_used").WithArgs(42)
						if stage == "counter" {
							counter.WillReturnError(failure)
						} else {
							counter.WillReturnResult(sqlmock.NewResult(0, 1))
							mock.ExpectExec("INSERT INTO match_event .*'substitution'").WillReturnResult(sqlmock.NewErrorResult(failure))
						}
					}
				}
			}
			if stage == "invalid" || stage == "unavailable" {
				expectAtomicConsumerReject(mock)
			} else {
				mock.ExpectRollback()
			}
			e.processMatchCommandsAtomic(42, 45)
			assertAtomicConsumerSilent(t, client)
		})
	}
}

func TestAtomicConsumerTacticFallbackAndNullTraining(t *testing.T) {
	db, mock := atomicCommandDB(t)
	db.SetMaxOpenConns(1)
	e := &MatchEngine{DB: db}
	client := atomicConsumerClient(t, e)
	c := atomicConsumerCommand{10, "tactic", `{"tactic":"balanced","marking":"zone","offside_trap":0}`}
	mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE.* AS payload FROM match_command .* ORDER BY id ASC LIMIT 10").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).AddRow(8, c.team, c.kind, c.payload))
	mock.ExpectQuery("SELECT COALESCE.*language.* FROM fixture").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("it-IT"))
	mock.ExpectQuery("SELECT name FROM staff").WithArgs(10).WillReturnError(sql.ErrNoRows)
	mock.ExpectQuery("JOIN formation f ON f.id IN").WithArgs(42, 10).WillReturnError(sql.ErrNoRows)
	mock.ExpectQuery("SELECT COALESCE.*language.* FROM fixture").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("it-IT"))
	mock.ExpectQuery("SELECT id, text, weight").WillReturnError(errors.New("cosmetic template unavailable"))
	expectAtomicConsumerStart(mock, c)
	mock.ExpectQuery("SELECT COALESCE.*home_formation_id.* FROM match_state").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"formation_id"}).AddRow(5))
	mock.ExpectQuery("SELECT team_id FROM formation .* FOR UPDATE").WithArgs(5).
		WillReturnRows(sqlmock.NewRows([]string{"team_id"}).AddRow(10))
	mock.ExpectExec("UPDATE formation SET tactic").WithArgs("balanced", "zone", 0, nil, sqlmock.AnyArg(), 5).
		WillReturnResult(sqlmock.NewResult(0, 0)) // Idempotent update is valid.
	mock.ExpectExec("INSERT INTO match_event .*'tactic_change'").WillReturnResult(sqlmock.NewResult(99, 1))
	expectAtomicCommandMarker(mock).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()
	e.processMatchCommandsAtomic(42, 45)
	select {
	case raw := <-client:
		var event map[string]interface{}
		if err := json.Unmarshal([]byte(raw), &event); err != nil {
			t.Fatal(err)
		}
		if event["description"] != fmt.Sprintf(getLocale("it-IT").TacticChange, "L'allenatore") || event["trained_tactic"] != "" {
			t.Fatalf("fallback/null training changed: %s", raw)
		}
	default:
		t.Fatal("fallback event missing")
	}
}
