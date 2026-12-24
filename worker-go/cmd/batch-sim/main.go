package main

import (
	"encoding/json"
	"flag"
	"fmt"
	"os"
	"sort"
	"strconv"
	"strings"
	"time"

	"gold-manager-worker/engine"
)

func main() {
	defaults := engine.DefaultBatchCalibrationConfig()
	thresholdDefault := envFloat("GM_GOAL_THRESHOLD", defaults.Threshold)

	matches := flag.Int("matches", defaults.Matches, "number of matches (minimum 100)")
	threshold := flag.Float64("threshold", thresholdDefault, "GM_GOAL_THRESHOLD value to test")
	seed := flag.Int64("seed", 0, "random seed; 0 generates and prints a new seed")
	homeStrength := flag.Float64("home-strength", defaults.HomeStrength, "synthetic home strength (1-99)")
	awayStrength := flag.Float64("away-strength", defaults.AwayStrength, "synthetic away strength (1-99)")
	homeEffort := flag.Int("home-effort", defaults.HomeEffort, "home effort (0-100)")
	awayEffort := flag.Int("away-effort", defaults.AwayEffort, "away effort (0-100)")
	homeTactic := flag.String("home-tactic", "", "active home tactic")
	awayTactic := flag.String("away-tactic", "", "active away tactic")
	homeTacticLevel := flag.Float64("home-tactic-level", 0, "trained home tactic level (0-100)")
	awayTacticLevel := flag.Float64("away-tactic-level", 0, "trained away tactic level (0-100)")
	homeOffside := flag.Bool("home-offside", false, "enable home offside trap")
	awayOffside := flag.Bool("away-offside", false, "enable away offside trap")
	homeOffsideLevel := flag.Float64("home-offside-level", defaults.HomeOffsideLevel, "home offside training (0-100)")
	awayOffsideLevel := flag.Float64("away-offside-level", defaults.AwayOffsideLevel, "away offside training (0-100)")
	decisive := flag.Bool("decisive", false, "play tied matches through extra time and penalties")
	format := flag.String("format", "text", "output format: text or json")
	// SIP-0269 step 4: compare formations/rosters instead of a flat scalar strength, so the depth
	// factor (department/lane numerical superiority) actually reaches the simulated matches.
	homeFormation := flag.String("home-formation", "", "home department counts as DF-MF-FW (e.g. 4-3-3); GK is implicit")
	awayFormation := flag.String("away-formation", "", "away department counts as DF-MF-FW (e.g. 3-5-2); GK is implicit")
	homeFormationQuality := flag.Float64("home-formation-quality", 60, "uniform per-slot quality (1-99) for -home-formation")
	awayFormationQuality := flag.Float64("away-formation-quality", 60, "uniform per-slot quality (1-99) for -away-formation")
	rostersFile := flag.String("rosters-file", "resources/strength/calibration-rosters-v1.json", "JSON roster export read by -home-roster/-away-roster")
	homeRoster := flag.String("home-roster", "", "named roster from -rosters-file for the home side")
	awayRoster := flag.String("away-roster", "", "named roster from -rosters-file for the away side")
	disableDepthFactor := flag.Bool("disable-depth-factor", false, "reproduce the pre-SIP-0269 aggregation (2.2.0, no depth factor) — for A/B comparisons")
	// SIP-0315 phase 2: weather calibration.
	weather := flag.String("weather", "", "weather code: sunny, overcast, windy, rain, fog, cold (empty = neutral)")
	homeHeatedPitch := flag.Bool("home-heated-pitch", false, "home side plays on a heated pitch (halves cold/rain penalties)")
	flag.Parse()

	if *seed == 0 {
		*seed = time.Now().UnixNano()
	}
	homeFormationCounts, err := parseFormationCounts(*homeFormation)
	if err != nil {
		fmt.Fprintln(os.Stderr, "-home-formation:", err)
		os.Exit(2)
	}
	awayFormationCounts, err := parseFormationCounts(*awayFormation)
	if err != nil {
		fmt.Fprintln(os.Stderr, "-away-formation:", err)
		os.Exit(2)
	}
	config := engine.BatchCalibrationConfig{
		Matches:              *matches,
		Threshold:            *threshold,
		Seed:                 *seed,
		HomeStrength:         *homeStrength,
		AwayStrength:         *awayStrength,
		HomeEffort:           *homeEffort,
		AwayEffort:           *awayEffort,
		HomeTactic:           *homeTactic,
		AwayTactic:           *awayTactic,
		HomeTacticLevel:      *homeTacticLevel,
		AwayTacticLevel:      *awayTacticLevel,
		HomeOffside:          *homeOffside,
		AwayOffside:          *awayOffside,
		HomeOffsideLevel:     *homeOffsideLevel,
		AwayOffsideLevel:     *awayOffsideLevel,
		Decisive:             *decisive,
		HomeFormation:        homeFormationCounts,
		AwayFormation:        awayFormationCounts,
		HomeFormationQuality: *homeFormationQuality,
		AwayFormationQuality: *awayFormationQuality,
		RostersFile:          *rostersFile,
		HomeRosterName:       *homeRoster,
		AwayRosterName:       *awayRoster,
		DisableDepthFactor:   *disableDepthFactor,
		Weather:              *weather,
		HomeHeatedPitch:      *homeHeatedPitch,
	}

	result, err := engine.RunBatchCalibration(config)
	if err != nil {
		fmt.Fprintln(os.Stderr, "batch simulation failed:", err)
		os.Exit(2)
	}

	switch *format {
	case "json":
		encoder := json.NewEncoder(os.Stdout)
		encoder.SetEscapeHTML(false)
		if err := encoder.Encode(result); err != nil {
			fmt.Fprintln(os.Stderr, "cannot encode result:", err)
			os.Exit(1)
		}
	case "text":
		printText(result)
	default:
		fmt.Fprintln(os.Stderr, "format must be text or json")
		os.Exit(2)
	}
}

func printText(result engine.BatchCalibrationResult) {
	c := result.Config
	fmt.Printf("Go match calibration: %d matches, threshold %.3f, seed %d\n", c.Matches, c.Threshold, c.Seed)
	depthFactor := "on"
	if c.DisableDepthFactor {
		depthFactor = "off (2.2.0)"
	}
	fmt.Printf("Scenario: home %s vs away %s, effort %d/%d, depth factor %s\n", scenarioLabel(c.HomeFormation, c.HomeRosterName, c.HomeStrength), scenarioLabel(c.AwayFormation, c.AwayRosterName, c.AwayStrength), c.HomeEffort, c.AwayEffort, depthFactor)
	fmt.Printf("Goals: avg %.3f (home %.3f, away %.3f), max %d\n", result.AverageGoals, result.AverageHomeGoals, result.AverageAwayGoals, result.MaxGoals)
	fmt.Printf("Results: home %.1f%%, draws %.1f%%, away %.1f%%\n", result.HomeWinPercent, result.DrawPercent, result.AwayWinPercent)
	if c.Decisive {
		fmt.Printf("Decisive lifecycle: 90min=%d, extra-time=%d (decided=%d), shootouts=%d\n",
			result.RegulationDecisions, result.ExtraTimeMatches, result.ExtraTimeDecisions, result.Shootouts)
		fmt.Printf("Shootouts: home=%d away=%d kicks=%d max-kicks=%d phase-errors=%d\n",
			result.ShootoutHomeWins, result.ShootoutAwayWins, result.ShootoutKicks, result.MaxShootoutKicks, result.PhaseErrors)
	}
	fmt.Printf("Distribution: 0-0 %.1f%%, 6+ goals %.1f%%, margin 5+ %.1f%%\n", result.NilNilPercent, result.SixPlusPercent, result.MarginFivePercent)
	fmt.Printf("Gates: action ticks %d, attack successes/shots %d/%d\n", result.ActionTicks, result.AttackSuccesses, result.Shots)
	fmt.Printf("Lanes: L %.1f%%, C %.1f%%, R %.1f%%\n", result.LanePercent["l"], result.LanePercent["c"], result.LanePercent["r"])
	fmt.Printf("Home lanes: L %.1f%%, C %.1f%%, R %.1f%%\n", result.HomeLanePercent["l"], result.HomeLanePercent["c"], result.HomeLanePercent["r"])
	fmt.Printf("Away lanes: L %.1f%%, C %.1f%%, R %.1f%%\n", result.AwayLanePercent["l"], result.AwayLanePercent["c"], result.AwayLanePercent["r"])

	type scoreline struct {
		Score string
		Count int
	}
	scores := make([]scoreline, 0, len(result.Scorelines))
	for score, count := range result.Scorelines {
		scores = append(scores, scoreline{Score: score, Count: count})
	}
	sort.Slice(scores, func(i, j int) bool {
		if scores[i].Count == scores[j].Count {
			return scores[i].Score < scores[j].Score
		}
		return scores[i].Count > scores[j].Count
	})
	if len(scores) > 10 {
		scores = scores[:10]
	}
	fmt.Print("Top scorelines:")
	for _, item := range scores {
		fmt.Printf(" %s=%d", item.Score, item.Count)
	}
	fmt.Println()
}

// scenarioLabel favors the most specific source RunBatchCalibration actually used, mirroring its
// own precedence (roster > formation > flat scalar) purely for readable batch-sim output.
func scenarioLabel(formation map[string]int, rosterName string, strength float64) string {
	if rosterName != "" {
		return "roster:" + rosterName
	}
	if len(formation) > 0 {
		return fmt.Sprintf("formation(DF%d-MF%d-FW%d)", formation["DF"], formation["MF"], formation["FW"])
	}
	return fmt.Sprintf("%.1f", strength)
}

// parseFormationCounts turns "4-3-3" into {"DF":4,"MF":3,"FW":3} (GK is implicit, added by
// syntheticFormationSlots's caller inside the engine package). An empty string is not a formation —
// it means "use -home-strength/-away-strength instead", so it returns a nil map, not an error.
func parseFormationCounts(spec string) (map[string]int, error) {
	if spec == "" {
		return nil, nil
	}
	parts := strings.Split(spec, "-")
	if len(parts) != 3 {
		return nil, fmt.Errorf("want DF-MF-FW (e.g. 4-3-3), got %q", spec)
	}
	labels := [3]string{"DF", "MF", "FW"}
	counts := map[string]int{"GK": 1}
	total := 1
	for i, part := range parts {
		n, err := strconv.Atoi(strings.TrimSpace(part))
		if err != nil || n < 0 {
			return nil, fmt.Errorf("want DF-MF-FW as non-negative integers, got %q", spec)
		}
		counts[labels[i]] = n
		total += n
	}
	if total != 11 {
		return nil, fmt.Errorf("DF+MF+FW+1(GK) must total 11 players, got %d from %q", total, spec)
	}
	return counts, nil
}

func envFloat(name string, fallback float64) float64 {
	raw := os.Getenv(name)
	value, err := strconv.ParseFloat(raw, 64)
	if err != nil || value <= 0 {
		return fallback
	}
	return value
}
