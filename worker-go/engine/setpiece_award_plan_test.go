package engine

import (
	"database/sql"
	"encoding/json"
	"errors"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

func awardPlanEffect(kind string) plannedEffect {
	setPiece := kind
	if kind == "penalty_awarded" {
		setPiece = "penalty"
	}
	detail, _ := json.Marshal(map[string]string{"description": "Award", "taker_name": "Taker", "set_piece": setPiece})
	return plannedEffect{Kind: kind, Side: "home", PlayerID: 2, Detail: string(detail)}
}

func TestSetPieceAwardThresholds(t *testing.T) {
	for _, tc := range []struct {
		primary string
		roll    float64
		want    string
	}{
		{"near_miss", 0, "corner"}, {"near_miss", 0.299999, "corner"}, {"near_miss", 0.30, ""},
		{"attack_attempt", 0, "penalty_awarded"}, {"attack_attempt", 0.029999, "penalty_awarded"},
		{"attack_attempt", 0.03, "freekick"}, {"attack_attempt", 0.129999, "freekick"},
		{"attack_attempt", 0.13, ""}, {"goal", 0, ""}, {"gk_save", 0, ""},
	} {
		if got := setPieceAwardKind(tc.primary, tc.roll); got != tc.want {
			t.Fatalf("%s/%f: %s != %s", tc.primary, tc.roll, got, tc.want)
		}
	}
}

func TestSetPieceAwardPlanValidation(t *testing.T) {
	for _, kind := range []string{"corner", "freekick", "penalty_awarded"} {
		for _, invalid := range []string{"", "v2", "not-final", "duplicate", "side", "player", "weeks", "detail", "injured", "red"} {
			t.Run(kind+"/"+invalid, func(t *testing.T) {
				state, _ := cardPlanFixture()
				award := awardPlanEffect(kind)
				plan := newTickEffectsPlan(state, []plannedEffect{award})
				switch invalid {
				case "v2":
					plan.Version = 2
				case "not-final":
					plan.Effects = append(plan.Effects, injuryPlanEffect("away", 88))
				case "duplicate":
					plan.Effects = append(plan.Effects, award)
				case "side":
					plan.Effects[0].Side = "unknown"
				case "player":
					plan.Effects[0].PlayerID = -1
				case "weeks":
					plan.Effects[0].Weeks = 1
				case "detail":
					plan.Effects[0].Detail = `{"description":"Award","set_piece":"wrong"}`
				case "injured":
					plan.Effects = append([]plannedEffect{injuryPlanEffect("home", 2)}, award)
				case "red":
					plan.Effects = append([]plannedEffect{{Kind: "red_card", Side: "home", PlayerID: 2, Detail: `{"description":"Red","player_name":"Taker"}`}}, award)
				}
				err := plan.validate(state, state.TickSequence+1)
				if (err != nil) != (invalid != "") {
					t.Fatalf("invalid=%s err=%v", invalid, err)
				}
			})
		}
	}
}

func TestSetPieceAwardDeferredUntilAfterCommands(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	state, _ := cardPlanFixture()
	plan := newTickEffectsPlan(state, []plannedEffect{awardPlanEffect("corner")})
	encoded, _ := json.Marshal(plan)
	raw := string(encoded)
	state.TickSequence++
	state.PendingTickEffects = &raw
	if err := e.resumeTickEffects(&state, true); err != nil || state.PendingTickEffects == nil || *state.PendingTickEffects != raw {
		t.Fatalf("award consumed before commands: %v", err)
	}
	// No SQL at all before the post-command stage.
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
	mock.ExpectBegin()
	mock.ExpectQuery("SELECT pending_tick_effects, tick_sequence").WithArgs(42).WillReturnRows(
		sqlmock.NewRows([]string{"pending_tick_effects", "tick_sequence", "current_minute", "added_minute", "clock_period_end", "clock_version", "phase"}).AddRow(raw, 10, 32, 0, 45, 1, "FIRST_HALF"))
	mock.ExpectQuery("SELECT home_team_id FROM fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(10))
	mock.ExpectQuery("SELECT id FROM player").WithArgs(2, 10).WillReturnRows(sqlmock.NewRows([]string{"id"}).AddRow(2))
	mock.ExpectExec("INSERT INTO match_event").WithArgs(42, 32, "corner", "home", 2, plan.Effects[0].Detail).WillReturnResult(sqlmock.NewResult(91, 1))
	mock.ExpectExec("UPDATE match_state SET added_minute").WithArgs(0, 45, 42).WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec("UPDATE match_state SET pending_tick_effects").WithArgs(nil, 42, int64(10)).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()
	client := atomicConsumerClient(t, e)
	if err := e.resumeTickEffects(&state, false); err != nil || state.PendingTickEffects != nil {
		t.Fatalf("award not consumed after commands: %v", err)
	}
	select {
	case event := <-client:
		var payload struct {
			Kind string `json:"event_type"`
			ID   int64  `json:"id"`
		}
		if err := json.Unmarshal([]byte(event), &payload); err != nil || payload.Kind != "corner" || payload.ID != 91 {
			t.Fatalf("award not published: %s %v", event, err)
		}
	default:
		t.Fatal("award missing")
	}
	assertAtomicConsumerSilent(t, client)
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestSetPieceAwardConsumeFailureAndMissingTaker(t *testing.T) {
	for _, failure := range []string{"event", "cursor", "commit", "ownership", "no-taker"} {
		t.Run(failure, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			state, _ := cardPlanFixture()
			effect := awardPlanEffect("freekick")
			if failure == "no-taker" {
				effect.PlayerID = 0
			}
			plan := newTickEffectsPlan(state, []plannedEffect{effect})
			encoded, _ := json.Marshal(plan)
			raw := string(encoded)
			state.TickSequence++
			state.PendingTickEffects = &raw
			client := atomicConsumerClient(t, e)
			mock.ExpectBegin()
			mock.ExpectQuery("SELECT pending_tick_effects, tick_sequence").WithArgs(42).WillReturnRows(
				sqlmock.NewRows([]string{"pending_tick_effects", "tick_sequence", "current_minute", "added_minute", "clock_period_end", "clock_version", "phase"}).AddRow(raw, 10, 32, 0, 45, 1, "FIRST_HALF"))
			mock.ExpectQuery("SELECT home_team_id FROM fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(10))
			if failure != "no-taker" {
				player := mock.ExpectQuery("SELECT id FROM player").WithArgs(2, 10)
				if failure == "ownership" {
					player.WillReturnError(sql.ErrNoRows)
				} else {
					player.WillReturnRows(sqlmock.NewRows([]string{"id"}).AddRow(2))
				}
			}
			if failure == "ownership" {
				// The taker was transferred off this team after the award was planned:
				// skipped like an already-applied effect, no event, cursor still drains.
				cursor := mock.ExpectExec("UPDATE match_state SET pending_tick_effects").WithArgs(nil, 42, int64(10))
				cursor.WillReturnResult(sqlmock.NewResult(0, 1))
			} else {
				var playerID interface{} = 2
				if failure == "no-taker" {
					playerID = nil
				}
				event := mock.ExpectExec("INSERT INTO match_event").WithArgs(42, 32, "freekick", "home", playerID, effect.Detail)
				if failure == "event" {
					event.WillReturnError(errors.New("event fault"))
				} else {
					event.WillReturnResult(sqlmock.NewResult(91, 1))
					mock.ExpectExec("UPDATE match_state SET added_minute").WithArgs(0, 45, 42).WillReturnResult(sqlmock.NewResult(0, 0))
					cursor := mock.ExpectExec("UPDATE match_state SET pending_tick_effects").WithArgs(nil, 42, int64(10))
					if failure == "cursor" {
						cursor.WillReturnError(errors.New("cursor fault"))
					} else {
						cursor.WillReturnResult(sqlmock.NewResult(0, 1))
					}
				}
			}
			switch failure {
			case "commit":
				mock.ExpectCommit().WillReturnError(errors.New("commit response lost"))
			case "no-taker", "ownership":
				mock.ExpectCommit()
			default:
				mock.ExpectRollback()
			}
			err := e.resumeTickEffects(&state, false)
			switch failure {
			case "no-taker":
				if err != nil || state.PendingTickEffects != nil {
					t.Fatalf("nullable taker rejected: %v", err)
				}
				select {
				case <-client:
				default:
					t.Fatal("committed award not published")
				}
			case "ownership":
				if err != nil || state.PendingTickEffects != nil {
					t.Fatalf("transferred taker not safely skipped: %v", err)
				}
			default:
				if err == nil || state.PendingTickEffects == nil || *state.PendingTickEffects != raw {
					t.Fatalf("failed award acknowledged: %v", err)
				}
			}
			assertAtomicConsumerSilent(t, client)
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestEndMatchRecoversAwardBeforeFinalization(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	state, _ := cardPlanFixture()
	plan := newTickEffectsPlan(state, []plannedEffect{awardPlanEffect("penalty_awarded")})
	encoded, _ := json.Marshal(plan)
	raw := string(encoded)
	expectTickLock(mock, 42)
	mock.ExpectQuery("SELECT status FROM fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"status"}).AddRow(1))
	mock.ExpectQuery("SELECT \\* FROM match_state").WithArgs(42).WillReturnRows(
		sqlmock.NewRows([]string{"fixture_id", "pending_tick_effects", "phase", "current_minute", "clock_version", "clock_period_end", "tick_sequence"}).AddRow(42, raw, "FIRST_HALF", 32, 1, 45, 10))
	mock.ExpectBegin()
	mock.ExpectQuery("SELECT pending_tick_effects, tick_sequence").WithArgs(42).WillReturnRows(
		sqlmock.NewRows([]string{"pending_tick_effects", "tick_sequence", "current_minute", "added_minute", "clock_period_end", "clock_version", "phase"}).AddRow(raw, 10, 32, 0, 45, 1, "FIRST_HALF"))
	mock.ExpectQuery("SELECT home_team_id FROM fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(10))
	mock.ExpectQuery("SELECT id FROM player").WithArgs(2, 10).WillReturnRows(sqlmock.NewRows([]string{"id"}).AddRow(2))
	mock.ExpectExec("INSERT INTO match_event").WillReturnResult(sqlmock.NewResult(91, 1))
	mock.ExpectExec("UPDATE match_state SET added_minute").WithArgs(0, 45, 42).WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec("UPDATE match_state SET pending_tick_effects").WithArgs(nil, 42, int64(10)).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()
	want := errors.New("stop at set-piece resolution")
	mock.ExpectQuery("SELECT id, minute, type, team_side, player_id, detail FROM match_event").WithArgs(42).WillReturnError(want)
	expectTickUnlock(mock, 42)
	if err := e.EndMatch(42); !errors.Is(err, want) {
		t.Fatalf("finalization bypassed pending award: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
