package engine

import "testing"

func TestHalfTimePauseTicksDefaultAndClamp(t *testing.T) {
	t.Setenv("GM_HALF_TIME_TICKS", "")
	if got := halfTimePauseTicks(); got != 15 {
		t.Fatalf("default halfTimePauseTicks = %d; want 15", got)
	}

	t.Setenv("GM_HALF_TIME_TICKS", "20")
	if got := halfTimePauseTicks(); got != 20 {
		t.Fatalf("configured halfTimePauseTicks = %d; want 20", got)
	}

	t.Setenv("GM_HALF_TIME_TICKS", "0")
	if got := halfTimePauseTicks(); got != 1 {
		t.Fatalf("min clamp halfTimePauseTicks = %d; want 1", got)
	}

	t.Setenv("GM_HALF_TIME_TICKS", "500")
	if got := halfTimePauseTicks(); got != 120 {
		t.Fatalf("max clamp halfTimePauseTicks = %d; want 120", got)
	}

	t.Setenv("GM_HALF_TIME_TICKS", "abc")
	if got := halfTimePauseTicks(); got != 15 {
		t.Fatalf("invalid halfTimePauseTicks = %d; want 15", got)
	}
}

func TestGoalThresholdFromEnv(t *testing.T) {
	t.Setenv("GM_GOAL_THRESHOLD", "")
	if got := goalThresholdFromEnv(); got != 2.2 {
		t.Errorf("default threshold = %.2f; want 2.2", got)
	}

	t.Setenv("GM_GOAL_THRESHOLD", "4.0")
	if got := goalThresholdFromEnv(); got != 4.0 {
		t.Errorf("configured threshold = %.2f; want 4.0", got)
	}

	t.Setenv("GM_GOAL_THRESHOLD", "0")
	if got := goalThresholdFromEnv(); got != 2.2 {
		t.Errorf("zero threshold should fall back to 2.2, got %.2f", got)
	}

	t.Setenv("GM_GOAL_THRESHOLD", "-1")
	if got := goalThresholdFromEnv(); got != 2.2 {
		t.Errorf("negative threshold should fall back to 2.2, got %.2f", got)
	}

	t.Setenv("GM_GOAL_THRESHOLD", "abc")
	if got := goalThresholdFromEnv(); got != 2.2 {
		t.Errorf("invalid threshold should fall back to 2.2, got %.2f", got)
	}
}

func TestEnvBool(t *testing.T) {
	cases := []struct {
		val  string
		def  bool
		want bool
	}{
		{"1", false, true},
		{"true", false, true},
		{"yes", false, true},
		{"on", false, true},
		{"0", true, false},
		{"false", true, false},
		{"no", true, false},
		{"off", true, false},
		{"", true, true},
		{"", false, false},
		{"garbage", true, true},
	}
	for _, c := range cases {
		t.Setenv("GM_TEST_BOOL_KEY", c.val)
		got := envBool("GM_TEST_BOOL_KEY", c.def)
		if got != c.want {
			t.Errorf("envBool(val=%q, default=%v) = %v; want %v", c.val, c.def, got, c.want)
		}
	}
}

func TestClampFloat(t *testing.T) {
	if got := clampFloat(0.5, 0.8, 1.2); got != 0.8 {
		t.Errorf("clampFloat below min: got %.2f; want 0.80", got)
	}
	if got := clampFloat(1.5, 0.8, 1.2); got != 1.2 {
		t.Errorf("clampFloat above max: got %.2f; want 1.20", got)
	}
	if got := clampFloat(1.0, 0.8, 1.2); got != 1.0 {
		t.Errorf("clampFloat in range: got %.2f; want 1.00", got)
	}
}

func TestClampInt(t *testing.T) {
	if got := clampInt(5, 10, 20); got != 10 {
		t.Errorf("clampInt below min: got %d; want 10", got)
	}
	if got := clampInt(25, 10, 20); got != 20 {
		t.Errorf("clampInt above max: got %d; want 20", got)
	}
	if got := clampInt(15, 10, 20); got != 15 {
		t.Errorf("clampInt in range: got %d; want 15", got)
	}
}

func TestYellowCardBanLength(t *testing.T) {
	t.Setenv("GM_DISCIPLINE_LATE_BAN_CAP", "")

	// Threshold hits: 1-match ban.
	for _, n := range []int{5, 9, 13, 16, 18} {
		if got := yellowCardBanLength(n); got != 1 {
			t.Errorf("yellowCardBanLength(%d) = %d; want 1", n, got)
		}
	}

	// Non-threshold values below 19: no ban.
	for _, n := range []int{0, 1, 4, 6, 8, 10, 14, 17} {
		if got := yellowCardBanLength(n); got != 0 {
			t.Errorf("yellowCardBanLength(%d) = %d; want 0", n, got)
		}
	}

	// From the 19th onward: escalating ban, capped at default 5.
	if got := yellowCardBanLength(19); got != 1 {
		t.Errorf("yellowCardBanLength(19) = %d; want 1", got)
	}
	if got := yellowCardBanLength(22); got != 4 {
		t.Errorf("yellowCardBanLength(22) = %d; want 4", got)
	}
	if got := yellowCardBanLength(23); got != 5 {
		t.Errorf("yellowCardBanLength(23) = %d; want 5", got)
	}
	if got := yellowCardBanLength(30); got != 5 {
		t.Errorf("yellowCardBanLength(30) = %d; want 5 (capped)", got)
	}
}

func TestDisciplineLateBanCap(t *testing.T) {
	t.Setenv("GM_DISCIPLINE_LATE_BAN_CAP", "")
	if got := disciplineLateBanCap(); got != 5 {
		t.Errorf("default disciplineLateBanCap = %d; want 5", got)
	}

	t.Setenv("GM_DISCIPLINE_LATE_BAN_CAP", "0")
	if got := disciplineLateBanCap(); got != 5 {
		t.Errorf("zero disciplineLateBanCap = %d; want 5 (PHP falsy fallback)", got)
	}

	t.Setenv("GM_DISCIPLINE_LATE_BAN_CAP", "3")
	if got := disciplineLateBanCap(); got != 3 {
		t.Errorf("configured disciplineLateBanCap = %d; want 3", got)
	}

	t.Setenv("GM_DISCIPLINE_LATE_BAN_CAP", "abc")
	if got := disciplineLateBanCap(); got != 5 {
		t.Errorf("invalid disciplineLateBanCap = %d; want 5", got)
	}
}

func TestOppositeSide(t *testing.T) {
	if got := oppositeSide("home"); got != "away" {
		t.Errorf("oppositeSide(home) = %q; want away", got)
	}
	if got := oppositeSide("away"); got != "home" {
		t.Errorf("oppositeSide(away) = %q; want home", got)
	}
	// default branch returns "away"
	if got := oppositeSide("unknown"); got != "away" {
		t.Errorf("oppositeSide(unknown) = %q; want away", got)
	}
}
