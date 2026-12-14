package engine

// SIP-0105: Kickoff 50/50 and second half inversion tests.

import "testing"

func TestKickoffDistributionIs5050(t *testing.T) {
	// Over a range of fixture IDs, kickoff side should be exactly 50% home / 50% away
	// because kickoffSideForFixture uses fixtureID % 2.
	const n = 1000
	home, away := 0, 0
	for id := 1; id <= n; id++ {
		if kickoffSideForFixture(id) == "home" {
			home++
		} else {
			away++
		}
	}
	if home != away {
		t.Errorf("kickoff distribution: home=%d away=%d; want exactly 500/500", home, away)
	}
}

func TestKickoffSecondHalfIsInverted(t *testing.T) {
	// Second half kickoff must be the OPPOSITE side of the first half kickoff.
	// The engine uses oppositeSide() for the second half start.
	cases := []struct {
		fixtureID       int
		firstHalfSide   string
		expectedSecond  string
	}{
		{1, "home", "away"},
		{2, "away", "home"},
		{101, "home", "away"},
		{200, "away", "home"},
	}

	for _, tc := range cases {
		first := kickoffSideForFixture(tc.fixtureID)
		if first != tc.firstHalfSide {
			t.Errorf("fixture %d: first half side = %q; want %q", tc.fixtureID, first, tc.firstHalfSide)
		}
		second := oppositeSide(first)
		if second != tc.expectedSecond {
			t.Errorf("fixture %d: second half side = %q; want %q", tc.fixtureID, second, tc.expectedSecond)
		}
	}
}

func TestKickoffSideIsDeterministicForSameID(t *testing.T) {
	// Same fixture ID must always return the same side (no randomness).
	for id := 1; id <= 100; id++ {
		a := kickoffSideForFixture(id)
		b := kickoffSideForFixture(id)
		if a != b {
			t.Errorf("fixture %d: kickoff side is non-deterministic: got %q then %q", id, a, b)
		}
	}
}

func TestKickoffNeverReturnsEmpty(t *testing.T) {
	for id := 0; id <= 200; id++ {
		side := kickoffSideForFixture(id)
		if side != "home" && side != "away" {
			t.Errorf("fixture %d: kickoffSideForFixture returned %q; want home or away", id, side)
		}
	}
}
