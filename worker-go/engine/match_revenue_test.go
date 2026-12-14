package engine

import "testing"

func TestCalculateGoMatchRevenueBaseFormulaTruncatesLikePHP(t *testing.T) {
	got := calculateGoMatchRevenue(1000, 20, 0.555, 0)
	want := 11100 // int(1000 * 20 * 0.555), same as PHP cast
	if got != want {
		t.Fatalf("calculateGoMatchRevenue = %d; want %d", got, want)
	}
}

func TestCalculateGoMatchRevenueClampsAttendance(t *testing.T) {
	if got := calculateGoMatchRevenue(1000, 20, -1, 0); got != 0 {
		t.Fatalf("negative attendance revenue = %d; want 0", got)
	}
	if got := calculateGoMatchRevenue(1000, 20, 2, 0); got != 20000 {
		t.Fatalf("over-100 attendance revenue = %d; want full capacity 20000", got)
	}
}

func TestCalculateGoMatchRevenueAppliesFailurePenalty(t *testing.T) {
	t.Setenv("GM_STADIUM_FAILURE_REVENUE_PENALTY", "0.25")

	got := calculateGoMatchRevenue(1000, 20, 1.0, 1)
	want := 15000
	if got != want {
		t.Fatalf("failure penalty revenue = %d; want %d", got, want)
	}
}
