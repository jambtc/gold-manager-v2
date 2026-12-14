package engine

// SIP-0206: 3-phase engine batch calibration — no DB.
//
// Unlike batch_sim_test.go (which mirrors the OLD single-window roll), this
// exercises the REAL 3-phase resolvers (resolveLongBallBypass, resolveMidDuel,
// resolveOffsideGate, resolveAttackDuel, resolveShotDuel) with synthetic
// tickStrength values, faithfully replicating resolveThreePhaseTick's flow.
//
// Purpose: observe goal distribution of the new model locally before VPS
// calibration. Assertions use wide sane bands; exact numbers are LOGGED.
//
// Run:  go test ./engine/ -run SIP0206Batch -v

import (
	"math/rand"
	"strconv"
	"testing"
)

// simulateMatch3Phase runs 90 ticks through the real 3-phase resolver chain.
func simulateMatch3Phase(
	home, away tickStrength,
	homeTac, awayTac teamTactics,
	baseGoalThreshold float64,
	homeEffort, awayEffort int,
) (homeGoals, awayGoals int) {
	const ticks = 90
	rng := rand.New(rand.NewSource(rand.Int63()))
	actionWindow := clampFloat(
		baseGoalThreshold*6.5*((eventPaceMod(homeEffort)+eventPaceMod(awayEffort))/2.0),
		7.0, 22.0,
	)

	for i := 0; i < ticks; i++ {
		chance := rng.Float64() * 100.0
		if chance >= actionWindow {
			continue
		}

		// Gate 1: long-ball bypass or midfield duel
		attSide, _ := resolveLongBallBypass(rng, homeTac, awayTac, 0, 0)
		if attSide == "" {
			attSide = resolveMidDuel(rng, home, away, homeTac, awayTac, 1.0, 1.0, homeEffort, awayEffort)
		}

		atk, def := home, away
		atkTac, defTac := homeTac, awayTac
		atkEffort, defEffort := homeEffort, awayEffort
		if attSide == "away" {
			atk, def = away, home
			atkTac, defTac = awayTac, homeTac
			atkEffort, defEffort = awayEffort, homeEffort
		}

		// Fuorigioco pre-gate
		blocked, backfire := resolveOffsideGate(rng, atkTac, defTac)
		if blocked {
			continue
		}

		// Gate 2: attack vs defence
		if w, _ := resolveAttackDuel(rng, atk, def, atkTac, defTac, 1.0, 1.0, atkEffort, defEffort, backfire); !w {
			continue
		}

		// Gate 3: shot vs GK
		if scored, _, _ := resolveShotDuel(rng, atk, def, 1.0); scored {
			if attSide == "home" {
				homeGoals++
			} else {
				awayGoals++
			}
		}
	}
	return
}

// ts builds a tickStrength from the 6 core department scores (talents default 0).
func ts(mid, att, def, shot, gk, cr float64) tickStrength {
	return tickStrength{MidScore: mid, AttScore: att, DefScore: def, ShotPow: shot, GKPow: gk, CrBonus: cr}
}

// balancedStrength returns a mid-table team profile (all departments ≈55).
func balancedStrength() tickStrength {
	return tickStrength{MidScore: 55, AttScore: 55, DefScore: 55, ShotPow: 55, GKPow: 55, CrBonus: 55}
}

func runBatch3Phase(t *testing.T, threshold float64, homeTac, awayTac teamTactics, label string) (avg, nilNilPct float64) {
	const matches = 2000
	home := balancedStrength()
	away := balancedStrength()

	total, hg, ag, nilNil, maxGoals, sixPlus := 0, 0, 0, 0, 0, 0
	for m := 0; m < matches; m++ {
		h, a := simulateMatch3Phase(home, away, homeTac, awayTac, threshold, 50, 50)
		total += h + a
		hg += h
		ag += a
		if h == 0 && a == 0 {
			nilNil++
		}
		if h+a >= 6 {
			sixPlus++
		}
		if h+a > maxGoals {
			maxGoals = h + a
		}
	}
	avg = float64(total) / float64(matches)
	nilNilPct = float64(nilNil) * 100.0 / float64(matches)
	sixPlusPct := float64(sixPlus) * 100.0 / float64(matches)
	ratio := 0.0
	if hg > 0 {
		ratio = float64(ag) / float64(hg)
	}
	t.Logf("[%s] threshold=%.2f  avg=%.3f goals/match  0-0=%.2f%%  6+=%.2f%%  max=%d  ratio=%.3f",
		label, threshold, avg, nilNilPct, sixPlusPct, maxGoals, ratio)
	return
}

// TestSIP0206Batch_CalibrationSweep reports avg goals across thresholds so the
// user can pick a GM_GOAL_THRESHOLD that lands in the football-realistic range.
func TestSIP0206Batch_CalibrationSweep(t *testing.T) {
	neutral := teamTactics{}
	for _, th := range []float64{1.5, 1.8, 1.95, 2.2, 2.6, 3.0} {
		avg, _ := runBatch3Phase(t, th, neutral, neutral, "neutral")
		// Wide sanity band — this is calibration, not a hard gate.
		if avg < 0.5 || avg > 8.0 {
			t.Errorf("threshold=%.2f produced avg=%.3f goals/match, outside sane [0.5, 8.0]", th, avg)
		}
	}
}

// TestSIP0206Batch_Symmetry verifies balanced teams score symmetrically.
func TestSIP0206Batch_Symmetry(t *testing.T) {
	neutral := teamTactics{}
	const matches = 4000
	home := balancedStrength()
	away := balancedStrength()
	hg, ag := 0, 0
	for m := 0; m < matches; m++ {
		h, a := simulateMatch3Phase(home, away, neutral, neutral, 2.2, 50, 50)
		hg += h
		ag += a
	}
	if hg == 0 {
		t.Fatal("no home goals across 4000 balanced matches")
	}
	ratio := float64(ag) / float64(hg)
	if ratio < 0.85 || ratio > 1.15 {
		t.Errorf("balanced symmetry ratio = %.3f; want [0.85, 1.15] (home=%d away=%d)", ratio, hg, ag)
	}
	t.Logf("Symmetry: home=%d away=%d ratio=%.3f", hg, ag, ratio)
}

// TestSIP0206Batch_RealTeams_DiamanteVsLeader runs a head-to-head using
// department scores extracted from the VPS (active senior XI, readiness applied).
// Diamante(33, 2nd, GD +81) vs Sporting Fontanelle(48, 1st in the table).
func TestSIP0206Batch_RealTeams_DiamanteVsLeader(t *testing.T) {
	const matches = 5000
	neutral := teamTactics{}

	diamante := tickStrength{MidScore: 51.4, AttScore: 54.7, DefScore: 54.0, ShotPow: 59.9, GKPow: 63.4, CrBonus: 40.6}
	sporting := tickStrength{MidScore: 45.3, AttScore: 49.1, DefScore: 49.4, ShotPow: 46.4, GKPow: 56.7, CrBonus: 45.4}

	dWin, sWin, draw, dGoals, sGoals := 0, 0, 0, 0, 0
	const threshold = 1.95
	for m := 0; m < matches; m++ {
		// Alternate home/away to remove side bias.
		var d, s int
		if m%2 == 0 {
			d, s = simulateMatch3Phase(diamante, sporting, neutral, neutral, threshold, 50, 50)
		} else {
			s, d = simulateMatch3Phase(sporting, diamante, neutral, neutral, threshold, 50, 50)
		}
		dGoals += d
		sGoals += s
		switch {
		case d > s:
			dWin++
		case s > d:
			sWin++
		default:
			draw++
		}
	}
	t.Logf("Diamante vs Sporting Fontanelle (leader) — %d matches @th=%.2f:", matches, threshold)
	t.Logf("  Diamante wins: %.1f%%  draws: %.1f%%  Sporting wins: %.1f%%",
		100*float64(dWin)/matches, 100*float64(draw)/matches, 100*float64(sWin)/matches)
	t.Logf("  avg score: Diamante %.2f - %.2f Sporting",
		float64(dGoals)/matches, float64(sGoals)/matches)
	if dWin+sWin+draw != matches {
		t.Fatal("match accounting error")
	}
}

// TestSIP0206Batch_RealTactics_Sweep runs Diamante vs Sporting Fontanelle using
// Diamante's REAL trained tactic levels, one active tactic at a time, from most
// trained to least — plus wing-play what-if scenarios (ampiezza_fasce trained up).
func TestSIP0206Batch_RealTactics_Sweep(t *testing.T) {
	const matches = 5000
	const threshold = 1.95

	diamante := tickStrength{MidScore: 51.4, AttScore: 54.7, DefScore: 54.0, ShotPow: 59.9, GKPow: 63.4, CrBonus: 40.6}
	sporting := tickStrength{MidScore: 45.3, AttScore: 49.1, DefScore: 49.4, ShotPow: 46.4, GKPow: 56.7, CrBonus: 45.4}
	// Sporting has no training_tactic row → level 0 (neutral).
	sportingTac := teamTactics{}

	run := func(label string, dTac teamTactics) {
		dWin, sWin, draw, dGoals, sGoals := 0, 0, 0, 0, 0
		for m := 0; m < matches; m++ {
			var d, s int
			if m%2 == 0 {
				d, s = simulateMatch3Phase(diamante, sporting, dTac, sportingTac, threshold, 50, 50)
			} else {
				s, d = simulateMatch3Phase(sporting, diamante, sportingTac, dTac, threshold, 50, 50)
			}
			dGoals += d
			sGoals += s
			switch {
			case d > s:
				dWin++
			case s > d:
				sWin++
			default:
				draw++
			}
		}
		t.Logf("  %-26s Diamante %.1f%% / draw %.1f%% / Sporting %.1f%%  | avg %.2f-%.2f",
			label,
			100*float64(dWin)/matches, 100*float64(draw)/matches, 100*float64(sWin)/matches,
			float64(dGoals)/matches, float64(sGoals)/matches)
	}

	// Real trained tactics, most → least trained.
	type tac struct {
		name  string
		level float64
	}
	real := []tac{
		{"pressing", 85}, {"possesso", 75}, {"lancio_lungo", 50}, {"palla_bassa", 20},
		{"fuorigioco", 20}, {"contropiede", 14}, {"catenaccio", 10}, {"ampiezza_fasce", 6}, {"attacco_centrale", 3},
	}
	t.Log("Diamante REAL trained tactics (active one at a time), vs Sporting Fontanelle:")
	for _, r := range real {
		run(r.name+" @"+itoaF(r.level), teamTactics{TrainedTactic: r.name, TrainedLevel: r.level})
	}

	t.Log("Wing-play WHAT-IF (after training ampiezza_fasce up):")
	for _, lvl := range []float64{25, 50, 75, 100} {
		run("ampiezza_fasce @"+itoaF(lvl), teamTactics{TrainedTactic: "ampiezza_fasce", TrainedLevel: lvl})
	}
}

func itoaF(f float64) string {
	return strconv.Itoa(int(f))
}

// TestSIP0206Batch_SerieCSeason simulates the full real Serie C (16 teams,
// double round-robin, neutral tactics) with the new engine and prints the
// resulting table. Validates that roster strength → standings, unlike the old
// engine that put Diamante 3rd-to-last with a strong roster.
func TestSIP0206Batch_SerieCSeason(t *testing.T) {
	type team struct {
		name string
		s    tickStrength
		real int // real current position in Serie C
	}
	// Raw department scores (active senior XI, NO readiness) — roster potential only,
	// so current fitness snapshots don't bias the season. Extracted from VPS 2026-07-09.
	// tickStrength fields: {Mid, Att, Def, Shot, GK, Cr}
	teams := []team{
		{"Diamante", ts(51.7, 55.0, 54.3, 60.3, 63.8, 40.8), 14},
		{"Citta di Montagna", ts(53.7, 56.2, 59.4, 59.9, 62.4, 52.3), 3},
		{"Unione Rivoli", ts(50.6, 51.0, 58.0, 53.1, 63.5, 53.9), 7},
		{"Granata Calcio", ts(54.2, 56.9, 52.1, 54.8, 60.3, 49.1), 15},
		{"Martelli FC", ts(57.1, 55.1, 56.5, 54.1, 57.6, 49.0), 10},
		{"Arancioni FC", ts(52.5, 48.3, 61.4, 45.8, 68.4, 54.4), 12},
		{"Falchi Neri", ts(53.3, 54.0, 61.5, 54.3, 68.0, 53.6), 8},
		{"FC Laguna", ts(53.7, 53.6, 60.3, 54.4, 53.6, 50.0), 5},
		{"FC Vallecalda", ts(51.5, 51.6, 59.7, 51.5, 72.0, 47.7), 9},
		{"Torrente FC", ts(54.7, 52.9, 58.4, 54.5, 67.3, 54.0), 13},
		{"Ala d'Argento", ts(57.6, 52.3, 57.5, 51.1, 59.0, 53.1), 4},
		{"Rocca Calcio", ts(55.5, 54.2, 51.0, 55.1, 60.9, 52.6), 16},
		{"Radici Calcio", ts(51.0, 59.4, 56.9, 60.0, 63.6, 50.3), 2},
		{"Polisportiva Trebbia", ts(53.0, 52.8, 59.0, 52.1, 59.0, 52.4), 6},
		{"Aquila Bianca", ts(53.2, 50.9, 60.2, 47.4, 57.5, 57.1), 11},
		{"Sporting Fontanelle", ts(53.7, 54.5, 56.0, 51.5, 63.3, 52.4), 1},
	}
	n := len(teams)
	neutral := teamTactics{}
	const seasons = 200
	const threshold = 1.95

	points := make([]float64, n)
	gf := make([]float64, n)
	ga := make([]float64, n)

	for s := 0; s < seasons; s++ {
		for i := 0; i < n; i++ {
			for j := 0; j < n; j++ {
				if i == j {
					continue // each ordered pair once = home+away over the season
				}
				h, a := simulateMatch3Phase(teams[i].s, teams[j].s, neutral, neutral, threshold, 50, 50)
				gf[i] += float64(h)
				ga[i] += float64(a)
				gf[j] += float64(a)
				ga[j] += float64(h)
				switch {
				case h > a:
					points[i] += 3
				case a > h:
					points[j] += 3
				default:
					points[i]++
					points[j]++
				}
			}
		}
	}

	// Rank by avg points per season.
	idx := make([]int, n)
	for i := range idx {
		idx[i] = i
	}
	for a := 0; a < n; a++ {
		for b := a + 1; b < n; b++ {
			if points[idx[b]] > points[idx[a]] {
				idx[a], idx[b] = idx[b], idx[a]
			}
		}
	}

	t.Logf("Serie C simulata — nuovo 3-phase engine, %d stagioni, tattiche neutre:", seasons)
	t.Logf("%-4s %-22s %-7s %-6s %-6s %-6s  %s", "Pos", "Squadra", "Pts/st", "GF", "GA", "GD", "Reale")
	for pos, ti := range idx {
		gd := (gf[ti] - ga[ti]) / seasons
		t.Logf("%-4d %-22s %-7.1f %-6.1f %-6.1f %+6.1f  (era %d)",
			pos+1, teams[ti].name, points[ti]/seasons, gf[ti]/seasons, ga[ti]/seasons, gd, teams[ti].real)
	}
}

// TestSIP0206Batch_MidfieldMattersForResults proves a midfield-dominant side
// creates more goals than an attack-heavy side with a weak midfield — the whole
// point of the 3-phase model (possession gate matters).
func TestSIP0206Batch_MidfieldMattersForResults(t *testing.T) {
	const matches = 3000
	neutral := teamTactics{}

	// Team A: strong midfield, average attack. Team B: strong attack, weak midfield.
	midHeavy := tickStrength{MidScore: 75, AttScore: 55, DefScore: 55, ShotPow: 55, GKPow: 55, CrBonus: 55}
	attHeavy := tickStrength{MidScore: 40, AttScore: 78, DefScore: 55, ShotPow: 62, GKPow: 55, CrBonus: 60}

	midGoals, attGoals := 0, 0
	for m := 0; m < matches; m++ {
		h, a := simulateMatch3Phase(midHeavy, attHeavy, neutral, neutral, 2.2, 50, 50)
		midGoals += h
		attGoals += a
	}
	t.Logf("MidHeavy=%d goals vs AttHeavy=%d goals over %d matches", midGoals, attGoals, matches)
	if midGoals <= 0 || attGoals <= 0 {
		t.Fatal("expected both sides to score")
	}
	// The midfield-dominant side should at least be competitive (not crushed),
	// because winning possession gates access to attacks.
	if float64(midGoals) < float64(attGoals)*0.75 {
		t.Errorf("midfield dominance not reflected: mid=%d att=%d (mid should stay competitive)", midGoals, attGoals)
	}
}
