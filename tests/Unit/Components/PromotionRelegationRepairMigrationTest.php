<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\models\Fixture;
use app\models\Team;
use Codeception\Test\Unit;
use ReflectionMethod;
use Yii;

require_once dirname(__DIR__, 3) . '/migrations/m260903_200000_three_up_three_down_rollover.php';

final class PromotionRelegationRepairMigrationTest extends Unit
{
    private const COUNTRY = 'DE';
    private const SEASON = 94;
    private const COMP_BASE = 997540;
    private const TEAM_BASE = 9975400;

    protected function _after(): void
    {
        $db = Yii::$app->db;
        $compIds = [self::COMP_BASE + 1, self::COMP_BASE + 2, self::COMP_BASE + 3];
        $generatedIds = array_map('intval', (new \yii\db\Query())->select('team_id')->from('{{%standing}}')
            ->where(['competition_id' => $compIds])->andWhere(['>', 'team_id', self::TEAM_BASE + 49])->column($db));
        $db->createCommand()->delete('{{%division_movement_run}}', ['country_code' => self::COUNTRY])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => $compIds])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => $compIds])->execute();
        $db->createCommand()->delete('{{%standing_archive}}', ['competition_id' => $compIds])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => $compIds])->execute();
        $ids = array_merge(range(self::TEAM_BASE + 1, self::TEAM_BASE + 49), $generatedIds);
        Team::deleteAll(['id' => $ids]);
    }

    public function testUnstartedRolledSeasonIsRebuiltFromArchivedRanking(): void
    {
        ['ranked' => $ranked] = $this->seedRolledSeason();
        $db = Yii::$app->db;

        $migration = new \m260903_200000_three_up_three_down_rollover();
        $method = new ReflectionMethod($migration, 'repairRolledSeasons');
        $method->invoke($migration);

        self::assertSame(self::COMP_BASE + 2, (int) $db->createCommand('SELECT competition_id FROM {{%standing}} WHERE team_id=:id', [':id' => $ranked[3][0]])->queryScalar());
        self::assertSame(self::COMP_BASE + 1, (int) $db->createCommand('SELECT competition_id FROM {{%standing}} WHERE team_id=:id', [':id' => $ranked[2][0]])->queryScalar());
        self::assertSame(self::COMP_BASE + 3, (int) $db->createCommand('SELECT competition_id FROM {{%standing}} WHERE team_id=:id', [':id' => $ranked[2][15]])->queryScalar());
        self::assertSame(0, (int) Team::find()->select('is_active')->where(['id' => $ranked[3][15]])->scalar());
        foreach ([1, 2, 3] as $tier) {
            self::assertSame(16, (int) $db->createCommand('SELECT COUNT(*) FROM {{%standing}} WHERE competition_id=:id', [':id' => self::COMP_BASE + $tier])->queryScalar());
            self::assertSame(240, (int) Fixture::find()->where(['competition_id' => self::COMP_BASE + $tier, 'season' => self::SEASON])->count());
        }
    }

    public function testStartedRolledSeasonIsNeverRewritten(): void
    {
        ['ranked' => $ranked] = $this->seedRolledSeason();
        $db = Yii::$app->db;
        $db->createCommand()->update('{{%fixture}}', ['status' => Fixture::STATUS_PLAYING], [
            'competition_id' => self::COMP_BASE + 1,
        ])->execute();

        $migration = new \m260903_200000_three_up_three_down_rollover();
        $method = new ReflectionMethod($migration, 'repairRolledSeasons');
        $method->invoke($migration);

        self::assertSame(
            self::COMP_BASE + 3,
            (int) $db->createCommand('SELECT competition_id FROM {{%standing}} WHERE team_id=:id', [':id' => $ranked[3][0]])->queryScalar()
        );
        self::assertFalse((new \yii\db\Query())->from('{{%division_movement_run}}')->where([
            'country_code' => self::COUNTRY,
            'season' => self::SEASON - 1,
        ])->exists());
    }

    /** @return array{ranked:array<int,int[]>} */
    private function seedRolledSeason(): array
    {
        $db = Yii::$app->db;
        $now = time();
        $ranked = [];
        for ($tier = 1; $tier <= 3; $tier++) {
            $compId = self::COMP_BASE + $tier;
            $db->createCommand()->insert('{{%competition}}', [
                'id' => $compId, 'name' => "_sip253_repair_comp_{$tier}", 'type' => 'league',
                'tier' => $tier, 'group_number' => 1, 'season' => self::SEASON,
                'country_code' => self::COUNTRY, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
            for ($position = 1; $position <= 16; $position++) {
                $teamId = self::TEAM_BASE + (($tier - 1) * 16) + $position;
                $ranked[$tier][] = $teamId;
                $db->createCommand()->insert('{{%team}}', [
                    'id' => $teamId, 'name' => "_sip253_repair_{$tier}_{$position}",
                    'is_cpu' => 1, 'is_active' => 1, 'budget' => 3_000_000,
                    'country_code' => self::COUNTRY, 'created_at' => $now, 'updated_at' => $now,
                ])->execute();
                $db->createCommand()->insert('{{%standing_archive}}', [
                    'standing_id' => $teamId, 'competition_id' => $compId, 'team_id' => $teamId,
                    'season' => self::SEASON - 1, 'final_position' => $position,
                    'points' => 100 - $position, 'played' => 30, 'won' => 0, 'drawn' => 0,
                    'lost' => 0, 'goals_for' => 100 - $position, 'goals_against' => $position,
                    'archived_at' => $now,
                ])->execute();
            }
        }
        $freshId = self::TEAM_BASE + 49;
        $db->createCommand()->insert('{{%team}}', [
            'id' => $freshId, 'name' => '_sip253_repair_fresh', 'is_cpu' => 1, 'is_active' => 1,
            'budget' => 3_000_000, 'country_code' => self::COUNTRY, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $members = [
            1 => $ranked[1],
            2 => array_merge(array_slice($ranked[2], 1), [$ranked[3][1]]),
            3 => array_merge([$ranked[3][0]], array_slice($ranked[3], 2), [$freshId]),
        ];
        foreach ($members as $tier => $teamIds) {
            foreach ($teamIds as $teamId) {
                $db->createCommand()->insert('{{%standing}}', [
                    'competition_id' => self::COMP_BASE + $tier, 'team_id' => $teamId,
                    'created_at' => $now, 'updated_at' => $now,
                ])->execute();
            }
            $db->createCommand()->insert('{{%fixture}}', [
                'competition_id' => self::COMP_BASE + $tier,
                'home_team_id' => $teamIds[0], 'away_team_id' => $teamIds[1],
                'match_date' => $now + 86400, 'status' => Fixture::STATUS_SCHEDULED,
                'season' => self::SEASON, 'language' => 'en-US',
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        return ['ranked' => $ranked];
    }
}
