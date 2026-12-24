package engine

import "sort"

// SIP-0306 staging extension: the team's chosen trained tactic (formation.trained_tactic, the
// same single value loadFormationTactics already reads for the duel math) changes HOW a tick
// that match.go has already resolved is drawn -- never what happens. Two layers, both cosmetic:
//
//   - team shape: the defending side's tactic (pressing = lines step up and one player closes the
//     ball; catenaccio = low, narrow block) and the attacking side's tactic (ampiezza_fasce = a
//     winger sprints down the touchline; contropiede = forwards already high for the run;
//     attacco_centrale = narrow front line plus a midfielder inserting centrally) move players
//     inside the frame, bounded like every other Phase 4 nudge;
//   - ball route: on ticks that progress the attack, the ball is played through a short,
//     tactic-specific sequence of teammates before reaching where match.go put it (possesso =
//     lateral exchanges, palla_bassa = straight ground passes line by line, lancio_lungo = one
//     diagonal ball from the back over midfield, contropiede = one vertical ball, ampiezza_fasce
//     = out to the winger then the cross, attacco_centrale = through the inserting midfielder).
//     Carried on the frame as an unexported field (never serialized, so the "state" broadcast and
//     its JSON are unchanged) and consumed by the spatial layer (SpatialState.SetBallPath).
//
// No math/rand anywhere: choices that need variety (which flank) derive from the tick's own lane
// and minute, so the match RNG sequence -- and therefore every outcome -- is untouched.

// ballWaypoint is one point the ball visits on its way to the frame's final ball position, in
// the frame's absolute coordinates (same space as MatchFrame.BallX/BallY: width NOT mirrored for
// the away side, unlike PlayerPos.Y).
//
// PlayerIdx (SIP-0312) is the frame.Players index this stop was taken from, or -1 when the stop
// is not tied to a specific player (e.g. the final target appended by SetBallPath). Man marking
// runs after this path is built (see positionFrame) and can move one of these same players, so
// positionFrame re-derives each stop's X/Y from PlayerIdx's live position afterward -- otherwise
// the ball would still aim at the player's pre-marking spot.
type ballWaypoint struct {
	X, Y      float64
	PlayerIdx int
}

const (
	stagingPressingDefensePush  = 0.05 // pressing: back line steps up
	stagingPressingMidfieldPush = 0.07 // pressing: midfield steps up further
	stagingPressingAttackPush   = 0.04 // pressing: forwards press the opponent's build-up
	stagingPresserPull          = 0.5  // pressing: fraction of the way the nearest player closes the ball
	stagingCatenaccioDrop       = 0.06 // catenaccio: defence and midfield sit deeper
	stagingCatenaccioSqueeze    = 0.7  // catenaccio: width kept (1 = unchanged), block gets narrow
	stagingWingerTouchline      = 0.06 // ampiezza_fasce: winger's width, team-relative, from the touchline
	stagingWingerRun            = 0.06 // ampiezza_fasce: winger's forward run
	stagingWideStretch          = 1.25 // ampiezza_fasce: forward line spread toward the flanks
	stagingCounterLineRun       = 0.05 // contropiede: forwards already high, ready to run
	stagingCentralSqueeze       = 0.5  // attacco_centrale: forwards pulled toward the centre
	stagingInsertRun            = 0.08 // attacco_centrale: the inserting midfielder's run
)

// tacticStagingEligible: only real open-play ticks with a side in possession. A goal restart is
// a kickoff reset (everyone back in their half) and set pieces have their own staged frames.
func tacticStagingEligible(attackSide, branch string) bool {
	if attackSide != "home" && attackSide != "away" {
		return false
	}
	return branch != "" && branch != "goal_restart"
}

// tacticBranchProgresses: ticks where the attack actually moves forward (it reaches the defence,
// a counter, a shot or a goal) get the attacking side's full ball route; calm build-up ticks only
// get possesso's circulation; contested/long-range ticks get no route at all.
func tacticBranchProgresses(branch string) bool {
	switch branch {
	case "attack_attempt", "counter_attack_home", "counter_attack_away", "goal_home", "goal_away",
		"home_critical_save_or_miss", "away_critical_save_or_miss":
		return true
	}
	return false
}

func tacticBranchCalm(branch string) bool {
	return branch == "possession_control" || branch == "none"
}

// teamDepth maps an absolute x to the side's own attacking depth (0 = own goal line, 1 = the
// goal it attacks); it is its own inverse.
func teamDepth(side string, x float64) float64 {
	if side == "away" {
		return 1 - x
	}
	return x
}

func ballPointAt(p PlayerPos) ballWaypoint {
	y := p.Y
	if p.Side == "away" {
		y = 1 - p.Y
	}
	return ballWaypoint{X: p.X, Y: y}
}

func linesByPlayer(slots []SlotPos) map[int]pitchLine {
	out := make(map[int]pitchLine, len(slots))
	for _, s := range slots {
		out[s.PlayerID] = lineForZone(s.Zone)
	}
	return out
}

// sideOutfield returns the frame indexes of side's outfield players whose formation line passes
// keep (nil keep = every outfield player), in frame order.
func sideOutfield(frame *MatchFrame, side string, lines map[int]pitchLine, keep func(pitchLine) bool) []int {
	var out []int
	for i, p := range frame.Players {
		if p.Side != side || p.GK {
			continue
		}
		if keep != nil {
			line, ok := lines[p.ID]
			if !ok || !keep(line) {
				continue
			}
		}
		out = append(out, i)
	}
	return out
}

func onLine(want ...pitchLine) func(pitchLine) bool {
	return func(l pitchLine) bool {
		for _, w := range want {
			if l == w {
				return true
			}
		}
		return false
	}
}

// pickBy returns the index (from idx) minimising score, or -1 when idx is empty. Ties keep the
// first in frame order, so the choice is deterministic.
func pickBy(frame *MatchFrame, idx []int, score func(PlayerPos) float64) int {
	best, bestScore := -1, 0.0
	for _, i := range idx {
		s := score(frame.Players[i])
		if best < 0 || s < bestScore {
			best, bestScore = i, s
		}
	}
	return best
}

func absf(v float64) float64 {
	if v < 0 {
		return -v
	}
	return v
}

// stagingFlank turns the tick's lane into a concrete flank ("l" = low team-relative width, "r" =
// high); a central or unknown lane alternates by minute instead of always favouring one side.
func stagingFlank(lane string, minute int) string {
	if lane == "l" || lane == "r" {
		return lane
	}
	if minute%2 == 0 {
		return "l"
	}
	return "r"
}

// widthOnFlank scores a player for "how far out on this flank": lower is wider.
func widthOnFlank(flank string) func(PlayerPos) float64 {
	return func(p PlayerPos) float64 {
		if flank == "l" {
			return p.Y
		}
		return -p.Y
	}
}

func centrality(p PlayerPos) float64 { return absf(p.Y - 0.5) }

func moveDepth(p *PlayerPos, side string, delta, minDepth, maxDepth float64) {
	d := clampFloat(teamDepth(side, p.X)+delta, minDepth, maxDepth)
	p.X = teamDepth(side, d)
}

// applyDefensiveTacticShape stages the DEFENDING side's tactic. pressing: every line steps up and
// the outfield player nearest the ball closes it down (bounded pull, never on top of it);
// catenaccio: defence and midfield drop deeper and narrow into a compact low block. Any other
// tactic leaves the defending shape exactly as SynthesizeFrame built it. Returns true if anything
// moved (the caller then re-applies the onside constraint).
func applyDefensiveTacticShape(frame *MatchFrame, defendSide, tactic string, lines map[int]pitchLine) bool {
	switch tactic {
	case "pressing":
		for _, i := range sideOutfield(frame, defendSide, lines, nil) {
			push := stagingPressingAttackPush
			switch lines[frame.Players[i].ID] {
			case defenseLine:
				push = stagingPressingDefensePush
			case midfieldLine:
				push = stagingPressingMidfieldPush
			}
			moveDepth(&frame.Players[i], defendSide, push, 0.02, 0.98)
		}
		ballY := frame.BallY
		if defendSide == "away" {
			ballY = 1 - frame.BallY // player width is team-relative, ball width absolute
		}
		presser := pickBy(frame, sideOutfield(frame, defendSide, lines, nil), func(p PlayerPos) float64 {
			dx, dy := p.X-frame.BallX, p.Y-ballY
			return dx*dx + dy*dy
		})
		if presser >= 0 {
			p := &frame.Players[presser]
			p.X = clampFloat(p.X+stagingPresserPull*(frame.BallX-p.X), 0.02, 0.98)
			p.Y = clampFloat(p.Y+stagingPresserPull*(ballY-p.Y), 0.02, 0.98)
		}
		return true
	case "catenaccio":
		for _, i := range sideOutfield(frame, defendSide, lines, onLine(defenseLine, midfieldLine)) {
			p := &frame.Players[i]
			floor := 0.22 // midfield stays ahead of the back line
			if lines[p.ID] == defenseLine {
				floor = 0.14 // just ahead of the goalkeeper (gkFrameX)
			}
			moveDepth(p, defendSide, -stagingCatenaccioDrop, floor, 0.98)
			p.Y = clampFloat(0.5+(p.Y-0.5)*stagingCatenaccioSqueeze, 0.02, 0.98)
		}
		return true
	}
	return false
}

// applyAttackingTacticShape stages the ATTACKING side's team shape for its tactic and reports
// which player (frame index, or -1) the tactic features: the winger for ampiezza_fasce, the
// inserting midfielder for attacco_centrale. Other tactics keep the synthesized shape.
func applyAttackingTacticShape(frame *MatchFrame, attackSide, tactic, lane string, minute int, lines map[int]pitchLine) (featured int, moved bool) {
	switch tactic {
	case "ampiezza_fasce":
		flank := stagingFlank(lane, minute)
		for _, i := range sideOutfield(frame, attackSide, lines, onLine(attackLine)) {
			p := &frame.Players[i]
			p.Y = clampFloat(0.5+(p.Y-0.5)*stagingWideStretch, 0.02, 0.98)
		}
		winger := pickBy(frame, sideOutfield(frame, attackSide, lines, onLine(attackLine, midfieldLine)), widthOnFlank(flank))
		if winger >= 0 {
			p := &frame.Players[winger]
			p.Y = stagingWingerTouchline
			if flank == "r" {
				p.Y = 1 - stagingWingerTouchline
			}
			moveDepth(p, attackSide, stagingWingerRun, 0.02, 0.92)
		}
		return winger, true
	case "contropiede":
		for _, i := range sideOutfield(frame, attackSide, lines, onLine(attackLine)) {
			moveDepth(&frame.Players[i], attackSide, stagingCounterLineRun, 0.02, 0.92)
		}
		return -1, true
	case "attacco_centrale":
		for _, i := range sideOutfield(frame, attackSide, lines, onLine(attackLine)) {
			p := &frame.Players[i]
			p.Y = clampFloat(0.5+(p.Y-0.5)*stagingCentralSqueeze, 0.02, 0.98)
		}
		inserter := pickBy(frame, sideOutfield(frame, attackSide, lines, onLine(midfieldLine)), centrality)
		if inserter >= 0 {
			p := &frame.Players[inserter]
			p.Y = clampFloat(0.5+(p.Y-0.5)*stagingCentralSqueeze, 0.02, 0.98)
			moveDepth(p, attackSide, stagingInsertRun, 0.02, 0.92)
		}
		return inserter, true
	}
	return -1, false
}

// clampOnside keeps every attacking outfield player behind the defending side's last real
// defender (same rule SynthesizeFrame applies to the attack line via clampAttackLine), after the
// tactic shapes above may have moved either line. No defender in the lineup = nothing to clamp.
func clampOnside(frame *MatchFrame, attackSide string, defendLines map[int]pitchLine) {
	defendSide := oppositeSide(attackSide)
	last, ok := 0.0, false
	for _, i := range sideOutfield(frame, defendSide, defendLines, onLine(defenseLine)) {
		d := teamDepth(attackSide, frame.Players[i].X)
		if !ok || d > last {
			last, ok = d, true
		}
	}
	if !ok {
		return
	}
	limit := last - lineGap
	for i := range frame.Players {
		p := &frame.Players[i]
		if p.Side != attackSide || p.GK {
			continue
		}
		if teamDepth(attackSide, p.X) > limit {
			p.X = teamDepth(attackSide, limit)
		}
	}
}

// tacticBallRoute picks the teammates the ball is played through for the attacking tactic, in
// order. featured is the player applyAttackingTacticShape put in the spotlight (or -1).
func tacticBallRoute(frame *MatchFrame, attackSide, tactic, lane string, minute int, lines map[int]pitchLine, featured int) []int {
	defenders := sideOutfield(frame, attackSide, lines, onLine(defenseLine))
	mids := sideOutfield(frame, attackSide, lines, onLine(midfieldLine))
	forwards := sideOutfield(frame, attackSide, lines, onLine(attackLine))
	mostAdvanced := func(idx []int) int {
		return pickBy(frame, idx, func(p PlayerPos) float64 { return -teamDepth(attackSide, p.X) })
	}
	switch tactic {
	case "possesso":
		// Short lateral exchanges across the midfield: left neighbour, the most central player,
		// right neighbour of the midfield line sorted by width.
		sorted := append([]int(nil), mids...)
		sort.SliceStable(sorted, func(a, b int) bool { return frame.Players[sorted[a]].Y < frame.Players[sorted[b]].Y })
		if len(sorted) == 0 {
			return nil
		}
		c := 0
		for k := range sorted {
			if centrality(frame.Players[sorted[k]]) < centrality(frame.Players[sorted[c]]) {
				c = k
			}
		}
		var route []int
		if c > 0 {
			route = append(route, sorted[c-1])
		}
		route = append(route, sorted[c])
		if c+1 < len(sorted) {
			route = append(route, sorted[c+1])
		}
		return route
	case "palla_bassa":
		// Straight ground passes line by line along the attack's own channel.
		channel := 0.5 + laneBiasY(lane)*0.25
		near := func(p PlayerPos) float64 { return absf(p.Y - channel) }
		return compactRoute(pickBy(frame, defenders, near), pickBy(frame, mids, near), pickBy(frame, forwards, near))
	case "lancio_lungo":
		// One long diagonal from a back-line player on one flank to a forward on the other,
		// skipping the midfield entirely.
		flank := stagingFlank(lane, minute)
		other := "r"
		if flank == "r" {
			other = "l"
		}
		target := pickBy(frame, forwards, widthOnFlank(flank))
		if target < 0 {
			target = mostAdvanced(mids)
		}
		return compactRoute(pickBy(frame, defenders, widthOnFlank(other)), target)
	case "contropiede":
		// Few touches, straight up the pitch: the deepest central player to the furthest forward.
		starter := pickBy(frame, defenders, centrality)
		if starter < 0 {
			starter = pickBy(frame, mids, centrality)
		}
		all := append(append([]int(nil), forwards...), mids...)
		return compactRoute(starter, mostAdvanced(all))
	case "ampiezza_fasce":
		// Out from the centre of the pitch to the winger on the touchline; the final leg (to the
		// box, where match.go puts the ball) reads as the cross.
		return compactRoute(pickBy(frame, mids, centrality), featured)
	case "attacco_centrale":
		// Through the middle to the midfielder inserting centrally.
		return compactRoute(pickBy(frame, defenders, centrality), featured)
	}
	return nil
}

// compactRoute drops missing (-1) and consecutive duplicate stops.
func compactRoute(stops ...int) []int {
	var out []int
	for _, s := range stops {
		if s < 0 || (len(out) > 0 && out[len(out)-1] == s) {
			continue
		}
		out = append(out, s)
	}
	return out
}

// applyTacticStaging is the single entry point positionFrame calls: it shapes both teams for
// their tactics and returns the ball route for this tick (nil = straight to the final ball, as
// before). attackTactic/defendTactic are the two sides' formation.trained_tactic values.
func applyTacticStaging(frame *MatchFrame, attackSide, branch, lane string, minute int, attackTactic, defendTactic string, home, away []SlotPos) []ballWaypoint {
	if !tacticStagingEligible(attackSide, branch) {
		return nil
	}
	defendSide := oppositeSide(attackSide)
	attackSlots, defendSlots := home, away
	if attackSide == "away" {
		attackSlots, defendSlots = away, home
	}
	attackLines, defendLines := linesByPlayer(attackSlots), linesByPlayer(defendSlots)

	defMoved := applyDefensiveTacticShape(frame, defendSide, defendTactic, defendLines)
	featured, atkMoved := applyAttackingTacticShape(frame, attackSide, attackTactic, lane, minute, attackLines)
	if defMoved || atkMoved {
		// Both directions, like SynthesizeFrame: a pressing side's own forwards stepping up must
		// not end up beyond the attacking side's back line either.
		clampOnside(frame, attackSide, defendLines)
		clampOnside(frame, defendSide, attackLines)
	}

	var route []int
	switch {
	case tacticBranchProgresses(branch):
		route = tacticBallRoute(frame, attackSide, attackTactic, lane, minute, attackLines, featured)
	case tacticBranchCalm(branch) && attackTactic == "possesso":
		route = tacticBallRoute(frame, attackSide, attackTactic, lane, minute, attackLines, featured)
	}
	if len(route) == 0 {
		return nil
	}
	path := make([]ballWaypoint, 0, len(route))
	for _, i := range route {
		wp := ballPointAt(frame.Players[i])
		wp.PlayerIdx = i
		path = append(path, wp)
	}
	return path
}

// reconcileBallPathAfterManMarking re-derives each ball-path stop's X/Y from its PlayerIdx
// player's CURRENT position. applyTacticStaging freezes each stop's coordinates when the route
// is built, before man marking runs (deliberately -- see positionFrame's comment: an assigned
// marker must still track their own opponent over the team shape). Man marking is a standing
// assignment, not tied to who has the ball, so the attacking side can have its own markers
// active; if one of them is also a route stop, marking moves them AFTER their stop was already
// frozen, and the ball would cross empty space instead of passing through them. Re-deriving every
// stop is safe even when nothing moved: a player marking did not touch recomputes to the same
// spot.
func reconcileBallPathAfterManMarking(frame *MatchFrame) {
	for i := range frame.ballPath {
		idx := frame.ballPath[i].PlayerIdx
		if idx < 0 || idx >= len(frame.Players) {
			continue
		}
		wp := ballPointAt(frame.Players[idx])
		wp.PlayerIdx = idx
		frame.ballPath[i] = wp
	}
}

// stagingTactics reads both sides' current trained tactic through the same loader the tick's
// duel math uses (it follows the fixture's formation snapshot, which live tactic commands
// rewrite), so the staging always matches the tactic actually in force this tick. Read-only.
func (e *MatchEngine) stagingTactics(fixtureID int) (home, away string) {
	if e == nil || e.DB == nil {
		return "", ""
	}
	_, _, home = e.loadFormationTactics(fixtureID, "home")
	_, _, away = e.loadFormationTactics(fixtureID, "away")
	return home, away
}
