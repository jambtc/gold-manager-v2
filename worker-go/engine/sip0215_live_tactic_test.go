package engine

import (
	"database/sql"
	"encoding/json"
	"regexp"
	"testing"

	"gold-manager-worker/stream"

	"github.com/DATA-DOG/go-sqlmock"
)

// SIP-0215: two holes closed together.
//
//  1. The live "tactic" command had no case in the engine's switch: it fell through and was
//     still marked processed by the UPDATE after it. 146 commands were swallowed in silence.
//  2. Tactics were read from the LIVE active formation on every tick, so editing the
//     formation mid-match rewrote the running match — the very hole the snapshot closed for
//     players, still open one door along.
//
// The fix makes the snapshot the single source of truth for a running match: the engine
// reads tactics from it, and the live command writes to it.

func TestLoadFormationTacticsReadsTheSnapshotNotTheLiveFormation(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	// Must join match_state -> formation. A query against `is_active = 1` would mean the
	// live formation is still being read, i.e. the leak is back.
	mock.ExpectQuery(regexp.QuoteMeta("FROM match_state ms")).
		WithArgs(5283).
		WillReturnRows(sqlmock.NewRows([]string{"offside_trap", "marking", "trained_tactic"}).
			AddRow(1, "man", "catenaccio"))

	offside, manMarking, trained := e.loadFormationTactics(5283, "home")

	if !offside || !manMarking || trained != "catenaccio" {
		t.Fatalf("snapshot values not applied: offside=%v man=%v trained=%q", offside, manMarking, trained)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("expectations: %v", err)
	}
}

func TestLoadFormationTacticsPicksTheSideSpecificSnapshot(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectQuery(regexp.QuoteMeta("ms.away_formation_id")).
		WithArgs(5283).
		WillReturnRows(sqlmock.NewRows([]string{"offside_trap", "marking", "trained_tactic"}).
			AddRow(0, "zone", "pressing"))

	offside, manMarking, trained := e.loadFormationTactics(5283, "away")

	if offside || manMarking || trained != "pressing" {
		t.Fatalf("away snapshot not applied: offside=%v man=%v trained=%q", offside, manMarking, trained)
	}
}

// Pre-snapshot fixtures have no snapshot to read: they must keep working on the live
// formation, which is what they ran on to begin with.
func TestLoadFormationTacticsFallsBackWhenNoSnapshotExists(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectQuery(regexp.QuoteMeta("FROM match_state ms")).
		WithArgs(4000).
		WillReturnError(sql.ErrNoRows)
	mock.ExpectQuery(regexp.QuoteMeta("SELECT home_team_id FROM fixture WHERE id = ?")).
		WithArgs(4000).
		WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(33))
	mock.ExpectQuery(regexp.QuoteMeta("is_active = 1")).
		WithArgs(33).
		WillReturnRows(sqlmock.NewRows([]string{"offside_trap", "marking", "trained_tactic"}).
			AddRow(1, "zone", "possesso"))

	_, _, trained := e.loadFormationTactics(4000, "home")

	if trained != "possesso" {
		t.Fatalf("fallback not used: trained=%q", trained)
	}
}

func TestLoadFormationTacticsRejectsInvalidFixture(t *testing.T) {
	e, _, closeDB := newMockEngine(t)
	defer closeDB()

	offside, manMarking, trained := e.loadFormationTactics(0, "home")

	// Defaults must be safe, not zero values that would silently disable the offside trap.
	if !offside || manMarking || trained != "" {
		t.Fatalf("unexpected defaults: offside=%v man=%v trained=%q", offside, manMarking, trained)
	}
}

// SIP-0105: with the PHP tick switched off, the Go engine is the only thing left that can
// honour a live tactic change. These tests pin the case that now exists in the command loop.

// processMatchCommands is fire-and-forget on errors, so the mock is the assertion: if the
// UPDATE never reaches the snapshot, ExpectationsWereMet fails.
func TestLiveTacticCommandWritesTheSnapshotAndEmitsTheEvent(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	e.Hub = stream.NewHub()

	const fixtureID = 5283
	const commandPayload = `{"tactic":"ultra_defensive","marking":"man","offside_trap":1,"trained_tactic":"catenaccio"}`
	client := e.Hub.AddClient(fixtureID)
	defer e.Hub.RemoveClient(fixtureID, client)

	mock.ExpectQuery(regexp.QuoteMeta("SELECT id, team_id, command_type, COALESCE(payload, '') AS payload FROM match_command WHERE fixture_id = ? AND processed = 0 ORDER BY id ASC LIMIT 10")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).
			AddRow(91, 7, "tactic", commandPayload))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(language,'it-IT') FROM fixture")).WillReturnError(sql.ErrNoRows)
	expectTacticChangeCommentary(mock, fixtureID, 7, 63, "Claudio Rossi", "{coach} sprona i suoi dalla panchina.")
	expectLiveTacticCommandTransaction(mock, fixtureID, 91, 7, 7, 12, commandPayload)
	// The snapshot, not the live formation: the id comes from match_state.
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(home_formation_id, 0) FROM match_state")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"id"}).AddRow(9001))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT team_id FROM formation WHERE id = ? FOR UPDATE")).
		WithArgs(9001).
		WillReturnRows(sqlmock.NewRows([]string{"team_id"}).AddRow(7))
	mock.ExpectExec(regexp.QuoteMeta("UPDATE formation SET tactic = ?")).
		WithArgs("ultra_defensive", "man", 1, "catenaccio", sqlmock.AnyArg(), 9001).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO match_event")).
		WillReturnResult(sqlmock.NewResult(500, 1))
	mock.ExpectExec(regexp.QuoteMeta("UPDATE match_command SET processed = 1, executed_at_minute = ? WHERE fixture_id = ? AND id = ? AND processed = 0")).
		WithArgs(63, fixtureID, 91).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()

	e.processMatchCommands(fixtureID, 63)

	select {
	case raw := <-client:
		var payload map[string]interface{}
		if err := json.Unmarshal([]byte(raw), &payload); err != nil {
			t.Fatalf("invalid SSE payload: %v", err)
		}
		if payload["event_type"] != "tactic_change" ||
			payload["tactic"] != "ultra_defensive" ||
			payload["marking"] != "man" ||
			payload["offside_trap"] != float64(1) ||
			payload["trained_tactic"] != "catenaccio" {
			t.Fatalf("incomplete tactic SSE payload: %#v", payload)
		}
		if payload["description"] != "Claudio Rossi sprona i suoi dalla panchina." {
			t.Fatalf("tactic commentary did not use coach template: %#v", payload)
		}
	default:
		t.Fatal("tactic command did not emit an SSE event")
	}

	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("the live tactic never reached the snapshot: %v", err)
	}
}

// An away command must not rewrite the home side's snapshot.
func TestLiveTacticCommandPicksTheCommandingSide(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	e.Hub = stream.NewHub()

	const fixtureID = 5283
	const commandPayload = `{"tactic":"all_out_attack","marking":"zone","offside_trap":0}`

	mock.ExpectQuery(regexp.QuoteMeta("SELECT id, team_id, command_type, COALESCE(payload, '') AS payload FROM match_command WHERE fixture_id = ? AND processed = 0 ORDER BY id ASC LIMIT 10")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).
			AddRow(92, 12, "tactic", commandPayload))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(language,'it-IT') FROM fixture")).WillReturnError(sql.ErrNoRows)
	expectTacticChangeCommentary(mock, fixtureID, 12, 71, "Marco Bianchi", "{coach} spinge la squadra in avanti.")
	expectLiveTacticCommandTransaction(mock, fixtureID, 92, 12, 7, 12, commandPayload)
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(away_formation_id, 0) FROM match_state")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"id"}).AddRow(9002))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT team_id FROM formation WHERE id = ? FOR UPDATE")).
		WithArgs(9002).
		WillReturnRows(sqlmock.NewRows([]string{"team_id"}).AddRow(12))
	// trained_tactic absent from the payload must store NULL, not the empty string: an empty
	// string is not a tactic the contract knows.
	mock.ExpectExec(regexp.QuoteMeta("UPDATE formation SET tactic = ?")).
		WithArgs("all_out_attack", "zone", 0, nil, sqlmock.AnyArg(), 9002).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO match_event")).
		WillReturnResult(sqlmock.NewResult(501, 1))
	mock.ExpectExec(regexp.QuoteMeta("UPDATE match_command SET processed = 1, executed_at_minute = ? WHERE fixture_id = ? AND id = ? AND processed = 0")).
		WithArgs(71, fixtureID, 92).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()

	e.processMatchCommands(fixtureID, 71)

	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("away tactic mis-routed: %v", err)
	}
}

func expectLiveTacticCommandTransaction(mock sqlmock.Sqlmock, fixtureID, commandID, teamID, homeTeamID, awayTeamID int, payload string) {
	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT fixture_id FROM match_state WHERE fixture_id = ? FOR UPDATE")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"fixture_id"}).AddRow(fixtureID))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT id, team_id, command_type, COALESCE(payload, '') AS payload FROM match_command WHERE fixture_id = ? AND id = ? AND processed = 0 FOR UPDATE")).
		WithArgs(fixtureID, commandID).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).
			AddRow(commandID, teamID, "tactic", payload))
	mock.ExpectExec(regexp.QuoteMeta("SAVEPOINT match_command_gameplay")).
		WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT home_team_id, away_team_id FROM fixture WHERE id = ?")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"home_team_id", "away_team_id"}).AddRow(homeTeamID, awayTeamID))
}

func expectTacticChangeCommentary(mock sqlmock.Sqlmock, fixtureID, teamID, minute int, coach, text string) {
	mock.ExpectQuery(regexp.QuoteMeta("SELECT name\n\t\tFROM staff")).
		WithArgs(teamID).
		WillReturnRows(sqlmock.NewRows([]string{"name"}).AddRow(coach))
	// #158: tactic in play before the change; unreadable here, so the generic lines are used.
	mock.ExpectQuery("JOIN formation f ON f.id IN").
		WithArgs(fixtureID, teamID).
		WillReturnError(sql.ErrNoRows)
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(language,'it-IT') FROM fixture")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("it-IT"))
	mock.ExpectQuery("SELECT id, text, weight").
		WithArgs("tactic_change", "it-IT", "", "", "", "", minute, minute, "", "").
		WillReturnRows(sqlmock.NewRows([]string{"id", "text", "weight", "subtype", "game_state"}).
			AddRow(1, text, 100, "", ""))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT t.name FROM team t")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"name"}).AddRow("Home"))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT t.name FROM team t")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"name"}).AddRow("Away"))
	mock.ExpectQuery("SELECT detail").
		WithArgs(fixtureID, "tactic_change", 5).
		WillReturnRows(sqlmock.NewRows([]string{"detail"}))
}

// A malformed payload must not silently blank a running match's tactics.
func TestLiveTacticCommandWithoutTacticTouchesNothing(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	const commandPayload = `{"marking":"man"}`
	mock.ExpectQuery(regexp.QuoteMeta("SELECT id, team_id, command_type, COALESCE(payload, '') AS payload FROM match_command WHERE fixture_id = ? AND processed = 0 ORDER BY id ASC LIMIT 10")).
		WithArgs(5283).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).
			AddRow(93, 7, "tactic", commandPayload))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(language,'it-IT') FROM fixture")).WillReturnError(sql.ErrNoRows)
	expectLiveTacticCommandTransaction(mock, 5283, 93, 7, 7, 12, commandPayload)
	// No UPDATE formation expected. It is still consumed, so it cannot be retried forever.
	mock.ExpectExec(regexp.QuoteMeta("ROLLBACK TO SAVEPOINT match_command_gameplay")).
		WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec(regexp.QuoteMeta("UPDATE match_command SET processed = 1, executed_at_minute = ? WHERE fixture_id = ? AND id = ? AND processed = 0")).
		WithArgs(63, 5283, 93).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()

	e.processMatchCommands(5283, 63)

	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("empty tactic was not ignored: %v", err)
	}
}
