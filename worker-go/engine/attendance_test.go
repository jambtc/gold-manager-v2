package engine

import (
	"strings"
	"testing"
)

// SIP-0264 audit (2026-09-23): attendanceFromContext is the pure formula competitiveAttendanceTx
// has always used for revenue crediting, extracted so BuildPreMatchPayload's spectator narration
// can share it instead of drawing an unrelated random number. These cases mirror the original
// PHP MatchRevenueService::competitiveAttendance() semantics.

func TestAttendanceFromContextNoStandingDataUsesBase(t *testing.T) {
	got := attendanceFromContext(0, 0, 0, 0, 0)
	if got != 0.60 {
		t.Fatalf("attendance = %.3f; want base 0.60", got)
	}
}

func TestAttendanceFromContextTopPositionBoostsAttendance(t *testing.T) {
	// Home team 1st of 20: posRatio=1, bonus = (1-0.5)*0.30 = +0.15 -> 0.75.
	got := attendanceFromContext(1, 0, 20, 0, 0)
	if got < 0.74 || got > 0.76 {
		t.Fatalf("home 1st of 20 attendance = %.3f; want ~0.75", got)
	}
}

func TestAttendanceFromContextBottomPositionReducesAttendance(t *testing.T) {
	// Home team last of 20: posRatio=0, bonus = (0-0.5)*0.30 = -0.15 -> 0.45.
	got := attendanceFromContext(20, 0, 20, 0, 0)
	if got < 0.44 || got > 0.46 {
		t.Fatalf("home last of 20 attendance = %.3f; want ~0.45", got)
	}
}

func TestAttendanceFromContextAwayPositionHasSmallerWeightThanHome(t *testing.T) {
	homeTop := attendanceFromContext(1, 0, 20, 0, 0) - 0.60
	awayTop := attendanceFromContext(0, 1, 20, 0, 0) - 0.60
	if !(homeTop > awayTop) {
		t.Fatalf("home position bonus (%.3f) should outweigh away position bonus (%.3f)", homeTop, awayTop)
	}
}

func TestAttendanceFromContextEarlyAndLateSeasonBonus(t *testing.T) {
	early := attendanceFromContext(0, 0, 0, 1, 20) // 5% through -> <=0.10 -> +0.12
	if early < 0.71 || early > 0.73 {
		t.Fatalf("early-season attendance = %.3f; want ~0.72", early)
	}
	late := attendanceFromContext(0, 0, 0, 19, 20) // 95% through -> >=0.90 -> +0.18
	if late < 0.77 || late > 0.79 {
		t.Fatalf("late-season attendance = %.3f; want ~0.78", late)
	}
}

func TestAttendanceFromContextClampsToUnitRangeWithFloor(t *testing.T) {
	// Worst case (last + away bottom + mid-season): still floored at 0.10, never 0 or negative.
	got := attendanceFromContext(20, 20, 20, 10, 20)
	if got < 0.10 {
		t.Fatalf("attendance = %.3f; must never go below the 0.10 floor", got)
	}
	// Best case: capped at 1.0, never above.
	got = attendanceFromContext(1, 1, 20, 2, 20)
	if got > 1.0 {
		t.Fatalf("attendance = %.3f; must never exceed 1.0", got)
	}
}

// fakeAttendanceDB is a minimal sqlxGetter double so competitiveAttendanceCore's DB-fetch + formula
// wiring is tested without a real database — same fake-over-interface style already used elsewhere
// in this codebase (e.g. CpuAiClientInterface) rather than a full sqlmock setup.
type fakeAttendanceDB struct {
	standingTeamIDs []int
	totalRounds     int
	roundsPlayed    int
}

func (f *fakeAttendanceDB) Select(dest interface{}, query string, args ...interface{}) error {
	rows := dest.(*[]struct {
		TeamID int `db:"team_id"`
	})
	for _, id := range f.standingTeamIDs {
		*rows = append(*rows, struct {
			TeamID int `db:"team_id"`
		}{TeamID: id})
	}
	return nil
}

func (f *fakeAttendanceDB) Get(dest interface{}, query string, args ...interface{}) error {
	switch d := dest.(type) {
	case *int:
		if strings.Contains(query, "status = 2") {
			*d = f.roundsPlayed
		} else {
			*d = f.totalRounds
		}
	}
	return nil
}

func TestCompetitiveAttendanceCoreMatchesSharedFormula(t *testing.T) {
	fake := &fakeAttendanceDB{standingTeamIDs: []int{5, 7, 9}, totalRounds: 10, roundsPlayed: 5}
	// home=5 -> position 1, away=9 -> position 3, totalTeams=3, roundsPlayed/totalRounds=5/10=0.5 (no bonus).
	got, err := competitiveAttendanceCore(fake, 1, 5, 9, 0)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	want := attendanceFromContext(1, 3, 3, 5, 10)
	if got != want {
		t.Fatalf("competitiveAttendanceCore = %.3f; want %.3f (same as attendanceFromContext with equivalent inputs)", got, want)
	}
}

func TestCompetitiveAttendanceCoreUnknownTeamsFallBackToZeroPosition(t *testing.T) {
	fake := &fakeAttendanceDB{standingTeamIDs: []int{1, 2}, totalRounds: 0, roundsPlayed: 0}
	// Neither 999 nor 998 appear in the standing -> both positions resolve to 0 (unknown), same as
	// the original map-lookup-with-ok pattern this was extracted from.
	got, err := competitiveAttendanceCore(fake, 1, 999, 998, 0)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if got != 0.60 {
		t.Fatalf("unknown teams attendance = %.3f; want base 0.60", got)
	}
}
