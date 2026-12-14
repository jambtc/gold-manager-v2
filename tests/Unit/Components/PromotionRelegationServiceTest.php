<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PromotionRelegationService;
use app\models\Competition;
use app\models\Fixture;
use app\models\Standing;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;

final class PromotionRelegationServiceTest extends Unit
{
    private const COUNTRY = 'ES';
    private const SEASON = 93;
    private const COMP_BASE = 997530;
    private const TEAM_BASE = 9975300;

    protected function _after(): void
    {
        $db = Yii::$app->db;
        $compIds = [self::COMP_BASE + 1, self::COMP_BASE + 2, self::COMP_BASE + 3];
        $teamIds = array_map('intval', (new \yii\db\Query())->select('team_id')->from('{{%standing_archive}}')
            ->where(['competition_id' => $compIds, 'season' => self::SEASON])->column($db));
        $replacementIds = array_map('intval', (new \yii\db\Query())->select('team_id')->from('{{%standing}}')
            ->where(['competition_id' => self::COMP_BASE + 3])->andWhere(['>', 'team_id', self::TEAM_BASE + 48])->column($db));
        $db->createCommand()->delete('{{%division_movement_run}}', ['country_code' => self::COUNTRY, 'season' => self::SEASON])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => $compIds])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => $compIds])->execute();
        $db->createCommand()->delete('{{%standing_archive}}', ['competition_id' => $compIds])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => $compIds])->execute();
        Team::deleteAll(['id' => array_values(array_unique(array_merge($teamIds, $replacementIds)))]);
    }

    public function testBuildPlanUsesAbsoluteTablePositionsRegardlessOfManagerType(): void
    {
        $plan = PromotionRelegationService::buildPlan([
            Competition::TIER_A => range(1, 16),
            Competition::TIER_B => range(101, 116),
            Competition::TIER_C => range(201, 216),
        ]);

        self::assertSame([101, 102, 103], $plan['promoted_b']);
        self::assertSame([14, 15, 16], $plan['relegated_a']);
        self::assertSame([201, 202, 203], $plan['promoted_c']);
        self::assertSame([114, 115, 116], $plan['relegated_b']);
        self::assertSame([214, 215, 216], $plan['retired_c']);
    }

    public function testCountryPreparationMovesThreeTeamsAndIsIdempotent(): void
    {
        $now = time();
        for ($tier = 1; $tier <= 3; $tier++) {
            $competitionId = self::COMP_BASE + $tier;
            Yii::$app->db->createCommand()->insert('{{%competition}}', [
                'id' => $competitionId, 'name' => "_sip253_{$tier}", 'type' => 'league',
                'tier' => $tier, 'group_number' => 1, 'season' => self::SEASON,
                'country_code' => self::COUNTRY, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
            for ($position = 1; $position <= 16; $position++) {
                $teamId = self::TEAM_BASE + (($tier - 1) * 16) + $position;
                Yii::$app->db->createCommand()->insert('{{%team}}', [
                    'id' => $teamId, 'name' => "_sip253_{$tier}_{$position}", 'is_cpu' => 1,
                    'is_active' => 1, 'budget' => 3_000_000, 'country_code' => self::COUNTRY,
                    'created_at' => $now, 'updated_at' => $now,
                ])->execute();
                Yii::$app->db->createCommand()->insert('{{%standing}}', [
                    'competition_id' => $competitionId, 'team_id' => $teamId,
                    'points' => 100 - $position, 'played' => 30, 'won' => 0, 'drawn' => 0,
                    'lost' => 0, 'goals_for' => 100 - $position, 'goals_against' => $position,
                    'created_at' => $now, 'updated_at' => $now,
                ])->execute();
            }
            Yii::$app->db->createCommand()->insert('{{%fixture}}', [
                'competition_id' => $competitionId,
                'home_team_id' => self::TEAM_BASE + (($tier - 1) * 16) + 1,
                'away_team_id' => self::TEAM_BASE + (($tier - 1) * 16) + 2,
                'match_date' => $now - 3600, 'home_score' => 1, 'away_score' => 0,
                'status' => Fixture::STATUS_FINISHED, 'season' => self::SEASON,
                'language' => 'en-US', 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        $result = PromotionRelegationService::prepareCountry(self::COUNTRY, self::SEASON);
        self::assertTrue($result['applied']);
        self::assertSame(3, $result['replacements']);
        self::assertSame(self::COMP_BASE + 1, (int) Standing::find()->select('competition_id')->where(['team_id' => self::TEAM_BASE + 17])->scalar());
        self::assertSame(self::COMP_BASE + 2, (int) Standing::find()->select('competition_id')->where(['team_id' => self::TEAM_BASE + 33])->scalar());
        self::assertSame(self::COMP_BASE + 3, (int) Standing::find()->select('competition_id')->where(['team_id' => self::TEAM_BASE + 30])->scalar());
        self::assertSame(0, (int) Team::find()->select('is_active')->where(['id' => self::TEAM_BASE + 46])->scalar());
        self::assertCount(16, Standing::findAll(['competition_id' => self::COMP_BASE + 3]));

        $again = PromotionRelegationService::prepareCountry(self::COUNTRY, self::SEASON);
        self::assertFalse($again['applied']);
    }
}
