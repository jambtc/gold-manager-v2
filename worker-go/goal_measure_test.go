package main

import (
	"math"
	"testing"
)

func TestIsSimDatabaseAcceptsOnlyThrowAwayCopies(t *testing.T) {
	for name, want := range map[string]bool{
		"gold_manager_sim":  true,
		"x_sim":             true,
		"gold_manager":      false,
		"_sim":              false,
		"":                  false,
		"gold_manager_sim2": false,
		"sim_gold_manager":  false,
	} {
		if got := isSimDatabase(name); got != want {
			t.Errorf("isSimDatabase(%q) = %v, want %v", name, got, want)
		}
	}
}

func TestSummarizeGoals(t *testing.T) {
	s := summarizeGoals([]goalResult{{0, 0}, {2, 1}, {1, 1}, {0, 3}, {5, 4}}, 1, "2.0", 7)
	if s.Matches != 5 || s.Failed != 1 || s.Threshold != "2.0" || s.Seed != 7 {
		t.Fatalf("header = %+v", s)
	}
	if math.Abs(s.AverageGoals-17.0/5) > 1e-9 || math.Abs(s.AverageHome-8.0/5) > 1e-9 || math.Abs(s.AverageAway-9.0/5) > 1e-9 {
		t.Errorf("averages = %v %v %v", s.AverageGoals, s.AverageHome, s.AverageAway)
	}
	if s.NilNilPercent != 20 || s.SixPlusPercent != 20 {
		t.Errorf("0-0 %v, 6+ %v", s.NilNilPercent, s.SixPlusPercent)
	}
	if s.HomeWinPercent != 40 || s.DrawPercent != 40 || s.AwayWinPercent != 20 {
		t.Errorf("H/D/A = %v/%v/%v", s.HomeWinPercent, s.DrawPercent, s.AwayWinPercent)
	}
	// 9 goals land in the last bucket (8 or more)
	want := []int{1, 0, 1, 2, 0, 0, 0, 0, 1}
	for i, n := range want {
		if s.GoalsHistogram[i] != n {
			t.Fatalf("histogram = %v, want %v", s.GoalsHistogram, want)
		}
	}
}

func TestSummarizeGoalsEmpty(t *testing.T) {
	s := summarizeGoals(nil, 3, "2.1", 1)
	if s.Matches != 0 || s.Failed != 3 || s.AverageGoals != 0 || len(s.GoalsHistogram) != 9 {
		t.Errorf("empty summary = %+v", s)
	}
}
