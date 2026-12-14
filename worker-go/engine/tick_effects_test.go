package engine

import (
	"database/sql"
	"encoding/json"
	"errors"
	"strings"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
	"gold-manager-worker/models"
)

func cardPlanFixture() (models.MatchState, *tickEffectsPlan) {
	state := models.MatchState{ID: 7, FixtureID: 42, Phase: "FIRST_HALF", ClockVersion: 1,
		ClockPeriodEnd: 45, CurrentMinute: 32, TickSequence: 9}
	plan := newTickEffectsPlan(state, []plannedEffect{{Side: "home", Kind: "yellow_card", PlayerID: 77,
		Detail: `{"description":"Card","player_name":"Player"}`}})
	// Keep the original recovery suite exercising persisted version-1 plans.
	plan.Version, plan.Cards, plan.Effects = 1, plan.Effects, nil
	return state, plan
}

func injuryPlanEffect(side string, playerID int) plannedEffect {
	return plannedEffect{Side: side, Kind: "injury", PlayerID: playerID, Weeks: 2, InjuryType: "medio",
		Detail: `{"description":"Injury","player_name":"Player","injury_type":"medio","injury_weeks":2}`}
}

func TestTickEffectsInjuryValidation(t *testing.T) {
	for _, invalid := range []string{"", "legacy-injury", "mixed-versions", "weeks-low", "weeks-high", "injury-type", "detail", "duplicate", "red-injured", "card-after-injury", "card-severity", "version"} {
		t.Run(invalid, func(t *testing.T) {
			state, old := cardPlanFixture()
			plan := newTickEffectsPlan(state, append(old.Cards, injuryPlanEffect("home", 77)))
			plan.Version = 2
			state.TickSequence++
			switch invalid {
			case "legacy-injury":
				plan.Version = 1
				plan.Cards = plan.Effects
				plan.Effects = nil
			case "mixed-versions":
				plan.Cards = old.Cards
			case "weeks-low":
				plan.Effects[1].Weeks = 0
			case "weeks-high":
				plan.Effects[1].Weeks = 5
			case "injury-type":
				plan.Effects[1].InjuryType = ""
			case "detail":
				plan.Effects[1].Detail = plan.Effects[0].Detail
			case "duplicate":
				plan.Effects = append(plan.Effects, plan.Effects[1])
			case "red-injured":
				plan.Effects[0].Kind = "red_card"
			case "card-after-injury":
				plan.Effects[0], plan.Effects[1] = plan.Effects[1], plan.Effects[0]
			case "card-severity":
				plan.Effects[0].Weeks = 2
			case "version":
				plan.Version = 4
			}
			encoded, err := json.Marshal(plan)
			if err != nil {
				t.Fatal(err)
			}
			_, err = decodeTickEffects(string(encoded), state)
			if (err != nil) != (invalid != "") {
				t.Fatalf("case %s: %v", invalid, err)
			}
		})
	}
	state, _ := cardPlanFixture()
	plan := newTickEffectsPlan(state, []plannedEffect{injuryPlanEffect("away", 88)})
	if plan == nil || plan.Version != 3 || len(plan.Cards) != 0 || len(plan.Effects) != 1 {
		t.Fatalf("injury-only plan missing: %+v", plan)
	}
	if err := plan.validate(state, state.TickSequence+1); err != nil {
		t.Fatal(err)
	}
	if newTickEffectsPlan(state, nil) != nil {
		t.Fatal("empty effects must not create a plan")
	}
}

func TestTickEffectsStrictValidation(t *testing.T) {
	for _, invalid := range []string{"", "version", "fixture", "sequence", "clock", "phase", "cursor", "side", "kind", "player", "detail", "duplicate", "empty", "unknown", "trailing", "oversize"} {
		t.Run(invalid, func(t *testing.T) {
			state, plan := cardPlanFixture()
			state.TickSequence++
			switch invalid {
			case "version":
				plan.Version++
			case "fixture":
				plan.FixtureID++
			case "sequence":
				plan.Sequence++
			case "clock":
				plan.Added++
			case "phase":
				plan.Phase = "HALF_TIME"
			case "cursor":
				plan.Cursor = len(plan.Cards)
			case "side":
				plan.Cards[0].Side = "foreign"
			case "kind":
				plan.Cards[0].Kind = "goal"
			case "player":
				plan.Cards[0].PlayerID = 0
			case "detail":
				plan.Cards[0].Detail = "null"
			case "duplicate":
				plan.Cards = append(plan.Cards, plan.Cards[0])
			case "empty":
				plan.Cards = nil
			}
			encoded, err := json.Marshal(plan)
			if err != nil {
				t.Fatal(err)
			}
			raw := string(encoded)
			switch invalid {
			case "unknown":
				raw = `{"unexpected":true,` + raw[1:]
			case "trailing":
				raw += `{}`
			case "oversize":
				raw = strings.Repeat(" ", 65536) + raw
			}
			_, err = decodeTickEffects(raw, state)
			if (err != nil) != (invalid != "") {
				t.Fatalf("validation case %q: %v", invalid, err)
			}
		})
	}
}

func TestInjuryPlanningExcludesPendingRedAndPropagatesVitalsError(t *testing.T) {
	for _, noCandidate := range []bool{false, true} {
		t.Run(map[bool]string{false: "vitals-error", true: "only-reds"}[noCandidate], func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			rows := sqlmock.NewRows([]string{"id", "name"}).AddRow(77, "Sent off")
			if !noCandidate {
				rows.AddRow(99, "Eligible")
			}
			mock.ExpectQuery("SELECT p.id, p.name").WithArgs(42, "home").WillReturnRows(rows)
			want := errors.New("vitals read failed")
			if noCandidate {
				mock.ExpectQuery("SELECT p.id, p.name").WithArgs(42, "away").WillReturnRows(sqlmock.NewRows([]string{"id", "name"}).AddRow(88, "Away red"))
			} else {
				mock.ExpectQuery("SELECT freshness, `condition`, form").WithArgs(99).WillReturnError(want)
			}
			cards := []plannedEffect{{Side: "home", Kind: "red_card", PlayerID: 77}, {Side: "away", Kind: "red_card", PlayerID: 88}}
			injuries, err := e.planGoInjuries(42, 32, teamTraitProfile{}, teamTraitProfile{}, 50, 50, cards)
			if (noCandidate && err != nil) || (!noCandidate && !errors.Is(err, want)) || len(injuries) != 0 {
				t.Fatalf("unexpected planning: %+v %v", injuries, err)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestInjuryPlanResumeAtomicity(t *testing.T) {
	for _, failure := range []string{"cursor", "commit", "ownership", "already-injured"} {
		t.Run(failure, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			state, _ := cardPlanFixture()
			plan := newTickEffectsPlan(state, []plannedEffect{injuryPlanEffect("home", 77)})
			encoded, _ := json.Marshal(plan)
			raw := string(encoded)
			state.TickSequence++
			state.PendingTickEffects = &raw
			client := atomicConsumerClient(t, e)
			mock.ExpectBegin()
			mock.ExpectQuery("SELECT pending_tick_effects, tick_sequence").WithArgs(42).WillReturnRows(
				sqlmock.NewRows([]string{"pending_tick_effects", "tick_sequence", "current_minute", "added_minute", "clock_period_end", "clock_version", "phase"}).AddRow(raw, 10, 32, 0, 45, 1, "FIRST_HALF"))
			mock.ExpectQuery("SELECT home_team_id FROM fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(10))
			player := mock.ExpectQuery("SELECT COALESCE.*injury_weeks.*FROM player").WithArgs(77, 10)
			switch failure {
			case "ownership":
				// The player was transferred off this team after the effect was planned.
				player.WillReturnError(sql.ErrNoRows)
			case "already-injured":
				player.WillReturnRows(sqlmock.NewRows([]string{"injury_weeks"}).AddRow(3))
			default:
				player.WillReturnRows(sqlmock.NewRows([]string{"injury_weeks"}).AddRow(0))
				mock.ExpectExec("UPDATE player SET injury_weeks").WithArgs(2, "medio", 77).WillReturnResult(sqlmock.NewResult(0, 1))
				mock.ExpectExec("DELETE FROM man_marking").WithArgs(77, 77).WillReturnResult(sqlmock.NewResult(0, 1))
				mock.ExpectExec("DELETE fs FROM formation_slot").WithArgs(77, 10).WillReturnResult(sqlmock.NewResult(0, 1))
				mock.ExpectExec("INSERT INTO match_event").WillReturnResult(sqlmock.NewResult(91, 1))
				mock.ExpectExec("UPDATE match_state SET added_minute").WithArgs(0, 45, 42).WillReturnResult(sqlmock.NewResult(0, 0))
			}
			cursor := mock.ExpectExec("UPDATE match_state SET pending_tick_effects").WithArgs(nil, 42, int64(10))
			if failure == "cursor" {
				cursor.WillReturnError(errors.New("cursor fault"))
				mock.ExpectRollback()
			} else {
				cursor.WillReturnResult(sqlmock.NewResult(0, 1))
				if failure == "commit" {
					mock.ExpectCommit().WillReturnError(errors.New("commit response lost"))
				} else {
					mock.ExpectCommit()
				}
			}
			err := e.resumeTickEffects(&state, false)
			switch failure {
			case "already-injured", "ownership":
				// Both are no-op outcomes: nothing left to apply, cursor still drains.
				if err != nil || state.PendingTickEffects != nil {
					t.Fatalf("no-op injury not safely consumed: %v", err)
				}
			default:
				if err == nil || state.PendingTickEffects == nil || *state.PendingTickEffects != raw {
					t.Fatalf("failed injury acknowledged: %v", err)
				}
			}
			assertAtomicConsumerSilent(t, client)
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestOrdinaryTickPlanCheckpointRollback(t *testing.T) {
	for _, failure := range []string{"", "state", "occupied", "event", "checkpoint", "commit"} {
		t.Run(failure, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			state, plan := cardPlanFixture()
			encoded, _ := json.Marshal(plan)
			mock.ExpectBegin()
			change := mock.ExpectExec("UPDATE match_state SET current_minute .*pending_tick_effects.*pending_tick_effects IS NULL").
				WithArgs(32, 0, 0, 0, 0, 0, 0, 0, 45, string(encoded), 7)
			if failure == "state" {
				change.WillReturnError(errors.New("state fault"))
			} else if failure == "occupied" {
				change.WillReturnResult(sqlmock.NewResult(0, 0))
			} else {
				change.WillReturnResult(sqlmock.NewResult(0, 1))
				event := mock.ExpectExec("INSERT INTO match_event").WillReturnResult(sqlmock.NewResult(91, 1))
				if failure == "event" {
					event.WillReturnError(errors.New("event fault"))
				} else {
					mock.ExpectExec("UPDATE fixture SET home_score").WithArgs(0, 0, 42).WillReturnResult(sqlmock.NewResult(0, 1))
					checkpoint := mock.ExpectExec("UPDATE match_state SET tick_sequence").WithArgs(42, int64(9))
					if failure == "checkpoint" {
						checkpoint.WillReturnError(errors.New("checkpoint fault"))
					} else {
						checkpoint.WillReturnResult(sqlmock.NewResult(0, 1))
					}
				}
			}
			if failure == "" {
				mock.ExpectCommit()
			} else if failure == "commit" {
				mock.ExpectCommit().WillReturnError(errors.New("commit fault"))
			} else {
				mock.ExpectRollback()
			}
			id, err := e.commitOrdinaryTick(&state, "possession_control", "home", nil, "{}", plan)
			if failure == "" {
				if err != nil || id != 91 || state.PendingTickEffects == nil || *state.PendingTickEffects != string(encoded) {
					t.Fatalf("plan not committed with primary: id=%d err=%v state=%+v", id, err, state)
				}
			} else if err == nil || id != 0 || state.PendingTickEffects != nil {
				t.Fatalf("failed primary leaked plan: id=%d err=%v state=%+v", id, err, state)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestPendingEffectsPreventNewActionWithoutSQL(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	state, _ := cardPlanFixture()
	raw := "pending"
	state.PendingTickEffects = &raw
	if _, err := e.commitOrdinaryTick(&state, "goal", "home", nil, "{}"); err == nil {
		t.Fatal("new action bypassed pending plan")
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestPlannedCardFailureDoesNotAcknowledgeOrPublish(t *testing.T) {
	for _, failure := range []string{"cursor", "commit"} {
		t.Run(failure, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			state, plan := cardPlanFixture()
			state.TickSequence++
			encoded, _ := json.Marshal(plan)
			raw := string(encoded)
			state.PendingTickEffects = &raw
			client := atomicConsumerClient(t, e)
			mock.ExpectBegin()
			mock.ExpectQuery("SELECT pending_tick_effects, tick_sequence").WithArgs(42).
				WillReturnRows(sqlmock.NewRows([]string{"pending_tick_effects", "tick_sequence", "current_minute", "added_minute", "clock_period_end", "clock_version", "phase"}).
					AddRow(raw, 10, 32, 0, 45, 1, "FIRST_HALF"))
			mock.ExpectQuery("SELECT home_team_id FROM fixture").WithArgs(42).
				WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(10))
			mock.ExpectQuery("SELECT yellow_cards, suspended_matches FROM player").WithArgs(77, 10).
				WillReturnRows(sqlmock.NewRows([]string{"yellow_cards", "suspended_matches"}).AddRow(4, 0))
			mock.ExpectExec("UPDATE player SET yellow_cards").WithArgs(5, 1, 77).WillReturnResult(sqlmock.NewResult(0, 1))
			mock.ExpectExec("INSERT INTO match_event").WillReturnResult(sqlmock.NewResult(91, 1))
			mock.ExpectExec("UPDATE match_state SET added_minute").WithArgs(0, 45, 42).WillReturnResult(sqlmock.NewResult(0, 0))
			cursor := mock.ExpectExec("UPDATE match_state SET pending_tick_effects").WithArgs(nil, 42, int64(10))
			if failure == "cursor" {
				cursor.WillReturnError(errors.New("cursor fault"))
				mock.ExpectRollback()
			} else {
				cursor.WillReturnResult(sqlmock.NewResult(0, 1))
				mock.ExpectCommit().WillReturnError(errors.New("commit response lost"))
			}
			if err := e.resumeTickEffects(&state, false); err == nil {
				t.Fatal("failed effect acknowledged")
			}
			if state.PendingTickEffects == nil || *state.PendingTickEffects != raw {
				t.Fatal("failed effect advanced caller cursor")
			}
			assertAtomicConsumerSilent(t, client)
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestConsumePlannedEffectSkipsTransferredPlayer(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	state, plan := cardPlanFixture()
	state.TickSequence++
	encoded, _ := json.Marshal(plan)
	raw := string(encoded)
	state.PendingTickEffects = &raw
	mock.ExpectBegin()
	mock.ExpectQuery("SELECT pending_tick_effects, tick_sequence").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"pending_tick_effects", "tick_sequence", "current_minute", "added_minute", "clock_period_end", "clock_version", "phase"}).
			AddRow(raw, 10, 32, 0, 45, 1, "FIRST_HALF"))
	mock.ExpectQuery("SELECT home_team_id FROM fixture").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(10))
	// The player was transferred off this team after the effect was planned.
	mock.ExpectQuery("SELECT yellow_cards, suspended_matches FROM player").WithArgs(77, 10).
		WillReturnError(sql.ErrNoRows)
	mock.ExpectExec("UPDATE match_state SET pending_tick_effects").WithArgs(nil, 42, int64(10)).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()
	effect, result, next, err := e.consumePlannedEffect(42)
	if err != nil {
		t.Fatalf("a transferred player must be skipped, not retried forever: %v", err)
	}
	if result.EventID != 0 {
		t.Fatalf("a skipped effect must not publish an event: %+v", result)
	}
	if next != nil {
		t.Fatalf("the single-effect plan must still drain: %v", next)
	}
	if effect.PlayerID != 77 || effect.Kind != "yellow_card" {
		t.Fatalf("unexpected skipped effect: %+v", effect)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestRunTickRefusesMalformedPlanBeforeAnyNewGameplay(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	expectTickLock(mock, 42)
	mock.ExpectQuery("SELECT \\* FROM match_state").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"fixture_id", "pending_tick_effects", "phase", "current_minute", "clock_version", "clock_period_end", "tick_sequence"}).
			AddRow(42, "{}", "FIRST_HALF", 32, 1, 45, 10))
	mock.ExpectBegin()
	mock.ExpectQuery("SELECT pending_tick_effects, tick_sequence").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"pending_tick_effects", "phase", "current_minute", "clock_version", "clock_period_end", "tick_sequence"}).
			AddRow("{}", "FIRST_HALF", 32, 1, 45, 10))
	mock.ExpectRollback()
	expectTickUnlock(mock, 42)
	if err := e.RunTick(42); err == nil {
		t.Fatal("malformed plan was silently skipped")
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestRunTickRecoversPlanBeforeReadingNextAction(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	state, plan := cardPlanFixture()
	state.TickSequence++
	encoded, _ := json.Marshal(plan)
	raw := string(encoded)
	client := atomicConsumerClient(t, e)
	expectTickLock(mock, 42)
	mock.ExpectQuery("SELECT \\* FROM match_state").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"fixture_id", "pending_tick_effects", "phase", "current_minute", "clock_version", "clock_period_end", "tick_sequence"}).
			AddRow(42, raw, "FIRST_HALF", 32, 1, 45, 10))
	mock.ExpectBegin()
	mock.ExpectQuery("SELECT pending_tick_effects, tick_sequence").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"pending_tick_effects", "tick_sequence", "current_minute", "added_minute", "clock_period_end", "clock_version", "phase"}).
			AddRow(raw, 10, 32, 0, 45, 1, "FIRST_HALF"))
	mock.ExpectQuery("SELECT home_team_id FROM fixture").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(10))
	mock.ExpectQuery("SELECT yellow_cards, suspended_matches FROM player").WithArgs(77, 10).
		WillReturnRows(sqlmock.NewRows([]string{"yellow_cards", "suspended_matches"}).AddRow(0, 0))
	mock.ExpectExec("UPDATE player SET yellow_cards").WithArgs(1, 0, 77).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("INSERT INTO match_event").WillReturnResult(sqlmock.NewResult(91, 1))
	mock.ExpectExec("UPDATE match_state SET added_minute").WithArgs(0, 45, 42).WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec("UPDATE match_state SET pending_tick_effects").WithArgs(nil, 42, int64(10)).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()
	mock.ExpectQuery("SELECT COALESCE.*language.* FROM fixture").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("it-IT"))
	want := errors.New("stop before another primary action")
	mock.ExpectQuery("SELECT \\* FROM match_state").WithArgs(42).WillReturnError(want)
	expectTickUnlock(mock, 42)
	if err := e.RunTick(42); !errors.Is(err, want) {
		t.Fatalf("recovery did not precede next state read: %v", err)
	}
	select {
	case event := <-client:
		var payload struct {
			EventType string `json:"event_type"`
			ID        int64  `json:"id"`
		}
		if err := json.Unmarshal([]byte(event), &payload); err != nil || payload.EventType != "yellow_card" || payload.ID != 91 {
			t.Fatalf("recovered event not published: %s %v", event, err)
		}
	default:
		t.Fatal("recovered event missing")
	}
	assertAtomicConsumerSilent(t, client)
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestRunTickRecoversInjuryBeforeReadingNextAction(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	state, _ := cardPlanFixture()
	plan := newTickEffectsPlan(state, []plannedEffect{injuryPlanEffect("home", 77)})
	encoded, _ := json.Marshal(plan)
	raw := string(encoded)
	client := atomicConsumerClient(t, e)
	expectTickLock(mock, 42)
	mock.ExpectQuery("SELECT \\* FROM match_state").WithArgs(42).WillReturnRows(
		sqlmock.NewRows([]string{"fixture_id", "pending_tick_effects", "phase", "current_minute", "clock_version", "clock_period_end", "tick_sequence"}).AddRow(42, raw, "FIRST_HALF", 32, 1, 45, 10))
	mock.ExpectBegin()
	mock.ExpectQuery("SELECT pending_tick_effects, tick_sequence").WithArgs(42).WillReturnRows(
		sqlmock.NewRows([]string{"pending_tick_effects", "tick_sequence", "current_minute", "added_minute", "clock_period_end", "clock_version", "phase"}).AddRow(raw, 10, 32, 0, 45, 1, "FIRST_HALF"))
	mock.ExpectQuery("SELECT home_team_id FROM fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(10))
	mock.ExpectQuery("SELECT COALESCE.*injury_weeks.*FROM player").WithArgs(77, 10).WillReturnRows(sqlmock.NewRows([]string{"injury_weeks"}).AddRow(0))
	mock.ExpectExec("UPDATE player SET injury_weeks").WithArgs(2, "medio", 77).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("DELETE FROM man_marking").WithArgs(77, 77).WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec("DELETE fs FROM formation_slot").WithArgs(77, 10).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("INSERT INTO match_event").WillReturnResult(sqlmock.NewResult(91, 1))
	mock.ExpectExec("UPDATE match_state SET added_minute").WithArgs(0, 45, 42).WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec("UPDATE match_state SET pending_tick_effects").WithArgs(nil, 42, int64(10)).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()
	mock.ExpectQuery("SELECT COALESCE.*language.*FROM fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("it-IT"))
	mock.ExpectQuery("SELECT home_team_id FROM fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(10))
	mock.ExpectQuery("SELECT COALESCE.*user_id.*FROM team").WithArgs(10).WillReturnRows(sqlmock.NewRows([]string{"user_id"}).AddRow(0))
	mock.ExpectQuery("SELECT c.type FROM fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"type"}).AddRow("league"))
	want := errors.New("stop after injury recovery")
	mock.ExpectQuery("SELECT \\* FROM match_state").WithArgs(42).WillReturnError(want)
	expectTickUnlock(mock, 42)
	if err := e.RunTick(42); !errors.Is(err, want) {
		t.Fatalf("injury recovery did not precede next action: %v", err)
	}
	select {
	case event := <-client:
		var payload struct {
			Kind  string `json:"event_type"`
			ID    int64  `json:"id"`
			Weeks int    `json:"injury_weeks"`
		}
		if err := json.Unmarshal([]byte(event), &payload); err != nil || payload.Kind != "injury" || payload.ID != 91 || payload.Weeks != 2 {
			t.Fatalf("invalid recovered injury: %s %v", event, err)
		}
	default:
		t.Fatal("recovered injury not published")
	}
	assertAtomicConsumerSilent(t, client)
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
