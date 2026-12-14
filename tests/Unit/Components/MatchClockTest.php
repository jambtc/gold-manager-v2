<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchClock;
use app\models\MatchState;
use app\models\MatchEvent;
use app\models\Fixture;
use app\models\Competition;
use app\models\Team;
use app\components\MatchEngine;
use Codeception\Test\Unit;

final class MatchClockTest extends Unit
{
    public function testScorerSummaryKeepsRecoveryMinutes(): void
    {
        self::assertSame('45+2', MatchClock::format(45, 2));
        self::assertSame('46', MatchClock::format(46));
        self::assertSame("Test player 90+3'", \app\components\ScorerSheetService::compactString([
            'home' => [['player_name' => 'Test player', 'minute' => 90, 'added_minute' => 3, 'is_penalty' => false]],
            'away' => [],
        ]));
    }

    /** @dataProvider restartCases */
    public function testDurableRestartPrecedesWhistle(string $side, int $minute, string $origin): void
    {
        $competition = new Competition(['name' => '_test_clock_', 'type' => 'youth', 'season' => 1, 'tier' => 'C', 'group_number' => 1, 'country_code' => 'IT']);
        self::assertTrue($competition->save(false));
        $home = new Team(['name' => '_clock_home_', 'is_cpu' => 1, 'country_code' => 'IT']);
        $away = new Team(['name' => '_clock_away_', 'is_cpu' => 1, 'country_code' => 'IT']);
        self::assertTrue($home->save(false));
        self::assertTrue($away->save(false));
        $fixture = new Fixture(['competition_id' => $competition->id, 'home_team_id' => $home->id,
            'away_team_id' => $away->id, 'match_date' => time(), 'status' => Fixture::STATUS_PLAYING, 'language' => 'en-US']);
        self::assertTrue($fixture->save(false));
        $state = new MatchState(['fixture_id' => $fixture->id, 'phase' => 'first_half', 'current_minute' => $minute,
            'clock_version' => 1, 'clock_period_end' => 45, 'added_minute' => 0, 'stoppage_seconds' => 0,
            'home_score' => $side === 'home' ? 1 : 0, 'away_score' => $side === 'away' ? 1 : 0,
            'pending_home_actions' => '[]', 'pending_away_actions' => '[]']);
        self::assertTrue($state->save(false));
        $goal = new MatchEvent(['fixture_id' => $fixture->id, 'minute' => $minute, 'clock_period_end' => 45,
            'added_minute' => 0, 'type' => 'goal', 'team_side' => $side, 'detail' => json_encode(['origin' => $origin])]);
        self::assertTrue($goal->save(false));
        try {
            $engine = new MatchEngine();
            $events = $engine->advanceTick($fixture);
            self::assertCount(1, $events);
            self::assertSame('goal_restart', $events[0]->type);
            self::assertSame($side === 'home' ? 'away' : 'home', $events[0]->team_side);
            self::assertSame((int) $goal->id, (int) $events[0]->source_event_id);
            self::assertSame(50, $events[0]->getDetailArray()['ball_position']);
            self::assertSame(min(45, $minute + 1), (int) $events[0]->minute);
            self::assertSame($minute === 45 ? 1 : 0, (int) $events[0]->added_minute);
            $state->refresh();
            self::assertSame('first_half', $state->phase);
            self::assertNull($state->restart_goal_id);
            self::assertSame(60, (int) $state->stoppage_seconds);
            self::assertSame(0, (int) $state->home_possession_ticks);
            self::assertSame(0, (int) $state->home_freshness_spent);
            if ($minute === 45) {
                $engine->advanceTick($fixture);
                $state->refresh();
                self::assertSame('half_time', $state->phase);
                self::assertSame(1, (int) MatchEvent::find()->where(['fixture_id' => $fixture->id, 'type' => 'goal_restart'])->count());
                $halfTime = MatchEvent::findOne(['fixture_id' => $fixture->id, 'type' => 'half_time']);
                self::assertSame(1, (int) $halfTime->added_minute);
                $state->half_time_ticks = 14;
                $state->save(false);
                $secondHalf = $engine->advanceTick($fixture);
                self::assertSame('second_half_start', $secondHalf[0]->type);
                self::assertSame(45, (int) $secondHalf[0]->minute);
                self::assertSame(0, (int) $secondHalf[0]->added_minute);
                $state->refresh();
                self::assertSame(0, (int) $state->added_minute);
                self::assertSame(0, (int) $state->stoppage_seconds);
                self::assertSame(90, (int) $state->clock_period_end);
            }
        } finally {
            MatchEvent::deleteAll(['fixture_id' => $fixture->id]);
            MatchState::deleteAll(['fixture_id' => $fixture->id]);
            $fixture->delete();
            $home->delete();
            $away->delete();
            $competition->delete();
        }
    }

    public static function restartCases(): array
    {
        return [['home', 44, 'open_play'], ['away', 45, 'corner'], ['home', 45, 'penalty'],
            ['away', 45, 'freekick'], ['home', 45, 'counter_attack']];
    }

    public function testDelaysHaveGoParityAndDeduplicateCards(): void
    {
        $events = [];
        foreach (['freekick', 'yellow_card', 'red_card'] as $type) {
            $events[] = ['minute' => 20, 'type' => $type, 'team_side' => 'home', 'player_id' => 7];
        }
        $events[] = ['minute' => 20, 'type' => 'yellow_card', 'team_side' => 'home', 'player_id' => 8];
        $events[] = ['minute' => 42, 'type' => 'goal'];
        $events[] = ['minute' => 43, 'type' => 'substitution'];
        $events[] = ['minute' => 45, 'added_minute' => 1, 'type' => 'foul'];
        $events[] = ['minute' => 45, 'added_minute' => 2, 'type' => 'foul'];
        $events[] = ['minute' => 45, 'added_minute' => 2, 'type' => 'goal_restart'];
        $events[] = ['minute' => 120, 'type' => 'penalty_shootout_goal'];
        self::assertSame(240, MatchClock::seconds($events));
    }

    public function testEveryPeriodWaitsForRecoveryAndRestart(): void
    {
        foreach (['first_half', 'second_half', 'extra_time', 'extra_time_second'] as $phase) {
            $state = new MatchState();
            $state->phase = $phase;
            $state->current_minute = MatchClock::periodEnd($phase) - 1;
            $state->added_minute = 0;
            $state->stoppage_seconds = 60;
            $state->restart_goal_id = null;
            MatchClock::advance($state);
            self::assertFalse(MatchClock::ready($state));
            MatchClock::advance($state);
            self::assertSame(MatchClock::periodEnd($phase), (int) $state->current_minute);
            self::assertSame(1, (int) $state->added_minute);
            self::assertTrue(MatchClock::ready($state));
            $state->restart_goal_id = 99;
            self::assertFalse(MatchClock::ready($state));
            $state->stoppage_seconds += 60;
            MatchClock::advance($state);
            $state->restart_goal_id = null;
            self::assertTrue(MatchClock::ready($state));
        }
    }

    public function testIntervalsAndShootoutDoNotAccrueStoppage(): void
    {
        foreach (['half_time', 'extra_time_wait', 'extra_time_half_time', 'shootout_wait', 'shootout', 'finished'] as $phase) {
            self::assertSame(0, MatchClock::periodEnd($phase));
        }
        self::assertSame(0, MatchClock::weight('penalty_shootout_goal'));
        self::assertSame(0, MatchClock::weight('goal_restart'));
    }
}
