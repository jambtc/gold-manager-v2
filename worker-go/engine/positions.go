package engine

import "sync"

// SIP-0259 — 3D Step 1: synthesized position stream.
//
// The match engine is NOT spatial: it resolves outcomes by lanes/phases, it does not track x,y
// coordinates of the 22 players. This file synthesizes an APPROXIMATE, plausible position frame per
// tick from the formation zones + ball depth + attacking side. It is purely additive and cosmetic:
// it never influences the simulation outcome. Coordinates are normalized to [0,1]:
//   x = pitch length, 0 = home goal line, 1 = away goal line.
//   y = pitch width,  0 = one touchline, 1 = the other.

// PositionFrameVersion versions the frame contract so 3D consumers can evolve safely.
const PositionFrameVersion = 1

// PlayerPos is one player's synthesized position for a tick.
type PlayerPos struct {
	ID   int     `json:"id"`
	Side string  `json:"side"` // "home" | "away"
	GK   bool    `json:"gk"`
	X    float64 `json:"x"`
	Y    float64 `json:"y"`
}

// MatchFrame is the per-tick synthesized spatial snapshot (contract for 3D clients).
type MatchFrame struct {
	CentreRestart bool        `json:"centre_restart,omitempty"`
	Version       int         `json:"version"`
	Minute        int         `json:"minute"`
	BallX         float64     `json:"ball_x"`
	BallY         float64     `json:"ball_y"`
	Players       []PlayerPos `json:"players"`
	// EndsSwapped (SIP-0306 staging extension, positions_sides.go): view this frame from the end
	// opposite the default one. Coordinates stay canonical (x=0 home goal line) either way; the
	// renderer turns its camera instead. Omitted when false, so older clients see no change.
	EndsSwapped bool `json:"ends_swapped,omitempty"`
	// ballPath (positions_tactic_staging.go): tactic-specific teammates the ball is played
	// through before reaching BallX/BallY. Unexported on purpose: never serialized, consumed only
	// by the spatial layer (updateSpatialTarget -> SpatialState.SetBallPath).
	ballPath []ballWaypoint
}

// SlotPos is the input for one player: which side, and the formation zone (stored-display or legacy).
type SlotPos struct {
	PlayerID int
	Zone     int
}

// zoneToBase decodes a formation zone into a base (x,y) for a HOME player attacking toward x=1.
// Formation zones are stored as DISPLAY cells on a 9-row × 7-column grid (PitchZoneHelper): a
// stored zone 1001..1064 decodes to display 1..64; display 64 is the goalkeeper; every other
// display value maps to (row 1..9, col 1..7) via row=(d-1)/7+1, col=(d-1)%7+1. Using distinct
// columns (7) avoids the overlap that a coarse 3-lane decode produced. row = depth, col = width.
// gkFrameX is halfway between the goal line (.08) and the front of the drawn six-yard box.
// Keep equal to pitch-3d.js GK_FRAME_X; the renderer anchors goals separately at .08.
const gkFrameX = 0.10435

type pitchLine uint8

const (
	goalkeeperLine pitchLine = iota
	defenseLine
	midfieldLine
	attackLine
)

const lineGap = 0.01

// Resting depths for display rows 1..9. Ten grass stripes span the whole [0,1] frame.
var displayRowDepth = [...]float64{0.74, 0.69, 0.64, 0.55, 0.45, 0.35, 0.27, 0.21, 0.15}

func displayCellForZone(zone int) (display int, isGK bool) {
	if zone >= 1001 && zone <= 1064 {
		display = zone - 1000
		return display, display == 64
	}
	if zone == 10 || zone == 64 {
		return 64, true
	}
	// Check current-zone encoding before raw display cells; their numeric ranges overlap.
	if isCurrentZone(zone) {
		return currentZoneToDisplay(zone), false
	}
	return zone, false
}

func zoneToBase(zone int) (x, y float64, isGK bool) {
	display, gk := displayCellForZone(zone)
	if gk {
		return gkFrameX, 0.5, true
	}
	return decodeDisplayCell(display)
}

func lineForZone(zone int) pitchLine {
	display, gk := displayCellForZone(zone)
	if gk {
		return goalkeeperLine
	}
	if display < 1 {
		display = 1
	}
	if display > 63 {
		display = 63
	}
	row := (display-1)/7 + 1
	switch {
	case row >= 7:
		return defenseLine
	case row >= 4:
		return midfieldLine
	default:
		return attackLine
	}
}

// isCurrentZone mirrors PitchZoneHelper::isCurrentZone (components/PitchZoneHelper.php): the older
// row*10+lane encoding (row 2..10, lane 1..3), GK at exactly zone 10.
func isCurrentZone(zone int) bool {
	if zone == 10 {
		return true
	}
	row := zone / 10
	lane := zone % 10
	return row >= 2 && row <= 10 && lane >= 1 && lane <= 3
}

// currentZoneToDisplay mirrors PitchZoneHelper::toLegacyDisplayZone's "current zone" branch: row is
// inverted (old row 10=attack -> display row 1), lane collapses to one of 3 legacy columns (2/4/6).
// Caller must have already confirmed isCurrentZone(zone) (this does not re-check GK).
func currentZoneToDisplay(zone int) int {
	row := zone / 10
	lane := zone % 10
	legacyRow := 11 - row
	legacyCol := 4
	switch lane {
	case 1:
		legacyCol = 2
	case 3:
		legacyCol = 6
	}
	return (legacyRow-1)*7 + legacyCol
}

// decodeDisplayCell maps a 1..63 display cell to a base (x,y) for a HOME player attacking toward x=1.
func decodeDisplayCell(display int) (x, y float64, isGK bool) {
	if display < 1 {
		display = 1
	}
	if display > 63 {
		display = 63
	}
	row := (display-1)/7 + 1 // 1..9
	col := (display-1)%7 + 1 // 1..7 (left → right)
	x = displayRowDepth[row-1]
	// col 1..7 spread across the width, kept off the touchlines (0.1 .. 0.9)
	y = 0.1 + float64(col-1)/6.0*0.8
	return x, y, false
}

// laneBiasY returns the lateral nudge direction for an attack lane: negative toward one touchline,
// positive toward the other, zero for centre/unknown. Matches the l/c/r convention already used
// for the 2D ball (SIP-0265/0266): "l"/"r" are relative to the team's own attacking direction.
func laneBiasY(lane string) float64 {
	switch lane {
	case "l":
		return -1
	case "r":
		return 1
	default:
		return 0
	}
}

func lineBounds(line pitchLine, side string) (low, high float64) {
	switch line {
	case goalkeeperLine:
		low, high = 0.08, 0.13
	case defenseLine:
		low, high = 0.1, 0.3
	case midfieldLine:
		low, high = 0.3, 0.6
	default:
		low, high = 0.6, 0.8
	}
	if side == "away" {
		return 1 - high, 1 - low
	}
	return low, high
}

// midfieldFront separates the opposing midfield lines while allowing the shape to follow the ball.
func midfieldFront(ballDepth float64) float64 {
	return clampFloat(0.5+0.2*(ballDepth-0.5), 0.4, 0.6)
}

// SynthesizeFrame builds a cosmetic frame from line-ups and ball depth. Home attacks
// toward x=1, away toward x=0. Formation bands and opposing lines constrain both
// teams on every tick; the frame never changes match outcomes.
// trapPushSide (SIP-0306 Phase 4): "home"/"away"/"" -- the side whose back line visibly steps
// up this tick because its offside trap actually sprang (resolveOffsideGate blocked or
// backfired, phase.OffsideState "success"/"backfire"). Cosmetic only, same invariant as the rest
// of this frame: never decides anything, only stages a decision already made elsewhere.
func SynthesizeFrame(minute int, attackSide string, ballDepth float64, lane string, home, away []SlotPos, trapPushSide string) MatchFrame {
	ballDepth = clampFloat(ballDepth, 0, 1)
	players := make([]PlayerPos, 0, len(home)+len(away))

	homeShift, awayShift := 0.0, 0.0
	switch attackSide {
	case "home":
		homeShift = 0.12 * (ballDepth - 0.5) * 2
		awayShift = -0.06
	case "away":
		awayShift = 0.12 * (0.5 - ballDepth) * 2
		homeShift = 0.06
	}
	front := midfieldFront(ballDepth)
	laneY := laneBiasY(lane)

	place := func(s SlotPos, side string, shift, laneShift float64) PlayerPos {
		bx, by, gk := zoneToBase(s.Zone)
		x := bx
		if side == "away" {
			x = 1 - bx
		}
		if gk {
			return PlayerPos{ID: s.PlayerID, Side: side, GK: true, X: x, Y: by}
		}
		line := lineForZone(s.Zone)
		reach := 0.4 + 0.6*bx
		low, high := lineBounds(line, side)
		if line == defenseLine && side == trapPushSide {
			// Still a look/feel value after the 2026-12-20 taratura pass: unlike wallDistance or
			// the penalty spot below, there is no rulebook distance for how far a defensive line
			// steps up -- the point is a visible step forward, not a precise one, and only
			// watching the render can say if 0.08 reads as too much or too little.
			// Shifts x itself (not just the clamp window) -- a resting defender normally sits well
			// inside [low,high], so widening the window alone would have no visible effect.
			const trapPushAmount = 0.08
			if side == "home" {
				low, high = low+trapPushAmount, high+trapPushAmount
				x += trapPushAmount
			} else {
				low, high = low-trapPushAmount, high-trapPushAmount
				x -= trapPushAmount
			}
		}
		if line == midfieldLine {
			if side == "home" && high > front-lineGap {
				high = front - lineGap
			} else if side == "away" && low < front+lineGap {
				low = front + lineGap
			}
		}
		x = clampFloat(x+shift*reach, low, high)
		y := by
		if laneShift != 0 {
			y = clampFloat(by+laneShift*reach, 0.02, 0.98)
		}
		return PlayerPos{ID: s.PlayerID, Side: side, X: x, Y: y}
	}

	homeLaneShift, awayLaneShift := 0.0, 0.0
	switch attackSide {
	case "home":
		homeLaneShift = 0.08 * laneY
	case "away":
		awayLaneShift = 0.08 * laneY
	}
	for _, s := range home {
		players = append(players, place(s, "home", homeShift, homeLaneShift))
	}
	awayStart := len(players)
	for _, s := range away {
		players = append(players, place(s, "away", -awayShift, awayLaneShift))
	}

	// Both sides remain behind the opposing actual defenders, regardless of possession.
	if awayLast, ok := defensiveLineX(players[awayStart:], away, "away"); ok {
		clampAttackLine(players[:awayStart], home, awayLast, "home")
	}
	if homeLast, ok := defensiveLineX(players[:awayStart], home, "home"); ok {
		clampAttackLine(players[awayStart:], away, homeLast, "away")
	}

	return MatchFrame{
		Version: PositionFrameVersion,
		Minute:  minute,
		BallX:   ballDepth,
		BallY:   0.5,
		Players: players,
	}
}

// defensiveLineX uses formation slots, not natural player roles or all outfield players.
func defensiveLineX(players []PlayerPos, slots []SlotPos, side string) (x float64, ok bool) {
	for i, slot := range slots {
		if lineForZone(slot.Zone) != defenseLine {
			continue
		}
		if !ok {
			x, ok = players[i].X, true
		} else if side == "home" && players[i].X > x {
			x = players[i].X
		} else if side == "away" && players[i].X < x {
			x = players[i].X
		}
	}
	return x, ok
}

func clampAttackLine(players []PlayerPos, slots []SlotPos, defenderX float64, side string) {
	for i, slot := range slots {
		if lineForZone(slot.Zone) != attackLine {
			continue
		}
		low, high := lineBounds(attackLine, side)
		if side == "home" && high > defenderX-lineGap {
			high = defenderX - lineGap
		} else if side == "away" && low < defenderX+lineGap {
			low = defenderX + lineGap
		}
		players[i].X = clampFloat(players[i].X, low, high)
	}
}

// ── Wiring: load the frozen XI (cached) and build the frame per tick ──────────

type lineupSnapshot struct {
	home []SlotPos
	away []SlotPos
}

var (
	lineupCache   = map[int]lineupSnapshot{}
	lineupCacheMu sync.RWMutex
)

func clearLineupCache(fixtureID int) {
	lineupCacheMu.Lock()
	delete(lineupCache, fixtureID)
	lineupCacheMu.Unlock()
}

// slotRow maps a formation_slot row.
type slotRow struct {
	Zone     int `db:"zone"`
	PlayerID int `db:"player_id"`
}

func (e *MatchEngine) lineupFor(fixtureID, homeFormID, awayFormID int) ([]SlotPos, []SlotPos) {
	lineupCacheMu.RLock()
	snap, ok := lineupCache[fixtureID]
	lineupCacheMu.RUnlock()
	if ok {
		return snap.home, snap.away
	}

	load := func(formID int, side string) []SlotPos {
		if formID <= 0 {
			return nil
		}
		var rows []slotRow
		if err := e.DB.Select(&rows,
			`SELECT fs.zone, fs.player_id FROM formation_slot fs
			 WHERE fs.formation_id = ? AND fs.player_id IS NOT NULL
			   AND NOT EXISTS (
			     SELECT 1 FROM match_event me
			     WHERE me.fixture_id = ? AND me.team_side = ? AND me.type = 'red_card'
			       AND me.player_id = fs.player_id
			   )`,
			formID, fixtureID, side); err != nil {
			return nil
		}
		out := make([]SlotPos, 0, len(rows))
		for _, r := range rows {
			out = append(out, SlotPos{PlayerID: r.PlayerID, Zone: r.Zone})
		}
		return out
	}

	snap = lineupSnapshot{home: load(homeFormID, "home"), away: load(awayFormID, "away")}
	lineupCacheMu.Lock()
	lineupCache[fixtureID] = snap
	lineupCacheMu.Unlock()
	return snap.home, snap.away
}

func intOr0(p *int) int {
	if p == nil {
		return 0
	}
	return *p
}

// applyShooterRun (bugfix 2026-12-20, reported live): a defender or midfielder's own formation
// zone sits deep -- showing them strike a shot from there reads as shooting from defense, which
// cannot happen. The player who actually gets the shot away is moved to a believable in-the-box
// spot for this frame only (a late run meeting the ball), regardless of their normal zone, and
// the ball is anchored there too (via anchorBallToPlayer, which already knows the away-side Y
// mirroring). inBoxDepth sits well inside the box; there's no rulebook answer for exactly where a
// shot is struck from, so this is a look/feel pick like the rest of this file's staging spreads.
// No-op if the player cannot be found.
func applyShooterRun(frame *MatchFrame, side string, playerID int, lane string) {
	const inBoxDepth = 0.90
	depth := inBoxDepth
	if side == "away" {
		depth = 1 - inBoxDepth
	}
	y := clampFloat(0.5+laneBiasY(lane)*0.15, 0.22, 0.78)
	for i := range frame.Players {
		if frame.Players[i].ID == playerID && frame.Players[i].Side == side {
			frame.Players[i].X, frame.Players[i].Y = depth, y
			break
		}
	}
	anchorBallToPlayer(frame, side, playerID)
}

// anchorBallToPlayer keeps cosmetic possession/duel ticks at the named player's feet.
// If the player left the pitch, the frame keeps its synthesized ball position.
func anchorBallToPlayer(frame *MatchFrame, side string, playerID int) bool {
	if playerID <= 0 {
		return false
	}
	for _, player := range frame.Players {
		if player.ID == playerID && player.Side == side {
			frame.BallX, frame.BallY = player.X, player.Y
			// Player width is team-relative; ball width is absolute for the viewer.
			if side == "away" {
				frame.BallY = 1 - player.Y
			}
			return true
		}
	}
	return false
}

// positionFrame builds the SIP-0259 synthesized frame for the current tick. Purely additive: it
// reads the frozen XI and the already-computed ball depth, and never affects the simulation.
// homeManMarking/awayManMarking (SIP-0306 Phase 4, part 3): only when a side's own tactic is
// actually "man" (same flag the duel math already keys off) does that side's assigned markers
// visibly track their opponent; a stale man_marking row left over from a tactic later switched
// back to zone must not show a following behaviour the engine isn't mechanically applying.
func (e *MatchEngine) positionFrame(fixtureID, minute int, attackSide, branch, lane string, homeFormID, awayFormID *int, trapPushSide string, homeManMarking, awayManMarking bool) MatchFrame {
	home, away := e.lineupFor(fixtureID, intOr0(homeFormID), intOr0(awayFormID))
	ballDepth := clampFloat(ballPositionForTick(attackSide, branch)/100.0, 0, 1)
	frame := SynthesizeFrame(minute, attackSide, ballDepth, lane, home, away, trapPushSide)
	frame.EndsSwapped = e.endsSwapped(fixtureID)
	// Tactic staging runs before man marking so an assigned marker still ends up tracking their
	// own opponent (man marking wins over the team shape, as it does on the pitch).
	if tacticStagingEligible(attackSide, branch) {
		homeTactic, awayTactic := e.stagingTactics(fixtureID)
		attackTactic, defendTactic := homeTactic, awayTactic
		if attackSide == "away" {
			attackTactic, defendTactic = awayTactic, homeTactic
		}
		frame.ballPath = applyTacticStaging(&frame, attackSide, branch, lane, minute, attackTactic, defendTactic, home, away)
	}
	if homeManMarking || awayManMarking {
		homeMarkings, awayMarkings := e.markingsFor(fixtureID)
		if homeManMarking {
			applyManMarking(&frame, "home", home, homeMarkings)
		}
		if awayManMarking {
			applyManMarking(&frame, "away", away, awayMarkings)
		}
		// SIP-0312: man marking above can move a player the ball route (built earlier in this
		// function) already froze a stop at -- re-derive every stop from the final positions.
		reconcileBallPathAfterManMarking(&frame)
	}
	return frame
}

// setPieceBallDepth places a dead ball at a plausible depth for the kind, already flipped for
// the kicking side exactly like ballPositionForTick (0 = home goal line, 1 = away goal line).
// The engine does not track the real foul/corner location, so freekick/corner stay stand-in
// distances -- but the penalty spot has an exact rulebook answer (Law 14: 11m / 12 yards from
// the goal line), set to that precisely during the taratura pass (2026-12-20) instead of the
// earlier approximate 0.88.
func setPieceBallDepth(side, kind string) float64 {
	depth := 0.78 // freekick: a plausible dangerous-area distance
	switch kind {
	case "penalty_awarded":
		depth = 1 - 11.0/105.0 // Law 14: penalty spot, 11m from the goal line
	case "corner":
		// Measured live 2026-12-29: 0.97 left the ball 3m inside the pitch. The corner arc is
		// 1m wide, so the ball sits half a metre off the byline.
		depth = 1 - 0.5/105.0
	}
	if side == "away" {
		return clampFloat(1-depth, 0, 1)
	}
	return clampFloat(depth, 0, 1)
}

// anchorPlayerToBall moves the named player (not the ball) onto the frame's ball position. It is
// the mirror of anchorBallToPlayer: there, the ball snaps to a player because the player's spot is
// known and the ball's isn't; here the dead-ball spot is the known, fixed thing, and it's the
// taker standing at it. No-op if the player cannot be found (e.g. already resolved to id 0).
func anchorPlayerToBall(frame *MatchFrame, side string, playerID int) {
	if playerID <= 0 {
		return
	}
	for i := range frame.Players {
		if frame.Players[i].ID == playerID && frame.Players[i].Side == side {
			frame.Players[i].X, frame.Players[i].Y = frame.BallX, teamWidth(side, frame.BallY)
			return
		}
	}
}

// teamWidth converts between the ball's absolute width and a side's own, team-relative player
// width (the away side's is mirrored, as in anchorBallToPlayer); it is its own inverse. Measured
// live 2026-12-29 (#125): staging that compared an away player's width with the ball's or with
// a home player's sent the away player to the opposite flank -- man markers 35m from their man.
func teamWidth(side string, y float64) float64 {
	if side == "away" {
		return 1 - y
	}
	return y
}

// applyFreekickWall lines up to 3 of the defending side's own back-line players between the ball
// and their own goal. wallDistance is the one Phase 4 staging constant with an actual rulebook
// answer rather than a "how does it look" guess: Law 13 requires defenders to stay at least
// 9.15m (10 yards) from the ball at a free kick, i.e. 9.15/105 of pitch length -- set to exactly
// that during the taratura pass (2026-12-20). The headcount (3) and spread (offsets below) stay
// a look/feel choice, same as the rest of this file. defendingSlots must be that side's own
// lineup slots (the same ones passed to SynthesizeFrame), not the attacking side's.
func applyFreekickWall(frame *MatchFrame, defendingSide string, defendingSlots []SlotPos) {
	const wallSize = 3
	const wallDistance = 9.15 / 105.0 // Law 13: 10 yards from the ball
	wallX := frame.BallX + wallDistance
	if defendingSide == "home" {
		wallX = frame.BallX - wallDistance
	}
	wallX = clampFloat(wallX, 0.02, 0.98)
	offsets := [wallSize]float64{-0.04, 0, 0.04}
	placed := 0
	for _, slot := range defendingSlots {
		if placed >= wallSize {
			break
		}
		if lineForZone(slot.Zone) != defenseLine {
			continue
		}
		for i := range frame.Players {
			if frame.Players[i].ID == slot.PlayerID && frame.Players[i].Side == defendingSide {
				frame.Players[i].X = wallX
				frame.Players[i].Y = clampFloat(teamWidth(defendingSide, frame.BallY)+offsets[placed], 0.02, 0.98)
				placed++
				break
			}
		}
	}
}

// applyCornerScrum congregates both boxes for a corner instead of leaving the normal attacking
// disposition: a handful of attackers crowd the six-yard box, and the defending back line
// tightens up right in front of their own goal to meet them. Cosmetic only, same bounded-
// headcount pattern as applyFreekickWall. attackingSlots/defendingSlots must be each side's own
// lineup slots (the same ones passed to SynthesizeFrame).
func applyCornerScrum(frame *MatchFrame, attackingSide string, attackingSlots, defendingSlots []SlotPos) {
	const scrumSize = 4
	// Measured live 2026-12-29: the old 0.16 put the defenders 16.8m out, on the edge of the
	// penalty area, and the attackers outside it. Defenders now stand just past the goal-area
	// line (5.5m), attackers around the penalty spot: both groups inside the box.
	const defendDepth = 6.3 / 105.0
	const attackDepth = 10.5 / 105.0
	defendingSide := oppositeSide(attackingSide)
	goalX := defendDepth
	if defendingSide == "away" {
		goalX = 1 - defendDepth
	}
	// Attackers crowd just ahead of the defenders (further from the defended goal), not on top
	// of them, so the two groups read as separate rows instead of one overlapping blob.
	attackX := attackDepth
	if defendingSide == "away" {
		attackX = 1 - attackDepth
	}
	// The defending goalkeeper waits on the goal line, not at its usual roaming depth.
	for i := range frame.Players {
		if frame.Players[i].Side == defendingSide && frame.Players[i].GK {
			frame.Players[i].X = 0.02
			if defendingSide == "away" {
				frame.Players[i].X = 0.98
			}
			frame.Players[i].Y = 0.5
			break
		}
	}
	offsets := [scrumSize]float64{-0.10, -0.03, 0.03, 0.10}

	place := func(side string, slots []SlotPos, wantLine func(pitchLine) bool, x float64) {
		placed := 0
		for _, slot := range slots {
			if placed >= scrumSize {
				break
			}
			if !wantLine(lineForZone(slot.Zone)) {
				continue
			}
			for i := range frame.Players {
				if frame.Players[i].ID == slot.PlayerID && frame.Players[i].Side == side && !frame.Players[i].GK {
					frame.Players[i].X = x
					frame.Players[i].Y = clampFloat(0.5+offsets[placed], 0.02, 0.98)
					placed++
					break
				}
			}
		}
	}
	place(attackingSide, attackingSlots, func(l pitchLine) bool { return l != defenseLine }, attackX)
	place(defendingSide, defendingSlots, func(l pitchLine) bool { return l == defenseLine }, goalX)
}

// setPieceFrame (SIP-0306 Phase 4, parts 2 and 2-bis): a dedicated staged frame for the two-tick
// corner/freekick/penalty sequence (SIP-0297's setpiece_setup and its own resolution tick),
// which today broadcast no "positions" at all -- the pitch freezes on whatever frame the award
// tick left behind for both ticks. Reuses SynthesizeFrame as a baseline (keeps the rest of the
// formation plausible) then overrides only what a dead ball visibly changes: the taker stands
// over the restart spot; a free kick forms a wall; a corner congregates both boxes. The taker is
// anchored last so it always wins even if the corner scrum would otherwise have picked them up.
// Cosmetic only -- the outcome (goal/save/miss) is resolved elsewhere in match.go, never here.
func (e *MatchEngine) setPieceFrame(fixtureID, minute int, side, kind string, takerID int, homeFormID, awayFormID *int) MatchFrame {
	home, away := e.lineupFor(fixtureID, intOr0(homeFormID), intOr0(awayFormID))
	ballDepth := setPieceBallDepth(side, kind)
	frame := SynthesizeFrame(minute, side, ballDepth, "c", home, away, "")
	frame.EndsSwapped = e.endsSwapped(fixtureID)
	if kind == "corner" {
		frame.BallY = cornerFlagY(fixtureID, minute)
	}
	switch kind {
	case "freekick":
		defendingSide := oppositeSide(side)
		defendingSlots := home
		if defendingSide == "away" {
			defendingSlots = away
		}
		applyFreekickWall(&frame, defendingSide, defendingSlots)
	case "corner":
		attackingSlots, defendingSlots := home, away
		if side == "away" {
			attackingSlots, defendingSlots = away, home
		}
		applyCornerScrum(&frame, side, attackingSlots, defendingSlots)
	case "penalty_awarded":
		applyPenaltyClearArea(&frame, oppositeSide(side), takerID)
	}
	anchorPlayerToBall(&frame, side, takerID)
	return frame
}

// cornerFlagY puts a corner on one of the two flags instead of the middle of the byline
// (measured live 2026-12-29: the ball sat in front of the goal). The engine does not track the
// flank, so the flag is picked from fixture and minute: stable for the whole two-tick sequence,
// and both flags show up over a match.
func cornerFlagY(fixtureID, minute int) float64 {
	const flagY = 0.7 / 68.0 // inside the 1m corner arc
	if (fixtureID+minute)%2 == 0 {
		return flagY
	}
	return 1 - flagY
}

// applyPenaltyClearArea (bugfix 2026-12-20, reported live): penalty_awarded had no case at all
// here, so the defending side's back line stayed in its normal formation spot -- which, since a
// defensive line's normal depth band already reaches well inside its own box (SynthesizeFrame's
// lineBounds), left defenders standing in the area during a penalty, and the goalkeeper stayed at
// its normal mid-box roaming depth instead of the goal line. Law 14 requires everyone but the
// taker and the defending goalkeeper outside the box (and 9.15m from the spot, approximated here
// as "outside the box" since the engine has no point-distance exclusion zone), and the goalkeeper
// on the line until the kick. boxEdge is the actual penalty area depth (16.5m), not a look/feel
// guess.
func applyPenaltyClearArea(frame *MatchFrame, defendingSide string, takerID int) {
	const boxEdge = 16.5 / 105.0 // Law 14/Law 1: penalty area, 16.5m from the goal line
	gkIdx := -1
	for i := range frame.Players {
		if frame.Players[i].Side == defendingSide && frame.Players[i].GK {
			gkIdx = i
			break
		}
	}
	for i := range frame.Players {
		if i == gkIdx || frame.Players[i].ID == takerID {
			continue
		}
		if defendingSide == "home" {
			if frame.Players[i].X < boxEdge {
				frame.Players[i].X = boxEdge
			}
		} else if frame.Players[i].X > 1-boxEdge {
			frame.Players[i].X = 1 - boxEdge
		}
	}
	if gkIdx >= 0 {
		if defendingSide == "home" {
			frame.Players[gkIdx].X = 0.02
		} else {
			frame.Players[gkIdx].X = 0.98
		}
		frame.Players[gkIdx].Y = 0.5
	}
}

// ── Man marking (SIP-0306 Phase 4, part 3) ─────────────────────────────────────

type markingSnapshot struct {
	home map[int]int // marker_id (own player) -> marked_id (opponent) for the home side
	away map[int]int
}

var (
	markingCache   = map[int]markingSnapshot{}
	markingCacheMu sync.RWMutex
)

func clearMarkingCache(fixtureID int) {
	markingCacheMu.Lock()
	delete(markingCache, fixtureID)
	markingCacheMu.Unlock()
}

type markingRow struct {
	MarkerID int `db:"marker_id"`
	MarkedID int `db:"marked_id"`
}

// markingsFor loads this fixture's man-marking assignments (MarkingController only allows
// creating/changing them before kickoff, frozen for the match exactly like the lineup cached
// above), keyed by the marker's own player id -> the opponent they were assigned. Purely for
// staging: the duel math this match already applies ManMarking as a flat team-level modifier,
// independent of these specific pairs, and this never feeds back into it.
func (e *MatchEngine) markingsFor(fixtureID int) (home, away map[int]int) {
	markingCacheMu.RLock()
	snap, ok := markingCache[fixtureID]
	markingCacheMu.RUnlock()
	if ok {
		return snap.home, snap.away
	}

	load := func(side string) map[int]int {
		teamID, err := e.teamID(fixtureID, side)
		if err != nil || teamID <= 0 {
			return nil
		}
		var rows []markingRow
		if err := e.DB.Select(&rows, "SELECT marker_id, marked_id FROM man_marking WHERE fixture_id = ? AND team_id = ?", fixtureID, teamID); err != nil {
			return nil
		}
		out := make(map[int]int, len(rows))
		for _, r := range rows {
			out[r.MarkerID] = r.MarkedID
		}
		return out
	}

	snap = markingSnapshot{home: load("home"), away: load("away")}
	markingCacheMu.Lock()
	markingCache[fixtureID] = snap
	markingCacheMu.Unlock()
	return snap.home, snap.away
}

// applyManMarking pulls each assigned marker toward the specific opponent they were given
// before kickoff. A bounded pull, not a teleport: the marker is clamped back inside their own
// formation line's normal band, so they never abandon their line entirely just because the
// tracked opponent ran deep or wide -- cosmetic only, like the rest of this layer.
func applyManMarking(frame *MatchFrame, side string, slots []SlotPos, markings map[int]int) {
	if len(markings) == 0 {
		return
	}
	const pullX, pullY = 0.5, 0.8
	zoneFor := func(playerID int) int {
		for _, s := range slots {
			if s.PlayerID == playerID {
				return s.Zone
			}
		}
		return 0
	}
	for i := range frame.Players {
		if frame.Players[i].Side != side || frame.Players[i].GK {
			continue
		}
		markedID, ok := markings[frame.Players[i].ID]
		if !ok {
			continue
		}
		markedIdx := -1
		for j := range frame.Players {
			if frame.Players[j].ID == markedID && frame.Players[j].Side != side {
				markedIdx = j
				break
			}
		}
		if markedIdx < 0 {
			continue // marked opponent not on the pitch this frame (subbed off, sent off, ...)
		}
		low, high := lineBounds(lineForZone(zoneFor(frame.Players[i].ID)), side)
		marked := frame.Players[markedIdx]
		// the marked opponent's width in the marker's own team-relative terms
		targetY := teamWidth(side, teamWidth(marked.Side, marked.Y))
		frame.Players[i].X = clampFloat(frame.Players[i].X+pullX*(marked.X-frame.Players[i].X), low, high)
		frame.Players[i].Y = clampFloat(frame.Players[i].Y+pullY*(targetY-frame.Players[i].Y), 0.02, 0.98)
	}
}

// ── Midfield duel challenge (SIP-0306 Phase 4, part 4) ──────────────────────────

// applyMidfieldDuelChallenge stages a midfield_duel tick as a real contested battle instead of
// the attacking player standing alone: it pulls the defending outfield player who can get closest
// toward the exact spot anchorBallToPlayer already placed the ball at (the attacking player's own
// feet), stopping just short so the two bodies read as distinct rather than perfectly
// overlapping. Bounded like applyManMarking above -- the challenger is clamped inside their own
// formation line's band, never a teleport. The engine has already decided who wins the ball
// elsewhere (phase.MidWinner); this only shows the challenge, never the outcome.
func applyMidfieldDuelChallenge(frame *MatchFrame, attackingSide string, home, away []SlotPos) {
	defendingSide := oppositeSide(attackingSide)
	defendingSlots := home
	if defendingSide == "away" {
		defendingSlots = away
	}

	// Taratura 2026-12-29 (#125, "the two players meet on the ball"): 0.7 still left 15 of 40
	// challenges 7.3m away on a live match, because the midfield sits deep when the other side
	// attacks. The challenger now runs all the way to the standoff, within its band; the run is
	// animated at sprint speed by the spatial layer, never a cut.
	const pull = 1.0
	const standoff = 0.015 // stay just short of the ball, not perfectly on top of it
	targetX := frame.BallX - standoff
	if defendingSide == "away" {
		targetX = frame.BallX + standoff
	}
	zoneOf := func(id int) int {
		for _, s := range defendingSlots {
			if s.PlayerID == id {
				return s.Zone
			}
		}
		return 0
	}
	// Measured live 2026-12-29: the nearest defender was often a forward whose band stops short of
	// the ball, so the "challenge" ended 7.3m away. The challenger is now whoever gets closest to
	// the ball after the same bounded pull, usually a midfielder whose band contains it.
	ballY := teamWidth(defendingSide, frame.BallY) // the ball's width in the challenger's own terms
	best := -1
	var bestDist, bestX, bestY float64
	for i := range frame.Players {
		p := frame.Players[i]
		if p.Side != defendingSide || p.GK {
			continue
		}
		low, high := lineBounds(lineForZone(zoneOf(p.ID)), defendingSide)
		x := clampFloat(p.X+pull*(targetX-p.X), low, high)
		y := clampFloat(p.Y+pull*(ballY-p.Y), 0.02, 0.98)
		dx, dy := x-frame.BallX, y-ballY
		if dist := dx*dx + dy*dy; best < 0 || dist < bestDist {
			best, bestDist, bestX, bestY = i, dist, x, y
		}
	}
	if best < 0 {
		return
	}
	frame.Players[best].X, frame.Players[best].Y = bestX, bestY
}

// ── Talent breakthrough (SIP-0306 Phase 4, part 5) ────────────────────────────

// applyTalentBreakthrough nudges the talent holder forward along their own attacking direction
// when a decisive dribble ("dribbling") or pace burst ("velocita") just beat an opponent --
// deliberately NOT clamped to the player's own formation line band (the whole point is a visible
// gap ahead of where the rest of the normal shape sits, reading as "broke away"), unlike the
// bounded pulls above. Same cosmetic-nudge idea as trapPushSide (Phase 4 part 1), just for the
// attacking side. Untuned distance, like every other staging constant in this file -- the engine
// has already decided the outcome elsewhere; this only shows the moment.
func applyTalentBreakthrough(frame *MatchFrame, side string, playerID int) {
	if playerID <= 0 {
		return
	}
	const breakthroughAmount = 0.06
	for i := range frame.Players {
		if frame.Players[i].ID == playerID && frame.Players[i].Side == side {
			if side == "home" {
				frame.Players[i].X = clampFloat(frame.Players[i].X+breakthroughAmount, 0.02, 0.98)
			} else {
				frame.Players[i].X = clampFloat(frame.Players[i].X-breakthroughAmount, 0.02, 0.98)
			}
			return
		}
	}
}
