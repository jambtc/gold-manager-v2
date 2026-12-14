package engine

import (
	"math"
	"strings"
)

type strengthV2Config struct {
	Version                    string
	ScoreMin                   float64
	ScoreMax                   float64
	EmptyDepartment            float64
	EmptyLaneFactor            float64
	OverallWeights             map[string]float64
	SkillWeights               map[string]map[string]float64
	RoleFit                    map[string]map[string]float64
	LaneFit                    map[string]float64
	LaneRoleFit                map[string]map[string]float64
	StyleFit                   map[string]map[string]float64
	LaneSelectionFloor         float64
	LaneSelectionCap           float64
	LaneWingFocusWeight        float64
	LaneCentralFocusWeight     float64
	ReadinessFloor             map[string]float64
	ReadinessWeight            map[string]float64
	QuadrantInputCap           float64
	CellInputCap               float64
	ExperienceScale            float64
	OccupancyDivisor           float64
	StaffTechnicalCap          float64
	StaffTechnicalCoefficients map[string]map[string]float64
	StaffStyleGate             map[string]map[string]float64
	DepthFactorDepartment      map[string]strengthV2DepthParams
	DepthFactorLane            map[string]strengthV2DepthParams
}

// strengthV2DepthParams are the F_d(n) = clamp((n/reference)^alpha, min, max) coefficients for one
// department or lane group (SIP-0269). F(reference) = 1 regardless of alpha.
type strengthV2DepthParams struct {
	Reference float64
	Alpha     float64
	Min       float64
	Max       float64
}

// strengthV2DepthDetail is the SIP-0269 diagnostic breakdown for one department or lane: the raw
// occupant count, its quality (plain average, pre-factor), the depth factor applied, and the
// resulting effective value that def/mid/att/overall actually consume.
type strengthV2DepthDetail struct {
	Count     int     `json:"count"`
	Quality   float64 `json:"quality"`
	Factor    float64 `json:"depth_factor"`
	Effective float64 `json:"effective"`
}

type strengthV2DepthLanes struct {
	L strengthV2DepthDetail `json:"l"`
	C strengthV2DepthDetail `json:"c"`
	R strengthV2DepthDetail `json:"r"`
}

type strengthV2DepthReport struct {
	Count     int                  `json:"count"`
	Quality   float64              `json:"quality"`
	Factor    float64              `json:"depth_factor"`
	Effective float64              `json:"effective"`
	Lanes     strengthV2DepthLanes `json:"lanes"`
}

type strengthV2Slot struct {
	PlayerRole    string
	ExpectedRole  string
	Lane          string
	Foot          string
	Skills        map[string]float64
	Form          float64
	Freshness     float64
	Condition     float64
	QuadrantBonus float64
	CellBonus     float64
}

type laneStrengthV2 struct {
	L       float64 `json:"l"`
	C       float64 `json:"c"`
	R       float64 `json:"r"`
	Overall float64 `json:"overall"`
}

type strengthProfileV2 struct {
	Version  string                 `json:"version"`
	Mode     string                 `json:"mode"`
	Starters int                    `json:"starters"`
	GK       float64                `json:"gk"`
	Def      laneStrengthV2         `json:"def"`
	Mid      laneStrengthV2         `json:"mid"`
	Att      laneStrengthV2         `json:"att"`
	Shot     float64                `json:"shot"`
	Cross    float64                `json:"cross"`
	Overall  float64                `json:"overall"`
	Staff    strengthV2StaffProfile `json:"staff"`
	// SIP-0269 diagnostic breakdown — GK never gets an entry (depth factor is out of scope for it).
	Depth struct {
		Def strengthV2DepthReport `json:"def"`
		Mid strengthV2DepthReport `json:"mid"`
		Att strengthV2DepthReport `json:"att"`
	} `json:"depth"`
}

// evaluateStrengthProfileV2 scores a lineup with the neutral match style.
// Mirrors the PHP default parameter, so the two stay signature-compatible.
func evaluateStrengthProfileV2(slots []strengthV2Slot, live bool, staffProfiles ...strengthV2StaffProfile) strengthProfileV2 {
	return evaluateStrengthProfileV2WithStyle(slots, live, "balanced", staffProfiles...)
}

// evaluateStrengthProfileV2WithStyle applies the chosen match style: it trades one
// department for another (SIP-0215). No gate reads formation.tactic, so applying it here is
// the single application the ownership rule demands.
func evaluateStrengthProfileV2WithStyle(slots []strengthV2Slot, live bool, style string, staffProfiles ...strengthV2StaffProfile) strengthProfileV2 {
	return evaluateStrengthProfileV2WithDepth(
		slots, live, style, strengthProfileV2Config.Version,
		strengthProfileV2Config.DepthFactorDepartment, strengthProfileV2Config.DepthFactorLane,
		staffProfiles...,
	)
}

// The kickoff contract selects the depth parameters for every subsequent live tick.
// Version 2.2.0 passes nil maps, reproducing its pre-depth aggregation exactly.
func evaluateStrengthProfileV2WithDepth(
	slots []strengthV2Slot, live bool, style, version string,
	departmentDepth, laneDepth map[string]strengthV2DepthParams,
	staffProfiles ...strengthV2StaffProfile,
) strengthProfileV2 {
	staff := strengthV2StaffProfileFromRows(nil)
	if len(staffProfiles) > 0 {
		staff = normalizeStrengthV2StaffProfile(staffProfiles[0])
	}
	departmentScores := map[string][]float64{"GK": {}, "DF": {}, "MF": {}, "FW": {}}
	laneScores := map[string]map[string][]float64{
		"DF": {"L": {}, "C": {}, "R": {}},
		"MF": {"L": {}, "C": {}, "R": {}},
		"FW": {"L": {}, "C": {}, "R": {}},
	}
	shotScores := []float64{}
	crossScores := []float64{}
	starters := 0

	for _, slot := range slots {
		expectedRole := strings.ToUpper(slot.ExpectedRole)
		if _, ok := departmentScores[expectedRole]; !ok {
			continue
		}
		playerRole := strings.ToUpper(slot.PlayerRole)
		lane := strings.ToUpper(slot.Lane)
		if lane != "L" && lane != "C" && lane != "R" {
			lane = "C"
		}
		roleFit := strengthV2RoleFit(expectedRole, playerRole)
		laneFit := strengthV2LaneFit(lane, slot.Foot, playerRole)
		laneRoleFit := strengthV2LaneRoleFit(lane, playerRole)
		styleFit := strengthV2StyleFit(style, expectedRole)
		experience := strengthV2ExperienceBonus(slot)
		readiness := 1.0
		if live {
			readiness = strengthV2Readiness(slot)
		}
		staffMultiplier := 1.0 + staff.TechnicalPercent[expectedRole]/100.0

		base := strengthV2WeightedSkill(expectedRole, slot.Skills)
		score := strengthV2Clamp(((base * roleFit * laneFit * laneRoleFit) + experience) * staffMultiplier * readiness * styleFit)
		departmentScores[expectedRole] = append(departmentScores[expectedRole], score)
		if expectedRole != "GK" {
			laneScores[expectedRole][lane] = append(laneScores[expectedRole][lane], score)
		}

		if expectedRole == "MF" || expectedRole == "FW" {
			shot := strengthV2WeightedSkill("SHOT", slot.Skills)
			shotScores = append(shotScores, strengthV2Clamp(((shot*roleFit*laneFit*laneRoleFit)+experience)*staffMultiplier*readiness*styleFit))
			cross := strengthV2WeightedSkill("CROSS", slot.Skills)
			crossScores = append(crossScores, strengthV2Clamp(((cross*roleFit*laneFit*laneRoleFit)+experience)*staffMultiplier*readiness*styleFit))
		}
		starters++
	}

	// SIP-0269: quality (Q, plain average) and depth (F, numerical-superiority factor) are two
	// separate views of the same occupants, multiplied once into the effective value (E) that
	// def/mid/att/overall consume. GK stays a pure average — no depth factor exists for it.
	departments := map[string]float64{}
	departmentRaw := map[string]strengthV2RawDepth{}
	for _, role := range []string{"GK", "DF", "MF", "FW"} {
		n := len(departmentScores[role])
		quality := strengthV2Average(departmentScores[role], strengthProfileV2Config.EmptyDepartment)
		if role == "GK" || n == 0 {
			// n=0 keeps the explicit empty-department fallback untouched (no power applied).
			departments[role] = quality
			departmentRaw[role] = strengthV2RawDepth{Count: n, Quality: quality, Factor: 1.0, Effective: quality}
			continue
		}
		factor := strengthV2DepthFactor(departmentDepth, role, n)
		effective := strengthV2Clamp(quality * factor)
		departments[role] = effective
		departmentRaw[role] = strengthV2RawDepth{Count: n, Quality: quality, Factor: factor, Effective: effective}
	}

	profile := strengthProfileV2{
		Version:  version,
		Mode:     "base",
		Starters: starters,
		GK:       strengthV2Round(departments["GK"]),
		Staff:    staff,
	}
	if live {
		profile.Mode = "live"
	}
	var defLanesRaw, midLanesRaw, attLanesRaw map[string]strengthV2RawDepth
	profile.Def, defLanesRaw = strengthV2LanesWithDepth(laneScores["DF"], departmentRaw["DF"].Quality, departments["DF"], laneDepth)
	profile.Mid, midLanesRaw = strengthV2LanesWithDepth(laneScores["MF"], departmentRaw["MF"].Quality, departments["MF"], laneDepth)
	profile.Att, attLanesRaw = strengthV2LanesWithDepth(laneScores["FW"], departmentRaw["FW"].Quality, departments["FW"], laneDepth)
	profile.Depth.Def = strengthV2BuildDepthReport(departmentRaw["DF"], defLanesRaw)
	profile.Depth.Mid = strengthV2BuildDepthReport(departmentRaw["MF"], midLanesRaw)
	profile.Depth.Att = strengthV2BuildDepthReport(departmentRaw["FW"], attLanesRaw)
	profile.Shot = strengthV2Round(strengthV2Max(shotScores, departments["FW"]))
	profile.Cross = strengthV2Round(strengthV2Average(crossScores, strengthProfileV2Config.EmptyDepartment))

	weighted := 0.0
	for role, weight := range strengthProfileV2Config.OverallWeights {
		weighted += departments[role] * weight
	}
	occupancy := clampFloat(float64(starters)/strengthProfileV2Config.OccupancyDivisor, 0, 1)
	profile.Overall = strengthV2Round(weighted * occupancy)
	return profile
}

// strengthV2RawDepth carries UNROUNDED intermediate values (SIP-0269): rounding happens only once,
// when building the public strengthV2DepthDetail/strengthV2DepthReport for output.
type strengthV2RawDepth struct {
	Count     int
	Quality   float64
	Factor    float64
	Effective float64
}

// strengthV2DepthFactor computes F_d(n) = clamp((n/reference)^alpha, min, max). Missing config or
// n<=0 is a neutral no-op factor of 1.0, never a crash — this is a diagnostic/balance lever, not a
// required contract field.
func strengthV2DepthFactor(cfg map[string]strengthV2DepthParams, key string, n int) float64 {
	if n <= 0 {
		return 1.0
	}
	params, ok := cfg[key]
	if !ok || params.Reference <= 0 {
		return 1.0
	}
	factor := math.Pow(float64(n)/params.Reference, params.Alpha)
	if factor < params.Min {
		factor = params.Min
	}
	if factor > params.Max {
		factor = params.Max
	}
	return factor
}

// strengthV2LanesWithDepth mirrors PHP's lane loop: lane quality/depth come from the lane's OWN raw
// scores, never derived from the department's effective value or multiplied by its factor — two
// views of the same occupants consumed by different gates, not compounding modifiers (SIP-0269).
// The empty-lane fallback derives from the department's QUALITY (pre-factor), not its effective
// value: an empty lane has no occupants of its own, so it must not inherit a numerical bonus nobody
// is actually providing.
func strengthV2LanesWithDepth(scores map[string][]float64, departmentQuality, departmentEffective float64, laneDepth map[string]strengthV2DepthParams) (laneStrengthV2, map[string]strengthV2RawDepth) {
	fallback := strengthV2Clamp(departmentQuality * strengthProfileV2Config.EmptyLaneFactor)
	laneOut := laneStrengthV2{Overall: strengthV2Round(departmentEffective)}
	raw := map[string]strengthV2RawDepth{}
	for _, lane := range []string{"L", "C", "R"} {
		values := scores[lane]
		n := len(values)
		group := "lateral"
		if lane == "C" {
			group = "center"
		}
		var quality, factor, effective float64
		if n == 0 {
			quality, factor, effective = fallback, 1.0, fallback
		} else {
			quality = strengthV2Average(values, fallback)
			factor = strengthV2DepthFactor(laneDepth, group, n)
			effective = strengthV2Clamp(quality * factor)
		}
		raw[lane] = strengthV2RawDepth{Count: n, Quality: quality, Factor: factor, Effective: effective}
		switch lane {
		case "L":
			laneOut.L = strengthV2Round(effective)
		case "C":
			laneOut.C = strengthV2Round(effective)
		case "R":
			laneOut.R = strengthV2Round(effective)
		}
	}
	return laneOut, raw
}

func strengthV2BuildDepthReport(department strengthV2RawDepth, lanes map[string]strengthV2RawDepth) strengthV2DepthReport {
	round := func(r strengthV2RawDepth) strengthV2DepthDetail {
		return strengthV2DepthDetail{
			Count: r.Count, Quality: strengthV2Round(r.Quality),
			Factor: strengthV2Round(r.Factor), Effective: strengthV2Round(r.Effective),
		}
	}
	return strengthV2DepthReport{
		Count: department.Count, Quality: strengthV2Round(department.Quality),
		Factor: strengthV2Round(department.Factor), Effective: strengthV2Round(department.Effective),
		Lanes: strengthV2DepthLanes{L: round(lanes["L"]), C: round(lanes["C"]), R: round(lanes["R"])},
	}
}

func strengthV2WeightedSkill(component string, skills map[string]float64) float64 {
	score := 0.0
	for skill, weight := range strengthProfileV2Config.SkillWeights[component] {
		score += skills[skill] * weight
	}
	return score
}

func strengthV2RoleFit(expectedRole, playerRole string) float64 {
	if value, ok := strengthProfileV2Config.RoleFit[expectedRole][playerRole]; ok {
		return value
	}
	return 0.70
}

// strengthV2LaneRoleFit is how well a ROLE suits a lane, foot aside. Without it a winger
// was strictly dominated: a cell's expected role comes from its row alone, so a wing cell
// asked for a forward and a real forward outscored the winger even out on the flank.
func strengthV2StyleFit(style, expectedRole string) float64 {
	if style == "" {
		style = "balanced"
	}
	if value, ok := strengthProfileV2Config.StyleFit[style][expectedRole]; ok {
		return value
	}
	return 1.0
}

func strengthV2LaneRoleFit(lane, playerRole string) float64 {
	group := "lateral"
	if lane == "C" {
		group = "center"
	}
	if value, ok := strengthProfileV2Config.LaneRoleFit[group][playerRole]; ok {
		return value
	}
	return 1.0
}

func strengthV2LaneFit(lane, foot, playerRole string) float64 {
	foot = strings.ToUpper(strings.TrimSpace(foot))
	if foot != "L" && foot != "R" && foot != "LR" {
		panic("StrengthProfile v2 requires foot L, R or LR")
	}
	if lane == "C" {
		return strengthProfileV2Config.LaneFit["center"]
	}
	if foot == "LR" {
		return strengthProfileV2Config.LaneFit["two_footed"]
	}
	matching := (lane == "L" && foot == "L") || (lane == "R" && foot == "R")
	if matching {
		return strengthProfileV2Config.LaneFit["matching_foot"]
	}
	if playerRole == "WG" {
		return strengthProfileV2Config.LaneFit["inverted_winger"]
	}
	return strengthProfileV2Config.LaneFit["wrong_foot"]
}

func strengthV2ExperienceBonus(slot strengthV2Slot) float64 {
	quadrant := clampFloat(slot.QuadrantBonus, 0, strengthProfileV2Config.QuadrantInputCap)
	cell := clampFloat(slot.CellBonus, 0, strengthProfileV2Config.CellInputCap)
	return (quadrant + cell) * strengthProfileV2Config.ExperienceScale
}

func strengthV2Readiness(slot strengthV2Slot) float64 {
	values := map[string]float64{
		"form":      slot.Form,
		"freshness": slot.Freshness,
		"condition": slot.Condition,
	}
	result := 1.0
	for _, key := range []string{"form", "freshness", "condition"} {
		value := clampFloat(values[key], 0, 100) / 100.0
		result *= strengthProfileV2Config.ReadinessFloor[key] + value*strengthProfileV2Config.ReadinessWeight[key]
	}
	return result
}

func strengthV2Average(values []float64, fallback float64) float64 {
	if len(values) == 0 {
		return fallback
	}
	total := 0.0
	for _, value := range values {
		total += value
	}
	return total / float64(len(values))
}

func strengthV2Max(values []float64, fallback float64) float64 {
	if len(values) == 0 {
		return fallback
	}
	result := values[0]
	for _, value := range values[1:] {
		if value > result {
			result = value
		}
	}
	return result
}

func strengthV2Clamp(value float64) float64 {
	return clampFloat(value, strengthProfileV2Config.ScoreMin, strengthProfileV2Config.ScoreMax)
}

func strengthV2Round(value float64) float64 {
	return math.Round(value*1_000_000) / 1_000_000
}
