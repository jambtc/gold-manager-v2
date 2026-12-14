package engine

import "testing"

func TestResolveSpectatorsUsesOverrideWhenPositive(t *testing.T) {
	const min, max = 1000, 2000

	for _, override := range []int{1, 999, 1500, 2000, 5000} {
		if got := resolveSpectators(min, max, override); got != override {
			t.Fatalf("resolveSpectators(%d, %d, %d) = %d, want %d (override)", min, max, override, got, override)
		}
	}
}

func TestResolveSpectatorsRandomizesWhenOverrideNotPositive(t *testing.T) {
	const min, max = 1000, 2000

	for _, override := range []int{0, -1, -100} {
		for i := 0; i < 50; i++ {
			got := resolveSpectators(min, max, override)
			if got < min || got > max {
				t.Fatalf("resolveSpectators(%d, %d, %d) = %d, want value in [%d, %d]", min, max, override, got, min, max)
			}
		}
	}
}

func TestKickoffSideForFixtureIsDeterministic(t *testing.T) {
	cases := []struct {
		fixtureID int
		want      string
	}{
		{fixtureID: 1, want: "home"},
		{fixtureID: 2, want: "away"},
		{fixtureID: 101, want: "home"},
		{fixtureID: 102, want: "away"},
	}

	for _, tc := range cases {
		if got := kickoffSideForFixture(tc.fixtureID); got != tc.want {
			t.Fatalf("kickoffSideForFixture(%d) = %q, want %q", tc.fixtureID, got, tc.want)
		}
	}
}

func TestPreMatchMilestoneTextAdvancesNarrative(t *testing.T) {
	payload := PreMatchPayload{
		HomeName:   "Diamante",
		AwayName:   "FC Laguna",
		Stadium:    "Stadio di Cirella",
		Spectators: 20769,
		Fallback:   "Report completo",
	}
	if got := preMatchMilestoneText(payload, 15, "it-IT"); got != payload.Fallback {
		t.Fatalf("-15 text = %q, want full fallback", got)
	}
	if got := preMatchMilestoneText(payload, 10, "it-IT"); got == payload.Fallback {
		t.Fatal("-10 milestone must advance crowd narrative")
	}
	if got := preMatchMilestoneText(payload, 5, "it-IT"); got == payload.Fallback {
		t.Fatal("-5 milestone must advance tunnel narrative")
	}
}
