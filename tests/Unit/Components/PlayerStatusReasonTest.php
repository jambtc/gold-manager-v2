<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ConditionRhythmHelper;
use app\components\PlayerStatusReason;
use app\components\SquadSeasonStats;
use app\models\Contract;
use app\models\Fixture;
use app\models\Player;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * Issue #87: season stats come from the fixture's season, and values that would read as a
 * bug (condition below the floor, morale in crisis, a player that cannot play) carry a reason.
 */
final class PlayerStatusReasonTest extends Unit
{
    private ?Transaction $transaction = null;

    protected function _before(): void
    {
        Yii::$app->language = 'en-US';
    }

    protected function _after(): void
    {
        $this->transaction?->rollBack();
        $this->transaction = null;
    }

    /** @param array<string,mixed> $attrs */
    private function player(array $attrs): Player
    {
        $player = new Player();
        $player->setAttributes(array_merge([
            'condition' => 80, 'morale' => 60, 'injury_weeks' => 0, 'suspended_matches' => 0,
        ], $attrs), false);

        return $player;
    }

    public function testUnavailableNamesInjuryOrSuspension(): void
    {
        $this->assertNull(PlayerStatusReason::unavailable($this->player([])));
        $this->assertSame(
            'Injured for 2 week(s): cannot be lined up.',
            PlayerStatusReason::unavailable($this->player(['injury_weeks' => 2, 'suspended_matches' => 1]))
        );
        $this->assertSame(
            'Suspended for 1 match(es): cannot be lined up.',
            PlayerStatusReason::unavailable($this->player(['suspended_matches' => 1]))
        );
    }

    public function testConditionReasonOnlyBelowTheFloorWithoutRecentMinutes(): void
    {
        $low = $this->player(['condition' => 0]);
        $this->assertSame(
            'No match in the last 7 days: condition climbs back to 40% by itself, faster by playing.',
            PlayerStatusReason::condition($low, 0)
        );
        $this->assertNull(PlayerStatusReason::condition($low, ConditionRhythmHelper::MIN_MINUTES));
        $this->assertNull(PlayerStatusReason::condition($this->player(['condition' => ConditionRhythmHelper::FLOOR]), 0));
        // An injured player is explained by the injury.
        $this->assertNull(PlayerStatusReason::condition($this->player(['condition' => 0, 'injury_weeks' => 1]), 0));
    }

    public function testMoraleReasonListsTheCausesTheDailyJobApplies(): void
    {
        $this->assertNull(PlayerStatusReason::morale($this->player(['morale' => 25]), null, 3, 0));

        $contract = new Contract();
        $contract->status = Contract::STATUS_ACTIVE;
        $contract->season_end = 3;
        $this->assertSame(
            'Low morale: injured, contract ending this season, not playing.',
            PlayerStatusReason::morale($this->player(['morale' => 0, 'injury_weeks' => 1]), $contract, 3, 0)
        );
        $this->assertSame(
            'Low morale: wins and playing time raise it.',
            PlayerStatusReason::morale($this->player(['morale' => 10]), null, 3, 90)
        );
    }

    public function testSquadSeasonStatsIgnorePastSeasonsOfTheSameLeague(): void
    {
        $this->transaction = Yii::$app->db->beginTransaction();
        $db = Yii::$app->db;
        $now = time();
        $tag = bin2hex(random_bytes(4));
        $teams = [];
        foreach (['A', 'B'] as $side) {
            $db->createCommand()->insert('{{%team}}', [
                'name' => 'Stats87-' . $side . $tag, 'budget' => 0, 'user_id' => null,
                'is_cpu' => 1, 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
            $teams[] = (int) $db->getLastInsertID();
        }
        // A league competition reused across seasons: it carries the current season (3).
        $db->createCommand()->insert('{{%competition}}', [
            'name' => 'League87-' . $tag, 'season' => 3, 'type' => 'league', 'tier' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $competitionId = (int) $db->getLastInsertID();
        $db->createCommand()->insert('{{%player}}', [
            'team_id' => $teams[0], 'is_youth' => 0, 'name' => 'Scorer87', 'position' => 'FW',
            'age' => 25, 'general_skill' => 50, 'number' => null, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $playerId = (int) $db->getLastInsertID();

        foreach ([2 => 20, 3 => 1] as $season => $goals) {
            $db->createCommand()->insert('{{%fixture}}', [
                'competition_id' => $competitionId, 'home_team_id' => $teams[0], 'away_team_id' => $teams[1],
                'match_date' => $now - 3600, 'home_score' => $goals, 'away_score' => 0,
                'status' => Fixture::STATUS_FINISHED, 'season' => $season, 'language' => 'en-GB',
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
            $db->createCommand()->insert('{{%player_stat}}', [
                'fixture_id' => (int) $db->getLastInsertID(), 'player_id' => $playerId, 'team_id' => $teams[0],
                'goals' => $goals, 'assists' => 1, 'minutes_played' => 90, 'created_at' => $now,
            ])->execute();
        }

        $this->assertSame([$playerId => ['goals' => 1, 'assists' => 1]], SquadSeasonStats::goalsAssists($teams[0], 3));
        $this->assertSame([$playerId => ['goals' => 20, 'assists' => 1]], SquadSeasonStats::goalsAssists($teams[0], 2));
        $this->assertSame([$playerId => 180], ConditionRhythmHelper::recentMinutes([$playerId], $now));
    }
}
