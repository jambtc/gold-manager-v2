package orchestrator

import (
	"bytes"
	"database/sql"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"net/url"
	"os"
	"strconv"
	"strings"
	"time"

	"github.com/jmoiron/sqlx"
)

type Runner struct {
	DB              *sqlx.DB
	Enabled         bool
	PollInterval    time.Duration
	BaseURL         string
	Token           string
	MaxAttempts     int
	RetryBackoffSec int
	HTTPClient      *http.Client
	// LocalJobs are schedule jobs the worker runs itself instead of calling a PHP
	// endpoint (SIP-0319: game.run_youth_fixtures). A local job wins over jobEndpoint.
	LocalJobs map[string]func() (map[string]any, error)
}

type scheduleRow struct {
	ID              int64  `db:"id"`
	JobName         string `db:"job_name"`
	IntervalSeconds int    `db:"interval_seconds"`
	PayloadJSON     string `db:"payload_json"`
	ScheduleType    string `db:"schedule_type"`
	RunHour         int    `db:"run_hour"`
	RunMinute       int    `db:"run_minute"`
	RunWeekday      int    `db:"run_weekday"`
	Timezone        string `db:"timezone"`
}

type eventRow struct {
	ID          int64  `db:"id"`
	EventType   string `db:"event_type"`
	AggregateID int64  `db:"aggregate_id"`
	PayloadJSON string `db:"payload_json"`
	Attempts    int    `db:"attempts"`
}

const slowEventType = "cpu.ai_strategy"

func NewRunnerFromEnv(db *sqlx.DB) *Runner {
	enabled := parseBool(os.Getenv("GM_ORCHESTRATOR_ENABLED"), false)
	pollMs := parseInt(os.Getenv("GM_ORCHESTRATOR_POLL_MS"), 1000)
	baseURL := strings.TrimRight(strings.TrimSpace(os.Getenv("GM_ORCHESTRATOR_INTERNAL_BASE_URL")), "/")
	if baseURL == "" {
		baseURL = "http://nginx"
	}

	return &Runner{
		DB:              db,
		Enabled:         enabled,
		PollInterval:    time.Duration(max(250, pollMs)) * time.Millisecond,
		BaseURL:         baseURL,
		Token:           strings.TrimSpace(os.Getenv("GM_ORCHESTRATOR_TOKEN")),
		MaxAttempts:     max(1, parseInt(os.Getenv("GM_ORCHESTRATOR_RETRY_MAX"), 8)),
		RetryBackoffSec: max(5, parseInt(os.Getenv("GM_ORCHESTRATOR_RETRY_BACKOFF_SEC"), 30)),
		HTTPClient: &http.Client{
			Timeout: time.Duration(max(30, parseInt(os.Getenv("GM_ORCHESTRATOR_HTTP_TIMEOUT_SEC"), 180))) * time.Second,
		},
	}
}

func (r *Runner) Start() {
	if !r.Enabled {
		log.Println("[orchestrator] disabled")
		return
	}
	if r.Token == "" {
		log.Println("[orchestrator] disabled: missing GM_ORCHESTRATOR_TOKEN")
		return
	}

	log.Printf("[orchestrator] enabled poll=%s base=%s", r.PollInterval, r.BaseURL)
	r.recoverInterruptedEvents()
	go r.startSlowEventLane()

	ticker := time.NewTicker(r.PollInterval)
	defer ticker.Stop()

	for range ticker.C {
		r.processEvents()
		r.processSchedules()
	}
}

func (r *Runner) startSlowEventLane() {
	ticker := time.NewTicker(r.PollInterval)
	defer ticker.Stop()

	for range ticker.C {
		r.processEventLane(true, 1)
	}
}

// recoverInterruptedEvents returns claims abandoned by a stopped worker to the queue.
// Event endpoints must remain idempotent because a worker can stop after domain work but
// before it records the event as done.
func (r *Runner) recoverInterruptedEvents() {
	now := time.Now().Unix()
	tx, err := r.DB.Beginx()
	if err != nil {
		log.Printf("[orchestrator] interrupted event recovery begin error: %v", err)
		return
	}

	runs, err := tx.Exec(`
		UPDATE orchestrator_run
		   SET status='failed',
		       finished_at=?,
		       error_text='worker restarted while event was processing'
		 WHERE source_type='event'
		   AND status='running'
	`, now)
	if err != nil {
		_ = tx.Rollback()
		log.Printf("[orchestrator] interrupted run recovery error: %v", err)
		return
	}

	events, err := tx.Exec(`
		UPDATE orchestrator_event
		   SET status=CASE WHEN attempts >= ? THEN 'failed' ELSE 'pending' END,
		       available_at=CASE WHEN attempts >= ? THEN available_at ELSE ? END,
		       processed_at=CASE WHEN attempts >= ? THEN ? ELSE NULL END,
		       last_error='recovered after worker restart'
		 WHERE status='processing'
	`, r.MaxAttempts, r.MaxAttempts, now, r.MaxAttempts, now)
	if err != nil {
		_ = tx.Rollback()
		log.Printf("[orchestrator] interrupted event recovery error: %v", err)
		return
	}
	if err := tx.Commit(); err != nil {
		log.Printf("[orchestrator] interrupted event recovery commit error: %v", err)
		return
	}

	runCount, _ := runs.RowsAffected()
	eventCount, _ := events.RowsAffected()
	if runCount > 0 || eventCount > 0 {
		log.Printf("[orchestrator] recovered interrupted work runs=%d events=%d", runCount, eventCount)
	}
}

func (r *Runner) processSchedules() {
	now := time.Now().Unix()
	rows := []scheduleRow{}
	err := r.DB.Select(&rows, `
		SELECT id, job_name, interval_seconds, COALESCE(payload_json, '') AS payload_json,
		       COALESCE(schedule_type, 'interval') AS schedule_type,
		       COALESCE(run_hour, 0) AS run_hour,
		       COALESCE(run_minute, 0) AS run_minute,
		       COALESCE(run_weekday, 0) AS run_weekday,
		       COALESCE(timezone, 'Europe/Rome') AS timezone
		FROM orchestrator_schedule
		WHERE enabled = 1
		  AND next_run_at <= ?
		ORDER BY next_run_at, id
		LIMIT 10
	`, now)
	if err != nil {
		log.Printf("[orchestrator] schedule select error: %v", err)
		return
	}

	for _, row := range rows {
		nextRun := computeNextRun(row, now)
		res, upErr := r.DB.Exec(`
			UPDATE orchestrator_schedule
			   SET next_run_at = ?, updated_at = ?
			 WHERE id = ?
			   AND enabled = 1
			   AND next_run_at <= ?
		`, nextRun, now, row.ID, now)
		if upErr != nil {
			log.Printf("[orchestrator] schedule claim error job=%s id=%d err=%v", row.JobName, row.ID, upErr)
			continue
		}
		affected, _ := res.RowsAffected()
		if affected != 1 {
			continue
		}

		runID := r.startRun("schedule", row.ID, row.JobName, fmt.Sprintf("schedule:%d:%d", row.ID, now), now)
		metrics, execErr := r.execScheduleJob(row)
		if execErr != nil {
			log.Printf("[orchestrator] schedule job error job=%s id=%d err=%v", row.JobName, row.ID, execErr)
			r.finishRun(runID, "failed", execErr.Error(), metrics, time.Now().Unix())
			_, _ = r.DB.Exec(
				"UPDATE orchestrator_schedule SET next_run_at=?, updated_at=? WHERE id=?",
				now+int64(r.RetryBackoffSec),
				time.Now().Unix(),
				row.ID,
			)
			continue
		}

		_, _ = r.DB.Exec("UPDATE orchestrator_schedule SET last_run_at=?, updated_at=? WHERE id=?", time.Now().Unix(), time.Now().Unix(), row.ID)
		r.finishRun(runID, "ok", "", metrics, time.Now().Unix())
	}
}

func (r *Runner) processEvents() {
	r.processEventLane(false, 20)
}

// processEventLane keeps slow LLM work isolated from gameplay and reconciliation events.
// It selects one row at a time so a newly-arrived high-priority event can run next instead
// of waiting behind a previously selected batch.
func (r *Runner) processEventLane(slow bool, limit int) {
	slowFlag := 0
	if slow {
		slowFlag = 1
	}

	for processed := 0; processed < limit; processed++ {
		now := time.Now().Unix()
		row := eventRow{}
		err := r.DB.Get(&row, `
			SELECT id, event_type, COALESCE(aggregate_id, 0) AS aggregate_id, COALESCE(payload_json, '') AS payload_json, attempts
			FROM orchestrator_event
			WHERE status = 'pending'
			  AND available_at <= ?
			  AND ((? = 1 AND event_type = '`+slowEventType+`')
			       OR (? = 0 AND event_type <> '`+slowEventType+`'))
			ORDER BY CASE event_type
			           WHEN 'friendly.start_now' THEN 0
			           WHEN 'match.rewards' THEN 1
			           WHEN 'cpu.formation_refresh' THEN 2
			           WHEN 'cpu.economy_tick' THEN 3
			           ELSE 10
			         END,
			         available_at,
			         id
			LIMIT 1
		`, now, slowFlag, slowFlag)
		if err == sql.ErrNoRows {
			return
		}
		if err != nil {
			log.Printf("[orchestrator] event select error slow=%t: %v", slow, err)
			return
		}

		res, upErr := r.DB.Exec(`
			UPDATE orchestrator_event
			   SET status = 'processing',
			       attempts = attempts + 1
			 WHERE id = ?
			   AND status = 'pending'
			   AND available_at <= ?
		`, row.ID, now)
		if upErr != nil {
			log.Printf("[orchestrator] event claim error id=%d err=%v", row.ID, upErr)
			continue
		}
		affected, _ := res.RowsAffected()
		if affected != 1 {
			continue
		}

		attempt := row.Attempts + 1
		runID := r.startRun("event", row.ID, row.EventType, fmt.Sprintf("event:%d:%d", row.ID, attempt), now)
		metrics, execErr := r.execEvent(row)
		if execErr != nil {
			log.Printf("[orchestrator] event error type=%s id=%d attempt=%d err=%v", row.EventType, row.ID, attempt, execErr)
			r.finishRun(runID, "failed", execErr.Error(), metrics, time.Now().Unix())

			if attempt >= r.MaxAttempts {
				_, _ = r.DB.Exec(`
					UPDATE orchestrator_event
					   SET status='failed',
					       processed_at=?,
					       last_error=?
					 WHERE id=?
				`, time.Now().Unix(), limitErr(execErr.Error()), row.ID)
				continue
			}

			_, _ = r.DB.Exec(`
				UPDATE orchestrator_event
				   SET status='pending',
				       available_at=?,
				       last_error=?
				 WHERE id=?
			`, time.Now().Unix()+int64(r.RetryBackoffSec), limitErr(execErr.Error()), row.ID)
			continue
		}

		_, _ = r.DB.Exec(`
			UPDATE orchestrator_event
			   SET status='done',
			       processed_at=?,
			       last_error=NULL
			 WHERE id=?
		`, time.Now().Unix(), row.ID)
		r.finishRun(runID, "ok", "", metrics, time.Now().Unix())
	}
}

// jobEndpoint maps job names to their internal PHP endpoint paths.
var jobEndpoint = map[string]string{
	// market
	"market.resolve_auctions": "/orchestrator/market-resolve",
	"economy.market_refresh":  "/orchestrator/market-refresh",
	"economy.flash_refresh":   "/orchestrator/flash-refresh",
	// fixtures (game.run_youth_fixtures is a LocalJobs entry since SIP-0319)
	"game.cup_progress":             "/orchestrator/cup-progress",
	"game.assign_weather":           "/orchestrator/assign-weather",
	"engagement.rebuild_reputation": "/orchestrator/rebuild-reputation",
	// notifications
	"notification.dispatch":  "/orchestrator/notification-dispatch",
	"notification.pre_match": "/orchestrator/pre-match-notifications",
	"economy.daily_digest":   "/orchestrator/daily-digest",
	// economy
	"economy.pay_wages":              "/orchestrator/pay-wages",
	"economy.settle_wages":           "/orchestrator/settle-wages",
	"economy.daily_training":         "/orchestrator/daily-training",
	"economy.weekly_recovery":        "/orchestrator/weekly-recovery",
	"economy.loan_returns":           "/orchestrator/loan-returns",
	"bank.process_installments":      "/orchestrator/bank-process-installments",
	"economy.auto_rollover":          "/orchestrator/auto-rollover",
	"economy.expansion_pool":         "/orchestrator/expansion-pool",
	"economy.expire_friendlies":      "/orchestrator/expire-friendlies",
	"economy.expire_transfers":       "/orchestrator/expire-transfers",
	"economy.apply_cpu_ai_decisions": "/orchestrator/apply-cpu-ai-decisions",
	// game
	"game.cpu_formations":      "/orchestrator/cpu-formations",
	"game.apply_match_rewards": "/orchestrator/apply-match-rewards",
	"scouting.process":         "/orchestrator/scouting",
	"scouting.recommend":       "/orchestrator/scouting-recommend",
	// academy
	"economy.academy_develop": "/orchestrator/academy-develop",
	// account retention (SIP-0299)
	"account.retention_scan":    "/orchestrator/retention-scan",
	"account.retention_delete":  "/orchestrator/retention-delete",
	"account.prune_access_logs": "/orchestrator/prune-access-logs",
	// transfer market retention (SIP-0311)
	"market.prune_expired_transfers": "/orchestrator/prune-expired-transfers",
}

func (r *Runner) execScheduleJob(row scheduleRow) (map[string]any, error) {
	if job, ok := r.LocalJobs[row.JobName]; ok {
		return job()
	}
	endpoint, ok := jobEndpoint[row.JobName]
	if !ok {
		return map[string]any{"job": row.JobName}, fmt.Errorf("unknown schedule job: %s", row.JobName)
	}
	out, err := r.callInternal(endpoint, nil)
	return map[string]any{"response": out}, err
}

func (r *Runner) execEvent(row eventRow) (map[string]any, error) {
	switch row.EventType {
	case "friendly.start_now":
		values := url.Values{}
		values.Set("id", strconv.FormatInt(row.AggregateID, 10))

		payload := map[string]any{}
		if row.PayloadJSON != "" {
			_ = json.Unmarshal([]byte(row.PayloadJSON), &payload)
			if challengeID, ok := payload["challenge_id"]; ok {
				switch v := challengeID.(type) {
				case float64:
					values.Set("id", strconv.FormatInt(int64(v), 10))
				case int64:
					values.Set("id", strconv.FormatInt(v, 10))
				case string:
					values.Set("id", v)
				}
			}
		}

		out, err := r.callInternal("/orchestrator/friendly-start-now", values)
		return map[string]any{"response": out}, err

	case "cpu.ai_strategy":
		values := url.Values{}
		values.Set("team_id", strconv.FormatInt(row.AggregateID, 10))
		out, err := r.callInternal("/orchestrator/cpu-ai-strategy", values)
		return map[string]any{"response": out}, err

	case "cpu.formation_refresh":
		values := url.Values{}
		values.Set("team_id", strconv.FormatInt(row.AggregateID, 10))
		out, err := r.callInternal("/orchestrator/cpu-formation-refresh", values)
		return map[string]any{"response": out}, err

	case "cpu.economy_tick":
		values := url.Values{}
		values.Set("team_id", strconv.FormatInt(row.AggregateID, 10))
		out, err := r.callInternal("/orchestrator/cpu-economy-tick", values)
		return map[string]any{"response": out}, err

	case "match.rewards":
		// SIP-0222: PHP applies the post-match weekly missions + achievements for this
		// official fixture. Idempotent on the PHP side via fixture.rewards_applied.
		values := url.Values{}
		values.Set("id", strconv.FormatInt(row.AggregateID, 10))
		out, err := r.callInternal("/orchestrator/apply-match-rewards", values)
		return map[string]any{"response": out}, err

	default:
		return map[string]any{"event": row.EventType}, fmt.Errorf("unknown event type: %s", row.EventType)
	}
}

func (r *Runner) callInternal(path string, form url.Values) (string, error) {
	endpoint := r.BaseURL + path
	if form == nil {
		form = url.Values{}
	}
	req, err := http.NewRequest(http.MethodPost, endpoint, bytes.NewBufferString(form.Encode()))
	if err != nil {
		return "", err
	}
	req.Header.Set("Content-Type", "application/x-www-form-urlencoded")
	req.Header.Set("X-Orchestrator-Token", r.Token)

	resp, err := r.HTTPClient.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 1024*16))
	raw := string(body)
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		return raw, fmt.Errorf("http %d: %s", resp.StatusCode, raw)
	}
	var envelope struct {
		OK    *bool  `json:"ok"`
		Error string `json:"error"`
	}
	if json.Unmarshal(body, &envelope) == nil && envelope.OK != nil && !*envelope.OK {
		if strings.TrimSpace(envelope.Error) == "" {
			envelope.Error = "application returned ok=false"
		}
		return raw, fmt.Errorf("application error: %s", envelope.Error)
	}
	return raw, nil
}

func (r *Runner) startRun(sourceType string, sourceID int64, jobName, idem string, now int64) int64 {
	res, err := r.DB.Exec(`
		INSERT INTO orchestrator_run
		(source_type, source_id, job_name, idempotency_key, status, started_at)
		VALUES (?, ?, ?, ?, 'running', ?)
	`, sourceType, sourceID, jobName, idem, now)
	if err != nil {
		log.Printf("[orchestrator] startRun insert error: %v", err)
		return 0
	}
	id, _ := res.LastInsertId()
	return id
}

func (r *Runner) finishRun(runID int64, status, errText string, metrics map[string]any, finishedAt int64) {
	if runID <= 0 {
		return
	}
	metricsJSON, _ := json.Marshal(metrics)
	_, err := r.DB.Exec(`
		UPDATE orchestrator_run
		   SET status=?, finished_at=?, error_text=?, metrics_json=?
		 WHERE id=?
	`, status, finishedAt, nullable(limitErr(errText)), nullable(string(metricsJSON)), runID)
	if err != nil {
		log.Printf("[orchestrator] finishRun update error: %v", err)
	}
}

func computeNextRun(row scheduleRow, now int64) int64 {
	switch row.ScheduleType {
	case "daily_at":
		return nextDailyAt(now, row.RunHour, row.RunMinute, row.Timezone)
	case "weekly_at":
		return nextWeeklyAt(now, row.RunWeekday, row.RunHour, row.RunMinute, row.Timezone)
	default:
		return now + int64(max(30, row.IntervalSeconds))
	}
}

func loadTZ(tz string) *time.Location {
	if tz != "" {
		if loc, err := time.LoadLocation(tz); err == nil {
			return loc
		}
		log.Printf("[orchestrator] invalid timezone %q, falling back to Europe/Rome", tz)
	}
	loc, _ := time.LoadLocation("Europe/Rome")
	return loc
}

func nextDailyAt(now int64, hour, minute int, tz string) int64 {
	loc := loadTZ(tz)
	t := time.Unix(now, 0).In(loc)
	target := time.Date(t.Year(), t.Month(), t.Day(), hour, minute, 0, 0, loc)
	if !target.After(t) {
		target = target.AddDate(0, 0, 1)
	}
	return target.Unix()
}

func nextWeeklyAt(now int64, isoWeekday, hour, minute int, tz string) int64 {
	loc := loadTZ(tz)
	t := time.Unix(now, 0).In(loc)
	// ISO: 1=Mon..7=Sun; Go time.Weekday: 0=Sun,1=Mon..6=Sat
	goWd := time.Weekday(isoWeekday % 7) // ISO 7 (Sun) → 0; ISO 1-6 → 1-6
	target := time.Date(t.Year(), t.Month(), t.Day(), hour, minute, 0, 0, loc)
	diff := (int(goWd) - int(t.Weekday()) + 7) % 7
	if diff == 0 && !target.After(t) {
		diff = 7
	}
	return target.AddDate(0, 0, diff).Unix()
}

func parseBool(raw string, def bool) bool {
	if strings.TrimSpace(raw) == "" {
		return def
	}
	switch strings.ToLower(strings.TrimSpace(raw)) {
	case "1", "true", "yes", "on":
		return true
	case "0", "false", "no", "off":
		return false
	default:
		return def
	}
}

func parseInt(raw string, def int) int {
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return def
	}
	n, err := strconv.Atoi(raw)
	if err != nil {
		return def
	}
	return n
}

func max(a, b int) int {
	if a > b {
		return a
	}
	return b
}

func nullable(v string) any {
	if strings.TrimSpace(v) == "" {
		return nil
	}
	return v
}

func limitErr(msg string) string {
	msg = strings.TrimSpace(msg)
	if len(msg) > 255 {
		return msg[:255]
	}
	return msg
}
