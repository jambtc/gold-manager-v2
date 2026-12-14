package engine

import "testing"

func TestPostMatchVitals(t *testing.T) {
	cases := []struct {
		name          string
		form, cond    int
		teamFor       int
		teamAgainst   int
		redCards      int
		minutes       int
		wantForm      int
		wantCond      int
	}{
		{
			name: "win starter",
			form: 60, cond: 70, teamFor: 2, teamAgainst: 0,
			redCards: 0, minutes: 90,
			wantForm: 62, wantCond: 62,
		},
		{
			name: "draw sub",
			form: 60, cond: 70, teamFor: 1, teamAgainst: 1,
			redCards: 0, minutes: 30,
			wantForm: 60, wantCond: 66,
		},
		{
			name: "narrow loss starter",
			form: 60, cond: 70, teamFor: 0, teamAgainst: 1,
			redCards: 0, minutes: 90,
			wantForm: 57, wantCond: 62,
		},
		{
			name: "heavy loss starter (>2 goals)",
			form: 60, cond: 70, teamFor: 0, teamAgainst: 3,
			redCards: 0, minutes: 90,
			wantForm: 55, wantCond: 62,
		},
		{
			name: "red card on win",
			form: 60, cond: 70, teamFor: 3, teamAgainst: 0,
			redCards: 1, minutes: 90,
			wantForm: 58, wantCond: 62, // +2 win -4 red = -2
		},
		{
			name: "floor form at 10",
			form: 12, cond: 10, teamFor: 0, teamAgainst: 5,
			redCards: 1, minutes: 90,
			wantForm: 10, wantCond: 5, // -5 heavy -4 red = -9, floor 10; cond 10-8=2, floor 5
		},
		{
			name: "form already at ceiling stays bounded",
			form: 99, cond: 99, teamFor: 2, teamAgainst: 0,
			redCards: 0, minutes: 90,
			wantForm: 99, wantCond: 91,
		},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			gotForm, gotCond := postMatchVitals(tc.form, tc.cond, tc.teamFor, tc.teamAgainst, tc.redCards, tc.minutes)
			if gotForm != tc.wantForm {
				t.Errorf("form: got %d, want %d", gotForm, tc.wantForm)
			}
			if gotCond != tc.wantCond {
				t.Errorf("cond: got %d, want %d", gotCond, tc.wantCond)
			}
		})
	}
}
