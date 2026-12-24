package orchestrator

import (
	"net/http"
	"net/http/httptest"
	"net/url"
	"regexp"
	"testing"
	"time"

	"github.com/DATA-DOG/go-sqlmock"
	"github.com/jmoiron/sqlx"
)

func TestCallInternalRejectsApplicationFalse(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"ok":false,"error":"llm_empty"}`))
	}))
	defer server.Close()

	runner := &Runner{BaseURL: server.URL, HTTPClient: server.Client()}
	_, err := runner.callInternal("/cpu-ai", url.Values{})
	if err == nil {
		t.Fatal("HTTP 200 with ok=false must be an orchestrator failure")
	}
}

func TestCallInternalAcceptsApplicationTrue(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"ok":true,"skipped":true}`))
	}))
	defer server.Close()

	runner := &Runner{BaseURL: server.URL, HTTPClient: server.Client()}
	if _, err := runner.callInternal("/cpu-ai", url.Values{}); err != nil {
		t.Fatalf("ok=true response rejected: %v", err)
	}
}

// referenceTime returns a Unix timestamp for a given local time in Europe/Rome.
func romeTZ(t *testing.T) *time.Location {
	t.Helper()
	loc, err := time.LoadLocation("Europe/Rome")
	if err != nil {
		t.Fatal(err)
	}
	return loc
}

func ts(t *testing.T, layout, value string) int64 {
	t.Helper()
	loc := romeTZ(t)
	parsed, err := time.ParseInLocation(layout, value, loc)
	if err != nil {
		t.Fatalf("ts parse %q: %v", value, err)
	}
	return parsed.Unix()
}

// ── computeNextRun / interval ─────────────────────────────────────────────────

func TestComputeNextRun_Interval(t *testing.T) {
	now := int64(1_000_000)
	row := scheduleRow{ScheduleType: "interval", IntervalSeconds: 300}
	got := computeNextRun(row, now)
	if got != now+300 {
		t.Errorf("got %d, want %d", got, now+300)
	}
}

func TestComputeNextRun_Interval_MinFloor(t *testing.T) {
	now := int64(1_000_000)
	row := scheduleRow{ScheduleType: "interval", IntervalSeconds: 10}
	got := computeNextRun(row, now)
	if got != now+30 {
		t.Errorf("got %d, want %d", got, now+30)
	}
}

func TestComputeNextRun_UnknownType_FallsBackToInterval(t *testing.T) {
	now := int64(1_000_000)
	row := scheduleRow{ScheduleType: "", IntervalSeconds: 60}
	got := computeNextRun(row, now)
	if got != now+60 {
		t.Errorf("got %d, want %d", got, now+60)
	}
}

// SIP-0319: youth fixtures are a local Go job; the PHP endpoint must not be called.
func TestYouthFixturesScheduleRunsLocalJobNotPHP(t *testing.T) {
	if _, ok := jobEndpoint["game.run_youth_fixtures"]; ok {
		t.Fatal("game.run_youth_fixtures must not map to a PHP endpoint")
	}
	called := 0
	r := &Runner{LocalJobs: map[string]func() (map[string]any, error){
		"game.run_youth_fixtures": func() (map[string]any, error) {
			called++
			return map[string]any{"started": true}, nil
		},
	}}
	out, err := r.execScheduleJob(scheduleRow{JobName: "game.run_youth_fixtures"})
	if err != nil || called != 1 || out["started"] != true {
		t.Fatalf("execScheduleJob = %v, %v (calls %d); want local job once", out, err, called)
	}
}

func TestReputationScheduleHasInternalEndpoint(t *testing.T) {
	got, ok := jobEndpoint["engagement.rebuild_reputation"]
	if !ok {
		t.Fatal("engagement.rebuild_reputation missing from orchestrator job map")
	}
	if got != "/orchestrator/rebuild-reputation" {
		t.Fatalf("got %q want %q", got, "/orchestrator/rebuild-reputation")
	}
}

func TestMatchRewardScheduleHasInternalEndpoint(t *testing.T) {
	got, ok := jobEndpoint["game.apply_match_rewards"]
	if !ok {
		t.Fatal("game.apply_match_rewards missing from orchestrator job map")
	}
	if got != "/orchestrator/apply-match-rewards" {
		t.Fatalf("got %q want %q", got, "/orchestrator/apply-match-rewards")
	}
}

func TestAssignWeatherScheduleHasInternalEndpoint(t *testing.T) {
	got, ok := jobEndpoint["game.assign_weather"]
	if !ok {
		t.Fatal("game.assign_weather missing from orchestrator job map")
	}
	if got != "/orchestrator/assign-weather" {
		t.Fatalf("got %q want %q", got, "/orchestrator/assign-weather")
	}
}

func TestSettleWagesScheduleHasInternalEndpoint(t *testing.T) {
	got, ok := jobEndpoint["economy.settle_wages"]
	if !ok {
		t.Fatal("economy.settle_wages missing from orchestrator job map")
	}
	if got != "/orchestrator/settle-wages" {
		t.Fatalf("got %q want %q", got, "/orchestrator/settle-wages")
	}
}

func TestCupProgressScheduleHasInternalEndpoint(t *testing.T) {
	got, ok := jobEndpoint["game.cup_progress"]
	if !ok {
		t.Fatal("game.cup_progress missing from orchestrator job map")
	}
	if got != "/orchestrator/cup-progress" {
		t.Fatalf("got %q want %q", got, "/orchestrator/cup-progress")
	}
}

func TestCpuAiApplyScheduleHasInternalEndpoint(t *testing.T) {
	got, ok := jobEndpoint["economy.apply_cpu_ai_decisions"]
	if !ok {
		t.Fatal("economy.apply_cpu_ai_decisions missing from orchestrator job map")
	}
	if got != "/orchestrator/apply-cpu-ai-decisions" {
		t.Fatalf("got %q want %q", got, "/orchestrator/apply-cpu-ai-decisions")
	}
}

func TestRegularEventLaneExcludesSlowAIAndPrioritizesGameplay(t *testing.T) {
	db, mock, err := sqlmock.New()
	if err != nil {
		t.Fatal(err)
	}
	defer db.Close()

	runner := &Runner{DB: sqlx.NewDb(db, "sqlmock")}
	query := regexp.QuoteMeta("AND ((? = 1 AND event_type = 'cpu.ai_strategy')") +
		".*" + regexp.QuoteMeta("WHEN 'friendly.start_now' THEN 0") +
		".*" + regexp.QuoteMeta("WHEN 'match.rewards' THEN 1")
	mock.ExpectQuery(query).
		WithArgs(sqlmock.AnyArg(), 0, 0).
		WillReturnRows(sqlmock.NewRows([]string{"id", "event_type", "aggregate_id", "payload_json", "attempts"}))

	runner.processEvents()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestSlowEventLaneSelectsOnlyCpuAI(t *testing.T) {
	db, mock, err := sqlmock.New()
	if err != nil {
		t.Fatal(err)
	}
	defer db.Close()

	runner := &Runner{DB: sqlx.NewDb(db, "sqlmock")}
	mock.ExpectQuery(regexp.QuoteMeta("AND ((? = 1 AND event_type = 'cpu.ai_strategy')")+".*LIMIT 1").
		WithArgs(sqlmock.AnyArg(), 1, 1).
		WillReturnRows(sqlmock.NewRows([]string{"id", "event_type", "aggregate_id", "payload_json", "attempts"}))

	runner.processEventLane(true, 1)
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestRecoverInterruptedEventsClosesRunsAndRequeuesClaims(t *testing.T) {
	db, mock, err := sqlmock.New()
	if err != nil {
		t.Fatal(err)
	}
	defer db.Close()

	runner := &Runner{DB: sqlx.NewDb(db, "sqlmock"), MaxAttempts: 8}
	mock.ExpectBegin()
	mock.ExpectExec("UPDATE orchestrator_run").
		WithArgs(sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(0, 2))
	mock.ExpectExec("UPDATE orchestrator_event").
		WithArgs(8, 8, sqlmock.AnyArg(), 8, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(0, 2))
	mock.ExpectCommit()

	runner.recoverInterruptedEvents()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

// ── nextDailyAt ───────────────────────────────────────────────────────────────

func TestNextDailyAt_BeforeTarget(t *testing.T) {
	now := ts(t, "2006-01-02 15:04", "2026-07-02 08:00")
	want := ts(t, "2006-01-02 15:04", "2026-07-02 09:30")
	got := nextDailyAt(now, 9, 30, "Europe/Rome")
	if got != want {
		t.Errorf("got %d want %d (diff %ds)", got, want, got-want)
	}
}

func TestNextDailyAt_AfterTarget_SchedulesNextDay(t *testing.T) {
	now := ts(t, "2006-01-02 15:04", "2026-07-02 10:00")
	want := ts(t, "2006-01-02 15:04", "2026-07-03 09:30")
	got := nextDailyAt(now, 9, 30, "Europe/Rome")
	if got != want {
		t.Errorf("got %d want %d (diff %ds)", got, want, got-want)
	}
}

func TestNextDailyAt_LateNight_SchedulesNextDay(t *testing.T) {
	now := ts(t, "2006-01-02 15:04", "2026-07-02 23:35")
	want := ts(t, "2006-01-02 15:04", "2026-07-03 09:30")
	got := nextDailyAt(now, 9, 30, "Europe/Rome")
	if got != want {
		t.Errorf("got %d want %d (diff %ds)", got, want, got-want)
	}
}

func TestNextDailyAt_ExactTime_SchedulesNextDay(t *testing.T) {
	now := ts(t, "2006-01-02 15:04", "2026-07-02 09:30")
	want := ts(t, "2006-01-02 15:04", "2026-07-03 09:30")
	got := nextDailyAt(now, 9, 30, "Europe/Rome")
	if got != want {
		t.Errorf("got %d want %d (diff %ds)", got, want, got-want)
	}
}

// ── nextWeeklyAt ──────────────────────────────────────────────────────────────

func TestNextWeeklyAt_BeforeTargetSameDay(t *testing.T) {
	// Monday 03:00, target Monday 04:00 → same day
	now := ts(t, "2006-01-02 15:04", "2026-06-29 03:00") // 2026-06-29 is a Monday
	want := ts(t, "2006-01-02 15:04", "2026-06-29 04:00")
	got := nextWeeklyAt(now, 1, 4, 0, "Europe/Rome") // ISO 1 = Monday
	if got != want {
		t.Errorf("got %d want %d (diff %ds)", got, want, got-want)
	}
}

func TestNextWeeklyAt_AfterTargetSameDay_SchedulesNextWeek(t *testing.T) {
	// Monday 05:00, target Monday 04:00 → next Monday
	now := ts(t, "2006-01-02 15:04", "2026-06-29 05:00")
	want := ts(t, "2006-01-02 15:04", "2026-07-06 04:00")
	got := nextWeeklyAt(now, 1, 4, 0, "Europe/Rome")
	if got != want {
		t.Errorf("got %d want %d (diff %ds)", got, want, got-want)
	}
}

func TestNextWeeklyAt_DifferentDay(t *testing.T) {
	// Wednesday 10:00, target Monday 04:00 → next Monday
	now := ts(t, "2006-01-02 15:04", "2026-07-01 10:00") // Wednesday
	want := ts(t, "2006-01-02 15:04", "2026-07-06 04:00")
	got := nextWeeklyAt(now, 1, 4, 0, "Europe/Rome")
	if got != want {
		t.Errorf("got %d want %d (diff %ds)", got, want, got-want)
	}
}

func TestNextWeeklyAt_Sunday_ISO7(t *testing.T) {
	// Friday 10:00, target Sunday (ISO 7) 20:00 → this Sunday
	now := ts(t, "2006-01-02 15:04", "2026-07-03 10:00")  // Friday
	want := ts(t, "2006-01-02 15:04", "2026-07-05 20:00") // Sunday
	got := nextWeeklyAt(now, 7, 20, 0, "Europe/Rome")
	if got != want {
		t.Errorf("got %d want %d (diff %ds)", got, want, got-want)
	}
}

// ── loadTZ ────────────────────────────────────────────────────────────────────

func TestLoadTZ_ValidTimezone(t *testing.T) {
	loc := loadTZ("Europe/Rome")
	if loc.String() != "Europe/Rome" {
		t.Errorf("got %s want Europe/Rome", loc.String())
	}
}

func TestLoadTZ_InvalidTimezone_FallsBackToRome(t *testing.T) {
	loc := loadTZ("Not/ATimezone")
	if loc.String() != "Europe/Rome" {
		t.Errorf("got %s want Europe/Rome", loc.String())
	}
}

func TestLoadTZ_Empty_FallsBackToRome(t *testing.T) {
	loc := loadTZ("")
	if loc.String() != "Europe/Rome" {
		t.Errorf("got %s want Europe/Rome", loc.String())
	}
}

func TestRetentionSchedulesHaveInternalEndpoints(t *testing.T) {
	want := map[string]string{
		"account.retention_scan":    "/orchestrator/retention-scan",
		"account.retention_delete":  "/orchestrator/retention-delete",
		"account.prune_access_logs": "/orchestrator/prune-access-logs",
	}
	for job, endpoint := range want {
		got, ok := jobEndpoint[job]
		if !ok {
			t.Fatalf("%s missing from orchestrator job map", job)
		}
		if got != endpoint {
			t.Fatalf("%s: got %q want %q", job, got, endpoint)
		}
	}
}

func TestTransferRetentionScheduleHasInternalEndpoint(t *testing.T) {
	got, ok := jobEndpoint["market.prune_expired_transfers"]
	if !ok {
		t.Fatal("market.prune_expired_transfers missing from orchestrator job map")
	}
	if got != "/orchestrator/prune-expired-transfers" {
		t.Fatalf("got %q want %q", got, "/orchestrator/prune-expired-transfers")
	}
}
