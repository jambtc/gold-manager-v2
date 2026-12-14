package engine

import (
	"math"
	"testing"
)

func assertFloatNear(t *testing.T, name string, got, want float64) {
	t.Helper()
	if math.Abs(got-want) > 0.000001 {
		t.Fatalf("%s = %.12f; want %.12f", name, got, want)
	}
}

func TestMatchTraitScalar(t *testing.T) {
	tests := []struct {
		name      string
		character string
		isLosing  bool
		isHome    bool
		want      float64
	}{
		{name: "grintoso-losing", character: "grintoso", isLosing: true, isHome: true, want: 1.10},
		{name: "grintoso-not-losing", character: "grintoso", isLosing: false, isHome: true, want: 1.00},
		{name: "ambizioso", character: "ambizioso", isLosing: false, isHome: true, want: 1.05},
		{name: "introverso-home", character: "introverso", isLosing: false, isHome: true, want: 1.00},
		{name: "introverso-away", character: "introverso", isLosing: false, isHome: false, want: 0.95},
		{name: "razionale-away", character: "razionale", isLosing: false, isHome: false, want: 1.05},
		{name: "irrequieto-home", character: "irrequieto", isLosing: false, isHome: true, want: 1.10},
		{name: "irrequieto-away", character: "irrequieto", isLosing: false, isHome: false, want: 0.95},
		{name: "egoista-home", character: "egoista", isLosing: false, isHome: true, want: 1.08},
		{name: "egoista-away", character: "egoista", isLosing: false, isHome: false, want: 0.97},
		{name: "fantasioso", character: "fantasioso", isLosing: false, isHome: true, want: 1.03},
		{name: "corretto", character: "corretto", isLosing: false, isHome: true, want: 1.03},
		{name: "carismatico", character: "carismatico", isLosing: false, isHome: true, want: 1.03},
		{name: "unknown", character: "sconosciuto", isLosing: false, isHome: true, want: 1.00},
		{name: "normalizes-input", character: "  GRINTOSO  ", isLosing: true, isHome: true, want: 1.10},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			got := MatchTraitScalar(tt.character, tt.isLosing, tt.isHome)
			assertFloatNear(t, "MatchTraitScalar", got, tt.want)
		})
	}
}

func TestEffortGoalMod(t *testing.T) {
	cases := []struct{ level int; want float64 }{
		{0, 0.88},
		{25, 0.95},
		{50, 1.00},
		{75, 1.04},
		{100, 1.08},
		{42, 1.00},
	}
	for _, c := range cases {
		assertFloatNear(t, "effortGoalMod", effortGoalMod(c.level), c.want)
	}
}

func TestEffortGoalModMonotone(t *testing.T) {
	prev := effortGoalMod(0)
	for _, level := range []int{25, 50, 75, 100} {
		cur := effortGoalMod(level)
		if cur <= prev {
			t.Errorf("effortGoalMod not monotone: level %d gives %.3f <= previous %.3f", level, cur, prev)
		}
		prev = cur
	}
}

func TestEffortInjuryMod(t *testing.T) {
	cases := []struct{ level int; want float64 }{
		{0, 0.70},
		{25, 0.90},
		{50, 1.00},
		{75, 1.20},
		{100, 1.45},
		{42, 1.00},
	}
	for _, c := range cases {
		assertFloatNear(t, "effortInjuryMod", effortInjuryMod(c.level), c.want)
	}
}

func TestEffortInjuryModMonotone(t *testing.T) {
	low := effortInjuryMod(0)
	mid := effortInjuryMod(50)
	high := effortInjuryMod(100)

	if low >= mid {
		t.Errorf("effortInjuryMod: level 0 (%.2f) should be < level 50 (%.2f)", low, mid)
	}
	if mid >= high {
		t.Errorf("effortInjuryMod: level 50 (%.2f) should be < level 100 (%.2f)", mid, high)
	}
	if low >= 1.0 {
		t.Errorf("effortInjuryMod(0) = %.2f; want < 1.0", low)
	}
	if high <= 1.0 {
		t.Errorf("effortInjuryMod(100) = %.2f; want > 1.0", high)
	}
}

func TestNormalizeTrait(t *testing.T) {
	cases := []struct{ input, want string }{
		{"Grintoso", "grintoso"},
		{"AMBIZIOSO", "ambizioso"},
		{" razionale ", "razionale"},
		{"", ""},
	}
	for _, c := range cases {
		if got := normalizeTrait(c.input); got != c.want {
			t.Errorf("normalizeTrait(%q) = %q; want %q", c.input, got, c.want)
		}
	}
}

func TestLegacyTraitHelpers(t *testing.T) {
	assertFloatNear(t, "ApplyGrintoso losing", ApplyGrintoso(-1, 100), 110)
	assertFloatNear(t, "ApplyGrintoso winning", ApplyGrintoso(1, 100), 100)
	assertFloatNear(t, "ApplyCarismatico captain", ApplyCarismatico(true, 100), 105)
	assertFloatNear(t, "ApplyCarismatico non-captain", ApplyCarismatico(false, 100), 100)
}
