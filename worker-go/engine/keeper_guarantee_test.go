package engine

import (
	"reflect"
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

// Issue #151: no side kicks off without a goalkeeper. The rule is the same for CPU and human
// sides (the snapshot does not know who coaches the team), so every case below holds for both.

func outfield(zone, id, skill, po int) keeperSlot {
	return keeperSlot{Zone: zone, PlayerID: id, Position: "MF", Skill: skill, SkillPo: po}
}

func keeper(zone, id, po int) keeperSlot {
	return keeperSlot{Zone: zone, PlayerID: id, Position: "GK", Skill: 50, SkillPo: po}
}

// ten outfield players in display zones, skills 60..69, skill_po 10..19
func tenOutfield() []keeperSlot {
	zones := []int{1002, 1004, 1006, 1013, 1015, 1023, 1025, 1033, 1035, 1044}
	out := make([]keeperSlot, 0, 10)
	for i, z := range zones {
		out = append(out, outfield(z, 100+i, 60+i, 10+i))
	}
	return out
}

func TestKeeperInGoalNeedsNothing(t *testing.T) {
	slots := append(tenOutfield(), keeper(64, 1, 70))
	if ops := planKeeper(slots, []keeperSlot{keeper(0, 2, 80)}); ops != nil {
		t.Fatalf("a keeper already in goal must not be touched, got %v", ops)
	}
	if ops := planKeeper(append(tenOutfield(), keeper(10, 1, 70)), nil); ops != nil {
		t.Fatalf("canonical keeper zone 10 counts as in goal, got %v", ops)
	}
}

// The production case: ten outfield players, the keeper left out of the snapshot (injured or
// suspended), another keeper available in the squad: he goes in goal, nobody leaves.
func TestTenWithoutKeeperTakeTheBestAvailableKeeperFromTheSquad(t *testing.T) {
	ops := planKeeper(tenOutfield(), []keeperSlot{keeper(0, 2, 55), keeper(0, 3, 72)})
	want := []keeperOp{{Kind: "insert", PlayerID: 3, ToZone: 64}}
	if !reflect.DeepEqual(ops, want) {
		t.Fatalf("best skill_po keeper must enter in goal: got %v want %v", ops, want)
	}
}

func TestKeeperOnTheBenchMovesInGoal(t *testing.T) {
	slots := append(tenOutfield(), keeper(200, 4, 66))
	ops := planKeeper(slots, []keeperSlot{keeper(0, 5, 60)})
	want := []keeperOp{{Kind: "move", PlayerID: 4, ToZone: 64}}
	if !reflect.DeepEqual(ops, want) {
		t.Fatalf("bench keeper must move in goal: got %v want %v", ops, want)
	}
}

// Eleven outfield players and no keeper: the weakest outfield player leaves the XI.
func TestCompleteXIDropsTheWeakestOutfieldPlayerForTheKeeper(t *testing.T) {
	slots := append(tenOutfield(), outfield(1046, 150, 40, 5))
	ops := planKeeper(slots, []keeperSlot{keeper(0, 2, 70)})
	want := []keeperOp{{Kind: "delete", Zone: 1046}, {Kind: "insert", PlayerID: 2, ToZone: 64}}
	if !reflect.DeepEqual(ops, want) {
		t.Fatalf("weakest outfield player must leave: got %v want %v", ops, want)
	}
}

// An outfield player put in goal by hand, XI complete: the keeper takes the goal, the weakest
// outfield player leaves and the one who stood in goal takes his zone.
func TestOutfieldPlayerInGoalMakesRoomForTheKeeper(t *testing.T) {
	slots := append(tenOutfield(), outfield(64, 160, 75, 30))
	ops := planKeeper(slots, []keeperSlot{keeper(0, 2, 70)})
	want := []keeperOp{
		{Kind: "delete", Zone: 1002},
		{Kind: "move", PlayerID: 160, ToZone: 1002},
		{Kind: "insert", PlayerID: 2, ToZone: 64},
	}
	if !reflect.DeepEqual(ops, want) {
		t.Fatalf("got %v want %v", ops, want)
	}
}

// Fewer than eleven with an outfield player in goal (legacy data: the save refuses it today):
// the keeper enters and the outfield player stays in the XI, in the first free midfield cell.
func TestOutfieldPlayerInGoalStaysOnThePitchWhenTheXIIsShort(t *testing.T) {
	slots := append(tenOutfield()[:9], outfield(64, 160, 75, 30))
	ops := planKeeper(slots, []keeperSlot{keeper(0, 2, 70)})
	want := []keeperOp{
		{Kind: "move", PlayerID: 160, ToZone: 1032},
		{Kind: "insert", PlayerID: 2, ToZone: 64},
	}
	if !reflect.DeepEqual(ops, want) {
		t.Fatalf("got %v want %v", ops, want)
	}
}

func TestFreeOutfieldZoneSkipsTakenCellsInEveryEncoding(t *testing.T) {
	xi := []keeperSlot{outfield(1032, 1, 50, 1), outfield(31, 2, 50, 1)}
	if z, ok := freeOutfieldZone(xi); !ok || z != 1033 {
		t.Fatalf("centre and centre-left taken, want 1033 got %d %v", z, ok)
	}
}

// No keeper anywhere: the outfield player with the best skill_po goes in goal.
func TestNoKeeperAvailableTheBestSaverGoesInGoal(t *testing.T) {
	slots := tenOutfield()
	slots[3].SkillPo = 45 // player 103 in zone 1013
	ops := planKeeper(slots, nil)
	want := []keeperOp{{Kind: "move", PlayerID: 103, ToZone: 64}}
	if !reflect.DeepEqual(ops, want) {
		t.Fatalf("best skill_po outfield player must go in goal: got %v want %v", ops, want)
	}
}

func TestKeeperPlayingOutfieldSwapsIntoGoal(t *testing.T) {
	slots := append(tenOutfield()[:9], keeper(1044, 7, 68), outfield(64, 160, 75, 30))
	ops := planKeeper(slots, nil)
	want := []keeperOp{
		{Kind: "move", PlayerID: 160, ToZone: 0},
		{Kind: "move", PlayerID: 7, ToZone: 64},
		{Kind: "move", PlayerID: 160, ToZone: 1044},
	}
	if !reflect.DeepEqual(ops, want) {
		t.Fatalf("got %v want %v", ops, want)
	}
}

func TestEmptyXINeedsNothing(t *testing.T) {
	if ops := planKeeper(nil, []keeperSlot{keeper(0, 2, 70)}); ops != nil {
		t.Fatalf("no XI, nothing to do: %v", ops)
	}
}

// The snapshot transaction inserts the reserve keeper (the CPU and the human path are the same
// statements: nothing in the snapshot depends on who coaches the side).
func TestEnsureKeeperTxInsertsTheReserveKeeper(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	cols := []string{"zone", "player_id", "position", "general_skill", "skill_po"}
	rows := sqlmock.NewRows(cols)
	for _, s := range tenOutfield() {
		rows.AddRow(s.Zone, s.PlayerID, s.Position, s.Skill, s.SkillPo)
	}
	mock.ExpectBegin()
	mock.ExpectQuery(`(?s)SELECT fs\.zone.*FROM formation_slot fs`).WithArgs(901).WillReturnRows(rows)
	mock.ExpectQuery(`(?s)FROM player p.*p\.position = 'GK'.*injury_weeks.*suspended_matches`).
		WithArgs(901, 63, 901).
		WillReturnRows(sqlmock.NewRows(cols).AddRow(0, 2, "GK", 50, 71))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO formation_slot (formation_id, zone, player_id) VALUES (?, ?, ?)")).
		WithArgs(901, 64, 2).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()

	tx, err := e.DB.Beginx()
	if err != nil {
		t.Fatal(err)
	}
	if err := ensureKeeperTx(tx, 5283, 901, 63); err != nil {
		t.Fatalf("ensureKeeperTx: %v", err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("expectations: %v", err)
	}
}

func TestOnPitchZoneMatchesOnPitchSQLFamilies(t *testing.T) {
	for _, z := range []int{10, 64, 21, 103, 1, 63, 1001, 1063} {
		if !onPitchZone(z) {
			t.Errorf("zone %d is on the pitch", z)
		}
	}
	for _, z := range []int{0, 200, 1000, 1064, 104} {
		if onPitchZone(z) {
			t.Errorf("zone %d is not on the pitch", z)
		}
	}
}
