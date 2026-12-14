package engine

import "testing"

func TestComputeMatchRating(t *testing.T) {
	cases := []struct {
		name                              string
		goals, assists, saves, cleanSheet int
		yellow, red, minutes              int
		isGK                              bool
		teamWon, teamLost                 bool
		want                              float64
	}{
		{
			name:    "baseline 90 min win no events",
			minutes: 90, teamWon: true,
			want: 6.5, // 6.0 + 0.2 + 0.3
		},
		{
			name:    "goal scorer win 90 min",
			goals: 2, minutes: 90, teamWon: true,
			want: 8.9, // 6.0 + 2.4 + 0.2 + 0.3
		},
		{
			name:    "goal and assist 90 min win",
			goals: 1, assists: 1, minutes: 90, teamWon: true,
			want: 8.4, // 6.0 + 1.2 + 0.7 + 0.2 + 0.3
		},
		{
			name:    "GK clean sheet win 90 min",
			saves: 3, cleanSheet: 1, minutes: 90, isGK: true, teamWon: true,
			want: 8.2, // 6.0 + 1.2 + 0.5 + 0.2 + 0.3
		},
		{
			name:    "red card loss sub (<45)",
			red: 1, minutes: 30, teamLost: true,
			want: 3.2, // 6.0 - 2.0 - 0.5 - 0.3
		},
		{
			name:    "floor at 1.0 (double red, short game, loss)",
			red: 2, yellow: 1, minutes: 10, teamLost: true,
			want: 1.0, // 6.0 - 4.0 - 0.5 - 1.0 - 0.3 = 0.2 → clamped
		},
		{
			name:    "sub <45 draw",
			minutes: 40,
			want: 5.5, // 6.0 - 0.5
		},
		{
			name:    "sub <20 loss",
			minutes: 15, teamLost: true,
			want: 4.7, // 6.0 - 1.0 - 0.3
		},
		{
			name:    "cap at 10.0 (hat-trick win)",
			goals: 5, minutes: 90, teamWon: true,
			want: 10.0, // 6.0 + 6.0 + 0.2 + 0.3 = 12.5 → capped
		},
		{
			name:    "saves not counted for outfield player",
			saves: 5, minutes: 90, isGK: false,
			want: 6.2, // 6.0 + 0.2 (saves ignored for non-GK)
		},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			got := computeMatchRating(tc.goals, tc.assists, tc.saves, tc.cleanSheet, tc.yellow, tc.red, tc.minutes, tc.isGK, tc.teamWon, tc.teamLost)
			if got != tc.want {
				t.Errorf("got %.1f, want %.1f", got, tc.want)
			}
		})
	}
}
