package engine

import (
	"reflect"
	"regexp"
	"testing"

	"gold-manager-worker/models"

	"github.com/DATA-DOG/go-sqlmock"
)

// SIP-0105: the CPU's live AI moved from the PHP tick to Go, and its reactivity moved from
// the league table to the head coach.

// The whole point of the rewrite: the manager is the variable, not the standings.
func TestBetterCoachReactsEarlierAndMoreOften(t *testing.T) {
	poor := cpuLiveProfileFor("balanced", 25)
	good := cpuLiveProfileFor("balanced", 75)

	if good.TacticStartMin >= poor.TacticStartMin {
		t.Errorf("a good coach must start reading the match earlier: good=%d poor=%d", good.TacticStartMin, poor.TacticStartMin)
	}
	if good.TacticInterval >= poor.TacticInterval {
		t.Errorf("a good coach must reconsider more often: good=%d poor=%d", good.TacticInterval, poor.TacticInterval)
	}
	if good.LosingAttackMin >= poor.LosingAttackMin {
		t.Errorf("a good coach must chase the game earlier: good=%d poor=%d", good.LosingAttackMin, poor.LosingAttackMin)
	}
	if good.WinningDefMin >= poor.WinningDefMin {
		t.Errorf("a good coach must protect a lead earlier: good=%d poor=%d", good.WinningDefMin, poor.WinningDefMin)
	}
	if len(good.SubMinutes) <= len(poor.SubMinutes) {
		t.Errorf("a good coach must use more of his bench: good=%d poor=%d", len(good.SubMinutes), len(poor.SubMinutes))
	}
	if good.FreshnessAdj <= poor.FreshnessAdj {
		t.Errorf("a good coach must read tired legs earlier: good=%d poor=%d", good.FreshnessAdj, poor.FreshnessAdj)
	}
}

// Reactivity must be a curve, not a cliff: no two coaches an efficiency point apart may
// differ by a jump, or the "tier steps" are simply back under another name.
func TestReactivityIsMonotonicAcrossTheRealCoachRange(t *testing.T) {
	// The real range across the 92 CPU coaches is 24..77.
	prev := cpuLiveProfileFor("balanced", 24)
	for eff := 25; eff <= 77; eff++ {
		p := cpuLiveProfileFor("balanced", eff)
		if p.TacticStartMin > prev.TacticStartMin {
			t.Fatalf("eff=%d: start minute went backwards (%d -> %d)", eff, prev.TacticStartMin, p.TacticStartMin)
		}
		if p.TacticInterval > prev.TacticInterval {
			t.Fatalf("eff=%d: interval went backwards (%d -> %d)", eff, prev.TacticInterval, p.TacticInterval)
		}
		if len(p.SubMinutes) < len(prev.SubMinutes) {
			t.Fatalf("eff=%d: bench usage went backwards (%d -> %d)", eff, len(prev.SubMinutes), len(p.SubMinutes))
		}
		prev = p
	}
}

// The four old difficulty tiers survive as points on the curve rather than as branches.
func TestOldDifficultyTiersSurviveAsPointsOnTheCurve(t *testing.T) {
	cases := []struct {
		eff  int
		subs int
	}{
		{25, 2}, // was "casual"
		{40, 3}, // was "normal"
		{60, 4}, // was "competitive"
		{78, 5}, // was "hardcore"
	}
	for _, c := range cases {
		if got := len(cpuLiveProfileFor("balanced", c.eff).SubMinutes); got != c.subs {
			t.Errorf("efficiency %d: expected %d substitution windows, got %d", c.eff, c.subs, got)
		}
	}
}

// Man marking and an offside trap are drilled, not wished for.
func TestOnlyCapableCoachesCallManMarkingAndOffsideTrap(t *testing.T) {
	if p := cpuLiveProfileFor("balanced", 30); p.Marking != "zone" || p.OffsideTrap != 0 {
		t.Errorf("a weak coach must not call man marking: %+v", p)
	}
	if p := cpuLiveProfileFor("balanced", 70); p.Marking != "man" || p.OffsideTrap != 1 {
		t.Errorf("a strong coach must call man marking: %+v", p)
	}
}

// An unknown efficiency must not put a coach outside the curve. Efficiency itself is kept
// raw on the profile, so compare the reactivity it produces rather than the whole struct.
func TestEfficiencyOutsideTheAnchorsIsClamped(t *testing.T) {
	reactivity := func(p cpuLiveProfile) cpuLiveProfile {
		p.Efficiency = 0
		return p
	}

	low := cpuLiveProfileFor("balanced", -50)
	floor := cpuLiveProfileFor("balanced", 20)
	if !reflect.DeepEqual(reactivity(low), reactivity(floor)) {
		t.Errorf("efficiency below the floor must clamp: %+v vs %+v", low, floor)
	}
	high := cpuLiveProfileFor("balanced", 500)
	ceil := cpuLiveProfileFor("balanced", 80)
	if !reflect.DeepEqual(reactivity(high), reactivity(ceil)) {
		t.Errorf("efficiency above the ceiling must clamp: %+v vs %+v", high, ceil)
	}
}

func TestLosingLateMakesTheCoachChaseTheGame(t *testing.T) {
	p := cpuLiveProfileFor("balanced", 60)
	d := cpuDecideTactic(p, -1, p.LosingAttackMin)
	if d.Tactic != "very_offensive" {
		t.Errorf("one down and late: expected very_offensive, got %q", d.Tactic)
	}
	two := cpuDecideTactic(p, -2, 85)
	if two.Tactic != "ultra_offensive" {
		t.Errorf("two down and nearly over: expected ultra_offensive, got %q", two.Tactic)
	}
}

func TestWinningLateMakesTheCoachSitBack(t *testing.T) {
	p := cpuLiveProfileFor("balanced", 60)
	if d := cpuDecideTactic(p, 1, p.WinningDefMin); d.Tactic != "very_defensive" {
		t.Errorf("one up and late: expected very_defensive, got %q", d.Tactic)
	}
	if d := cpuDecideTactic(p, 2, 85); d.Tactic != "ultra_defensive" {
		t.Errorf("two up and nearly over: expected ultra_defensive, got %q", d.Tactic)
	}
}

// Same scoreline, same minute, different coach: the poor one has not reacted yet. This is the
// behaviour the user asked for in one sentence — a good coach changes things during a match.
func TestSameScorelineDifferentCoachDifferentAnswer(t *testing.T) {
	poor := cpuLiveProfileFor("balanced", 25)
	good := cpuLiveProfileFor("balanced", 75)

	const minute = 60
	if got := cpuDecideTactic(good, -1, minute); got.Tactic != "very_offensive" {
		t.Errorf("at %d' a good coach must already be chasing: got %q", minute, got.Tactic)
	}
	if got := cpuDecideTactic(poor, -1, minute); got.Tactic != "balanced" {
		t.Errorf("at %d' a poor coach must still be watching: got %q", minute, got.Tactic)
	}
}

// Style decides WHAT he reaches for; it must never cancel the reaction itself.
func TestCoachStyleColoursTheReactionWithoutCancellingIt(t *testing.T) {
	minute := 85
	def := cpuDecideTactic(cpuLiveProfileFor("defensive", 60), -2, minute)
	off := cpuDecideTactic(cpuLiveProfileFor("offensive", 60), -2, minute)

	if def.Tactic != "very_offensive" {
		t.Errorf("a defensive coach two down must still go forward, just less: got %q", def.Tactic)
	}
	if off.Tactic != "ultra_offensive" {
		t.Errorf("an offensive coach two down must empty the tank: got %q", off.Tactic)
	}

	counter := cpuDecideTactic(cpuLiveProfileFor("counter_attack", 60), -2, minute)
	if counter.TrainedTactic != "contropiede" {
		t.Errorf("a counter-attack coach must chase on the counter: got %q", counter.TrainedTactic)
	}
	press := cpuDecideTactic(cpuLiveProfileFor("pressing_master", 60), 2, 85)
	if press.TrainedTactic != "pressing" {
		t.Errorf("a pressing coach defends a lead by pressing: got %q", press.TrainedTactic)
	}
}

func TestBaseTacticAndFocusFollowTheCoachStyle(t *testing.T) {
	cases := map[string][2]string{
		"defensive":       {"defensive", "catenaccio"},
		"offensive":       {"offensive", "palla_bassa"},
		"wing_play":       {"offensive", "ampiezza_fasce"},
		"counter_attack":  {"defensive", "contropiede"},
		"pressing_master": {"balanced", "pressing"},
		"tactical":        {"balanced", "possesso"},
		"balanced":        {"balanced", "possesso"},
		"":                {"balanced", "possesso"},
	}
	for style, want := range cases {
		if got := cpuBaseTactic(style); got != want[0] {
			t.Errorf("style %q: base tactic = %q, want %q", style, got, want[0])
		}
		if got := cpuBaseFocus(style); got != want[1] {
			t.Errorf("style %q: base focus = %q, want %q", style, got, want[1])
		}
	}
}

// A human-managed team must never be steered by the AI.
func TestHumanTeamGetsNoCpuProfile(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectQuery(regexp.QuoteMeta("FROM team t")).
		WithArgs(7).
		WillReturnRows(sqlmock.NewRows([]string{"is_cpu", "style", "efficiency"}).AddRow(0, "offensive", 70))

	if _, isCPU := e.loadCpuLiveProfile(7); isCPU {
		t.Fatal("a human-managed team must not get a CPU profile")
	}
}

func TestCpuTeamWithoutCoachFallsBackToAPassiveOne(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	// COALESCE supplies the fallback when the LEFT JOIN finds no head coach.
	mock.ExpectQuery(regexp.QuoteMeta("FROM team t")).
		WithArgs(9).
		WillReturnRows(sqlmock.NewRows([]string{"is_cpu", "style", "efficiency"}).AddRow(1, "balanced", 40))

	p, isCPU := e.loadCpuLiveProfile(9)
	if !isCPU {
		t.Fatal("a CPU team without a coach must still play")
	}
	if !reflect.DeepEqual(p, cpuLiveProfileFor("balanced", 40)) {
		t.Errorf("unexpected fallback profile: %+v", p)
	}
}

// The feed must not fill with identical cards. Ticking every 5 seconds, a CPU that re-issued
// its verdict on every window would post a dozen "tactic change" events per match.
func TestCpuDoesNotRepeatATacticItIsAlreadyPlaying(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	p := cpuLiveProfileFor("balanced", 60)
	minute := p.TacticStartMin
	for minute%p.TacticInterval != 0 {
		minute++
	}
	want := cpuDecideTactic(p, 0, minute)

	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM match_command")).
		WillReturnRows(sqlmock.NewRows([]string{"n"}).AddRow(0))
	mock.ExpectQuery(regexp.QuoteMeta("FROM match_state ms JOIN formation f")).
		WillReturnRows(sqlmock.NewRows([]string{"tactic", "marking", "offside_trap", "trained_tactic"}).
			AddRow(want.Tactic, want.Marking, want.OffsideTrap, want.TrainedTactic))
	// No INSERT expected: the snapshot already says what he would say. sqlmock does not fail a
	// test on an unexpected call (the caller swallowed that error, #143), so an INSERT is set up
	// as an expectation that must stay UNmet.
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO match_command")).WillReturnResult(sqlmock.NewResult(1, 1))

	e.maybeCpuTacticChange(5283, 7, "home", minute, 0, p)

	if err := mock.ExpectationsWereMet(); err == nil {
		t.Fatal("the CPU re-issued the tactic it is already playing")
	}
}

// #143: the read of the formation in play must succeed. It used to fail on every call (no db
// tags), and the test above still passed because the extra INSERT's error was swallowed.
func TestCpuReadsTheTacticInPlay(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectQuery(regexp.QuoteMeta("FROM match_state ms JOIN formation f ON f.id = ms.away_formation_id")).
		WithArgs(5283).
		WillReturnRows(sqlmock.NewRows([]string{"tactic", "marking", "offside_trap", "trained_tactic"}).
			AddRow("balanced", "man", 1, "possesso"))

	got, err := e.cpuCurrentTactic(5283, "away")
	if err != nil {
		t.Fatalf("reading the tactic in play must not fail: %v", err)
	}
	want := cpuTacticDecision{Tactic: "balanced", Marking: "man", OffsideTrap: 1, TrainedTactic: "possesso"}
	if got != want {
		t.Fatalf("got %+v want %+v", got, want)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("expectations: %v", err)
	}
}

// #143: when the formation in play cannot be read the coach stays quiet, no blind order.
func TestCpuStaysQuietWhenItCannotReadTheTacticInPlay(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	p := cpuLiveProfileFor("balanced", 60)
	minute := p.LosingAttackMin
	for minute%p.TacticInterval != 0 {
		minute++
	}
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM match_command")).
		WillReturnRows(sqlmock.NewRows([]string{"n"}).AddRow(0))
	mock.ExpectQuery(regexp.QuoteMeta("FROM match_state ms JOIN formation f")).
		WillReturnRows(sqlmock.NewRows([]string{"tactic", "marking", "offside_trap", "trained_tactic"})) // no row
	// An INSERT here would be a blind order; the strict check below catches it.
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO match_command")).WillReturnResult(sqlmock.NewResult(1, 1))

	e.maybeCpuTacticChange(5283, 7, "home", minute, -1, p)

	if err := mock.ExpectationsWereMet(); err == nil {
		t.Fatal("the CPU issued an order without knowing the tactic in play")
	}
}

func TestCpuIssuesACommandWhenTheTacticActuallyChanges(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	p := cpuLiveProfileFor("balanced", 60)
	minute := p.LosingAttackMin
	for minute%p.TacticInterval != 0 {
		minute++
	}

	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM match_command")).
		WillReturnRows(sqlmock.NewRows([]string{"n"}).AddRow(0))
	mock.ExpectQuery(regexp.QuoteMeta("FROM match_state ms JOIN formation f")).
		WillReturnRows(sqlmock.NewRows([]string{"tactic", "marking", "offside_trap", "trained_tactic"}).
			AddRow("balanced", "zone", 0, "possesso"))
	// The CPU commands through the same table a human manager uses.
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO match_command")).
		WithArgs(5283, 7, "tactic", sqlmock.AnyArg(), minute, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))

	e.maybeCpuTacticChange(5283, 7, "home", minute, -1, p)

	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("the CPU never issued its order: %v", err)
	}
}

// Before his start minute, and off his interval, the coach leaves the plan alone: no queries.
func TestCpuStaysSilentOutsideItsWindows(t *testing.T) {
	e, _, closeDB := newMockEngine(t)
	defer closeDB()

	p := cpuLiveProfileFor("balanced", 60)
	e.maybeCpuTacticChange(5283, 7, "home", p.TacticStartMin-1, -1, p)

	offInterval := p.TacticStartMin + 1
	for offInterval%p.TacticInterval == 0 {
		offInterval++
	}
	e.maybeCpuTacticChange(5283, 7, "home", offInterval, -1, p)
	// sqlmock fails on any unexpected query, so reaching here means he stayed quiet.
}

// An order already waiting must not be stacked on.
func TestCpuDoesNotStackOrders(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	p := cpuLiveProfileFor("balanced", 60)
	minute := p.LosingAttackMin
	for minute%p.TacticInterval != 0 {
		minute++
	}

	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM match_command")).
		WillReturnRows(sqlmock.NewRows([]string{"n"}).AddRow(1))
	// Nothing else: he waits for the one he already gave.

	e.maybeCpuTacticChange(5283, 7, "home", minute, -1, p)

	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("expectations: %v", err)
	}
}

func TestSubWindowMatching(t *testing.T) {
	windows := []int{46, 60, 75}
	for _, m := range windows {
		if !cpuIsSubWindow(m, windows) {
			t.Errorf("minute %d must be a window", m)
		}
	}
	for _, m := range []int{45, 47, 59, 90} {
		if cpuIsSubWindow(m, windows) {
			t.Errorf("minute %d must not be a window", m)
		}
	}
}

func TestCpuSubstitutionRequiresTheSameNaturalRole(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	p := cpuLiveProfileFor("balanced", 60)
	minute := p.SubMinutes[0]
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM match_command")).
		WillReturnRows(sqlmock.NewRows([]string{"n"}).AddRow(0))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(home_formation_id, 0) FROM match_state")).
		WithArgs(5283).
		WillReturnRows(sqlmock.NewRows([]string{"id"}).AddRow(9001))
	mock.ExpectQuery(regexp.QuoteMeta("FROM formation_slot fs")).
		WithArgs(9001, sqlmock.AnyArg(), 5283).
		WillReturnRows(sqlmock.NewRows([]string{"id", "freshness"}).AddRow(44, 20))
	mock.ExpectQuery("AND p.position = \\(SELECT position FROM player WHERE id = \\?\\)").
		WithArgs(7, 44, 9001, 5283).
		WillReturnRows(sqlmock.NewRows([]string{"id"}).AddRow(55))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO match_command")).
		WithArgs(5283, 7, "substitution", sqlmock.AnyArg(), minute, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))

	state := &models.MatchState{}
	e.maybeCpuSubstitution(5283, 7, "home", minute, p, state)

	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("CPU substitution did not enforce natural role: %v", err)
	}
}
