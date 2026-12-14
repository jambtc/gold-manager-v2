<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PostMatchAnalysisService;

/**
 * SIP-0211 Part A: the deterministic post-match summary and its tier gating.
 */
final class PostMatchAnalysisTest extends \Codeception\Test\Unit
{
    public function testAmbientCommentaryIsNotAWonDuelOrAnAttack(): void
    {
        $events = [];
        for ($i = 0; $i < 46; $i++) {
            $events[] = ['minute' => $i + 1, 'type' => 'midfield_duel', 'team_side' => 'away',
                'detail' => '{"attack_lane_source":"ambient"}'];
        }
        $events[] = ['minute' => 50, 'type' => 'attack_attempt', 'team_side' => 'away', 'detail' => '{"attack_lane_source":"ambient"}'];
        $events[] = ['minute' => 51, 'type' => 'goal', 'team_side' => 'home', 'detail' => '{}'];
        $events[] = ['minute' => 52, 'type' => 'attack_attempt', 'team_side' => 'home', 'detail' => '{"attack_lane_source":"selected"}'];
        $facts = PostMatchAnalysisService::phaseFacts($events);
        self::assertNull($facts['midfield']);
        self::assertSame(['home' => 2, 'away' => 0], $facts['attacks']);
    }

    public function testRealPhasesCountOnceAndLongBallsDoNotWinMidfieldDuels(): void
    {
        $event = static fn(int $minute, string $type, string $winner, string $attacker): array => [
            'minute' => $minute, 'type' => $type, 'team_side' => $attacker,
            'detail' => json_encode(['match_stats' => ['version' => 1, 'midfield_winner' => $winner, 'attack_side' => $attacker]]),
        ];
        $facts = PostMatchAnalysisService::phaseFacts([
            $event(1, 'goal', 'home', 'home'),
            $event(2, 'attack_attempt', 'away', 'away'),
            $event(3, 'near_miss', '', 'home'),
            $event(4, 'midfield_duel', '', ''),
            $event(5, 'phase_result', 'home', 'home'),
            ['minute' => 5, 'type' => 'goal', 'team_side' => 'home', 'detail' => '{}'],
            ['minute' => 5, 'type' => 'gk_save', 'team_side' => 'away', 'detail' => '{"origin":"corner"}'],
        ]);
        self::assertSame(['home' => 2, 'away' => 1], $facts['midfield']);
        self::assertSame(['home' => 3, 'away' => 2], $facts['attacks']);
    }

    public function testOldAiReportsMustNotReuseFalseStatistics(): void
    {
        self::assertFalse(PostMatchAnalysisService::hasCurrentStatistics(null));
        self::assertFalse(PostMatchAnalysisService::hasCurrentStatistics('{"facts":{"midfield_wins":46}}'));
        self::assertTrue(PostMatchAnalysisService::hasCurrentStatistics('{"facts":{"statistics_version":2}}'));
    }

    public function testPartialTelemetryDoesNotPretendToBeACompleteMidfieldCount(): void
    {
        $facts = PostMatchAnalysisService::phaseFacts([
            ['minute' => 1, 'type' => 'midfield_duel', 'team_side' => 'home', 'detail' => '{}'],
            ['minute' => 2, 'type' => 'goal', 'team_side' => 'away',
                'detail' => '{"match_stats":{"version":1,"midfield_winner":"away","attack_side":"away"}}'],
        ]);
        self::assertNull($facts['midfield']);
        self::assertSame(['home' => 0, 'away' => 1], $facts['attacks']);
    }

    public function testResolvedShotFactsCountEveryTerminalOutcomeOnce(): void
    {
        $facts = PostMatchAnalysisService::resolvedShotFacts([
            'goal' => 2,
            'gk_save' => 2,
            'near_miss' => 1,
        ]);

        $this->assertSame(5, $facts['total']);
        $this->assertSame(4, $facts['on_target']);
        $this->assertSame(1, $facts['near_misses']);
        $this->assertSame(2, $facts['saved']);
    }

    private function facts(string $result = 'win'): array
    {
        return [
            'result' => $result,
            'goals_for' => 2, 'goals_against' => 1,
            'possession' => 58, 'shots' => 7, 'shots_on_target' => 4, 'near_misses' => 3,
            'saves_made' => 4, 'saves_conceded' => 2,
            'midfield_wins' => 9, 'attacks' => 12,
            'opp_shots' => 5, 'opp_shots_on_target' => 3, 'opp_midfield' => 4,
        ];
    }

    public function testTier1MentionsResultAndMidfield(): void
    {
        $s = PostMatchAnalysisService::buildSummary($this->facts(), 1, 'en-US');
        $this->assertStringContainsString('2-1', $s);
        $this->assertStringContainsString('possession', $s);
        // tier 1 stops before attacking/defensive detail
        $this->assertStringNotContainsString('near misses', $s);
    }

    public function testTier2AddsAttackingOutput(): void
    {
        $s = PostMatchAnalysisService::buildSummary($this->facts(), 2, 'en-US');
        $this->assertStringContainsString('near misses', $s);
        $this->assertStringContainsString('4 on target', $s);
        $this->assertStringNotContainsString('conceded', $s);
    }

    public function testTier3AddsDefensiveDetail(): void
    {
        $s = PostMatchAnalysisService::buildSummary($this->facts(), 3, 'en-US');
        $this->assertStringContainsString('conceded', $s);
        $this->assertStringContainsString('3 on target', $s);
    }

    public function testSummaryGrowsWithTier(): void
    {
        $t1 = strlen(PostMatchAnalysisService::buildSummary($this->facts(), 1, 'en-US'));
        $t3 = strlen(PostMatchAnalysisService::buildSummary($this->facts(), 3, 'en-US'));
        $this->assertGreaterThan($t1, $t3);
    }

    public function testResultLabelReflectsOutcome(): void
    {
        $win  = PostMatchAnalysisService::buildSummary($this->facts('win'), 1, 'en-US');
        $loss = PostMatchAnalysisService::buildSummary($this->facts('loss'), 1, 'en-US');
        $this->assertStringContainsString('win', $win);
        $this->assertStringContainsString('defeat', $loss);
    }

    /**
     * gemma3:4b (the largest model the VPS RAM fits) is fluent but weak at numbers: it swapped
     * a 7-0 midfield into "0-0" and mistranslated "on target". The fix is to let the table own
     * the figures and tell the narrative to speak in words. This pins that instruction so a
     * later edit cannot quietly bring the digits — and the errors — back into the prose.
     */
    public function testPromptTellsTheNarrativeNotToQuoteNumbers(): void
    {
        $ref = new \ReflectionMethod(PostMatchAnalysisService::class, 'buildPrompt');
        $ref->setAccessible(true);
        $prompt = (string) $ref->invoke(null, ['result' => 'loss', 'possession' => 54], 3, 'it-IT');

        $this->assertStringContainsString('Do NOT quote exact numbers', $prompt);
        $this->assertStringNotContainsString('Quote the numbers that explain', $prompt, 'the old number-quoting rule must be gone');
    }
}
