<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;
use app\components\FixtureLiveDataService;
use app\models\Fixture;
use app\models\MatchEvent;
use Codeception\Test\Unit;

final class MatchEngineCupShootoutTest extends Unit
{
    /** @dataProvider winnerRequirementProvider */
    public function testWinnerRequirementMatchesCompetitionRules(
        string $competitionType,
        int $playToPenalties,
        bool $expected
    ): void
    {
        $this->assertSame(
            $expected,
            MatchEngine::competitionRequiresWinner($competitionType, $playToPenalties)
        );
    }

    public static function winnerRequirementProvider(): array
    {
        return [
            'cup' => ['cup', 0, true],
            'regular friendly' => ['friendly', 0, false],
            'decisive friendly' => ['friendly', 1, true],
            'league ignores flag' => ['league', 1, false],
        ];
    }

    public function testNamedShootoutDescriptionIsNotReplacedByGenericFallback(): void
    {
        $method = new \ReflectionMethod(MatchEngine::class, 'fallbackDescription');
        $fixture = new Fixture();
        $description = 'Mario Rossi walks to the spot for Gold FC and places the ball.';

        $actual = $method->invoke(
            new MatchEngine(),
            'penalty_shootout_taker',
            $fixture,
            ['description' => $description],
            120,
            'home',
            'Mario Rossi'
        );

        $this->assertSame($description, $actual);
    }

    public function testShootoutAnnouncementAndOutcomeUseSeparateTicks(): void
    {
        $method = new \ReflectionMethod(MatchEngine::class, 'phpShootoutTickStep');
        $engine = new MatchEngine();
        $kickCount = 5;

        for ($progress = 0; $progress < $kickCount * 2; $progress++) {
            $step = $method->invoke($engine, $progress, $kickCount);
            $this->assertFalse($step['complete']);
            $this->assertSame(intdiv($progress, 2), $step['kick_index']);
            $this->assertSame($progress % 2 === 0, $step['announce']);
        }

        $complete = $method->invoke($engine, $kickCount * 2, $kickCount);
        $this->assertTrue($complete['complete']);
        $this->assertFalse($complete['announce']);
    }

    /** @dataProvider shootoutDecisionProvider */
    public function testSuddenDeathRequiresACompletePairOfKicks(
        int $home,
        int $away,
        int $homeTaken,
        int $awayTaken,
        bool $expected
    ): void {
        $method = new \ReflectionMethod(MatchEngine::class, 'phpShootoutIsDecided');
        $actual = $method->invoke(new MatchEngine(), $home, $away, $homeTaken, $awayTaken);
        $this->assertSame($expected, $actual);
    }

    public static function shootoutDecisionProvider(): array
    {
        return [
            'initial unreachable lead' => [4, 1, 4, 3, true],
            'initial reachable lead' => [3, 1, 4, 3, false],
            'winner after five each' => [4, 3, 5, 5, true],
            'home has taken first sudden-death kick' => [4, 3, 6, 5, false],
            'away has taken first sudden-death kick' => [3, 4, 5, 6, false],
            'winner after complete sudden-death round' => [4, 3, 6, 6, true],
            'tie after complete sudden-death round' => [4, 4, 6, 6, false],
        ];
    }

    public function testShootoutChanceAcceptsOnlyTakerAndKeeper(): void
    {
        $method = new \ReflectionMethod(MatchEngine::class, 'phpShootoutGoalChance');
        $this->assertSame(2, $method->getNumberOfParameters());
    }

    public function testLivePayloadExposesPartialShootoutScore(): void
    {
        $event = new MatchEvent([
            'id' => 99,
            'fixture_id' => 10,
            'minute' => 120,
            'type' => 'penalty_shootout_goal',
            'team_side' => 'home',
            'detail' => json_encode([
                'description' => 'Mario Rossi scores.',
                'home_penalties' => 3,
                'away_penalties' => 2,
            ]),
        ]);

        $payload = FixtureLiveDataService::serializeEvent($event);
        $this->assertSame(3, $payload['home_penalties']);
        $this->assertSame(2, $payload['away_penalties']);
    }
}
