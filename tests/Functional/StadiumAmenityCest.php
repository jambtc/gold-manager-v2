<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\components\SeasonHelper;
use app\components\StadiumAmenityService;
use app\models\ClubInfrastructure;
use app\models\Stadium;
use app\models\Team;
use app\models\TeamTransaction;
use app\models\User;
use app\tests\Support\FunctionalTester;
use Yii;
use yii\helpers\Url;

final class StadiumAmenityCest
{
    private ?User $_user = null;
    private ?Team $_team = null;

    public function _before(FunctionalTester $I): void
    {
        $this->_user = new User([
            'username' => 'amenity_test_' . bin2hex(random_bytes(4)),
            'password_hash' => Yii::$app->security->generatePasswordHash(bin2hex(random_bytes(16))),
            'auth_key' => Yii::$app->security->generateRandomString(),
            'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $I->assertTrue($this->_user->save(false));

        $this->_team = new Team([
            'name' => 'Amenity Functional ' . bin2hex(random_bytes(4)),
            'user_id' => (int) $this->_user->id,
            'is_cpu' => 0,
            'is_active' => 1,
            'budget' => 1000000,
            'country_code' => 'IT',
        ]);
        $I->assertTrue($this->_team->save(false));

        $stadium = new Stadium([
            'team_id' => (int) $this->_team->id,
            'name' => 'Stadio di ' . $this->_team->name,
            'capacity' => 10000,
            'level' => 1,
            'upgrade_cost' => 500000,
            'ticket_price' => 15,
            'season_revenue' => 0,
        ]);
        $I->assertTrue($stadium->save(false));
        $I->amLoggedInAs($this->_user);
    }

    public function _after(): void
    {
        if ($this->_team !== null && !$this->_team->isNewRecord) {
            TeamTransaction::deleteAll(['team_id' => (int) $this->_team->id]);
            ClubInfrastructure::deleteAll(['team_id' => (int) $this->_team->id]);
            Stadium::deleteAll(['team_id' => (int) $this->_team->id]);
            $this->_team->delete();
        }
        $this->_user?->delete();
    }

    public function managerCanBuildAmenityFromStadiumPage(FunctionalTester $I): void
    {
        $I->amOnRoute('stadium/view');
        $I->seeResponseCodeIsSuccessful();
        $I->seeElement('#stadium-3d-canvas');
        // SIP-0293 point 1: amenities now share _building_card.php with Club
        // Infrastructure, so the form id is the same frmBuild_<type> for both.
        $I->seeElement('#frmBuild_parking');
        $I->dontSeeElement('#stadium-2d');

        $I->submitForm('#frmBuild_parking', []);
        $I->seeElement('#stadium-3d-canvas');

        $parking = ClubInfrastructure::findOne([
            'team_id' => (int) $this->_team->id,
            'type' => ClubInfrastructure::TYPE_PARKING,
        ]);
        $I->assertNotNull($parking);
        $I->assertTrue($parking->isUnderConstruction());
        $this->_team->refresh();
        $I->assertSame(1000000 - ClubInfrastructure::getCost(ClubInfrastructure::TYPE_PARKING, 1), (int) $this->_team->budget);
        $I->assertSame(Team::MAX_STADIUM_AMENITY_UPGRADES - 1, $this->_team->seasonUpgradesRemaining(
            SeasonHelper::currentSeason(),
            Team::UPGRADE_GROUP_STADIUM_AMENITY
        ));

        $parking->build_ends_at = time() - 1;
        $I->assertTrue($parking->save(false));
        $I->amOnRoute('stadium/view');
        $I->seeResponseCodeIsSuccessful();
        $parking->refresh();
        $I->assertSame(1, (int) $parking->level);
        $I->assertSame(
            ClubInfrastructure::WEEKLY_REVENUE_PER_LEVEL[ClubInfrastructure::TYPE_PARKING],
            StadiumAmenityService::weeklyInstallment((int) $this->_team->id)
        );
        $I->seeInSource('"parking":1');

        $I->amOnRoute('club-infrastructure/index');
        $I->seeResponseCodeIsSuccessful();
        $I->seeCurrentUrlEquals(Url::to(['/stadium/view', '#' => 'club-facilities']));
        $I->seeElement('#club-facilities');
        $I->seeElement('#frmBuild_medical_center');
        $I->dontSeeElement('.infra-3d-wrap');
    }

    public function campusUsesOnlyOwnTeamLevelsAndCompletesFacilities(FunctionalTester $I): void
    {
        ClubInfrastructure::ensureForTeam((int) $this->_team->id);
        $medical = ClubInfrastructure::findOne(['team_id' => $this->_team->id, 'type' => ClubInfrastructure::TYPE_MEDICAL_CENTER]);
        $I->assertNotNull($medical);
        $medical->level = 1;
        $I->assertTrue($medical->save(false));
        $I->amOnRoute('stadium/view', ['team_id' => 1]);
        $I->seeInSource('"medical_center":{"level":1,"maxLevel":');
        $I->seeElement('script#stadium-3d-data[type="application/json"]');
        $I->seeInSource('"infrastructure":{');
        $I->seeElement('#club-facilities');
        $I->dontSeeElement('.infra-3d-wrap');
        $I->submitForm('#frmBuild_medical_center', []);
        $medical->refresh();
        $I->assertTrue($medical->isUnderConstruction());
        $I->seeCurrentUrlEquals(Url::to(['/stadium/view', '#' => 'club-facilities']));
        $I->seeInSource('"medical_center":{"level":1,"maxLevel":');
        $medical->build_ends_at = time() - 1;
        $I->assertTrue($medical->save(false));
        $I->amOnRoute('stadium/view');
        $I->seeResponseCodeIsSuccessful();
        $medical->refresh();
        $I->assertSame(2, (int) $medical->level);
        $I->seeInSource('"medical_center":{"level":2,"maxLevel":');
    }

    public function exhaustedGroupsDisableBuildsAndNewSeasonRestoresThem(FunctionalTester $I): void
    {
        $season = SeasonHelper::currentSeason();
        $this->_team->season_upgrades_season = $season;
        $this->_team->stadium_upgrades = Team::MAX_STADIUM_UPGRADES;
        $this->_team->facility_upgrades = Team::MAX_FACILITY_UPGRADES;
        $this->_team->academy_upgrades = Team::MAX_ACADEMY_UPGRADES;
        $this->_team->stadium_amenity_upgrades = Team::MAX_STADIUM_AMENITY_UPGRADES;
        $I->assertTrue($this->_team->save(false));
        $I->amOnRoute('stadium/view');
        $I->seeResponseCodeIsSuccessful();
        $I->dontSeeElement('#frmStadiumUpgrade');
        $I->seeElement('#stadium-expansion button[disabled]');
        // SIP-0293 point 1: amenities and facilities now share the same frmBuild_<type> id.
        foreach (ClubInfrastructure::ALL_TYPES as $type) {
            $I->dontSeeElement('#frmBuild_' . $type);
        }
        $I->seeInSource('0/4');
        $I->seeInSource('0/2');
        $I->seeInSource('0/3');

        // A stale client POST must still be rejected without spending money or starting work.
        $I->sendAjaxPostRequest(Url::to(['/club-infrastructure/build', 'type' => ClubInfrastructure::TYPE_MEDICAL_CENTER]), [
            Yii::$app->request->csrfParam => Yii::$app->request->getCsrfToken(),
        ]);
        $I->assertSame(
            Yii::t('app', 'Season upgrade limit reached for this group (max {max} per season).', ['max' => Team::MAX_FACILITY_UPGRADES]),
            Yii::$app->session->getFlash('error', null, false)
        );
        $this->_team->refresh();
        $I->assertSame(1000000, (int) $this->_team->budget);
        $medical = ClubInfrastructure::findOne(['team_id' => $this->_team->id, 'type' => ClubInfrastructure::TYPE_MEDICAL_CENTER]);
        $I->assertNotNull($medical);
        $I->assertFalse($medical->isUnderConstruction());

        // Facility exhaustion must not disable the independent academy group.
        $this->_team->academy_upgrades = 0;
        $I->assertTrue($this->_team->save(false));
        $I->amOnRoute('stadium/view');
        $I->dontSeeElement('#frmBuild_medical_center');
        $I->seeElement('#frmBuild_academy_support');
        $I->seeElement('#frmBuild_media_room');
        $I->dontSeeElement('#frmStadiumUpgrade');
        $I->dontSeeElement('#frmBuild_parking');

        $this->_team->season_upgrades_season = $season - 1;
        $I->assertTrue($this->_team->save(false));
        $I->amOnRoute('stadium/view');
        $I->seeElement('#frmStadiumUpgrade');
        foreach (ClubInfrastructure::ALL_TYPES as $type) {
            $I->seeElement('#frmBuild_' . $type);
        }
    }

    public function economyPageIncludesAmenityIncomeInEstimatedRevenue(FunctionalTester $I): void
    {
        ClubInfrastructure::ensureForTeam((int) $this->_team->id);
        $parking = ClubInfrastructure::findOne(['team_id' => $this->_team->id, 'type' => ClubInfrastructure::TYPE_PARKING]);
        $parking->level = 2;
        $I->assertTrue($parking->save(false));

        $expected = StadiumAmenityService::weeklyInstallment((int) $this->_team->id);
        $I->assertGreaterThan(0, $expected);

        $I->amOnRoute('economy/index');
        $I->seeResponseCodeIsSuccessful();
        $I->seeInSource('€' . number_format($expected, 0, ',', '.'));
    }
}
