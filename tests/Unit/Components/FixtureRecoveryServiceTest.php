<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FixtureRecoveryService;
use app\commands\GameController;
use app\models\Fixture;
use app\models\MatchState;
use Yii;

final class FixtureRecoveryServiceTest extends \Codeception\Test\Unit
{
    private const COMP_ID = 995251;
    private const HOME_ID = 995251;
    private const AWAY_ID = 995252;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        foreach ([[self::HOME_ID, '_recover_home_'], [self::AWAY_ID, '_recover_away_']] as [$id, $name]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id,
                'name' => $name,
                'is_cpu' => 1,
                'budget' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID,
            'name' => '_recover_youth_',
            'type' => 'youth',
            'season' => 2,
            'country_code' => 'IT',
            'tier' => 3,
            'group_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testTerminalStateReconcilesPlayingFixture(): void
    {
        $fixtureId = $this->insertFixture();
        $this->insertState($fixtureId, MatchState::PHASE_FINISHED, 3, 1);

        $result = FixtureRecoveryService::reconcileTerminal($fixtureId);
        $fixture = Fixture::findOne($fixtureId);

        $this->assertFalse($result['already_reconciled']);
        $this->assertSame(Fixture::STATUS_FINISHED, (int) $fixture->status);
        $this->assertSame(3, (int) $fixture->home_score);
        $this->assertSame(1, (int) $fixture->away_score);
    }

    public function testNonTerminalStateIsRejected(): void
    {
        $fixtureId = $this->insertFixture();
        $this->insertState($fixtureId, MatchState::PHASE_SECOND_HALF, 1, 1);

        $this->expectException(\RuntimeException::class);
        FixtureRecoveryService::reconcileTerminal($fixtureId);
    }

    public function testYouthRunnerIgnoresPastSeasonScheduledFixture(): void
    {
        $fixtureId = $this->insertFixture();
        Fixture::updateAll(['status' => Fixture::STATUS_SCHEDULED], ['id' => $fixtureId]);

        $exitCode = (new GameController('game', Yii::$app))->actionRunYouthFixtures();

        $this->assertSame(0, $exitCode);
        $this->assertSame(
            Fixture::STATUS_SCHEDULED,
            (int) Fixture::find()->where(['id' => $fixtureId])->select('status')->scalar()
        );
        $this->assertFalse(MatchState::find()->where(['fixture_id' => $fixtureId])->exists());
    }

    private function insertFixture(): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => self::COMP_ID,
            'home_team_id' => self::HOME_ID,
            'away_team_id' => self::AWAY_ID,
            'match_date' => $now - 600,
            'status' => Fixture::STATUS_PLAYING,
            'season' => 1,
            'language' => 'it-IT',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    private function insertState(int $fixtureId, string $phase, int $homeScore, int $awayScore): void
    {
        Yii::$app->db->createCommand()->insert('{{%match_state}}', [
            'fixture_id' => $fixtureId,
            'current_minute' => 91,
            'phase' => $phase,
            'home_score' => $homeScore,
            'away_score' => $awayScore,
        ])->execute();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $fixtureIds = (new \yii\db\Query())
            ->select('id')
            ->from('{{%fixture}}')
            ->where(['competition_id' => self::COMP_ID]);
        $db->createCommand()->delete('{{%match_state}}', ['fixture_id' => $fixtureIds])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::HOME_ID, self::AWAY_ID]])->execute();
    }
}
