package engine

import (
	"database/sql"
	"encoding/json"
	"fmt"

	"gold-manager-worker/models"
)

type queuedSubstitution struct {
	ID      int    `db:"id"`
	TeamID  int    `db:"team_id"`
	Payload string `db:"payload"`
}

type substitutionOrder struct {
	Out     int  `json:"out"`
	In      int  `json:"in"`
	Batch   int  `json:"batch_id,omitempty"`
	Index   int  `json:"pair_index,omitempty"`
	Started bool `json:"batch_started,omitempty"`
}

// match_command is the durable shared queue; a batch freezes the commands already accepted.
// Consumption, slot replacement, counter and events commit together, without a browser ACK.
func (e *MatchEngine) runSubstitutionTick(state *models.MatchState) (bool, error) {
	end := playingPeriodEnd(state.Phase)
	if end == 0 && state.Phase != "HALF_TIME" && state.Phase != "EXTRA_TIME_WAIT" && state.Phase != "EXTRA_TIME_HALF_TIME" {
		return false, nil
	}
	tx, err := e.DB.Beginx()
	if err != nil {
		return false, err
	}
	defer tx.Rollback()
	var locked int
	if err = tx.Get(&locked, "SELECT fixture_id FROM match_state WHERE fixture_id = ? FOR UPDATE", state.FixtureID); err != nil {
		return false, err
	}
	var commands []queuedSubstitution
	if err = tx.Select(&commands, "SELECT id, team_id, payload FROM match_command WHERE fixture_id = ? AND command_type = 'substitution' AND processed = 0 ORDER BY id ASC LIMIT 20 FOR UPDATE", state.FixtureID); err != nil {
		return false, err
	}
	if len(commands) == 0 {
		return false, nil
	}
	var home, away int
	if err = tx.QueryRow("SELECT home_team_id, away_team_id FROM fixture WHERE id = ?", state.FixtureID).Scan(&home, &away); err != nil {
		return false, err
	}
	type cancellation struct {
		id     int64
		side   string
		detail streamPayload
	}
	var cancelled []cancellation
	publishCancelled := func() {
		for _, event := range cancelled {
			e.broadcastEvent(state.FixtureID, event.id, state.CurrentMinute, "substitution_cancelled", event.side, "", state.HomeScore, state.AwayScore, "", event.detail)
		}
	}
	var first substitutionOrder
	_ = json.Unmarshal([]byte(commands[0].Payload), &first)
	batch := first.Batch
	if batch == 0 {
		batch = commands[0].ID
		for i := range commands {
			var order substitutionOrder
			_ = json.Unmarshal([]byte(commands[i].Payload), &order)
			if order.Batch != 0 {
				continue
			}
			order.Batch, order.Index = batch, i
			data, _ := json.Marshal(order)
			commands[i].Payload = string(data)
			if _, err = tx.Exec("UPDATE match_command SET payload = ? WHERE id = ?", string(data), commands[i].ID); err != nil {
				return false, err
			}
		}
	}
	for _, command := range commands {
		var order substitutionOrder
		_ = json.Unmarshal([]byte(command.Payload), &order)
		if order.Batch != batch {
			continue
		}
		pair, valid, validationErr := substitutionPair(tx, state, command.TeamID, home, away, order)
		if validationErr != nil {
			return false, validationErr
		}
		if !valid {
			if order.Started {
				side := "home"
				if command.TeamID == away {
					side = "away"
				}
				detail := streamPayload{"sequence_version": 1, "batch_id": batch, "pair_index": order.Index, "out": order.Out, "in": order.In}
				encoded, _ := json.Marshal(detail)
				result, insertErr := tx.Exec("INSERT INTO match_event (fixture_id, minute, added_minute, clock_period_end, type, team_side, detail) VALUES (?, ?, ?, ?, 'substitution_cancelled', ?, ?)", state.FixtureID, state.CurrentMinute, state.AddedMinute, end, side, string(encoded))
				if insertErr != nil {
					return false, insertErr
				}
				id, idErr := result.LastInsertId()
				if idErr != nil {
					return false, idErr
				}
				cancelled = append(cancelled, cancellation{id, side, detail})
			}
			if _, err = tx.Exec("UPDATE match_command SET processed = 1, executed_at_minute = ? WHERE id = ?", state.CurrentMinute, command.ID); err != nil {
				return false, err
			}
			continue
		}
		next := *state
		if end != 0 {
			// One stoppage per batch; later animation ticks keep its match clock.
			if !order.Started {
				advanceClock(&next)
			}
			next.StoppageSeconds += 60
		} else {
			next.HalfTimeTicks++
		}
		var batchEventID int64
		var batchDetail map[string]interface{}
		if !order.Started {
			pairs := []map[string]interface{}{}
			reserved := map[int]bool{}
			remaining := map[int]int{home: 5 - state.HomeSubsUsed, away: 5 - state.AwaySubsUsed}
			for _, waiting := range commands {
				var pending substitutionOrder
				_ = json.Unmarshal([]byte(waiting.Payload), &pending)
				if pending.Batch != batch {
					continue
				}
				data, ok, pairErr := substitutionPair(tx, state, waiting.TeamID, home, away, pending)
				if pairErr != nil {
					return false, pairErr
				}
				if ok && !reserved[pending.Out] && !reserved[pending.In] && remaining[waiting.TeamID] > 0 {
					pairs = append(pairs, data)
					reserved[pending.Out], reserved[pending.In] = true, true
					remaining[waiting.TeamID]--
				} else {
					if _, err = tx.Exec("UPDATE match_command SET processed = 1, executed_at_minute = ? WHERE id = ?", next.CurrentMinute, waiting.ID); err != nil {
						return false, err
					}
				}
				pending.Started = true
				encoded, _ := json.Marshal(pending)
				if _, err = tx.Exec("UPDATE match_command SET payload = ? WHERE id = ?", string(encoded), waiting.ID); err != nil {
					return false, err
				}
			}
			batchDetail = map[string]interface{}{"sequence_version": 1, "batch_id": batch, "pairs": pairs}
			pair["pairs"] = pairs
			start, _ := json.Marshal(batchDetail)
			startResult, startErr := tx.Exec("INSERT INTO match_event (fixture_id, minute, added_minute, clock_period_end, type, team_side, detail) VALUES (?, ?, ?, ?, 'substitution_batch_start', ?, ?)", state.FixtureID, next.CurrentMinute, next.AddedMinute, end, pair["team_side"], string(start))
			if startErr != nil {
				return false, startErr
			}
			batchEventID, err = startResult.LastInsertId()
			if err != nil {
				return false, err
			}
		}
		side := pair["team_side"].(string)
		formID, subs := next.HomeFormationID, next.HomeSubsUsed
		subsCol := "home_subs_used"
		if side == "away" {
			formID, subs = next.AwayFormationID, next.AwaySubsUsed
			subsCol = "away_subs_used"
		}
		result, updateErr := tx.Exec("UPDATE formation_slot SET player_id = ? WHERE formation_id = ? AND player_id = ? LIMIT 1", order.In, formID, order.Out)
		if updateErr != nil {
			return false, updateErr
		}
		count, countErr := result.RowsAffected()
		if countErr != nil {
			return false, countErr
		}
		if count != 1 {
			return false, fmt.Errorf("substitution slot changed")
		}
		language := "it-IT"
		_ = tx.Get(&language, "SELECT COALESCE(language,'it-IT') FROM fixture WHERE id=?", state.FixtureID)
		pair["description"] = fmt.Sprintf(getLocale(language).Substitution, pair["out_name"], pair["in_name"])
		detail, _ := json.Marshal(pair)
		result, err = tx.Exec("INSERT INTO match_event (fixture_id, minute, added_minute, clock_period_end, type, team_side, player_id, detail) VALUES (?, ?, ?, ?, 'substitution', ?, ?, ?)", state.FixtureID, next.CurrentMinute, next.AddedMinute, end, side, order.In, string(detail))
		if err != nil {
			return false, err
		}
		id, idErr := result.LastInsertId()
		if idErr != nil {
			return false, idErr
		}
		if _, err = tx.Exec(fmt.Sprintf("UPDATE match_state SET current_minute = ?, added_minute = ?, stoppage_seconds = ?, half_time_ticks = ?, %s = ? WHERE fixture_id = ?", subsCol), next.CurrentMinute, next.AddedMinute, next.StoppageSeconds, next.HalfTimeTicks, subs+1, state.FixtureID); err != nil {
			return false, err
		}
		if _, err = tx.Exec("UPDATE match_command SET processed = 1, executed_at_minute = ? WHERE id = ?", next.CurrentMinute, command.ID); err != nil {
			return false, err
		}
		if err = e.commitTimelineTick(tx.Tx, &next); err != nil {
			return false, err
		}
		next.TickSequence++
		if side == "home" {
			next.HomeSubsUsed++
		} else {
			next.AwaySubsUsed++
		}
		*state = next
		e.cacheClock(next)
		clearMatchStrengthCache(state.FixtureID)
		publishCancelled()
		if batchEventID > 0 {
			e.broadcastEvent(state.FixtureID, batchEventID, next.CurrentMinute, "substitution_batch_start", side, "", next.HomeScore, next.AwayScore, "", streamPayload(batchDetail))
		}
		e.broadcastEvent(state.FixtureID, id, next.CurrentMinute, "substitution", side, pair["description"].(string), next.HomeScore, next.AwayScore, "", streamPayload(pair))
		e.broadcast(state.FixtureID, streamPayload{"type": "state", "minute": next.CurrentMinute, "added_minute": next.AddedMinute, "phase": next.Phase, "home_score": next.HomeScore, "away_score": next.AwayScore})
		return true, nil
	}
	if err = tx.Commit(); err != nil {
		return false, err
	}
	publishCancelled()
	return e.runSubstitutionTick(state)
}

// A bench player is an available member of this team absent from the fixture's on-pitch snapshot.
func substitutionPair(tx interface {
	QueryRow(string, ...interface{}) *sql.Row
}, state *models.MatchState, team, home, away int, order substitutionOrder) (map[string]interface{}, bool, error) {
	side, form, used := "home", state.HomeFormationID, state.HomeSubsUsed
	if team == away {
		side, form, used = "away", state.AwayFormationID, state.AwaySubsUsed
	} else if team != home {
		return nil, false, nil
	}
	if order.Out <= 0 || order.In <= 0 || order.Out == order.In || form == nil || *form <= 0 || used >= 5 {
		return nil, false, nil
	}
	var zone, outNumber, inNumber int
	var outName, inName, position string
	err := tx.QueryRow(`SELECT fs.zone, po.name, COALESCE(po.number,0), pi.name, COALESCE(pi.number,0), pi.position
		FROM formation_slot fs JOIN player po ON po.id = fs.player_id JOIN player pi ON pi.id = ?
		JOIN formation f ON f.id = fs.formation_id AND f.team_id = po.team_id
		WHERE fs.formation_id = ? AND fs.player_id = ? AND po.team_id = ? AND pi.team_id = ?
		AND pi.injury_weeks = 0 AND pi.suspended_matches = 0
		AND po.is_youth = 0 AND pi.is_youth = 0
		AND NOT EXISTS (SELECT 1 FROM formation_slot fi WHERE fi.formation_id = fs.formation_id AND fi.player_id = pi.id)
		AND NOT EXISTS (SELECT 1 FROM match_event me WHERE me.fixture_id = ? AND
		 ((me.type = 'red_card' AND me.player_id IN (po.id,pi.id)) OR
		 (me.type = 'substitution' AND (CAST(JSON_UNQUOTE(JSON_EXTRACT(me.detail,'$.out')) AS UNSIGNED) = pi.id
		 OR CAST(JSON_UNQUOTE(JSON_EXTRACT(me.detail,'$.in')) AS UNSIGNED) = pi.id))))
		LIMIT 1`, order.In, form, order.Out, team, team, state.FixtureID).Scan(&zone, &outName, &outNumber, &inName, &inNumber, &position)
	if err == sql.ErrNoRows {
		return nil, false, nil
	}
	if err != nil {
		return nil, false, err
	}
	if !((zone >= 1 && zone <= 64) || isCurrentZone(zone) || (zone >= 1001 && zone <= 1063)) {
		return nil, false, nil
	}
	return map[string]interface{}{"sequence_version": 1, "batch_id": order.Batch, "pair_index": order.Index,
		"out": order.Out, "in": order.In, "out_name": outName, "in_name": inName, "out_number": outNumber,
		"in_number": inNumber, "zone": zone, "team_side": side,
		"sub_in": map[string]interface{}{"player_id": order.In, "name": inName, "number": inNumber, "position": position, "zone": zone}}, true, nil
}
