package engine

import (
	"database/sql"
	"encoding/json"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

// #158: the commentary type follows the change actually made.
func TestTacticChangeSubtypeFollowsTheRealChange(t *testing.T) {
	base := cpuTacticDecision{Tactic: "balanced", Marking: "zone", OffsideTrap: 0}
	with := func(f func(*cpuTacticDecision)) cpuTacticDecision {
		next := base
		f(&next)
		return next
	}
	cases := []struct {
		name string
		next cpuTacticDecision
		want string
	}{
		{"more offensive", with(func(d *cpuTacticDecision) { d.Tactic = "ultra_offensive" }), tacticSubtypeAttack},
		{"more defensive", with(func(d *cpuTacticDecision) { d.Tactic = "very_defensive" }), tacticSubtypeDefend},
		{"direction wins over marking", with(func(d *cpuTacticDecision) { d.Tactic = "defensive"; d.Marking = "man" }), tacticSubtypeDefend},
		{"to man marking", with(func(d *cpuTacticDecision) { d.Marking = "man" }), tacticSubtypeMarkingMan},
		{"offside trap on", with(func(d *cpuTacticDecision) { d.OffsideTrap = 1 }), tacticSubtypeOffsideOn},
		{"only trained tactic", with(func(d *cpuTacticDecision) { d.TrainedTactic = "possesso" }), ""},
		{"unknown tactic name", with(func(d *cpuTacticDecision) { d.Tactic = "mystery" }), ""},
	}
	for _, c := range cases {
		if got := tacticChangeSubtype(base, c.next); got != c.want {
			t.Errorf("%s: got %q want %q", c.name, got, c.want)
		}
	}

	manTrap := cpuTacticDecision{Tactic: "offensive", Marking: "man", OffsideTrap: 1}
	if got := tacticChangeSubtype(manTrap, cpuTacticDecision{Tactic: "offensive", Marking: "zone", OffsideTrap: 1}); got != tacticSubtypeMarkingZone {
		t.Errorf("to zonal marking: got %q", got)
	}
	if got := tacticChangeSubtype(manTrap, cpuTacticDecision{Tactic: "offensive", Marking: "man", OffsideTrap: 0}); got != tacticSubtypeOffsideOff {
		t.Errorf("offside trap off: got %q", got)
	}
}

func TestFilterTemplateRowsDropsCoachLinesOnlyWhenAsked(t *testing.T) {
	rows := []commentaryTemplateRow{{Text: "{coach} passa all'attacco."}, {Text: "La squadra si alza."}}
	if got := filterTemplateRows(rows, nil); len(got) != 2 {
		t.Fatalf("nil filter must keep every row, got %d", len(got))
	}
	got := filterTemplateRows(rows, templateDoesNotNameCoach)
	if len(got) != 1 || got[0].Text != "La squadra si alza." {
		t.Fatalf("got %+v", got)
	}
}

// #158 end to end: a team with no head coach goes ultra offensive. The engine asks for the
// attack lines and, among them, takes the one written without a coach.
func TestTacticCommandWithoutCoachUsesAnAttackLineWithoutName(t *testing.T) {
	db, mock := atomicCommandDB(t)
	db.SetMaxOpenConns(1)
	e := &MatchEngine{DB: db}
	client := atomicConsumerClient(t, e)
	c := atomicConsumerCommand{10, "tactic", `{"tactic":"ultra_offensive","marking":"zone","offside_trap":0}`}
	const want = "La squadra si alza e spinge in avanti a caccia del gol."

	mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE.* AS payload FROM match_command .* ORDER BY id ASC LIMIT 10").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).AddRow(8, c.team, c.kind, c.payload))
	mock.ExpectQuery("SELECT COALESCE.*language.* FROM fixture").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("it-IT"))
	mock.ExpectQuery("SELECT name FROM staff").WithArgs(10).WillReturnError(sql.ErrNoRows)
	mock.ExpectQuery("JOIN formation f ON f.id IN").WithArgs(42, 10).
		WillReturnRows(sqlmock.NewRows([]string{"tactic", "marking", "offside_trap", "trained_tactic"}).
			AddRow("balanced", "zone", 0, ""))
	mock.ExpectQuery("SELECT COALESCE.*language.* FROM fixture").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("it-IT"))
	mock.ExpectQuery("SELECT id, text, weight").
		WithArgs("tactic_change", "it-IT", "attack", "attack", "", "", 45, 45, "", "attack").
		WillReturnRows(sqlmock.NewRows([]string{"id", "text", "weight", "subtype", "game_state"}).
			AddRow(1, "{coach} passa all'attacco.", 100, "attack", "").
			AddRow(2, want, 10, "attack", "").
			AddRow(3, "Cambio tattico in campo.", 50, "", ""))
	mock.ExpectQuery("SELECT t.name FROM team t").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"name"}).AddRow("Home"))
	mock.ExpectQuery("SELECT t.name FROM team t").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"name"}).AddRow("Away"))
	mock.ExpectQuery("SELECT detail").WithArgs(42, "tactic_change", 5).
		WillReturnRows(sqlmock.NewRows([]string{"detail"}))
	expectAtomicConsumerStart(mock, c)
	mock.ExpectQuery("SELECT COALESCE.*home_formation_id.* FROM match_state").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"formation_id"}).AddRow(5))
	mock.ExpectQuery("SELECT team_id FROM formation .* FOR UPDATE").WithArgs(5).
		WillReturnRows(sqlmock.NewRows([]string{"team_id"}).AddRow(10))
	mock.ExpectExec("UPDATE formation SET tactic").WithArgs("ultra_offensive", "zone", 0, nil, sqlmock.AnyArg(), 5).
		WillReturnResult(sqlmock.NewResult(0, 1))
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
		if event["description"] != want {
			t.Fatalf("description = %v, want %q", event["description"], want)
		}
	default:
		t.Fatal("tactic_change event missing")
	}
}
