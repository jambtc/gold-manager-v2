package engine

import (
	"math"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

func TestPositionLineUsesFormationSlotZone(t *testing.T) {
	for _, tc := range []struct {
		zone int
		want pitchLine
	}{
		{1046, defenseLine}, // stored display row 7
		{1025, midfieldLine},
		{1004, attackLine},
		{22, defenseLine}, // older canonical row 2
		{92, attackLine},  // older canonical row 9
		{1064, goalkeeperLine},
	} {
		if got := lineForZone(tc.zone); got != tc.want {
			t.Fatalf("zone %d line=%d want %d", tc.zone, got, tc.want)
		}
	}
}

func TestPositionInterpolationStaysInsideBandsAndBetweenLines(t *testing.T) {
	home := []SlotPos{
		{PlayerID: 1, Zone: 1064},
		{PlayerID: 2, Zone: 1046},
		{PlayerID: 3, Zone: 1025},
		{PlayerID: 4, Zone: 1039},
		{PlayerID: 5, Zone: 1004},
	}
	away := []SlotPos{
		{PlayerID: 11, Zone: 1064},
		{PlayerID: 12, Zone: 1046},
		{PlayerID: 13, Zone: 1025},
		{PlayerID: 14, Zone: 1039},
		{PlayerID: 15, Zone: 1004},
	}
	from := SynthesizeFrame(1, "home", 1, "", home, away, "")
	to := SynthesizeFrame(2, "away", 0, "", home, away, "")
	for _, fraction := range []float64{0, 0.25, 0.5, 0.75, 1} {
		xs := make([]float64, len(from.Players))
		for i, p := range from.Players {
			xs[i] = p.X + (to.Players[i].X-p.X)*fraction
			var slot SlotPos
			if i < len(home) {
				slot = home[i]
			} else {
				slot = away[i-len(home)]
			}
			low, high := lineBounds(lineForZone(slot.Zone), p.Side)
			if xs[i] < low-1e-9 || xs[i] > high+1e-9 {
				t.Fatalf("fraction %.2f id %d x %.3f outside [%.2f,%.2f]",
					fraction, p.ID, xs[i], low, high)
			}
		}
		homeDef, homeMF, homeATT := xs[1], math.Max(xs[2], xs[3]), xs[4]
		awayDef, awayMF, awayATT := xs[6], math.Min(xs[7], xs[8]), xs[9]
		if homeMF > awayMF-2*lineGap+1e-9 ||
			homeATT > awayDef-lineGap+1e-9 ||
			awayATT < homeDef+lineGap-1e-9 {
			t.Fatalf("fraction %.2f: opposing lines crossed: %v", fraction, xs)
		}
	}
}

func TestLineupForReloadsAfterSubstitution(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	const fixtureID = 99002
	defer clearLineupCache(fixtureID)
	query := "SELECT fs.zone, fs.player_id FROM formation_slot fs.*NOT EXISTS.*red_card"
	for _, playerID := range []int{2, 3} {
		mock.ExpectQuery(query).WithArgs(11, fixtureID, "home").
			WillReturnRows(sqlmock.NewRows([]string{"zone", "player_id"}).AddRow(1046, playerID))
		mock.ExpectQuery(query).WithArgs(22, fixtureID, "away").
			WillReturnRows(sqlmock.NewRows([]string{"zone", "player_id"}).AddRow(1064, 4))
		home, _ := e.lineupFor(fixtureID, 11, 22)
		if len(home) != 1 || home[0].PlayerID != playerID {
			t.Fatalf("want player %d after refresh, got %+v", playerID, home)
		}
		clearLineupCache(fixtureID)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestAnchorBallToNamedMidfielder(t *testing.T) {
	frame := SynthesizeFrame(14, "away", 0.42, "c",
		[]SlotPos{{PlayerID: 1, Zone: 1064}},
		[]SlotPos{{PlayerID: 970, Zone: 1034}}, "")
	originalX, originalY := frame.BallX, frame.BallY
	if anchorBallToPlayer(&frame, "home", 970) {
		t.Fatal("actor on wrong side should not move ball")
	}
	if frame.BallX != originalX || frame.BallY != originalY {
		t.Fatal("failed lookup changed ball position")
	}
	if !anchorBallToPlayer(&frame, "away", 970) {
		t.Fatal("active actor not found")
	}
	if frame.BallX != frame.Players[1].X || frame.BallY != 1-frame.Players[1].Y {
		t.Fatalf("ball (%.3f, %.3f) did not follow actor (%.3f, %.3f)",
			frame.BallX, frame.BallY, frame.Players[1].X, frame.Players[1].Y)
	}
	if anchorBallToPlayer(&frame, "away", 999) {
		t.Fatal("missing actor should use generic ball position")
	}
}

func TestAnchorBallKeepsHomeWidthAndMirrorsAwayWidth(t *testing.T) {
	for _, side := range []string{"home", "away"} {
		frame := MatchFrame{Players: []PlayerPos{{ID: 7, Side: side, X: 0.45, Y: 0.2}}}
		if !anchorBallToPlayer(&frame, side, 7) {
			t.Fatal("active player not found")
		}
		wantY := 0.2
		if side == "away" {
			wantY = 0.8
		}
		if frame.BallX != 0.45 || frame.BallY != wantY {
			t.Fatalf("%s: ball (%v, %v), expected (0.45, %v)", side, frame.BallX, frame.BallY, wantY)
		}
	}
}
