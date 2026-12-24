package engine

import (
	"fmt"
	"math/rand"
)

// BatchCalibrationConfig describes a synthetic, in-memory calibration batch.
// It intentionally performs no DB writes and exercises the same pure 3-phase
// resolver used by live Go matches.
type BatchCalibrationConfig struct {
	Matches          int     `json:"matches"`
	Threshold        float64 `json:"threshold"`
	Seed             int64   `json:"seed"`
	HomeStrength     float64 `json:"home_strength"`
	AwayStrength     float64 `json:"away_strength"`
	HomeEffort       int     `json:"home_effort"`
	AwayEffort       int     `json:"away_effort"`
	HomeTactic       string  `json:"home_tactic,omitempty"`
	AwayTactic       string  `json:"away_tactic,omitempty"`
	HomeTacticLevel  float64 `json:"home_tactic_level,omitempty"`
	AwayTacticLevel  float64 `json:"away_tactic_level,omitempty"`
	HomeOffside      bool    `json:"home_offside"`
	AwayOffside      bool    `json:"away_offside"`
	HomeOffsideLevel float64 `json:"home_offside_level"`
	AwayOffsideLevel float64 `json:"away_offside_level"`
	Decisive         bool    `json:"decisive"`
	// SIP-0269 step 4: three ways (checked in this order) to give a side a real, department/lane-
	// aware strength profile — depth factor included — instead of calibrationStrengthProfile's flat
	// scalar (same value on every department/lane, occupants never counted, structurally unable to
	// exercise the depth factor). HomeStrength/AwayStrength stay the default when none of these are
	// set, so the existing goal-threshold calibration (SIP-0090) is unaffected.
	//
	// HomeSlots/AwaySlots is the lowest-level form (package-internal: strengthV2Slot is unexported,
	// so only engine-package code — tests, or the two options below — can populate it directly).
	// HomeFormation/AwayFormation (department counts, e.g. {"MF":5,"DF":4,"FW":2}) plus
	// HomeFormationQuality/AwayFormationQuality build a uniform-quality XI via
	// syntheticFormationSlots — for comparing formations at equal skill (step 4 leg A), reachable
	// from other packages (cmd/batch-sim) without naming the internal slot type.
	// RostersFile + HomeRosterName/AwayRosterName load a named real XI exported by
	// scripts/strength-depth-baseline.php (step 4 leg B), same cross-package reachability.
	HomeSlots            []strengthV2Slot `json:"-"`
	AwaySlots            []strengthV2Slot `json:"-"`
	HomeFormation        map[string]int   `json:"home_formation,omitempty"`
	AwayFormation        map[string]int   `json:"away_formation,omitempty"`
	HomeFormationQuality float64          `json:"home_formation_quality,omitempty"`
	AwayFormationQuality float64          `json:"away_formation_quality,omitempty"`
	RostersFile          string           `json:"rosters_file,omitempty"`
	HomeRosterName       string           `json:"home_roster_name,omitempty"`
	AwayRosterName       string           `json:"away_roster_name,omitempty"`
	// DisableDepthFactor reproduces version 2.2.0's pre-depth aggregation for this batch (see
	// RunBatchCalibration) — the A/B toggle for step 4 leg B, comparing the same rosters with the
	// depth factor on vs off. Has no effect on the flat-scalar path (HomeStrength/AwayStrength),
	// which never carried the factor in the first place.
	DisableDepthFactor bool `json:"disable_depth_factor,omitempty"`
	// SIP-0315 phase 2: weather code (empty = neutral) and the home heated pitch, applied
	// to both sides' trained tactics exactly as the live tick does.
	Weather         string `json:"weather,omitempty"`
	HomeHeatedPitch bool   `json:"home_heated_pitch,omitempty"`
}

// BatchCalibrationResult contains one append-safe calibration record.
type BatchCalibrationResult struct {
	Engine              string                 `json:"engine"`
	Mode                string                 `json:"mode"`
	Config              BatchCalibrationConfig `json:"config"`
	TotalGoals          int                    `json:"total_goals"`
	HomeGoals           int                    `json:"home_goals"`
	AwayGoals           int                    `json:"away_goals"`
	AverageGoals        float64                `json:"average_goals"`
	AverageHomeGoals    float64                `json:"average_home_goals"`
	AverageAwayGoals    float64                `json:"average_away_goals"`
	HomeWins            int                    `json:"home_wins"`
	Draws               int                    `json:"draws"`
	AwayWins            int                    `json:"away_wins"`
	HomeWinPercent      float64                `json:"home_win_percent"`
	DrawPercent         float64                `json:"draw_percent"`
	AwayWinPercent      float64                `json:"away_win_percent"`
	NilNil              int                    `json:"nil_nil"`
	NilNilPercent       float64                `json:"nil_nil_percent"`
	SixPlus             int                    `json:"six_plus"`
	SixPlusPercent      float64                `json:"six_plus_percent"`
	MarginFivePlus      int                    `json:"margin_five_plus"`
	MarginFivePercent   float64                `json:"margin_five_plus_percent"`
	MaxGoals            int                    `json:"max_goals"`
	ActionTicks         int                    `json:"action_ticks"`
	AttackSuccesses     int                    `json:"attack_successes"`
	Shots               int                    `json:"shots"`
	LaneSelections      map[string]int         `json:"lane_selections"`
	LanePercent         map[string]float64     `json:"lane_percent"`
	HomeLaneSelections  map[string]int         `json:"home_lane_selections"`
	AwayLaneSelections  map[string]int         `json:"away_lane_selections"`
	HomeLanePercent     map[string]float64     `json:"home_lane_percent"`
	AwayLanePercent     map[string]float64     `json:"away_lane_percent"`
	Scorelines          map[string]int         `json:"scorelines"`
	RegulationDecisions int                    `json:"regulation_decisions"`
	ExtraTimeMatches    int                    `json:"extra_time_matches"`
	ExtraTimeDecisions  int                    `json:"extra_time_decisions"`
	Shootouts           int                    `json:"shootouts"`
	ShootoutHomeWins    int                    `json:"shootout_home_wins"`
	ShootoutAwayWins    int                    `json:"shootout_away_wins"`
	ShootoutKicks       int                    `json:"shootout_kicks"`
	MaxShootoutKicks    int                    `json:"max_shootout_kicks"`
	PhaseErrors         int                    `json:"phase_errors"`
}

func DefaultBatchCalibrationConfig() BatchCalibrationConfig {
	return BatchCalibrationConfig{
		Matches:          100,
		Threshold:        2.2,
		HomeStrength:     55,
		AwayStrength:     55,
		HomeEffort:       50,
		AwayEffort:       50,
		HomeOffsideLevel: 50,
		AwayOffsideLevel: 50,
	}
}

// RunBatchCalibration executes 90 open-play ticks per match. Set pieces,
// discipline, injuries and economy side effects are outside this calibration
// mode; goal generation and lane gates are the production Go resolver.
func RunBatchCalibration(config BatchCalibrationConfig) (BatchCalibrationResult, error) {
	if err := resolveCalibrationSlots(&config); err != nil {
		return BatchCalibrationResult{}, fmt.Errorf("resolve calibration rosters: %w", err)
	}
	if err := validateBatchCalibrationConfig(config); err != nil {
		return BatchCalibrationResult{}, err
	}

	rand.Seed(config.Seed)
	// Dedicated *rand.Rand for resolveThreePhaseCore (SIP-0286 per-fixture RNG
	// isolation): live matches use fixtureRand(fixtureID); calibration keeps its
	// own deterministic source, seeded the same way as the global one above, so
	// Seed still reproduces a batch run.
	calibRNG := rand.New(rand.NewSource(config.Seed))
	// SIP-0269 step 4 leg B: DisableDepthFactor reproduces version 2.2.0's pre-depth aggregation
	// (nil department/lane maps — see evaluateStrengthProfileV2WithDepth's own doc comment) so the
	// SAME rosters can be run twice, factor-ON vs factor-OFF, isolating the depth factor's own
	// effect from everything else in the resolver.
	version := strengthProfileV2Config.Version
	deptDepth := strengthProfileV2Config.DepthFactorDepartment
	laneDepth := strengthProfileV2Config.DepthFactorLane
	if config.DisableDepthFactor {
		version = "2.2.0"
		deptDepth = nil
		laneDepth = nil
	}
	var homeStrength, awayStrength tickStrength
	var homeProfile, awayProfile strengthProfileV2
	if len(config.HomeSlots) > 0 {
		homeProfile = evaluateStrengthProfileV2WithDepth(config.HomeSlots, true, "balanced", version, deptDepth, laneDepth)
		homeStrength = tickStrengthFromStrengthProfileV2(homeProfile)
	} else {
		homeProfile = calibrationStrengthProfile(config.HomeStrength)
		homeStrength = calibrationTickStrength(config.HomeStrength)
	}
	if len(config.AwaySlots) > 0 {
		awayProfile = evaluateStrengthProfileV2WithDepth(config.AwaySlots, true, "balanced", version, deptDepth, laneDepth)
		awayStrength = tickStrengthFromStrengthProfileV2(awayProfile)
	} else {
		awayProfile = calibrationStrengthProfile(config.AwayStrength)
		awayStrength = calibrationTickStrength(config.AwayStrength)
	}
	homeTactics := calibrationTactics(config.HomeTactic, config.HomeTacticLevel, config.HomeOffside, config.HomeOffsideLevel)
	awayTactics := calibrationTactics(config.AwayTactic, config.AwayTacticLevel, config.AwayOffside, config.AwayOffsideLevel)
	if config.Weather != "" {
		code := NormalizeWeatherCode(config.Weather)
		applyWeatherToTactics(&homeTactics, code, config.HomeHeatedPitch)
		applyWeatherToTactics(&awayTactics, code, false)
	}

	result := BatchCalibrationResult{
		Engine:             "go",
		Mode:               "three_phase_lane_open_play",
		Config:             config,
		LaneSelections:     map[string]int{"l": 0, "c": 0, "r": 0},
		LanePercent:        map[string]float64{"l": 0, "c": 0, "r": 0},
		HomeLaneSelections: map[string]int{"l": 0, "c": 0, "r": 0},
		AwayLaneSelections: map[string]int{"l": 0, "c": 0, "r": 0},
		HomeLanePercent:    map[string]float64{"l": 0, "c": 0, "r": 0},
		AwayLanePercent:    map[string]float64{"l": 0, "c": 0, "r": 0},
		Scorelines:         map[string]int{},
	}

	runTicks := func(ticks int, homeGoals, awayGoals *int) {
		for tick := 0; tick < ticks; tick++ {
			phase := resolveThreePhaseCore(
				calibRNG,
				calibRNG.Float64()*100.0,
				config.Threshold,
				homeStrength,
				awayStrength,
				&homeProfile,
				&awayProfile,
				homeTactics,
				awayTactics,
				1.0,
				1.0,
				1.0,
				1.0,
				config.HomeEffort,
				config.AwayEffort,
				1.0,
				1.0,
			)

			if phase.MidWinner != "" {
				result.ActionTicks++
			}
			if phase.AttackSuccess {
				result.AttackSuccesses++
				result.Shots++
			}
			if phase.AttackLane != "" {
				result.LaneSelections[phase.AttackLane]++
				if phase.AttackSide == "home" {
					result.HomeLaneSelections[phase.AttackLane]++
				} else if phase.AttackSide == "away" {
					result.AwayLaneSelections[phase.AttackLane]++
				}
			}
			switch phase.Branch {
			case "goal_home":
				*homeGoals++
			case "goal_away":
				*awayGoals++
			}
		}
	}

	homeTakers, awayTakers, homeKeeper, awayKeeper := calibrationShootoutLineups()
	for match := 0; match < config.Matches; match++ {
		homeGoals, awayGoals := 0, 0
		runTicks(90, &homeGoals, &awayGoals)

		winner := ""
		if !config.Decisive || homeGoals != awayGoals {
			result.RegulationDecisions++
		} else {
			result.ExtraTimeMatches++
			runTicks(30, &homeGoals, &awayGoals)
			if homeGoals != awayGoals {
				result.ExtraTimeDecisions++
			} else {
				result.Shootouts++
				firstSide := "home"
				if match%2 == 1 {
					firstSide = "away"
				}
				kicks, homePens, awayPens := simulateShootoutSequence(
					match+1, homeTakers, awayTakers, homeKeeper, awayKeeper, firstSide,
				)
				result.ShootoutKicks += len(kicks)
				if len(kicks) > result.MaxShootoutKicks {
					result.MaxShootoutKicks = len(kicks)
				}
				result.PhaseErrors += validateCalibrationShootout(kicks, firstSide, homePens, awayPens)
				if homePens > awayPens {
					winner = "home"
					result.ShootoutHomeWins++
				} else if awayPens > homePens {
					winner = "away"
					result.ShootoutAwayWins++
				} else {
					result.PhaseErrors++
				}
			}
		}

		result.HomeGoals += homeGoals
		result.AwayGoals += awayGoals
		total := homeGoals + awayGoals
		if total > result.MaxGoals {
			result.MaxGoals = total
		}
		if homeGoals == 0 && awayGoals == 0 {
			result.NilNil++
		}
		if total >= 6 {
			result.SixPlus++
		}
		margin := homeGoals - awayGoals
		if margin < 0 {
			margin = -margin
		}
		if margin >= 5 {
			result.MarginFivePlus++
		}
		switch {
		case winner == "home":
			result.HomeWins++
		case winner == "away":
			result.AwayWins++
		case homeGoals > awayGoals:
			result.HomeWins++
		case awayGoals > homeGoals:
			result.AwayWins++
		default:
			result.Draws++
		}
		result.Scorelines[fmt.Sprintf("%d-%d", homeGoals, awayGoals)]++
	}
	if config.Decisive {
		if result.RegulationDecisions+result.ExtraTimeMatches != config.Matches {
			result.PhaseErrors++
		}
		if result.ExtraTimeDecisions+result.Shootouts != result.ExtraTimeMatches {
			result.PhaseErrors++
		}
		if result.HomeWins+result.AwayWins != config.Matches || result.Draws != 0 {
			result.PhaseErrors++
		}
	}

	result.TotalGoals = result.HomeGoals + result.AwayGoals
	matches := float64(config.Matches)
	result.AverageGoals = roundCalibration(float64(result.TotalGoals) / matches)
	result.AverageHomeGoals = roundCalibration(float64(result.HomeGoals) / matches)
	result.AverageAwayGoals = roundCalibration(float64(result.AwayGoals) / matches)
	result.HomeWinPercent = roundCalibration(float64(result.HomeWins) * 100 / matches)
	result.DrawPercent = roundCalibration(float64(result.Draws) * 100 / matches)
	result.AwayWinPercent = roundCalibration(float64(result.AwayWins) * 100 / matches)
	result.NilNilPercent = roundCalibration(float64(result.NilNil) * 100 / matches)
	result.SixPlusPercent = roundCalibration(float64(result.SixPlus) * 100 / matches)
	result.MarginFivePercent = roundCalibration(float64(result.MarginFivePlus) * 100 / matches)

	totalLanes := result.LaneSelections["l"] + result.LaneSelections["c"] + result.LaneSelections["r"]
	if totalLanes > 0 {
		for _, lane := range []string{"l", "c", "r"} {
			result.LanePercent[lane] = roundCalibration(float64(result.LaneSelections[lane]) * 100 / float64(totalLanes))
		}
	}
	populateLanePercent(result.HomeLaneSelections, result.HomeLanePercent)
	populateLanePercent(result.AwayLaneSelections, result.AwayLanePercent)

	if result.PhaseErrors > 0 {
		return result, fmt.Errorf("decisive lifecycle produced %d phase error(s)", result.PhaseErrors)
	}
	return result, nil
}

func calibrationShootoutLineups() ([]lineupPlayer, []lineupPlayer, lineupPlayer, lineupPlayer) {
	home := make([]lineupPlayer, 0, 10)
	away := make([]lineupPlayer, 0, 10)
	for i := 1; i <= 10; i++ {
		home = append(home, lineupPlayer{ID: 100 + i, Name: fmt.Sprintf("Home Player %d", i), SkillTR: 55, SkillTC: 55, SkillCP: 55, Experience: 50})
		away = append(away, lineupPlayer{ID: 200 + i, Name: fmt.Sprintf("Away Player %d", i), SkillTR: 55, SkillTC: 55, SkillCP: 55, Experience: 50})
	}
	return home, away,
		lineupPlayer{ID: 100, Name: "Home Keeper", SkillPO: 55},
		lineupPlayer{ID: 200, Name: "Away Keeper", SkillPO: 55}
}

func validateCalibrationShootout(kicks []shootoutKick, firstSide string, homePens, awayPens int) int {
	errors := 0
	if len(kicks) == 0 || homePens == awayPens {
		errors++
	}
	for i, kick := range kicks {
		wantSide := firstSide
		if i%2 == 1 {
			wantSide = oppositeSide(firstSide)
		}
		if kick.Sequence != i+1 || kick.Side != wantSide || kick.Taker.ID == 0 || kick.Taker.Name == "" || kick.Keeper.ID == 0 || kick.Keeper.Name == "" {
			errors++
		}
		if kick.Outcome != "goal" && kick.Outcome != "saved" && kick.Outcome != "missed" {
			errors++
		}
	}
	return errors
}

func populateLanePercent(selections map[string]int, percentages map[string]float64) {
	total := selections["l"] + selections["c"] + selections["r"]
	if total <= 0 {
		return
	}
	for _, lane := range []string{"l", "c", "r"} {
		percentages[lane] = roundCalibration(float64(selections[lane]) * 100 / float64(total))
	}
}

func validateBatchCalibrationConfig(config BatchCalibrationConfig) error {
	if config.Matches < 100 {
		return fmt.Errorf("matches must be at least 100")
	}
	if config.Threshold <= 0 {
		return fmt.Errorf("threshold must be greater than zero")
	}
	if len(config.HomeSlots) == 0 && (config.HomeStrength < 1 || config.HomeStrength > 99) {
		return fmt.Errorf("strength must be between 1 and 99")
	}
	if len(config.AwaySlots) == 0 && (config.AwayStrength < 1 || config.AwayStrength > 99) {
		return fmt.Errorf("strength must be between 1 and 99")
	}
	if config.HomeEffort < 0 || config.HomeEffort > 100 || config.AwayEffort < 0 || config.AwayEffort > 100 {
		return fmt.Errorf("effort must be between 0 and 100")
	}
	return nil
}

func calibrationTickStrength(score float64) tickStrength {
	return tickStrength{
		MidScore: score,
		AttScore: score,
		DefScore: score,
		ShotPow:  score,
		GKPow:    score,
		CrBonus:  score,
	}
}

func calibrationStrengthProfile(score float64) strengthProfileV2 {
	lanes := laneStrengthV2{L: score, C: score, R: score, Overall: score}
	return strengthProfileV2{
		Version:  strengthProfileV2Config.Version,
		Mode:     "live",
		Starters: 11,
		GK:       score,
		Def:      lanes,
		Mid:      lanes,
		Att:      lanes,
		Shot:     score,
		Cross:    score,
		Overall:  score,
	}
}

func calibrationTactics(tactic string, level float64, offside bool, offsideLevel float64) teamTactics {
	return teamTactics{
		TrainedTactic:     tactic,
		TrainedLevel:      clampFloat(level, 0, 100),
		Fuorigioco:        clampFloat(offsideLevel, 0, 100),
		OffsideTrapActive: offside,
	}
}

func roundCalibration(value float64) float64 {
	return float64(int(value*1000+0.5)) / 1000
}
