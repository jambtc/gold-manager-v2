package main

import "testing"

func TestEnvIntBounded(t *testing.T) {
	t.Setenv("GM_TEST_BOUNDED", "")
	if got := envIntBounded("GM_TEST_BOUNDED", 7, 1, 10); got != 7 {
		t.Fatalf("default = %d, want 7", got)
	}

	t.Setenv("GM_TEST_BOUNDED", "0")
	if got := envIntBounded("GM_TEST_BOUNDED", 7, 1, 10); got != 1 {
		t.Fatalf("lower clamp = %d, want 1", got)
	}

	t.Setenv("GM_TEST_BOUNDED", "99")
	if got := envIntBounded("GM_TEST_BOUNDED", 7, 1, 10); got != 10 {
		t.Fatalf("upper clamp = %d, want 10", got)
	}

	t.Setenv("GM_TEST_BOUNDED", "bad")
	if got := envIntBounded("GM_TEST_BOUNDED", 7, 1, 10); got != 7 {
		t.Fatalf("invalid fallback = %d, want 7", got)
	}
}

func TestPreMatchMilestoneBuckets(t *testing.T) {
	cases := []struct {
		seconds int64
		stage   string
		minutes int
		ok      bool
	}{
		{901, "", 0, false},
		{900, "minus_15", 15, true},
		{601, "minus_15", 15, true},
		{600, "minus_10", 10, true},
		{301, "minus_10", 10, true},
		{300, "minus_5", 5, true},
		{1, "minus_5", 5, true},
	}
	for _, tc := range cases {
		stage, minutes, ok := preMatchMilestone(tc.seconds)
		if stage != tc.stage || minutes != tc.minutes || ok != tc.ok {
			t.Errorf("preMatchMilestone(%d) = (%q,%d,%v), want (%q,%d,%v)", tc.seconds, stage, minutes, ok, tc.stage, tc.minutes, tc.ok)
		}
	}
}
