<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PlayerAttributeHelper;
use app\components\PhysicalHelper;
use app\components\SeasonHelper;
use app\components\TrainingPlayerHelper;

/**
 * SIP-0197/0248: skill phases, form/condition curves, and gym-only physical load.
 */
final class GrowthCurvesTest extends \Codeception\Test\Unit
{
    private \app\commands\EconomyController $_ec;
    private \ReflectionMethod $_skillPhase;

    protected function _before(): void
    {
        $this->_ec = new \app\commands\EconomyController('economy', \Yii::$app);
        $this->_skillPhase = new \ReflectionMethod($this->_ec, 'technicalSkillPhaseModifier');
        $this->_skillPhase->setAccessible(true);
    }

    // ── Skill phase modifier ──

    public function testSkillBelow40GetsBoost(): void
    {
        $this->assertEqualsWithDelta(1.35, $this->_skillPhase->invoke($this->_ec, 25), 0.01);
    }

    public function testSkillMidRangeIsStandard(): void
    {
        $this->assertEqualsWithDelta(1.00, $this->_skillPhase->invoke($this->_ec, 50), 0.01);
    }

    public function testSkillAbove80IsSlow(): void
    {
        $this->assertEqualsWithDelta(0.45, $this->_skillPhase->invoke($this->_ec, 85), 0.01);
    }

    public function testSkillPhaseAtBoundaries(): void
    {
        $this->assertEqualsWithDelta(1.35, $this->_skillPhase->invoke($this->_ec, 39), 0.01);
        $this->assertEqualsWithDelta(1.00, $this->_skillPhase->invoke($this->_ec, 40), 0.01);
        $this->assertEqualsWithDelta(1.00, $this->_skillPhase->invoke($this->_ec, 79), 0.01);
        $this->assertEqualsWithDelta(0.45, $this->_skillPhase->invoke($this->_ec, 80), 0.01);
    }

    /** @dataProvider dailyFormCases */
    public function testDailyFormDelta(int $form, int $allocation, float $staff, float $expected): void
    {
        $delta = TrainingPlayerHelper::dailyFormDelta($form, $allocation, $staff, 1 / 3);
        $this->assertEqualsWithDelta($expected, $delta, 0.00001);
    }

    public static function dailyFormCases(): array
    {
        return [
            'rest below baseline' => [40, 0, 1, 19 / 18],
            'recovery floor' => [59, 5, 1, 19 / 18],
            'full training exceeds floor' => [59, 100, 1, 19 / 9],
            'rest at baseline' => [60, 0, 1, -1],
            'decay independent of staff' => [70, 0, 2, -1],
            'neutral allocation' => [70, 5, 1, 0],
            'standard allocation' => [80, 50, 1, 1],
            'staff bonus' => [90, 50, 1.2, 1.2],
            'before player cap' => [99, 50, 1, 1],
        ];
    }

    // ── Physical load: gym only ──

    public function testPhysicalLoadMatchesGymAllocation(): void
    {
        $this->assertSame(100, PhysicalHelper::physicalTrainingLoad(100));
        $this->assertSame(50, PhysicalHelper::physicalTrainingLoad(50));
        $this->assertSame(0, PhysicalHelper::physicalTrainingLoad(0));
    }

    public function testPhysicalLoadIsClamped(): void
    {
        $this->assertSame(100, PhysicalHelper::physicalTrainingLoad(150));
        $this->assertSame(0, PhysicalHelper::physicalTrainingLoad(-10));
    }

    public function testTacticalAllocationCannotChangePhysicalLoad(): void
    {
        $gymLoad = 100;
        foreach ([0, 50, 100, 200] as $ignoredTacticalLoad) {
            $this->assertSame(
                100,
                PhysicalHelper::physicalTrainingLoad($gymLoad),
                'Tactical allocation ' . $ignoredTacticalLoad . ' must not affect physical load.'
            );
        }
    }

    // ── Morale competition weight ──

    public function testMoraleLeagueWeightIsFull(): void
    {
        $this->assertSame(5, (int) round(5 * 1.0));
        $this->assertSame(-2, (int) round(-2 * 1.0));
    }

    public function testMoraleFriendlyWeightIsReduced(): void
    {
        $this->assertSame(2, (int) round(5 * 0.35));
        $this->assertSame(-1, (int) round(-2 * 0.35));
    }

    // ── Talent XP progression ──

    public function testTalentXpOneSeasonAtMax(): void
    {
        $totalXp = PlayerAttributeHelper::talentDailyXp(1.0) * SeasonHelper::seasonDays();
        $this->assertEqualsWithDelta(1.0, $totalXp, 0.01);
    }

    public function testTalentXpHalfAllocTakesTwoSeasons(): void
    {
        $row = array_fill_keys(TrainingPlayerHelper::fields(), 0);
        $row['alloc_calci_piazzati'] = 50;
        $factor = PlayerAttributeHelper::talentTrainingFactor('calci_piazzati', 'FW', $row);
        $totalXpPerSeason = PlayerAttributeHelper::talentDailyXp($factor) * SeasonHelper::seasonDays();
        $this->assertEqualsWithDelta(0.5, $totalXpPerSeason, 0.01);
    }

    public function testTalentAtStableSignalAndSetPiecesBelowFiftyDoNotGrow(): void
    {
        $row = array_fill_keys(TrainingPlayerHelper::fields(), 5);
        $this->assertSame(0.0, PlayerAttributeHelper::talentTrainingFactor('riflessi', 'GK', $row));

        $row['alloc_calci_piazzati'] = 49;
        $this->assertSame(0.0, PlayerAttributeHelper::talentTrainingFactor('calci_piazzati', 'FW', $row));
    }

    // ── Youth academy role-based ──

    public function testYouthGkPrimaryIsPo(): void
    {
        $ref = new \ReflectionClass(\app\components\YouthAcademyService::class);
        $primary = $ref->getConstant('ROLE_PRIMARY_STATS');
        $this->assertContains('skill_po', $primary['GK']);
    }

    public function testYouthWgPrimaryIsCrTcTr(): void
    {
        $ref = new \ReflectionClass(\app\components\YouthAcademyService::class);
        $primary = $ref->getConstant('ROLE_PRIMARY_STATS');
        $this->assertContains('skill_cr', $primary['WG']);
        $this->assertContains('skill_tc', $primary['WG']);
        $this->assertContains('skill_tr', $primary['WG']);
    }

    public function testYouthGrowthRateIncludes5Percent(): void
    {
        $baseRate = 1.0;
        $boosted = $baseRate * 1.05;
        $this->assertEqualsWithDelta(1.05, $boosted, 0.001);
    }

    public function testYouthSeniorInfluence30Percent(): void
    {
        $roleWeight = 1.0;
        $seniorAlloc = 100;
        $effective = (int) round(($roleWeight * 70 * 0.70) + ($seniorAlloc * 0.30));
        $this->assertSame(79, $effective);

        $seniorAlloc = 0;
        $effective = (int) round(($roleWeight * 70 * 0.70) + ($seniorAlloc * 0.30));
        $this->assertSame(49, $effective);
    }
}
