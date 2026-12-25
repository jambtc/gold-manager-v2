package main

import (
	"context"
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"math/rand"
	"net/http"
	"os"
	"os/signal"
	"strconv"
	"syscall"
	"time"

	_ "github.com/go-sql-driver/mysql"
	"github.com/jmoiron/sqlx"
	"gold-manager-worker/engine"
	"gold-manager-worker/orchestrator"
	"gold-manager-worker/stream"
)

var db *sqlx.DB
var matchEngine *engine.MatchEngine
var sseHub *stream.Hub
var notificationHub *stream.Hub
var orchestratorRunner *orchestrator.Runner

func initDB() {
	host := os.Getenv("DB_HOST")
	name := os.Getenv("DB_NAME")
	user := os.Getenv("DB_USER")
	pass := os.Getenv("DB_PASSWORD")

	dsn := fmt.Sprintf(
		"%s:%s@tcp(%s:3306)/%s?parseTime=true&charset=utf8mb4&collation=utf8mb4_unicode_ci&timeout=10s&readTimeout=30s&writeTimeout=30s",
		user,
		pass,
		host,
		name,
	)

	var err error
	db, err = sqlx.Connect("mysql", dsn)
	if err != nil {
		log.Fatalf("Error connecting to database: %v", err)
	}

	db.SetMaxOpenConns(matchDBConnections(envIntBounded("GM_MATCH_TICK_WORKERS", 1, 1, 4)))
	db.SetMaxIdleConns(10)
	db.SetConnMaxLifetime(time.Minute * 5)

	log.Println("Successfully connected to MariaDB")

	authURL := os.Getenv("GM_STREAM_AUTH_URL")
	if authURL == "" {
		authURL = "http://nginx/stream/authorize"
	}
	authorize, err := stream.NewSessionAuthorizer(authURL)
	if err != nil {
		log.Fatal("Invalid stream authorization configuration")
	}
	sseHub = stream.NewHub(authorize)
	matchEngine = &engine.MatchEngine{DB: db, Hub: sseHub}
	// SIP-0306 section 4, "Riconnessione e coerenza": send a fresh subscriber the current spatial
	// snapshot immediately, instead of leaving the pitch stale until the next logical tick.
	sseHub.SetOnSubscribe(matchEngine.InitialSnapshot)
	orchestratorRunner = orchestrator.NewRunnerFromEnv(db)
	// SIP-0319 phase 3: Primavera fixtures are played by the Go engine, not by PHP.
	orchestratorRunner.LocalJobs = map[string]func() (map[string]any, error){
		"game.run_youth_fixtures": startYouthFixturesJob,
	}

	// SIP-0291: separate hub/auth endpoint, no state shared with sseHub.
	notificationAuthURL := os.Getenv("GM_NOTIFICATIONS_STREAM_AUTH_URL")
	if notificationAuthURL == "" {
		notificationAuthURL = "http://nginx/stream/authorize-notifications"
	}
	notificationAuthorize, err := stream.NewUserSessionAuthorizer(notificationAuthURL)
	if err != nil {
		log.Fatal("Invalid notification stream authorization configuration")
	}
	notificationHub = stream.NewNotificationHub(notificationAuthorize)
}

func main() {
	log.Println("Starting Gold Manager Live Engine Worker with SSE Support...")
	rand.Seed(time.Now().UnixNano())
	initDB()
	defer db.Close()
	defer matchEngine.DrainAccessoryTasks()
	// SIP-0319 phase 2: one-off instant youth fixture, for local checks only.
	if len(os.Args) > 1 && os.Args[1] == "youth-instant" {
		code := runYouthInstantCommand(os.Args[2:])
		matchEngine.DrainAccessoryTasks()
		db.Close()
		os.Exit(code)
	}
	// SIP-0319 phase 4: goal distribution on a throw-away "_sim" copy of the database.
	if len(os.Args) > 1 && os.Args[1] == "goal-measure" {
		code := runGoalMeasureCommand(os.Args[2:])
		db.Close()
		os.Exit(code)
	}
	if err := requireTimelineSchema(context.Background()); err != nil {
		log.Fatalf("Match timeline schema unavailable; stop worker, apply timeline and m261111_120000_add_pending_tick_effects migrations, then start updated worker: %v", err)
	}

	// Start SSE Server in a goroutine
	go func() {
		address := os.Getenv("GM_STREAM_LISTEN_ADDR")
		if address == "" {
			address = ":8080"
		}
		log.Printf("Starting SSE server on %s", address)
		http.Handle("/stream/", sseHub)
		http.HandleFunc("/notifications-stream/", notificationHub.ServeResolvedHTTP)
		if err := http.ListenAndServe(address, nil); err != nil {
			log.Fatalf("SSE server failed: %v", err)
		}
	}()

	// On startup: finalize only fixtures whose engine state was already committed
	// as FINISHED. Active extra time and shootout pauses must resume normally.
	finalizeZombieFixtures()

	// SIP-0077 slice-1 orchestrator loop (schedule + event consumer)
	go orchestratorRunner.Start()

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	// SIP-0291: one shared query per tick for every connected notification
	// channel, instead of one query per connection.
	go runNotificationPump(ctx, db, notificationHub, time.Second)

	if err := runMatchScheduler(ctx, processFixtureAdmissions, processPreMatchPreparation); err != nil && !errors.Is(err, context.Canceled) {
		log.Fatalf("Match scheduler stopped: %v", err)
	}
}

var admissionCursorDate int64
var admissionCursorID int

func processFixtureAdmissions() {
	scanStarted := time.Now()
	startedCount := 0
	defer func() {
		stats := db.Stats()
		log.Printf("[match_admission] scan_ms=%d admitted=%d db_in_use=%d db_wait_count=%d db_wait_ms=%d", time.Since(scanStarted).Milliseconds(), startedCount, stats.InUse, stats.WaitCount, stats.WaitDuration.Milliseconds())
	}()
	now := time.Now().Unix()
	catchupWindow := int64(envIntBounded("GM_MATCH_CATCHUP_WINDOW_SECONDS", 7*86400, 3600, 30*86400))

	var fixtures []struct {
		ID        int   `db:"id"`
		Status    int   `db:"status"`
		MatchDate int64 `db:"match_date"`
	}

	err := db.Select(&fixtures, `
		SELECT f.id, f.status, f.match_date
		FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		WHERE c.type != 'youth'
		  AND f.status = 0 AND f.match_date <= ? AND f.match_date >= ? - ?
		  AND (f.match_date > ? OR (f.match_date = ? AND f.id > ?))
		ORDER BY f.match_date, f.id LIMIT 256
	`, now, now, catchupWindow, admissionCursorDate, admissionCursorDate, admissionCursorID)
	if err != nil {
		log.Printf("Error fetching active fixtures: %v", err)
		return
	}
	if len(fixtures) == 0 {
		admissionCursorDate, admissionCursorID = 0, 0
		return
	}

	for _, f := range fixtures {
		admissionCursorDate, admissionCursorID = f.MatchDate, f.ID

		// SIP-0138: defensive guard — skip if either team is already live in another fixture
		if f.Status == 0 && isAnyTeamAlreadyLive(f.ID) {
			log.Printf("[SIP-0138] fixture %d skipped — a team is already live in another match", f.ID)
			continue
		}
		if err := ensureCPUFormationsForFixture(f.ID); err != nil {
			log.Printf("Error ensuring CPU formations for fixture %d: %v", f.ID, err)
			continue
		}

		if f.Status == 0 {
			tx, err := db.Begin()
			if err != nil {
				log.Printf("Error opening start transaction for match %d: %v", f.ID, err)
				continue
			}
			// Lock before cleanup: competing workers must not reset an already-started match.
			var currentStatus int
			if err := tx.QueryRow("SELECT status FROM fixture WHERE id = ? FOR UPDATE", f.ID).Scan(&currentStatus); err != nil {
				tx.Rollback()
				log.Printf("Error claiming scheduled match %d: %v", f.ID, err)
				continue
			}
			if currentStatus != 0 {
				tx.Rollback()
				continue
			}

			// SIP fix: if PHP already created a pre_match preview (FixtureViewHelper::
			// ensurePreMatchEvent, e.g. user opened fixture/live before this poll), reuse
			// its spectators count so "pre-partita" and "inizio partita" telecronaca match.
			existingSpectators := 0
			var existingDetail sql.NullString
			if scanErr := tx.QueryRow(
				"SELECT detail FROM match_event WHERE fixture_id = ? AND type = 'pre_match' ORDER BY id DESC LIMIT 1",
				f.ID,
			).Scan(&existingDetail); scanErr == nil && existingDetail.Valid {
				var detail map[string]interface{}
				if json.Unmarshal([]byte(existingDetail.String), &detail) == nil {
					if sp, ok := detail["spectators"].(float64); ok && sp > 0 {
						existingSpectators = int(sp)
					}
				}
			}

			if _, err := tx.Exec("DELETE FROM match_event WHERE fixture_id = ? AND type <> 'pre_match'", f.ID); err != nil {
				tx.Rollback()
				log.Printf("Error cleaning events for scheduled match %d: %v", f.ID, err)
				continue
			}
			if _, err := tx.Exec("DELETE FROM match_state WHERE fixture_id = ?", f.ID); err != nil {
				tx.Rollback()
				log.Printf("Error cleaning state for scheduled match %d: %v", f.ID, err)
				continue
			}

			var preMatch engine.PreMatchPayload
			preEventID := int64(0)
			var preEventCount int
			if err := tx.QueryRow("SELECT COUNT(*) FROM match_event WHERE fixture_id = ? AND type = 'pre_match'", f.ID).Scan(&preEventCount); err != nil {
				tx.Rollback()
				log.Printf("Error checking pre-match events for match %d: %v", f.ID, err)
				continue
			}
			if preEventCount == 0 {
				var buildErr error
				preMatch, buildErr = matchEngine.BuildPreMatchPayload(f.ID, existingSpectators)
				if buildErr != nil {
					tx.Rollback()
					log.Printf("Error building pre-match payload for match %d: %v", f.ID, buildErr)
					continue
				}
				detailBytes, _ := json.Marshal(map[string]interface{}{
					"description":     preMatch.Fallback,
					"weather":         preMatch.Weather,
					"field_condition": preMatch.FieldCondition,
					"spectators":      preMatch.Spectators,
					"stage":           "kickoff_wait",
				})
				res, insertErr := tx.Exec(
					"INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 0, 'pre_match', 'home', ?)",
					f.ID,
					string(detailBytes),
				)
				if insertErr != nil {
					tx.Rollback()
					log.Printf("Error writing pre-match event for match %d: %v", f.ID, insertErr)
					continue
				}
				preEventID, _ = res.LastInsertId()
			}

			// SIP-0315: a fixture reaching kickoff without weather keeps the neutral code
			// the pre-match narrated. Separate statement: an error here must not block the start.
			if _, err := tx.Exec("UPDATE fixture SET weather = ? WHERE id = ? AND weather IS NULL", engine.NeutralWeatherCode, f.ID); err != nil {
				log.Printf("[weather] fixture_id=%d neutral fallback not stored: %v", f.ID, err)
			}
			if _, err := tx.Exec(
				"UPDATE fixture SET status = 1, home_score = 0, away_score = 0 WHERE id = ? AND status = 0",
				f.ID,
			); err != nil {
				tx.Rollback()
				log.Printf("Error starting scheduled match %d: %v", f.ID, err)
				continue
			}
			if err := tx.Commit(); err != nil {
				log.Printf("Error committing scheduled match start %d: %v", f.ID, err)
				continue
			}
			startedCount++
			if f.MatchDate < now-3600 {
				log.Printf("[catchup] recovered fixture ID: %d (late by %s)", f.ID, time.Duration(now-f.MatchDate)*time.Second)
			}
			log.Printf("[match_scheduler] admitted fixture_id=%d admission_lag_seconds=%d", f.ID, time.Now().Unix()-f.MatchDate)
			if preEventID > 0 {
				matchEngine.BroadcastPreMatchEvent(f.ID, preEventID, preMatch, true)
				matchEngine.EnrichPreMatchAsync(f.ID, preEventID, preMatch)
			}
			continue
		}
	}
}

func envIntBounded(name string, fallback, minValue, maxValue int) int {
	value := fallback
	if raw := os.Getenv(name); raw != "" {
		if parsed, err := strconv.Atoi(raw); err == nil {
			value = parsed
		}
	}
	if value < minValue {
		return minValue
	}
	if value > maxValue {
		return maxValue
	}
	return value
}

func preMatchMilestone(remainingSeconds int64) (string, int, bool) {
	if remainingSeconds <= 0 {
		return "", 0, false
	}
	switch {
	case remainingSeconds > 0 && remainingSeconds <= 300:
		return "minus_5", 5, true
	case remainingSeconds <= 600:
		return "minus_10", 10, true
	case remainingSeconds <= 900:
		return "minus_15", 15, true
	default:
		return "", 0, false
	}
}

func emitPreMatchMilestone(fixtureID int, remainingSeconds int64) {
	stage, minutes, ok := preMatchMilestone(remainingSeconds)
	if !ok {
		return
	}

	var exists int
	pattern := "%\"stage\":\"" + stage + "\"%"
	if err := db.Get(&exists, "SELECT COUNT(*) FROM match_event WHERE fixture_id = ? AND type = 'pre_match' AND detail LIKE ?", fixtureID, pattern); err != nil || exists > 0 {
		return
	}
	if remainingSeconds >= 5 {
		if isAnyTeamAlreadyLive(fixtureID) {
			return
		}
		if err := ensureCPUFormationsForFixture(fixtureID); err != nil {
			log.Printf("[match_prewarm] fixture_id=%d preparation failed: %v", fixtureID, err)
			return
		}
	}

	existingSpectators := 0
	existingWeather := ""
	existingField := ""
	var existingDetail sql.NullString
	if err := db.Get(&existingDetail, "SELECT detail FROM match_event WHERE fixture_id = ? AND type = 'pre_match' ORDER BY id ASC LIMIT 1", fixtureID); err == nil && existingDetail.Valid {
		var detail map[string]interface{}
		if json.Unmarshal([]byte(existingDetail.String), &detail) == nil {
			if value, ok := detail["spectators"].(float64); ok {
				existingSpectators = int(value)
			}
			existingWeather, _ = detail["weather"].(string)
			existingField, _ = detail["field_condition"].(string)
		}
	}

	payload, err := matchEngine.BuildPreMatchPayload(fixtureID, existingSpectators)
	if err != nil {
		log.Printf("Error building pre-match milestone for match %d: %v", fixtureID, err)
		return
	}
	if existingWeather != "" {
		payload.Weather = existingWeather
	}
	if existingField != "" {
		payload.FieldCondition = existingField
	}
	payload = matchEngine.PreMatchMilestonePayload(fixtureID, payload, minutes)

	detailBytes, _ := json.Marshal(map[string]interface{}{
		"description":      payload.Fallback,
		"weather":          payload.Weather,
		"field_condition":  payload.FieldCondition,
		"spectators":       payload.Spectators,
		"stage":            stage,
		"minutes_to_start": minutes,
	})
	res, err := db.Exec("INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 0, 'pre_match', 'home', ?)", fixtureID, string(detailBytes))
	if err != nil {
		log.Printf("Error writing pre-match milestone for match %d: %v", fixtureID, err)
		return
	}
	eventID, _ := res.LastInsertId()
	matchEngine.BroadcastPreMatchEvent(fixtureID, eventID, payload, minutes == 15)
	if minutes == 15 {
		matchEngine.EnrichPreMatchAsync(fixtureID, eventID, payload)
	}
	log.Printf("[MATCH %d] pre-match milestone -%d minutes", fixtureID, minutes)
}

// isAnyTeamAlreadyLive returns true if home or away team of fixtureID is already
// STATUS=1 (playing) in a different fixture. Used as a defensive guard (SIP-0138).
func isAnyTeamAlreadyLive(fixtureID int) bool {
	var count int
	err := db.Get(&count, `
		SELECT COUNT(*)
		FROM fixture f2
		JOIN fixture f1 ON f1.id = ?
		WHERE f2.status = 1
		  AND f2.id != ?
		  AND (f2.home_team_id = f1.home_team_id
		       OR f2.home_team_id = f1.away_team_id
		       OR f2.away_team_id = f1.home_team_id
		       OR f2.away_team_id = f1.away_team_id)
	`, fixtureID, fixtureID)
	if err != nil {
		log.Printf("[match_admission] fixture_id=%d team eligibility unavailable: %v", fixtureID, err)
		return true
	}
	return count > 0
}

// finalizeZombieFixtures repairs only fixtures that crashed after match_state
// reached FINISHED but before fixture.status was committed by EndMatch.
func finalizeZombieFixtures() {
	type zombie struct {
		FixtureID int `db:"fixture_id"`
		HomeScore int `db:"home_score"`
		AwayScore int `db:"away_score"`
	}
	var rows []zombie
	err := db.Select(&rows, `
		SELECT ms.fixture_id, ms.home_score, ms.away_score
		FROM match_state ms
		JOIN fixture f ON f.id = ms.fixture_id
		JOIN competition c ON c.id = f.competition_id
		WHERE UPPER(ms.phase) = 'FINISHED'
		  AND f.status = 1
		  AND c.type != 'youth'
		  AND f.match_date >= UNIX_TIMESTAMP() - 7200
	`)
	if err != nil || len(rows) == 0 {
		return
	}
	for _, z := range rows {
		if err2 := matchEngine.EndMatch(z.FixtureID); err2 != nil {
			log.Printf("finalizeZombie: fixture %d remains pending for retry: %v", z.FixtureID, err2)
		} else {
			log.Printf("finalizeZombie: fixture %d finalized via EndMatch %d-%d", z.FixtureID, z.HomeScore, z.AwayScore)
		}
	}
}

func ensureCPUFormationsForFixture(fixtureID int) error {
	type row struct {
		HomeTeamID int `db:"home_team_id"`
		AwayTeamID int `db:"away_team_id"`
		HomeIsCPU  int `db:"home_is_cpu"`
		AwayIsCPU  int `db:"away_is_cpu"`
	}

	var r row
	if err := db.Get(&r, `
		SELECT f.home_team_id, f.away_team_id,
		       COALESCE(th.is_cpu, 0) AS home_is_cpu,
		       COALESCE(ta.is_cpu, 0) AS away_is_cpu
		FROM fixture f
		LEFT JOIN team th ON th.id = f.home_team_id
		LEFT JOIN team ta ON ta.id = f.away_team_id
		WHERE f.id = ?
	`, fixtureID); err != nil {
		return err
	}

	if r.HomeIsCPU == 1 {
		if err := ensureCPUActiveFormation(fixtureID, r.HomeTeamID); err != nil {
			return fmt.Errorf("home team %d: %w", r.HomeTeamID, err)
		}
	}
	if r.AwayIsCPU == 1 {
		if err := ensureCPUActiveFormation(fixtureID, r.AwayTeamID); err != nil {
			return fmt.Errorf("away team %d: %w", r.AwayTeamID, err)
		}
	}

	return nil
}

func ensureCPUActiveFormation(fixtureID int, teamID int) error {
	var competitionType string
	_ = db.Get(&competitionType, `
		SELECT c.type
		FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		WHERE f.id = ?
	`, fixtureID)
	isYouth := competitionType == "youth"

	var formationID int
	formationQuery := "SELECT id FROM formation WHERE team_id = ?"
	if isYouth {
		formationQuery += " AND is_youth = 1 ORDER BY id ASC LIMIT 1"
	} else {
		formationQuery += " AND is_active = 1 AND COALESCE(is_youth, 0) = 0 ORDER BY id ASC LIMIT 1"
	}
	err := db.Get(&formationID, formationQuery, teamID)
	if err != nil {
		if err != sql.ErrNoRows {
			return err
		}

		isActive := 1
		isYouthFlag := 0
		if isYouth {
			isActive = 0
			isYouthFlag = 1
		}
		res, insErr := db.Exec(`
			INSERT INTO formation (team_id, name, is_active, is_youth, tactic, marking, offside_trap, trained_tactic, effort, created_at, updated_at)
			VALUES (?, 'Auto 4-4-2', ?, ?, 'balanced', 'zone', 1, NULL, 3, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
		`, teamID, isActive, isYouthFlag)
		if insErr != nil {
			return insErr
		}
		lastID, _ := res.LastInsertId()
		formationID = int(lastID)
	}

	// SIP-0105 fix: the safety net must count starters with the SAME rule the engine uses to
	// field them (engine.OnPitchSQL). A private copy of this rule had dropped the GK display
	// zone, so a valid CPU XI (keeper in zone 64) counted as 10 and the module was rebuilt.
	var starters int
	if err := db.Get(&starters, fmt.Sprintf(`
		SELECT COUNT(DISTINCT p.id) FROM formation_slot fs
		JOIN player p ON p.id = fs.player_id AND p.team_id = ?
		WHERE fs.formation_id = ?
		  AND %s
		  AND COALESCE(p.injury_weeks, 0) = 0 AND COALESCE(p.suspended_matches, 0) = 0
	`, engine.OnPitchSQL("fs.zone")), teamID, formationID); err != nil {
		return err
	}
	if starters >= 11 {
		return nil
	}

	type playerRow struct {
		ID       int    `db:"id"`
		Position string `db:"position"`
		Skill    int    `db:"general_skill"`
	}
	players := []playerRow{}
	if err := db.Select(&players, `
		SELECT id, position, general_skill
		FROM player
		WHERE team_id = ? AND COALESCE(injury_weeks, 0) = 0 AND COALESCE(suspended_matches, 0) = 0`+func() string {
		if isYouth {
			return " AND is_youth = 1"
		}
		return " AND COALESCE(is_youth, 0) = 0"
	}()+`
		ORDER BY general_skill DESC, id ASC
	`, teamID); err != nil {
		return err
	}

	if len(players) == 0 {
		_, _ = db.Exec("DELETE FROM formation_slot WHERE formation_id = ?", formationID)
		return nil
	}

	type slotTpl struct {
		Zone int
		Role string
	}
	template := []slotTpl{
		{Zone: 10, Role: "GK"},
		{Zone: 31, Role: "DF"}, {Zone: 22, Role: "DF"}, {Zone: 32, Role: "DF"}, {Zone: 33, Role: "DF"},
		{Zone: 61, Role: "MF"}, {Zone: 62, Role: "MF"}, {Zone: 72, Role: "MF"}, {Zone: 63, Role: "MF"},
		{Zone: 82, Role: "FW"}, {Zone: 92, Role: "FW"},
	}

	used := make(map[int]bool)
	assignments := make([]struct {
		Zone     int
		PlayerID int
	}, 0, 11)

	pickByRole := func(role string) (int, bool) {
		for _, p := range players {
			if used[p.ID] {
				continue
			}
			if p.Position == role {
				return p.ID, true
			}
		}
		return 0, false
	}
	pickAny := func() (int, bool) {
		for _, p := range players {
			if !used[p.ID] {
				return p.ID, true
			}
		}
		return 0, false
	}

	for _, slot := range template {
		playerID, ok := pickByRole(slot.Role)
		if !ok {
			playerID, ok = pickAny()
		}
		if !ok {
			break
		}
		used[playerID] = true
		assignments = append(assignments, struct {
			Zone     int
			PlayerID int
		}{Zone: slot.Zone, PlayerID: playerID})
	}

	tx, err := db.Begin()
	if err != nil {
		return err
	}

	if _, err := tx.Exec("DELETE FROM formation_slot WHERE formation_id = ?", formationID); err != nil {
		tx.Rollback()
		return err
	}
	for _, row := range assignments {
		if _, err := tx.Exec(
			"INSERT INTO formation_slot (formation_id, zone, player_id) VALUES (?, ?, ?)",
			formationID, row.Zone, row.PlayerID,
		); err != nil {
			tx.Rollback()
			return err
		}
	}
	if _, err := tx.Exec(
		"UPDATE formation SET name = 'Auto 4-4-2', tactic = 'balanced', marking = 'zone', offside_trap = 1, is_active = ?, is_youth = ?, updated_at = UNIX_TIMESTAMP() WHERE id = ?",
		func() int {
			if isYouth {
				return 0
			}
			return 1
		}(),
		func() int {
			if isYouth {
				return 1
			}
			return 0
		}(),
		formationID,
	); err != nil {
		tx.Rollback()
		return err
	}
	if err := tx.Commit(); err != nil {
		return err
	}

	log.Printf("CPU auto-formation rebuilt for team %d (formation %d, starters %d)", teamID, formationID, len(assignments))
	return nil
}
