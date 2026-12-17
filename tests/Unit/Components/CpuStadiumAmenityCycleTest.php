<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\commands\EconomyController;
use app\components\SeasonHelper;
use app\controllers\StadiumController;
use app\models\ClubInfrastructure;
use app\models\Team;
use Yii;

final class CpuStadiumAmenityCycleTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 995073;

    protected function _before(): void
    {
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID,
            'name' => '_cpu_amenity_test_',
            'is_cpu' => 1,
            'is_active' => 1,
            'budget' => 5000000,
            'season_upgrades_season' => SeasonHelper::currentSeason(),
            'stadium_amenity_upgrades' => Team::MAX_STADIUM_AMENITY_UPGRADES,
            'created_at' => time(),
            'updated_at' => time(),
        ])->execute();

        ClubInfrastructure::ensureForTeam(self::TEAM_ID);
        foreach (ClubInfrastructure::find()->where(['team_id' => self::TEAM_ID])->all() as $building) {
            $building->level = $building->type === ClubInfrastructure::TYPE_PARKING ? 0 : 1;
            $building->save(false);
        }
    }

    protected function _after(): void
    {
        Yii::$app->db->createCommand()->delete('{{%team_transaction}}', ['team_id' => self::TEAM_ID])->execute();
        Yii::$app->db->createCommand()->delete('{{%club_infrastructure}}', ['team_id' => self::TEAM_ID])->execute();
        Yii::$app->db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    private function runInfrastructureCycle(): int
    {
        $controller = new EconomyController('economy', Yii::$app);
        $scope = new \ReflectionProperty($controller, '_cpuTickOnlyTeamId');
        $scope->setValue($controller, self::TEAM_ID);

        return (new \ReflectionMethod($controller, 'runCpuInfrastructureCycle'))->invoke($controller);
    }

    public function testCpuSkipsExhaustedAmenityGroupAndBuildsAvailableFacility(): void
    {
        $this->assertSame(1, $this->runInfrastructureCycle());

        $facility = ClubInfrastructure::findOne(['team_id' => self::TEAM_ID, 'type' => ClubInfrastructure::TYPE_TRAINING_FIELDS]);
        $parking = ClubInfrastructure::findOne(['team_id' => self::TEAM_ID, 'type' => ClubInfrastructure::TYPE_PARKING]);
        $this->assertTrue($facility->isUnderConstruction());
        $this->assertFalse($parking->isUnderConstruction());
        $this->assertSame(0, Team::findOne(self::TEAM_ID)->seasonUpgradesRemaining(
            SeasonHelper::currentSeason(),
            Team::UPGRADE_GROUP_STADIUM_AMENITY
        ));
    }

    public function testCpuDoesNotBuildWhenEveryGroupReachedItsCap(): void
    {
        Team::updateAll([
            'facility_upgrades' => Team::MAX_FACILITY_UPGRADES,
            'academy_upgrades' => Team::MAX_ACADEMY_UPGRADES,
        ], ['id' => self::TEAM_ID]);

        $this->assertSame(0, $this->runInfrastructureCycle());
        $this->assertSame(0, ClubInfrastructure::find()
            ->where(['team_id' => self::TEAM_ID])
            ->andWhere(['not', ['build_ends_at' => null]])
            ->count());
    }

    public function testStadiumRowDisablesBuildWhenSeasonCapIsExhausted(): void
    {
        // SIP-0293 point 1: amenities now share the same card/route as Club
        // Infrastructure, so the cap check reads the team's real counter
        // instead of a value passed in by the caller. _building_card.php's
        // relative route needs an active controller to resolve, which a
        // plain unit-test render does not provide by default.
        $previousController = Yii::$app->controller;
        Yii::$app->controller = new StadiumController('stadium', Yii::$app);
        try {
            $parking = ClubInfrastructure::findOne(['team_id' => self::TEAM_ID, 'type' => ClubInfrastructure::TYPE_PARKING]);
            $view = Yii::$app->view;
            $season = SeasonHelper::currentSeason();

            // _before() seeds stadium_amenity_upgrades at the max — exhausted by default.
            $team = Team::findOne(self::TEAM_ID);
            $disabled = $view->renderFile('@app/views/club-infrastructure/_building_card.php', [
                'building' => $parking,
                'team' => $team,
                'season' => $season,
            ]);
            $this->assertStringContainsString('0/3', $disabled);
            $this->assertStringNotContainsString('frmBuild_parking', $disabled);

            $team->stadium_amenity_upgrades = 0;
            $this->assertTrue($team->save(false));
            $enabled = $view->renderFile('@app/views/club-infrastructure/_building_card.php', [
                'building' => $parking,
                'team' => $team,
                'season' => $season,
            ]);
            $this->assertStringContainsString('frmBuild_parking', $enabled);
        } finally {
            Yii::$app->controller = $previousController;
        }
    }
}
