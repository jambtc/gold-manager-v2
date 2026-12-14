package engine

import "testing"

// standingPoints is the pure point logic extracted from updateStandingTx.
func standingPoints(goalsFor, goalsAgainst int) (won, drawn, lost, points int) {
	if goalsFor > goalsAgainst {
		return 1, 0, 0, 3
	} else if goalsFor == goalsAgainst {
		return 0, 1, 0, 1
	}
	return 0, 0, 1, 0
}

func TestStandingPointsWin(t *testing.T) {
	w, d, l, p := standingPoints(2, 1)
	if w != 1 || d != 0 || l != 0 || p != 3 {
		t.Errorf("win: got won=%d drawn=%d lost=%d points=%d; want 1,0,0,3", w, d, l, p)
	}
}

func TestStandingPointsDraw(t *testing.T) {
	w, d, l, p := standingPoints(1, 1)
	if w != 0 || d != 1 || l != 0 || p != 1 {
		t.Errorf("draw: got won=%d drawn=%d lost=%d points=%d; want 0,1,0,1", w, d, l, p)
	}
}

func TestStandingPointsLoss(t *testing.T) {
	w, d, l, p := standingPoints(0, 3)
	if w != 0 || d != 0 || l != 1 || p != 0 {
		t.Errorf("loss: got won=%d drawn=%d lost=%d points=%d; want 0,0,1,0", w, d, l, p)
	}
}

func TestStandingPointsZeroZero(t *testing.T) {
	w, d, l, p := standingPoints(0, 0)
	if w != 0 || d != 1 || l != 0 || p != 1 {
		t.Errorf("0-0 draw: got won=%d drawn=%d lost=%d points=%d; want 0,1,0,1", w, d, l, p)
	}
}

func TestStandingPointsMutuallyExclusive(t *testing.T) {
	cases := [][2]int{{3, 1}, {0, 0}, {1, 4}, {5, 5}, {0, 1}}
	for _, c := range cases {
		w, d, l, _ := standingPoints(c[0], c[1])
		if w+d+l != 1 {
			t.Errorf("standingPoints(%d,%d): exactly one of won/drawn/lost must be 1, got %d+%d+%d",
				c[0], c[1], w, d, l)
		}
	}
}
