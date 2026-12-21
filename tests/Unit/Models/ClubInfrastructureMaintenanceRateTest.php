<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\components\SeasonHelper;
use app\models\ClubInfrastructure;
use Yii;

/**
 * SIP-0289 DEP-11.A: maintenanceCost() used a single global rate (1% PER WEEK, about
 * 12.9%/season) identical for all 13 types. Now each type has its own seasonal rate,
 * prorated to one week by real days (not a cycle count) — these tests pin both halves:
 * the per-type differentiation, and the day-based proration formula itself.
 */
final class ClubInfrastructureMaintenanceRateTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 995073;

    protected function _before(): void
    {
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'name' => '_maint_rate_test_', 'is_cpu' => 1, 'budget' => 0,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->db->createCommand()->delete('{{%club_infrastructure}}', ['team_id' => self::TEAM_ID])->execute();
        Yii::$app->db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    private function build(string $type, int $level): ClubInfrastructure
    {
        $row = new ClubInfrastructure();
        $row->team_id = self::TEAM_ID;
        $row->type = $type;
        $row->level = $level;
        $row->save(false);
        return $row;
    }

    /**
     * Pinned to the exact numbers in SIP-0289 DEP-11.A's worked example: medical_center
     * level 5, invested capital 50000+120000+250000+500000+1000000 = 1,920,000; seasonal
     * rate 6%; weekly = round(1920000 * 0.06 * 7/90) = round(8960.0) = 8960, versus the old
     * formula's 19200 (1% flat per week) — under half, as the SIP's example states.
     */
    public function testMedicalCenterLevelFiveMatchesTheSipWorkedExample(): void
    {
        $building = $this->build(ClubInfrastructure::TYPE_MEDICAL_CENTER, 5);

        $this->assertSame(8960, $building->maintenanceCost());
    }

    public function testDifferentTypesAtTheSameLevelAndInvestmentPayDifferentRates(): void
    {
        // Same single-level cost bracket so only the rate differs: parking L1=60000 (1%),
        // medical_center L1=50000 (6%) — picked close enough that the rate dominates.
        $parking = $this->build(ClubInfrastructure::TYPE_PARKING, 1);
        $medical = $this->build(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1);

        $weeklyFraction = SeasonHelper::WAGE_PERIOD_DAYS / SeasonHelper::seasonDays();
        $this->assertSame((int) round(60000 * 0.01 * $weeklyFraction), $parking->maintenanceCost());
        $this->assertSame((int) round(50000 * 0.06 * $weeklyFraction), $medical->maintenanceCost());
        $this->assertGreaterThan($parking->maintenanceCost(), $medical->maintenanceCost());
    }

    public function testEveryRealTypeHasAnAssignedRateNotTheFallbackDefault(): void
    {
        foreach (ClubInfrastructure::ALL_TYPES as $type) {
            $building = $this->build($type, 1);
            $this->assertGreaterThan(0, $building->maintenanceCost(), $type);
        }
    }

    public function testLevelZeroCostsNothingRegardlessOfRate(): void
    {
        $building = $this->build(ClubInfrastructure::TYPE_PERFORMANCE_LAB, 0);

        $this->assertSame(0, $building->maintenanceCost());
    }

    public function testProrationUsesRealDaysNotAFixedCycleCount(): void
    {
        // Same formula must hold for any season length, not an assumed 12 or 13 cycles.
        putenv('GM_SEASON_DAYS=30');
        try {
            $building = $this->build(ClubInfrastructure::TYPE_MUSEUM, 1); // invested 120000, rate 2%
            $expected = (int) round(120000 * 0.02 * (SeasonHelper::WAGE_PERIOD_DAYS / 30));
            $this->assertSame($expected, $building->maintenanceCost());
        } finally {
            putenv('GM_SEASON_DAYS');
        }
    }
}
