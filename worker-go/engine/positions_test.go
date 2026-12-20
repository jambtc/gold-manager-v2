package engine

import (
	"fmt"
	"math"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

// SIP-0259: la sintesi delle posizioni è additiva e plausibile; qui verifichiamo il contratto.

func inUnit(v float64) bool { return v >= 0 && v <= 1 }

func TestZoneToBaseDecoding(t *testing.T) {
	// GK zones (legacy 10, display 64, stored-display 1064) → GK, near own line, centered.
	for _, z := range []int{10, 64, 1064} {
		x, y, gk := zoneToBase(z)
		if !gk {
			t.Fatalf("zone %d should be GK", z)
		}
		if math.Abs(x-gkFrameX) > 1e-9 {
			t.Fatalf("GK zone %d x=%.2f should be near own line", z, x)
		}
		if y < 0.45 || y > 0.55 {
			t.Fatalf("GK zone %d y=%.2f should be centered", z, y)
		}
	}

	// SIP-0267 fix (2026-09-16): PitchZoneHelper's own legacy migration comment ("old row 1(att) ->
	// new row 10(att)") is authoritative — row 1 is the ATTACK line, row 9 is the deepest defender.
	// Zone display 11 is row 2 (near attack); display 55 is row 8 (near defense) — so 11 must be
	// MORE advanced (higher x, closer to the opponent's goal) than 55.
	xNearAttack, _, _ := zoneToBase(1011)  // row 2
	xNearDefense, _, _ := zoneToBase(1055) // row 8
	if !(xNearAttack > xNearDefense) {
		t.Fatalf("row 2 (near attack) x=%.2f should be greater than row 8 (near defense) x=%.2f", xNearAttack, xNearDefense)
	}

	// Distinct columns map to distinct widths (display 51 col2 vs 55 col6).
	_, yA, _ := zoneToBase(1051)
	_, yB, _ := zoneToBase(1055)
	if yA == yB {
		t.Fatalf("distinct columns should differ in y: %.2f == %.2f", yA, yB)
	}
}

// TestCurrentZoneDecoding guards the SIP-0267 fix for the third, older zone scheme
// (PitchZoneHelper::isCurrentZone/toLegacyDisplayZone) still present in ~1% of formation_slot rows
// in production. Expected values derived by hand from the canonical PHP logic (row=zone/10,
// lane=zone%10, legacyRow=11-row, legacyCol = lane==1?2 : lane==3?6 : 4) — real zones observed in
// the DB for team players whose formation predates the stored-display migration.
func TestCurrentZoneDecoding(t *testing.T) {
	cases := []struct {
		zone           int
		wantDisplayRow int // 1..9, for documentation of the expected legacy display cell
		wantDisplayCol int
	}{
		{zone: 92, wantDisplayRow: 2, wantDisplayCol: 4}, // row9,lane2 -> legacyRow2,col4 -> display 11
		{zone: 82, wantDisplayRow: 3, wantDisplayCol: 4}, // row8,lane2 -> legacyRow3,col4 -> display 18
		{zone: 72, wantDisplayRow: 4, wantDisplayCol: 4}, // row7,lane2 -> legacyRow4,col4 -> display 25
		{zone: 61, wantDisplayRow: 5, wantDisplayCol: 2}, // row6,lane1 -> legacyRow5,col2 -> display 30
		{zone: 62, wantDisplayRow: 5, wantDisplayCol: 4}, // row6,lane2 -> legacyRow5,col4 -> display 32
	}
	seen := map[string]int{}
	for _, c := range cases {
		wantDisplay := (c.wantDisplayRow-1)*7 + c.wantDisplayCol
		x, y, gk := zoneToBase(c.zone)
		wantX, wantY, wantGK := decodeDisplayCell(wantDisplay)
		if gk != wantGK || x != wantX || y != wantY {
			t.Fatalf("zone %d: got (x=%.3f,y=%.3f,gk=%v), want (x=%.3f,y=%.3f,gk=%v) [display %d]",
				c.zone, x, y, gk, wantX, wantY, wantGK, wantDisplay)
		}
		seen[formatXY(x, y)]++
	}
	// The whole point of the fix: these five real production zones must decode to five DISTINCT
	// positions, not collide (which is what happened before, via the raw >63 clamp to display 63).
	if len(seen) != len(cases) {
		t.Fatalf("expected %d distinct positions from current-zone decoding, got %d", len(cases), len(seen))
	}
}

func TestIsCurrentZone(t *testing.T) {
	for _, z := range []int{10, 21, 62, 92, 103} {
		if !isCurrentZone(z) {
			t.Fatalf("zone %d should be a current zone", z)
		}
	}
	for _, z := range []int{0, 15, 64, 1011, 104, 19} {
		if isCurrentZone(z) {
			t.Fatalf("zone %d should NOT be a current zone", z)
		}
	}
}

func TestDecodeDisplayCellStripeAnchors(t *testing.T) {
	for row, want := range displayRowDepth {
		display := row*7 + 4
		got, _, gk := decodeDisplayCell(display)
		if gk || math.Abs(got-want) > 1e-9 {
			t.Fatalf("display row %d x=%.3f gk=%v; want %.3f", row+1, got, gk, want)
		}
		line := lineForZone(1000 + display)
		low, high := lineBounds(line, "home")
		if got < low || got > high {
			t.Fatalf("row %d x=%.3f outside %s band [%.2f,%.2f]", row+1, got, lineName(line), low, high)
		}
	}
}

func lineName(line pitchLine) string {
	switch line {
	case defenseLine:
		return "defense"
	case midfieldLine:
		return "midfield"
	case attackLine:
		return "attack"
	default:
		return "goalkeeper"
	}
}

func TestZoneDecodeHasNoOverlap(t *testing.T) {
	// Real stored-display zones of a live formation (GK + 10 outfield): all distinct positions.
	zones := []int{64, 1011, 1017, 1019, 1030, 1032, 1034, 1051, 1052, 1054, 1055}
	seen := map[string]int{}
	for _, z := range zones {
		x, y, _ := zoneToBase(z)
		key := formatXY(x, y)
		seen[key]++
	}
	if len(seen) != len(zones) {
		t.Fatalf("expected %d distinct positions, got %d (overlap)", len(zones), len(seen))
	}
}

func formatXY(x, y float64) string {
	return fmt.Sprintf("%.3f:%.3f", x, y)
}

func sampleXI(base int) []SlotPos {
	// GK + 10 outfielders across rows/lanes.
	slots := []SlotPos{{PlayerID: base, Zone: 1064}} // GK
	zones := []int{1011, 1017, 1019, 1030, 1032, 1034, 1051, 1052, 1054, 1055}
	for i, z := range zones {
		slots = append(slots, SlotPos{PlayerID: base + 1 + i, Zone: z})
	}
	return slots
}

func TestSynthesizeFrameContract(t *testing.T) {
	home := sampleXI(1000)
	away := sampleXI(2000)
	f := SynthesizeFrame(37, "home", 0.7, "", home, away, "")

	if f.Version != PositionFrameVersion {
		t.Fatalf("version=%d", f.Version)
	}
	if f.Minute != 37 {
		t.Fatalf("minute=%d", f.Minute)
	}
	if len(f.Players) != 22 {
		t.Fatalf("expected 22 players, got %d", len(f.Players))
	}
	if !inUnit(f.BallX) || !inUnit(f.BallY) {
		t.Fatalf("ball out of unit square: %.2f,%.2f", f.BallX, f.BallY)
	}

	homeGK, awayGK := 0, 0
	for _, p := range f.Players {
		if !inUnit(p.X) || !inUnit(p.Y) {
			t.Fatalf("player %d out of unit square: %.2f,%.2f", p.ID, p.X, p.Y)
		}
		if p.GK {
			if p.Side == "home" {
				homeGK++
			} else {
				awayGK++
			}
		}
	}
	if homeGK != 1 || awayGK != 1 {
		t.Fatalf("expected 1 GK per side, got home=%d away=%d", homeGK, awayGK)
	}
}

func TestSynthesizeFrameMirrorsSides(t *testing.T) {
	home := sampleXI(1000)
	away := sampleXI(2000)
	f := SynthesizeFrame(1, "home", 0.5, "", home, away, "")

	var homeGKx, awayGKx float64
	for _, p := range f.Players {
		if p.GK && p.Side == "home" {
			homeGKx = p.X
		}
		if p.GK && p.Side == "away" {
			awayGKx = p.X
		}
	}
	// Home GK defends x≈0, away GK defends x≈1: they are on opposite ends.
	if math.Abs(homeGKx-gkFrameX) > 1e-9 || math.Abs(awayGKx-(1-gkFrameX)) > 1e-9 {
		t.Fatalf("GKs not mirrored: home=%.2f away=%.2f", homeGKx, awayGKx)
	}
}

// TestSynthesizeFrameForwardIsMoreAdvancedThanDefender guards the SIP-0267 orientation fix
// end-to-end (not just zoneToBase in isolation): a home forward (display zone 4, row 1, the
// attack line) must sit closer to the opponent's goal (higher x) than a home deep defender
// (display zone 60, row 9, the deepest line), for both sides once mirrored.
func TestSynthesizeFrameForwardIsMoreAdvancedThanDefender(t *testing.T) {
	home := []SlotPos{
		{PlayerID: 1, Zone: 1064}, // GK
		{PlayerID: 2, Zone: 1060}, // row 9: deep defender (deepest outfield line)
		{PlayerID: 3, Zone: 1004}, // row 1: advanced forward (attack line)
	}
	away := []SlotPos{
		{PlayerID: 11, Zone: 1064},
		{PlayerID: 12, Zone: 1060},
		{PlayerID: 13, Zone: 1004},
	}
	f := SynthesizeFrame(1, "home", 0.5, "", home, away, "")

	var homeDef, homeFwd, awayDef, awayFwd float64
	for _, p := range f.Players {
		switch {
		case p.Side == "home" && p.ID == 2:
			homeDef = p.X
		case p.Side == "home" && p.ID == 3:
			homeFwd = p.X
		case p.Side == "away" && p.ID == 12:
			awayDef = p.X
		case p.Side == "away" && p.ID == 13:
			awayFwd = p.X
		}
	}
	// Home attacks toward x=1: the forward must be closer to x=1 than the deep defender.
	if !(homeFwd > homeDef) {
		t.Fatalf("home forward x=%.2f should be greater (more advanced) than home defender x=%.2f", homeFwd, homeDef)
	}
	// Away attacks toward x=0 (mirrored): the forward must be closer to x=0 than the deep defender.
	if !(awayFwd < awayDef) {
		t.Fatalf("away forward x=%.2f should be less (more advanced toward x=0) than away defender x=%.2f", awayFwd, awayDef)
	}
}

// TestSynthesizeFrameForwardReactsMoreThanDefender guards the SIP-0267 "reach" scaling: when the
// ball goes deep into the away half, the attacking home forward should surge forward noticeably
// more than the home deep defender — the line stretches, it doesn't translate as one rigid block.
func TestSynthesizeFrameForwardReactsMoreThanDefender(t *testing.T) {
	home := []SlotPos{
		{PlayerID: 1, Zone: 1064},
		{PlayerID: 2, Zone: 1060}, // deep defender
		{PlayerID: 3, Zone: 1010}, // row 2: advanced forward, with headroom below the x=0.98 clamp
	}
	away := []SlotPos{{PlayerID: 11, Zone: 1064}}

	shallow := SynthesizeFrame(1, "home", 0.5, "", home, away, "")
	deep := SynthesizeFrame(1, "home", 1.0, "", home, away, "")

	byID := func(f MatchFrame, id int) PlayerPos {
		for _, p := range f.Players {
			if p.ID == id {
				return p
			}
		}
		t.Fatalf("player %d not found", id)
		return PlayerPos{}
	}
	fwdDelta := byID(deep, 3).X - byID(shallow, 3).X
	defDelta := byID(deep, 2).X - byID(shallow, 2).X
	if !(fwdDelta > defDelta) {
		t.Fatalf("forward should react more than defender: fwdDelta=%.3f defDelta=%.3f", fwdDelta, defDelta)
	}
}

// TestSynthesizeFrameLaneDriftsAttackingSideOnly guards the SIP-0267 lateral lane bias: the
// attacking side drifts sideways with the lane; the defending side does not.
func TestSynthesizeFrameLaneDriftsAttackingSideOnly(t *testing.T) {
	home := []SlotPos{{PlayerID: 1, Zone: 1064}, {PlayerID: 3, Zone: 1004}}
	away := []SlotPos{{PlayerID: 11, Zone: 1064}, {PlayerID: 13, Zone: 1004}}

	left := SynthesizeFrame(1, "home", 0.5, "l", home, away, "")
	right := SynthesizeFrame(1, "home", 0.5, "r", home, away, "")

	byID := func(f MatchFrame, id int) PlayerPos {
		for _, p := range f.Players {
			if p.ID == id {
				return p
			}
		}
		t.Fatalf("player %d not found", id)
		return PlayerPos{}
	}
	// Attacking side (home) must actually differ between "l" and "r".
	if byID(left, 3).Y == byID(right, 3).Y {
		t.Fatalf("attacking side should drift with the lane, got the same y=%.3f", byID(left, 3).Y)
	}
	// Defending side (away) is not attacking: no lane drift.
	if byID(left, 13).Y != byID(right, 13).Y {
		t.Fatalf("defending side should not drift with the lane: l=%.3f r=%.3f", byID(left, 13).Y, byID(right, 13).Y)
	}
}

func TestSynthesizeFrameStripesAndMirror(t *testing.T) {
	home, away := sampleXI(1000), sampleXI(2000)
	for _, attackSide := range []string{"", "home", "away"} {
		for _, depth := range []float64{0, 0.25, 0.5, 0.75, 1} {
			f := SynthesizeFrame(10, attackSide, depth, "", home, away, "")
			for i, p := range f.Players {
				var slot SlotPos
				if i < len(home) {
					slot = home[i]
				} else {
					slot = away[i-len(home)]
				}
				line := lineForZone(slot.Zone)
				low, high := lineBounds(line, p.Side)
				if p.X < low-1e-9 || p.X > high+1e-9 {
					t.Fatalf("%s depth %.2f id=%d %s x=%.3f outside [%.2f,%.2f]",
						attackSide, depth, p.ID, lineName(line), p.X, low, high)
				}
			}
		}
	}
}

func TestSynthesizeFrameMidfieldsNeverCross(t *testing.T) {
	home := []SlotPos{{PlayerID: 1, Zone: 1039}, {PlayerID: 2, Zone: 1025}} // display rows 6 and 4
	away := []SlotPos{{PlayerID: 3, Zone: 1039}, {PlayerID: 4, Zone: 1025}}
	for _, attackSide := range []string{"home", "away"} {
		for _, depth := range []float64{0, 0.5, 1} {
			f := SynthesizeFrame(1, attackSide, depth, "", home, away, "")
			front := midfieldFront(depth)
			for _, p := range f.Players {
				if p.Side == "home" && p.X > front-lineGap+1e-9 {
					t.Fatalf("home midfield x=%.3f crossed front %.3f", p.X, front)
				}
				if p.Side == "away" && p.X < front+lineGap-1e-9 {
					t.Fatalf("away midfield x=%.3f crossed front %.3f", p.X, front)
				}
			}
		}
	}
}

func TestSynthesizeFrameAttackersStopAtActualDefendersOnBothSides(t *testing.T) {
	home := []SlotPos{
		{PlayerID: 1, Zone: 1004}, // forward at .74
		{PlayerID: 2, Zone: 1046}, // display row 7: defender at .27
		{PlayerID: 3, Zone: 1025}, // display row 4: midfielder
	}
	away := []SlotPos{
		{PlayerID: 21, Zone: 1004},
		{PlayerID: 22, Zone: 1046},
		{PlayerID: 23, Zone: 1025}, // closer to the opposing forward than the DF
	}
	for _, tc := range []struct {
		side  string
		depth float64
	}{
		{"home", 1}, {"away", 0}, {"home", 0.5}, {"away", 0.5},
	} {
		f := SynthesizeFrame(1, tc.side, tc.depth, "", home, away, "")
		homeDef, awayDef := f.Players[1].X, f.Players[4].X
		homeFwd, awayFwd := f.Players[0].X, f.Players[3].X
		if homeFwd > awayDef-lineGap+1e-9 || awayFwd < homeDef+lineGap-1e-9 {
			t.Fatalf("%s depth %.1f: forwards %.3f/%.3f passed defenders %.3f/%.3f",
				tc.side, tc.depth, homeFwd, awayFwd, homeDef, awayDef)
		}
		if homeFwd < 0.6 || awayFwd > 0.4 {
			t.Fatalf("%s: attacker forced out of own band: %.3f/%.3f", tc.side, homeFwd, awayFwd)
		}
		if tc.side == "home" && tc.depth == 1 && math.Abs(homeFwd-(awayDef-lineGap)) > 1e-9 {
			t.Fatalf("home forward should stop at away DF, got %.3f vs %.3f", homeFwd, awayDef)
		}
		if tc.side == "away" && tc.depth == 0 && math.Abs(awayFwd-(homeDef+lineGap)) > 1e-9 {
			t.Fatalf("away forward should stop at home DF, got %.3f vs %.3f", awayFwd, homeDef)
		}
	}
}

func TestClampAttackLineIgnoresMidfieldAndGoalkeeper(t *testing.T) {
	slots := []SlotPos{
		{PlayerID: 1, Zone: 1004}, // ATT
		{PlayerID: 2, Zone: 1025}, // MF
		{PlayerID: 3, Zone: 1064}, // GK
	}
	players := []PlayerPos{{X: 0.79}, {X: 0.45}, {X: 0.08, GK: true}}
	clampAttackLine(players, slots, 0.72, "home")
	if math.Abs(players[0].X-0.71) > 1e-9 || players[1].X != 0.45 || players[2].X != 0.08 {
		t.Fatalf("wrong clamp: %+v", players)
	}
}

func TestSynthesizeFrameNoDefendersUsesFixedAttackerBand(t *testing.T) {
	home := []SlotPos{{PlayerID: 1, Zone: 1004}}
	away := []SlotPos{{PlayerID: 2, Zone: 1064}, {PlayerID: 3, Zone: 1025}}
	f := SynthesizeFrame(1, "home", 1, "", home, away, "")
	if f.Players[0].X != 0.8 {
		t.Fatalf("no opposing DF: forward x=%.3f, want fixed band limit .8", f.Players[0].X)
	}
}

func TestSynthesizeFrameDeterministic(t *testing.T) {
	home := sampleXI(1000)
	away := sampleXI(2000)
	a := SynthesizeFrame(10, "away", 0.3, "", home, away, "")
	b := SynthesizeFrame(10, "away", 0.3, "", home, away, "")
	if len(a.Players) != len(b.Players) {
		t.Fatalf("length mismatch")
	}
	for i := range a.Players {
		if a.Players[i] != b.Players[i] {
			t.Fatalf("nondeterministic at %d", i)
		}
	}
}

func TestLineupForReloadsWithoutRedCardedPlayer(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	const fixtureID = 99001
	defer clearLineupCache(fixtureID)
	query := "SELECT fs.zone, fs.player_id FROM formation_slot fs.*NOT EXISTS.*red_card"
	mock.ExpectQuery(query).WithArgs(11, fixtureID, "home").
		WillReturnRows(sqlmock.NewRows([]string{"zone", "player_id"}).AddRow(1064, 1).AddRow(1046, 2))
	mock.ExpectQuery(query).WithArgs(22, fixtureID, "away").
		WillReturnRows(sqlmock.NewRows([]string{"zone", "player_id"}).AddRow(1064, 3))
	home, _ := e.lineupFor(fixtureID, 11, 22)
	if len(home) != 2 {
		t.Fatalf("initial lineup size=%d", len(home))
	}

	// The red-card path invalidates the cache; the SQL now excludes the expelled player.
	clearLineupCache(fixtureID)
	mock.ExpectQuery(query).WithArgs(11, fixtureID, "home").
		WillReturnRows(sqlmock.NewRows([]string{"zone", "player_id"}).AddRow(1064, 1))
	mock.ExpectQuery(query).WithArgs(22, fixtureID, "away").
		WillReturnRows(sqlmock.NewRows([]string{"zone", "player_id"}).AddRow(1064, 3))
	home, _ = e.lineupFor(fixtureID, 11, 22)
	if len(home) != 1 || home[0].PlayerID != 1 {
		t.Fatalf("expelled player remains in frame lineup: %+v", home)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
