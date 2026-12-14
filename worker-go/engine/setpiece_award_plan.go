package engine

import (
	"encoding/json"
	"errors"
	"fmt"
	"math/rand"
)

func isSetPieceAward(kind string) bool {
	return kind == "corner" || kind == "freekick" || kind == "penalty_awarded"
}

func setPieceAwardKind(primary string, roll float64) string {
	if primary == "near_miss" && roll < 0.30 {
		return "corner"
	}
	if primary == "attack_attempt" {
		if roll < 0.03 {
			return "penalty_awarded"
		}
		if roll < 0.13 {
			return "freekick"
		}
	}
	return ""
}

func validateSetPieceAward(effect plannedEffect) error {
	if (effect.Side != "home" && effect.Side != "away") || len(effect.Detail) > 32768 {
		return errors.New("invalid planned set-piece identity")
	}
	var detail struct {
		Description string `json:"description"`
		Taker       string `json:"taker_name"`
		SetPiece    string `json:"set_piece"`
	}
	expected := effect.Kind
	if expected == "penalty_awarded" {
		expected = "penalty"
	}
	if err := json.Unmarshal([]byte(effect.Detail), &detail); err != nil || detail.Description == "" || detail.SetPiece != expected || (effect.PlayerID > 0 && detail.Taker == "") {
		return errors.New("invalid planned set-piece detail")
	}
	return nil
}

func (e *MatchEngine) planSetPieceAward(fixtureID int, side string, minute int, kind string, effects []plannedEffect) plannedEffect {
	players := e.activeLineupPlayers(fixtureID, side, "")
	available := make([]lineupPlayer, 0, len(players))
	preferred := make([]lineupPlayer, 0, len(players))
	for _, player := range players {
		excluded := false
		for _, effect := range effects {
			if effect.PlayerID == player.ID && (effect.Kind == "red_card" || effect.Kind == "injury") {
				excluded = true
				break
			}
		}
		if excluded {
			continue
		}
		available = append(available, player)
		if (kind == "corner" && player.Position == "MF") || (kind != "corner" && (player.Position == "FW" || player.Position == "WG")) {
			preferred = append(preferred, player)
		}
	}
	if len(preferred) == 0 {
		preferred = available
	}
	takerID, taker := pickLineupPlayerExcluding(fixtureRand(fixtureID), preferred, 0)
	loc := getLocale(e.fixtureLang(fixtureID))
	setPiece := kind
	description := fmt.Sprintf(loc.FreekickAward, e.teamName(fixtureID, side), taker)
	if kind == "penalty_awarded" {
		setPiece = "penalty"
		description = fmt.Sprintf(loc.PenaltyAward, e.teamName(fixtureID, side), taker)
	} else if kind == "corner" {
		description = fmt.Sprintf(loc.CornerPhrases[rand.Intn(len(loc.CornerPhrases))], e.teamName(fixtureID, side), taker)
		if tpl, ok := e.pickTemplate("corner", "", deriveGameState(0, 0, side, minute), minute, fixtureID, map[string]string{
			"home_team": e.teamName(fixtureID, "home"), "away_team": e.teamName(fixtureID, "away"), "player_attacker": taker, "minute": fmt.Sprintf("%d", minute),
		}); ok {
			description = tpl
		}
	}
	detail := map[string]string{"description": description, "taker_name": taker, "set_piece": setPiece}
	if kind == "corner" {
		detail["attacker_name"] = taker
	}
	encoded, _ := json.Marshal(detail)
	return plannedEffect{Kind: kind, Side: side, PlayerID: takerID, Detail: string(encoded)}
}
