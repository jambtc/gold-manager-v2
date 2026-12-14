<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\YouthLeagueService;
use app\models\Competition;
use app\models\Fixture;
use Yii;

final class YouthLeagueSeasonScopeTest extends \Codeception\Test\Unit
{
    private const SENIOR_ID = 995255;
    private const YOUTH_ID = 995256;
    private const HOME_ID = 995255;
    private const AWAY_ID = 995256;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        foreach ([[self::HOME_ID, '_ys_home_'], [self::AWAY_ID, '_ys_away_']] as [$id, $name]) {
            Yii::$app->db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'name' => $name, 'is_cpu' => 1, 'budget' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        foreach ([[self::SENIOR_ID, 'league'], [self::YOUTH_ID, 'youth']] as [$id, $type]) {
            Yii::$app->db->createCommand()->insert('{{%competition}}', [
                'id' => $id, 'name' => '_ys_' . $type, 'type' => $type,
                'season' => 2, 'country_code' => 'IT', 'tier' => 3,
                'group_number' => $type === 'league' ? 91 : 92,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $this->insertSeniorFixture(1, $now - 86400);
        $this->insertSeniorFixture(2, $now + 86400);
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testSyncCopiesOnlySeniorCurrentSeason(): void
    {
        $method = new \ReflectionMethod(YouthLeagueService::class, 'syncFixtures');
        $method->setAccessible(true);
        $method->invoke(
            new YouthLeagueService(),
            Competition::findOne(self::SENIOR_ID),
            Competition::findOne(self::YOUTH_ID)
        );

        $fixtures = Fixture::find()->where(['competition_id' => self::YOUTH_ID])->all();
        $this->assertCount(1, $fixtures);
        $this->assertSame(2, (int) $fixtures[0]->season);
        $this->assertGreaterThan(time(), (int) $fixtures[0]->match_date);
    }

    private function insertSeniorFixture(int $season, int $matchDate): void
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => self::SENIOR_ID,
            'home_team_id' => self::HOME_ID,
            'away_team_id' => self::AWAY_ID,
            'match_date' => $matchDate,
            'status' => Fixture::STATUS_SCHEDULED,
            'season' => $season,
            'language' => 'it-IT',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => [self::SENIOR_ID, self::YOUTH_ID]])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => [self::SENIOR_ID, self::YOUTH_ID]])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => [self::SENIOR_ID, self::YOUTH_ID]])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::HOME_ID, self::AWAY_ID]])->execute();
    }
}
