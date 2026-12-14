package engine

import "testing"

func TestPhysicalFitnessModIdealBMI(t *testing.T) {
	// FW ideal BMI ~22.0 → pfi should be at or near max (1.04)
	got := physicalFitnessMod(180, 71, "FW") // BMI ≈ 21.9
	if got < 1.02 || got > 1.04 {
		t.Errorf("ideal FW BMI: pfi=%.3f; want ~1.04", got)
	}
}

func TestPhysicalFitnessModObese(t *testing.T) {
	// Very high BMI → pfi at floor (0.92)
	got := physicalFitnessMod(175, 130, "FW") // BMI ≈ 42.4
	if got != 0.92 {
		t.Errorf("obese player: pfi=%.3f; want 0.92 (floor)", got)
	}
}

func TestPhysicalFitnessModZeroHeight(t *testing.T) {
	// Zero height → returns 1.0 (neutral, no crash)
	got := physicalFitnessMod(0, 75, "MF")
	if got != 1.0 {
		t.Errorf("zero height: pfi=%.3f; want 1.0", got)
	}
}

func TestPhysicalFitnessModRange(t *testing.T) {
	positions := []string{"GK", "DF", "MF", "FW", "UNKNOWN"}
	heights := []int{160, 175, 185, 195}
	weights := []int{60, 75, 90, 110}

	for _, pos := range positions {
		for _, h := range heights {
			for _, w := range weights {
				got := physicalFitnessMod(h, w, pos)
				if got < 0.92 || got > 1.04 {
					t.Errorf("physicalFitnessMod(%d, %d, %q) = %.3f; outside [0.92, 1.04]", h, w, pos, got)
				}
			}
		}
	}
}

func TestNormalizeToCurrentZone(t *testing.T) {
	cases := []struct{ input, want int }{
		{10, 10},  // GK zone
		{64, 10},  // display GK → engine GK
		{22, 22},  // already current (row 2, lane 2)
		{93, 93},  // already current (row 9, lane 3)
		// Legacy zone 1: legacyRow=1, legacyCol=1 → newRow=10, newLane=1 → 101
		{1, 101},
		// Legacy zone 32: row=32/10=3, lane=32%10=2, in [2..10]×[1..3] → current zone, returned as-is
		{32, 32},
	}
	for _, c := range cases {
		got := normalizeToCurrentZone(c.input)
		if got != c.want {
			t.Errorf("normalizeToCurrentZone(%d) = %d; want %d", c.input, got, c.want)
		}
	}
}

func TestToDisplayZoneGK(t *testing.T) {
	cases := []int{10, 64}
	for _, z := range cases {
		if got := toDisplayZone(z); got != 64 {
			t.Errorf("toDisplayZone(%d) = %d; want 64 (GK display)", z, got)
		}
	}
}

func TestToDisplayZoneOutputRange(t *testing.T) {
	// toDisplayZone must return a value in [1, 64] for any valid input.
	// GK zones always return 64.
	inputs := []int{10, 64, 21, 22, 23, 32, 53, 62, 93, 102, 1, 32, 63}
	for _, z := range inputs {
		got := toDisplayZone(z)
		if got < 1 || got > 64 {
			t.Errorf("toDisplayZone(%d) = %d; outside [1, 64]", z, got)
		}
	}
	// GK zones → 64
	for _, z := range []int{10, 64} {
		if got := toDisplayZone(z); got != 64 {
			t.Errorf("toDisplayZone(%d) = %d; want 64", z, got)
		}
	}
}

func TestZoneToQuadrant(t *testing.T) {
	// Returns "band_side" format, e.g. "gk", "def_l", "att_c"
	if got := zoneToQuadrant(10); got != "gk" {
		t.Errorf("GK zone quadrant = %q; want gk", got)
	}
	// Row 2 lane 1 = defense left
	if got := zoneToQuadrant(21); got != "def_l" {
		t.Errorf("row 2 lane 1 quadrant = %q; want def_l", got)
	}
	// Row 10 lane 2 = attack center
	if got := zoneToQuadrant(102); got != "att_c" {
		t.Errorf("row 10 lane 2 quadrant = %q; want att_c", got)
	}
	// Row 5 lane 3 = midfield right
	if got := zoneToQuadrant(53); got != "mid_r" {
		t.Errorf("row 5 lane 3 quadrant = %q; want mid_r", got)
	}
}
