<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\components\StadiumAmenityService;
use app\models\ClubInfrastructure;
use Yii;

/**
 * SIP-0279: i 7 ampliamenti stadio riusano l'economia di ClubInfrastructure ma solo 3
 * (parking/museum/shopping_mall) generano ricavo passivo settimanale via
 * StadiumAmenityService.
 *
 * SIP-0289 DEP-09: gates/roof_upgrade/screen_upgrade ora alimentano un
 * attendanceBonus condiviso in getTeamBonuses() (prima erano no-op anche li).
 * heated_pitch resta deliberatamente no-op (il meteo non ha ancora un effetto
 * di gioco da mitigare).
 */
final class ClubInfrastructureStadiumAmenityTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 995072;

    protected function _before(): void
    {
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'name' => '_amenity_test_', 'is_cpu' => 1, 'budget' => 0,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->db->createCommand()->delete('{{%club_infrastructure}}', ['team_id' => self::TEAM_ID])->execute();
        Yii::$app->db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    private function build(string $type, int $level): void
    {
        $row = new ClubInfrastructure();
        $row->team_id = self::TEAM_ID;
        $row->type = $type;
        $row->level = $level;
        $row->save(false);
    }

    public function testHeatedPitchStaysNoOpInGameplayBonuses(): void
    {
        $baseline = ClubInfrastructure::getTeamBonuses(self::TEAM_ID);

        $this->build(ClubInfrastructure::TYPE_HEATED_PITCH, 10);

        $this->assertSame(
            $baseline,
            ClubInfrastructure::getTeamBonuses(self::TEAM_ID),
            'heated_pitch is deferred by SIP-0289: weather has no gameplay effect to mitigate yet'
        );
    }

    public function testRevenueAmenitiesStayOutOfGameplayBonuses(): void
    {
        $baseline = ClubInfrastructure::getTeamBonuses(self::TEAM_ID);

        foreach ([ClubInfrastructure::TYPE_PARKING, ClubInfrastructure::TYPE_MUSEUM, ClubInfrastructure::TYPE_SHOPPING_MALL] as $type) {
            $this->build($type, 3);
        }

        $this->assertSame(
            $baseline,
            ClubInfrastructure::getTeamBonuses(self::TEAM_ID),
            'passive-revenue amenities only feed StadiumAmenityService, never getTeamBonuses'
        );
    }

    public function testAttendanceTriadOnlyAffectsAttendanceBonus(): void
    {
        $baseline = ClubInfrastructure::getTeamBonuses(self::TEAM_ID);

        $this->build(ClubInfrastructure::TYPE_GATES, 3);
        $this->build(ClubInfrastructure::TYPE_ROOF_UPGRADE, 3);
        $this->build(ClubInfrastructure::TYPE_SCREEN_UPGRADE, 3);

        $expected = $baseline;
        $expected['attendanceBonus'] = 3 * 3 * 0.005; // 3 types x level 3 x 0.005
        $this->assertSame($expected, ClubInfrastructure::getTeamBonuses(self::TEAM_ID));
    }

    public function testAttendanceBonusCapsAtMaxInvestment(): void
    {
        $this->build(ClubInfrastructure::TYPE_GATES, 10);
        $this->build(ClubInfrastructure::TYPE_ROOF_UPGRADE, 10);
        $this->build(ClubInfrastructure::TYPE_SCREEN_UPGRADE, 10);

        $this->assertSame(0.15, ClubInfrastructure::getTeamBonuses(self::TEAM_ID)['attendanceBonus']);
    }

    public function testWeeklyInstallmentIsZeroWithoutAmenities(): void
    {
        $this->assertSame(0, StadiumAmenityService::weeklyInstallment(self::TEAM_ID));
    }

    public function testWeeklyInstallmentSumsOnlyRevenueTypesByLevel(): void
    {
        $this->build(ClubInfrastructure::TYPE_PARKING, 2);       // 2000 * 2 = 4000
        $this->build(ClubInfrastructure::TYPE_MUSEUM, 1);        // 3500 * 1 = 3500
        $this->build(ClubInfrastructure::TYPE_SHOPPING_MALL, 2); // 6000 * 2 = 12000
        // Attendance-bonus type at a high level must never add weekly revenue.
        $this->build(ClubInfrastructure::TYPE_GATES, 3);

        $this->assertSame(4000 + 3500 + 12000, StadiumAmenityService::weeklyInstallment(self::TEAM_ID));
    }

    public function testWeeklyInstallmentIgnoresLevelZeroRows(): void
    {
        $this->build(ClubInfrastructure::TYPE_PARKING, 0);

        $this->assertSame(0, StadiumAmenityService::weeklyInstallment(self::TEAM_ID));
    }

    public function testTalentGrowthModCapsAtSeventyPercentWithBothTypesMaxed(): void
    {
        $this->build(ClubInfrastructure::TYPE_PERFORMANCE_LAB, 10);
        $this->build(ClubInfrastructure::TYPE_ACADEMY_SUPPORT, 10);

        // 2%/level x10 + 5%/level x10 = 70, exactly the new cap (SIP-0289).
        $this->assertSame(1.70, ClubInfrastructure::getTeamBonuses(self::TEAM_ID)['talentGrowthMod']);
    }

    public function testInjuryPreventionModCapsAtEightyPercent(): void
    {
        $this->build(ClubInfrastructure::TYPE_PHYSIO_ROOM, 10);

        // 10%/level x10 = 1.0 uncapped, but SIP-0289 deliberately caps below that.
        $this->assertSame(0.80, ClubInfrastructure::getTeamBonuses(self::TEAM_ID)['injuryPreventionMod']);
    }

    public function testMedicalRecoveryPctCapsAtNinetyPercent(): void
    {
        $this->build(ClubInfrastructure::TYPE_MEDICAL_CENTER, 10);

        $this->assertSame(0.90, ClubInfrastructure::getTeamBonuses(self::TEAM_ID)['medicalRecoveryPct']);
    }

    public function testMediaRightsBonusCapsAtTenPercent(): void
    {
        $this->build(ClubInfrastructure::TYPE_MEDIA_ROOM, 10);

        $this->assertSame(0.10, ClubInfrastructure::getTeamBonuses(self::TEAM_ID)['mediaRightsBonus']);
    }
}
