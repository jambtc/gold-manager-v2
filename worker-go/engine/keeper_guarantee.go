package engine

import (
	"fmt"
	"log"
	"sort"
	"strings"

	"github.com/jmoiron/sqlx"
)

// Issue #151: a side never kicks off without a goalkeeper, CPU or human, in every competition.
//
// The kickoff snapshot (snapshotFormationForFixture) leaves out injured and suspended players:
// when the keeper was one of them the copy had nobody in goal and the side played the whole
// match with ten outfield players (713 team matches in production, May-December 2026). The rule
// approved by Sergio, applied to the snapshot before the match starts:
//
//  1. an available keeper (on the bench of the snapshot, or anywhere in the squad: not injured,
//     not suspended) goes in goal, the one with the best saving skill (skill_po). If the XI is
//     already complete, the weakest outfield player leaves it;
//  2. with no keeper available, the outfield player on the pitch with the best skill_po goes in
//     goal.
//
// Matches already played are left as they are (no migration).

// displayKeeperZone is the goalkeeper zone every formation understands (PHP DISPLAY_GK_ZONE;
// normalizedZoneRow maps it to row 1 in the engine).
const displayKeeperZone = 64

type keeperSlot struct {
	Zone     int    `db:"zone"`
	PlayerID int    `db:"player_id"`
	Position string `db:"position"`
	Skill    int    `db:"general_skill"`
	SkillPo  int    `db:"skill_po"`
}

// keeperOp is one change to the snapshot slots: "delete" removes the slot at Zone, "move" sets
// the zone of PlayerID to ToZone, "insert" adds PlayerID at ToZone.
type keeperOp struct {
	Kind     string
	Zone     int
	PlayerID int
	ToZone   int
}

func isKeeperZone(zone int) bool { return zone == 10 || zone == displayKeeperZone }

// onPitchZone mirrors OnPitchSQL: the same rule decides who is in the XI.
func onPitchZone(zone int) bool {
	switch {
	case zone == 10, zone == displayKeeperZone:
		return true
	case zone >= 20 && zone <= 103 && zone%10 >= 1 && zone%10 <= 3:
		return true
	case zone >= 1 && zone <= 63:
		return true
	case zone >= 1001 && zone <= 1063:
		return true
	}
	return false
}

func isKeeper(s keeperSlot) bool { return strings.EqualFold(strings.TrimSpace(s.Position), "GK") }

// planKeeper decides the changes that give the XI a keeper. slots are the snapshot slots (XI and
// bench), reserves are available keepers of the squad who are not in the snapshot at all. It
// returns no ops when a keeper already stands in the keeper zone, or when the XI is empty.
func planKeeper(slots []keeperSlot, reserves []keeperSlot) []keeperOp {
	var xi, bench []keeperSlot
	for _, s := range slots {
		if s.PlayerID <= 0 {
			continue
		}
		if onPitchZone(s.Zone) {
			xi = append(xi, s)
		} else {
			bench = append(bench, s)
		}
	}
	if len(xi) == 0 {
		return nil
	}
	var inGoal *keeperSlot
	for i := range xi {
		if isKeeperZone(xi[i].Zone) {
			inGoal = &xi[i]
			break
		}
	}
	if inGoal != nil && isKeeper(*inGoal) {
		return nil
	}
	keeperZone := displayKeeperZone
	if inGoal != nil {
		keeperZone = inGoal.Zone
	}

	// A keeper already in the XI but out of goal: he swaps with whoever stands in goal.
	for _, s := range xi {
		if isKeeper(s) {
			return swapIntoGoal(s, inGoal, keeperZone)
		}
	}

	// 1. the best available keeper: bench of the snapshot first in the pool, then the squad.
	pool := append(append([]keeperSlot{}, bench...), reserves...)
	var best *keeperSlot
	for i := range pool {
		if !isKeeper(pool[i]) {
			continue
		}
		if best == nil || pool[i].SkillPo > best.SkillPo || (pool[i].SkillPo == best.SkillPo && pool[i].PlayerID < best.PlayerID) {
			best = &pool[i]
		}
	}
	if best != nil {
		var ops []keeperOp
		if len(xi) >= 11 {
			// the XI is complete: the weakest outfield player leaves it
			weakest := weakestOutfield(xi)
			if inGoal != nil && weakest.PlayerID != inGoal.PlayerID {
				// the outfield player who stood in goal takes the place of the one leaving
				ops = append(ops, keeperOp{Kind: "delete", Zone: weakest.Zone},
					keeperOp{Kind: "move", PlayerID: inGoal.PlayerID, ToZone: weakest.Zone})
			} else {
				ops = append(ops, keeperOp{Kind: "delete", Zone: weakest.Zone})
			}
		} else if inGoal != nil {
			// fewer than eleven and an outfield player in goal: he stays in the XI, in the first
			// free cell from the centre of midfield outwards
			if free, ok := freeOutfieldZone(xi); ok {
				ops = append(ops, keeperOp{Kind: "move", PlayerID: inGoal.PlayerID, ToZone: free})
			} else {
				ops = append(ops, keeperOp{Kind: "delete", Zone: inGoal.Zone})
			}
		}
		if onBench(bench, best.PlayerID) {
			ops = append(ops, keeperOp{Kind: "move", PlayerID: best.PlayerID, ToZone: keeperZone})
		} else {
			ops = append(ops, keeperOp{Kind: "insert", PlayerID: best.PlayerID, ToZone: keeperZone})
		}
		return ops
	}

	// 2. no keeper at all: the outfield player on the pitch with the best skill_po goes in goal.
	sorted := append([]keeperSlot{}, xi...)
	sort.SliceStable(sorted, func(i, j int) bool {
		if sorted[i].SkillPo != sorted[j].SkillPo {
			return sorted[i].SkillPo > sorted[j].SkillPo
		}
		return sorted[i].PlayerID < sorted[j].PlayerID
	})
	standIn := sorted[0]
	if inGoal != nil && standIn.PlayerID == inGoal.PlayerID {
		return nil
	}
	return swapIntoGoal(standIn, inGoal, keeperZone)
}

// swapIntoGoal moves p into the keeper zone; whoever stood there takes p's old zone.
func swapIntoGoal(p keeperSlot, inGoal *keeperSlot, keeperZone int) []keeperOp {
	if inGoal == nil {
		return []keeperOp{{Kind: "move", PlayerID: p.PlayerID, ToZone: keeperZone}}
	}
	// through a free zone (0) so the two rows never share a zone mid-swap
	return []keeperOp{
		{Kind: "move", PlayerID: inGoal.PlayerID, ToZone: 0},
		{Kind: "move", PlayerID: p.PlayerID, ToZone: keeperZone},
		{Kind: "move", PlayerID: inGoal.PlayerID, ToZone: p.Zone},
	}
}

// freeOutfieldZone returns the first display cell (stored as 1001..1063) no player of the XI
// occupies, searching the midfield rows first and the central columns first. Display rows run
// from attack (1) to defence (9), seven columns per row, as in FormationAutoHelper.
func freeOutfieldZone(xi []keeperSlot) (int, bool) {
	taken := map[int]bool{}
	for _, s := range xi {
		switch {
		case s.Zone >= 1001 && s.Zone <= 1063:
			taken[s.Zone-1000] = true
		case s.Zone >= 1 && s.Zone <= 63:
			taken[s.Zone] = true
		}
	}
	for _, row := range []int{5, 6, 4, 7, 3, 8, 2, 9, 1} {
		for _, col := range []int{4, 3, 5, 2, 6, 1, 7} {
			cell := (row-1)*7 + col
			if !taken[cell] {
				return 1000 + cell, true
			}
		}
	}
	return 0, false
}

func weakestOutfield(xi []keeperSlot) keeperSlot {
	var w *keeperSlot
	for i := range xi {
		if isKeeper(xi[i]) {
			continue
		}
		if w == nil || xi[i].Skill < w.Skill || (xi[i].Skill == w.Skill && xi[i].PlayerID > w.PlayerID) {
			w = &xi[i]
		}
	}
	return *w
}

func onBench(bench []keeperSlot, playerID int) bool {
	for _, s := range bench {
		if s.PlayerID == playerID {
			return true
		}
	}
	return false
}

// ensureKeeperTx applies planKeeper to a snapshot inside the transaction that created it.
func ensureKeeperTx(tx *sqlx.Tx, fixtureID, formationID, teamID int) error {
	var slots []keeperSlot
	if err := tx.Select(&slots, `
		SELECT fs.zone, fs.player_id, p.position, COALESCE(p.general_skill, 0) AS general_skill, COALESCE(p.skill_po, 0) AS skill_po
		FROM formation_slot fs
		JOIN player p ON p.id = fs.player_id
		WHERE fs.formation_id = ?`, formationID); err != nil {
		return fmt.Errorf("keeper guarantee: slots: %w", err)
	}
	if planKeeper(slots, nil) == nil {
		return nil
	}
	var reserves []keeperSlot
	if err := tx.Select(&reserves, `
		SELECT 0 AS zone, p.id AS player_id, p.position, COALESCE(p.general_skill, 0) AS general_skill, COALESCE(p.skill_po, 0) AS skill_po
		FROM player p
		JOIN formation f ON f.id = ?
		WHERE p.team_id = ? AND p.position = 'GK'
		  AND COALESCE(p.is_youth, 0) = COALESCE(f.is_youth, 0)
		  AND COALESCE(p.injury_weeks, 0) = 0 AND COALESCE(p.suspended_matches, 0) = 0
		  AND p.id NOT IN (SELECT player_id FROM formation_slot WHERE formation_id = ? AND player_id IS NOT NULL)`,
		formationID, teamID, formationID); err != nil {
		return fmt.Errorf("keeper guarantee: reserves: %w", err)
	}
	ops := planKeeper(slots, reserves)
	for _, op := range ops {
		var err error
		switch op.Kind {
		case "delete":
			_, err = tx.Exec("DELETE FROM formation_slot WHERE formation_id = ? AND zone = ?", formationID, op.Zone)
		case "move":
			_, err = tx.Exec("UPDATE formation_slot SET zone = ? WHERE formation_id = ? AND player_id = ?", op.ToZone, formationID, op.PlayerID)
		case "insert":
			_, err = tx.Exec("INSERT INTO formation_slot (formation_id, zone, player_id) VALUES (?, ?, ?)", formationID, op.ToZone, op.PlayerID)
		}
		if err != nil {
			return fmt.Errorf("keeper guarantee: %s: %w", op.Kind, err)
		}
	}
	if len(ops) > 0 {
		log.Printf("[MATCH %d] keeper guarantee: team %d had nobody in goal, snapshot %d fixed with %v", fixtureID, teamID, formationID, ops)
	}
	return nil
}
