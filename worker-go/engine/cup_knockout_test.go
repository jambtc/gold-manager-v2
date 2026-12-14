package engine

import "testing"

func TestShootoutIsDeterministicAlternatingAndProducesWinner(t *testing.T) {
	home := []lineupPlayer{
		{ID: 11, Name: "Home One", SkillTR: 80, SkillTC: 70, SkillCP: 75, Experience: 60},
		{ID: 12, Name: "Home Two", SkillTR: 65, SkillTC: 62, SkillCP: 58, Experience: 40},
	}
	away := []lineupPlayer{
		{ID: 21, Name: "Away One", SkillTR: 78, SkillTC: 72, SkillCP: 70, Experience: 55},
		{ID: 22, Name: "Away Two", SkillTR: 60, SkillTC: 64, SkillCP: 55, Experience: 35},
	}
	homeGK := lineupPlayer{ID: 1, Name: "Home Keeper", SkillPO: 72, Reflexes: 2}
	awayGK := lineupPlayer{ID: 2, Name: "Away Keeper", SkillPO: 68, Reflexes: 1}

	kicksA, homeA, awayA := simulateShootoutSequence(6752, home, away, homeGK, awayGK, "away")
	kicksB, homeB, awayB := simulateShootoutSequence(6752, home, away, homeGK, awayGK, "away")
	if homeA != homeB || awayA != awayB || len(kicksA) != len(kicksB) {
		t.Fatalf("shootout changed across retries: %d-%d/%d vs %d-%d/%d", homeA, awayA, len(kicksA), homeB, awayB, len(kicksB))
	}
	if homeA == awayA {
		t.Fatalf("shootout remained tied: %d-%d", homeA, awayA)
	}
	for i, kick := range kicksA {
		wantSide := "away"
		if i%2 == 1 {
			wantSide = "home"
		}
		if kick.Side != wantSide {
			t.Fatalf("kick %d side = %s; want %s", i+1, kick.Side, wantSide)
		}
		if kick.Taker.ID == 0 || kick.Taker.Name == "" || kick.Keeper.ID == 0 || kick.Keeper.Name == "" {
			t.Fatalf("kick %d lacks real taker/keeper: %#v", i+1, kick)
		}
		if kick.Outcome != kicksB[i].Outcome || kick.Taker.ID != kicksB[i].Taker.ID {
			t.Fatalf("kick %d changed across retries", i+1)
		}
	}
}

func TestShootoutAdvancesAnnouncementAndOutcomeOnSeparateTicks(t *testing.T) {
	const kicks = 5
	for progress := 0; progress < kicks*2; progress++ {
		step := nextShootoutTickStep(progress, kicks)
		if step.Complete {
			t.Fatalf("progress %d completed before all kicks", progress)
		}
		if step.KickIndex != progress/2 {
			t.Fatalf("progress %d kick index = %d", progress, step.KickIndex)
		}
		wantAnnouncement := progress%2 == 0
		if step.Announce != wantAnnouncement {
			t.Fatalf("progress %d announce = %v; want %v", progress, step.Announce, wantAnnouncement)
		}
	}
	if step := nextShootoutTickStep(kicks*2, kicks); !step.Complete {
		t.Fatal("shootout must complete only after final outcome tick")
	}
}

func TestShootoutSuddenDeathRequiresBothTeamsToTakeTheirKick(t *testing.T) {
	cases := []struct {
		name                             string
		home, away, homeTaken, awayTaken int
		decided                          bool
	}{
		{"initial phase unreachable lead", 4, 1, 4, 3, true},
		{"initial phase still reachable", 3, 1, 4, 3, false},
		{"five kicks each with winner", 4, 3, 5, 5, true},
		{"home scores first sudden death kick", 4, 3, 6, 5, false},
		{"away scores first sudden death kick", 3, 4, 5, 6, false},
		{"completed sudden death round with winner", 4, 3, 6, 6, true},
		{"completed sudden death round still tied", 4, 4, 6, 6, false},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			if got := shootoutIsDecided(tc.home, tc.away, tc.homeTaken, tc.awayTaken); got != tc.decided {
				t.Fatalf("shootoutIsDecided(%d-%d, taken %d-%d) = %v; want %v", tc.home, tc.away, tc.homeTaken, tc.awayTaken, got, tc.decided)
			}
		})
	}
}

func TestShootoutChanceIgnoresMatchStyleAndEffort(t *testing.T) {
	taker := lineupPlayer{SkillTR: 80, SkillTC: 70, SkillCP: 75, Experience: 60, Composure: 2, SetPieceTalent: 2}
	keeper := lineupPlayer{SkillPO: 72, Reflexes: 2}
	first := shootoutGoalChance(taker, keeper)
	second := shootoutGoalChance(taker, keeper)
	if first != second {
		t.Fatalf("individual shootout chance changed without player attribute changes: %.4f != %.4f", first, second)
	}
}

func TestCompetitionRequiresWinner(t *testing.T) {
	cases := []struct {
		name            string
		competitionType string
		playToPenalties int
		requiresWinner  bool
	}{
		{"cup", "cup", 0, true},
		{"regular friendly", "friendly", 0, false},
		{"decisive friendly", "friendly", 1, true},
		{"league", "league", 1, false},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			if got := competitionRequiresWinner(tc.competitionType, tc.playToPenalties); got != tc.requiresWinner {
				t.Fatalf("competitionRequiresWinner(%q, %d) = %v; want %v", tc.competitionType, tc.playToPenalties, got, tc.requiresWinner)
			}
		})
	}
}

func TestExtraTimeUsesTwoFifteenMinutePeriods(t *testing.T) {
	if shouldEnterExtraTimeBreak(phaseExtraTimeFirst, 104) {
		t.Fatal("first extra-time period must continue through minute 104")
	}
	if !shouldEnterExtraTimeBreak(phaseExtraTimeFirst, 105) {
		t.Fatal("first extra-time period must stop at minute 105")
	}
	if shouldEnterExtraTimeBreak(phaseExtraTimeSecond, 105) {
		t.Fatal("second extra-time period must not re-enter the 105-minute break")
	}
	for _, phase := range []string{phaseExtraTimeFirst, phaseExtraTimeBreak, phaseExtraTimeSecond, phaseShootoutWait} {
		if got := matchMinuteLimit(phase); got != 120 {
			t.Fatalf("matchMinuteLimit(%s) = %d; want 120", phase, got)
		}
	}
	if got := matchMinuteLimit("SECOND_HALF"); got != 90 {
		t.Fatalf("regulation limit = %d; want 90", got)
	}
}

func TestExtraTimeAndShootoutPauseConfig(t *testing.T) {
	t.Setenv("GM_EXTRA_TIME_PAUSE_TICKS", "4")
	t.Setenv("GM_SHOOTOUT_PAUSE_TICKS", "5")
	if got := extraTimePauseTicks(); got != 4 {
		t.Fatalf("extra-time pause = %d; want 4", got)
	}
	if got := shootoutPauseTicks(); got != 5 {
		t.Fatalf("shootout pause = %d; want 5", got)
	}
}

func TestOnlyLeagueAffectsLeagueStandings(t *testing.T) {
	for _, competitionType := range []string{"cup", "playoff", "friendly", "youth", "admin_test"} {
		if competitionAffectsLeagueStandings(competitionType) {
			t.Fatalf("%s must not affect league standings", competitionType)
		}
	}
	if !competitionAffectsLeagueStandings("league") {
		t.Fatal("league must affect league standings")
	}
}

func TestCupServesOfficialSuspensions(t *testing.T) {
	if !competitionServesSuspensions("cup") {
		t.Fatal("cup must serve official suspensions")
	}
	if competitionServesSuspensions("friendly") {
		t.Fatal("friendly must not serve suspensions")
	}
}
