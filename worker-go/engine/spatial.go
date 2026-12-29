package engine

import "math"

// SIP-0306 Phase 1 — persistent spatial layer: position + velocity-bounded movement toward a
// target, per player and for the ball. This file is purely additive: nothing in match.go calls
// it yet, and it is not wired into the dispatcher, the broadcast loop or any transport. Those
// are later SIP-0306 phases (2: snapshot/transport, 3: client interpolation, 4: special-action
// staging). Phase 1's job is the movement MODEL itself, proven to run smoothly at 4 Hz locally.
//
// The match engine (match.go) stays spatially blind and keeps resolving outcomes by
// lanes/phases, exactly as before. SynthesizeFrame/positionFrame (SIP-0259, positions.go) are
// UNCHANGED: they still run once per logical tick (every MinSpacing, today 5s) and produce a
// cosmetic frame. That frame becomes this layer's TARGET, not the drawn position anymore — a
// SpatialState chases it continuously between logical ticks instead of snapping to it and then
// sitting idle, which is the stutter SIP-0306 exists to fix.
//
// Determinism / regression safety: nothing in this file reads math/rand or any other shared
// entropy source. Stepping the spatial layer can never shift the RNG sequence match.go's
// resolvers consume, so it cannot change which goals, cards or events happen, or in what order
// — only how the already-decided positions are animated between them. This is what lets the
// SIP-0306 regression baseline (same seed → identical event sequence) hold trivially for this
// phase: match.go is not modified at all yet.

// Movement caps, in normalized pitch units ([0,1] on each axis) per second. The pitch is roughly
// 105m long and 68m wide, so 1.0 in X is ~105m. A competitive outfield player's sustained sprint
// is ~8-9 m/s, i.e. ~0.085 of pitch length per second; goalkeepers cover far less ground.
// OutfieldMaxSpeed/GoalkeeperMaxSpeed were already grounded in real sprint speeds from Phase 1
// and are left as is. BallMaxSpeed was NOT: 0.45 is ~47 m/s (~170 km/h), faster than any real
// shot ever struck -- corrected during the Phase 4 taratura pass (2026-12-20) to ~25 m/s
// (~90 km/h), a firm driven pass/shot pace, still ~3x OutfieldMaxSpeed so it clearly outruns
// every player as required. The rest of the staging constants added across Phase 4 (push/pull
// amounts in positions.go) are about how convincing a moment LOOKS, not a physical fact with one
// correct number -- those need the person watching the render to say what to adjust, not a
// second guess from code alone.
const (
	OutfieldMaxSpeed   = 0.085
	GoalkeeperMaxSpeed = 0.035
	BallMaxSpeed       = 0.24
)

// arrivalRadius is the distance (normalized pitch units) inside which a mover eases its speed
// down toward zero as it nears its target, instead of moving at full speed until it lands
// exactly on it and stopping dead. Without this, every mover "skates" into position and snaps
// to a halt — the same unnatural stop-start look SIP-0306 calls out in the existing pitch-3d.js
// easing (which has no such cushion and idles once it reaches its target).
const arrivalRadius = 0.03

// mover is one tracked point — a player or the ball — with its current position and the latest
// target it is chasing. Advancing many movers by the same dt is what SpatialState.Step does.
type mover struct {
	X, Y             float64
	TargetX, TargetY float64
}

// step advances the mover toward its target by at most maxSpeed*dt, easing inside arrivalRadius
// so it settles without overshoot. dt <= 0 or an already-reached target are no-ops. maxSpeed <= 0
// is also a no-op (nothing at nonpositive speed can approach anything): it deliberately does NOT
// snap to the target in that case, so a misconfigured zero speed fails visibly as "frozen",
// never as a silent teleport.
func (m *mover) step(dt, maxSpeed float64) {
	if dt <= 0 || maxSpeed <= 0 {
		return
	}
	dx, dy := m.TargetX-m.X, m.TargetY-m.Y
	dist := math.Hypot(dx, dy)
	if dist < 1e-9 {
		m.X, m.Y = m.TargetX, m.TargetY
		return
	}
	speed := maxSpeed
	if dist < arrivalRadius {
		speed = maxSpeed * (dist / arrivalRadius)
	}
	moveBy := speed * dt
	if moveBy >= dist {
		m.X, m.Y = m.TargetX, m.TargetY
		return
	}
	m.X += dx / dist * moveBy
	m.Y += dy / dist * moveBy
}

// spatialPlayer is one player's mover plus the identity needed to match it against the next
// SIP-0259 frame (same ID can appear on either side across a match only via a swap, which this
// engine does not do — ID+Side together are the stable key) and to pick its speed cap.
type spatialPlayer struct {
	mover
	ID   int
	Side string
	GK   bool
}

// SpatialState is the persistent, per-fixture spatial layer: one mover per player plus the
// ball, continuously chasing whatever SynthesizeFrame last produced. Call SetTarget once per
// logical tick (whenever match.go computes a new positionFrame) and Step on whatever cadence
// drives the animation (4 Hz to start, per SIP-0306). Reading the live interpolated positions is
// Frame. Not safe for concurrent use: callers serialize access the same way match.go already
// serializes one fixture's tick processing.
type SpatialState struct {
	players []spatialPlayer
	ball    mover
	minute  int
	// queue/queueHoldS/queueWaitS (SIP-0306 Phase 4 bugfix, 2026-12-20): remaining waypoints for
	// a staged hand-off (e.g. a goal's assist-then-shooter pass) set by SetTargetSequence. Advanced
	// only by Step, the same single caller that already advances players/ball -- no new goroutine,
	// no wall clock, same producer (match.go via SetTarget*) / consumer (the animation loop's Step)
	// split this whole struct already relies on.
	queue      []MatchFrame
	queueHoldS float64
	queueWaitS float64
	// queueAgeS: seconds since the current staged frame became the target (#125).
	queueAgeS float64
	// ballPath (SIP-0306 tactic staging): ball-only waypoints still to visit before the ball
	// heads for the current target's own ball position (its last element). Independent of the
	// players, who chase their targets meanwhile -- the team moves while the ball is passed.
	ballPath []ballWaypoint
	// endsSwapped echoes the latest target's MatchFrame.EndsSwapped into Frame().
	endsSwapped bool
}

// ballPathBudget caps the ball's whole route (current position -> waypoints -> final ball) in
// normalized pitch units: at BallMaxSpeed that is under two seconds, inside the 2.5s logical
// tick spacing, so the tick's real outcome position is still reached before the next tick
// replaces the target. Over budget, the EARLIEST waypoints are dropped first: the pass that
// leads into the outcome is the one worth keeping.
const ballPathBudget = 0.45

// ballWaypointReach: the ball moves on to the next waypoint once this close (1m-ish), so a
// slower animation cadence (where the eased ball approaches but never lands exactly) cannot stall
// the route.
const ballWaypointReach = 0.01

// queueReach / queuePlayersMaxWaitS (#125): when a staged sequence moves on to its next frame.
// The eased approach inside arrivalRadius only lands EXACTLY on a target after many steps (a
// goalkeeper needs ~12s to close the last 3cm to 1e-9), so waiting for Settled() held a goal's
// assist frame for 4-5s and the shot played after the kick-off restart. Now the ball must reach
// its waypoint (it is the hand-off being shown), the players only need to be within ~1m, and they
// stop holding the sequence back after queuePlayersMaxWaitS whatever their distance.
const (
	queueReach           = 0.01
	queuePlayersMaxWaitS = 1.5
)

// NewSpatialState builds a spatial layer already AT the given frame: a brand-new match (or a
// viewer reconnecting, SIP-0306 section 4) must not animate a flight from (0,0) to the current
// play, it should simply start where the game already is.
func NewSpatialState(frame MatchFrame) *SpatialState {
	s := &SpatialState{minute: frame.Minute, endsSwapped: frame.EndsSwapped}
	s.players = make([]spatialPlayer, 0, len(frame.Players))
	for _, p := range frame.Players {
		s.players = append(s.players, spatialPlayer{
			mover: mover{X: p.X, Y: p.Y, TargetX: p.X, TargetY: p.Y},
			ID:    p.ID,
			Side:  p.Side,
			GK:    p.GK,
		})
	}
	s.ball = mover{X: frame.BallX, Y: frame.BallY, TargetX: frame.BallX, TargetY: frame.BallY}
	return s
}

// SetTarget records a newly synthesized frame as the goal every mover now chases, WITHOUT
// moving anything yet — only Step advances positions. Matches players by (ID, Side); a player
// seen for the first time (a substitute entering, SIP-0277) is added already at its target: this
// layer does not know a substitute should walk on from the touchline rather than appear in
// place, which is a real limitation, not an oversight — flagged in the Phase 1 report, left for
// a later phase's "caccia ai bug di azione" rather than guessed at here. A player who disappears
// (red card, SIP-0225) is dropped so it stops being advanced or reported.
func (s *SpatialState) SetTarget(frame MatchFrame) {
	s.minute = frame.Minute
	byKey := make(map[[2]interface{}]PlayerPos, len(frame.Players))
	for _, p := range frame.Players {
		byKey[[2]interface{}{p.ID, p.Side}] = p
	}
	kept := s.players[:0]
	seen := make(map[[2]interface{}]bool, len(frame.Players))
	for _, existing := range s.players {
		key := [2]interface{}{existing.ID, existing.Side}
		p, ok := byKey[key]
		if !ok {
			continue // left the pitch (red card, etc.): stop tracking it.
		}
		existing.TargetX, existing.TargetY = p.X, p.Y
		existing.GK = p.GK
		kept = append(kept, existing)
		seen[key] = true
	}
	for _, p := range frame.Players {
		key := [2]interface{}{p.ID, p.Side}
		if seen[key] {
			continue
		}
		// New arrival (substitute): start at the target, see doc comment above.
		kept = append(kept, spatialPlayer{
			mover: mover{X: p.X, Y: p.Y, TargetX: p.X, TargetY: p.Y},
			ID:    p.ID,
			Side:  p.Side,
			GK:    p.GK,
		})
	}
	s.players = kept
	s.ball.TargetX, s.ball.TargetY = frame.BallX, frame.BallY
	s.endsSwapped = frame.EndsSwapped
	s.ballPath = nil // a new target always supersedes an unfinished route, like the queue below
	// A plain SetTarget (an ordinary logical tick) always supersedes any waypoints left over from
	// an earlier staged sequence that never finished playing out within its tick's time budget --
	// SetTargetSequence re-queues its own right after calling this, so this never fights it.
	s.queue = nil
	s.queueWaitS = 0
}

// SetTargetSequence sets frames[0] as the immediate target, exactly like SetTarget, and queues
// the rest to be chased in order: once every mover has SETTLED on the current target and held
// there for holdSeconds, Step advances to the next one. holdSeconds <= 0 advances the instant
// movers settle. A nil/empty frames is a no-op. Replaces any previously queued waypoints.
func (s *SpatialState) SetTargetSequence(frames []MatchFrame, holdSeconds float64) {
	if len(frames) == 0 {
		return
	}
	s.SetTarget(frames[0])
	s.queue = append([]MatchFrame(nil), frames[1:]...)
	s.queueHoldS = holdSeconds
	s.queueWaitS = 0
	s.queueAgeS = 0
}

// SetBallPath routes the ball through path (absolute frame coordinates) before it reaches the
// ball position of the target already set by SetTarget/SetTargetSequence -- call it right after
// those. The route is trimmed from the front to ballPathBudget, measured from where the ball is
// now; an empty path, or one that does not fit at all, leaves the plain straight chase as is.
func (s *SpatialState) SetBallPath(path []ballWaypoint) {
	if len(path) == 0 {
		return
	}
	final := ballWaypoint{X: s.ball.TargetX, Y: s.ball.TargetY, PlayerIdx: -1}
	route := append(append([]ballWaypoint(nil), path...), final)
	for len(route) > 1 && routeLength(s.ball.X, s.ball.Y, route) > ballPathBudget {
		route = route[1:]
	}
	if len(route) == 1 {
		return
	}
	s.ball.TargetX, s.ball.TargetY = route[0].X, route[0].Y
	s.ballPath = route[1:]
}

func routeLength(x, y float64, route []ballWaypoint) float64 {
	total := 0.0
	for _, w := range route {
		total += math.Hypot(w.X-x, w.Y-y)
		x, y = w.X, w.Y
	}
	return total
}

// Step advances every player and the ball toward its current target by dt seconds, each at its
// own speed cap (goalkeeper vs. outfield; the ball separately and faster). Call this on the
// animation cadence (4 Hz, i.e. dt=0.25, to start) — NOT on the logical tick cadence, which
// stays at MinSpacing and only supplies new targets via SetTarget. Also advances any queued
// waypoint set by SetTargetSequence once the current target is reached and held.
func (s *SpatialState) Step(dt float64) {
	for i := range s.players {
		speed := OutfieldMaxSpeed
		if s.players[i].GK {
			speed = GoalkeeperMaxSpeed
		}
		s.players[i].step(dt, speed)
	}
	s.ball.step(dt, BallMaxSpeed)
	if len(s.ballPath) > 0 && math.Hypot(s.ball.TargetX-s.ball.X, s.ball.TargetY-s.ball.Y) <= ballWaypointReach {
		next := s.ballPath[0]
		s.ballPath = s.ballPath[1:]
		s.ball.TargetX, s.ball.TargetY = next.X, next.Y
	}
	if len(s.queue) > 0 {
		s.queueAgeS += dt
		if s.readyForNextStagedFrame() {
			s.queueWaitS += dt
			if s.queueWaitS >= s.queueHoldS {
				next, rest := s.queue[0], s.queue[1:]
				s.SetTarget(next) // clears the queue: put the remaining frames back
				s.queue = rest
				s.queueWaitS = 0
				s.queueAgeS = 0
			}
		}
	}
}

// readyForNextStagedFrame (#125): the ball has finished its route and is on its waypoint, and the
// players are close to theirs or have had queuePlayersMaxWaitS to get there.
func (s *SpatialState) readyForNextStagedFrame() bool {
	if len(s.ballPath) > 0 || math.Hypot(s.ball.TargetX-s.ball.X, s.ball.TargetY-s.ball.Y) > queueReach {
		return false
	}
	if s.queueAgeS >= queuePlayersMaxWaitS {
		return true
	}
	for _, p := range s.players {
		if math.Hypot(p.TargetX-p.X, p.TargetY-p.Y) > queueReach {
			return false
		}
	}
	return true
}

// Frame renders the CURRENT interpolated positions in the same MatchFrame shape SynthesizeFrame
// produces, so later phases can broadcast it with no new contract. minute is the last minute
// passed to SetTarget, not derived from wall-clock time (SIP-0306 section 4 ties the displayed
// minute to the rendered tick's timestamp; Phase 1 has no transport yet, so this simply echoes
// the most recent logical tick's minute).
func (s *SpatialState) Frame() MatchFrame {
	players := make([]PlayerPos, len(s.players))
	for i, p := range s.players {
		players[i] = PlayerPos{ID: p.ID, Side: p.Side, GK: p.GK, X: p.X, Y: p.Y}
	}
	return MatchFrame{
		Version:     PositionFrameVersion,
		Minute:      s.minute,
		BallX:       s.ball.X,
		BallY:       s.ball.Y,
		Players:     players,
		EndsSwapped: s.endsSwapped,
	}
}

// Settled reports whether every mover (players and ball) has already reached its current
// target — useful for tests and, later, for deciding whether it is worth broadcasting another
// snapshot at all.
func (s *SpatialState) Settled() bool {
	const eps = 1e-9
	if len(s.ballPath) > 0 {
		return false // the ball still has teammates to visit
	}
	if math.Hypot(s.ball.TargetX-s.ball.X, s.ball.TargetY-s.ball.Y) > eps {
		return false
	}
	for _, p := range s.players {
		if math.Hypot(p.TargetX-p.X, p.TargetY-p.Y) > eps {
			return false
		}
	}
	return true
}
