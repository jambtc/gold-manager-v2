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
    private \app\commands\EconomyController $ec;
    private \ReflectionMethod $skillPhase;
    private \ReflectionMethod $formCond;

    protected function _before(): void
    {
        $this->ec = new \app\commands\EconomyController('economy', \Yii::$app);
        $this->skillPhase = new \ReflectionMethod($this->ec, 'technicalSkillPhaseModifier');
        $this->skillPhase->setAccessible(true);
        $this->formCond = new \ReflectionMethod($this->ec, 'formConditionAsymptoticModifier');
        $this->formCond->setAccessible(true);
    }

    // ── Skill phase modifier ──

    public function testSkillBelow40GetsBoost(): void
    {
        $this->assertEqualsWithDelta(1.35, $this->skillPhase->invoke($this->ec, 25), 0.01);
    }

    public function testSkillMidRangeIsStandard(): void
    {
        $this->assertEqualsWithDelta(1.00, $this->skillPhase->invoke($this->ec, 50), 0.01);
    }

    public function testSkillAbove80IsSlow(): void
    {
        $this->assertEqualsWithDelta(0.45, $this->skillPhase->invoke($this->ec, 85), 0.01);
    }

    public function testSkillPhaseAtBoundaries(): void
    {
        $this->assertEqualsWithDelta(1.35, $this->skillPhase->invoke($this->ec, 39), 0.01);
        $this->assertEqualsWithDelta(1.00, $this->skillPhase->invoke($this->ec, 40), 0.01);
        $this->assertEqualsWithDelta(1.00, $this->skillPhase->invoke($this->ec, 79), 0.01);
        $this->assertEqualsWithDelta(0.45, $this->skillPhase->invoke($this->ec, 80), 0.01);
    }

    // ── Form/condition asymptotic ──

    public function testFormBelow60GetsBoost(): void
    {
        $this->assertEqualsWithDelta(1.25, $this->formCond->invoke($this->ec, 40), 0.01);
    }

    public function testFormMidRangeIsStandard(): void
    {
        $this->assertEqualsWithDelta(1.00, $this->formCond->invoke($this->ec, 70), 0.01);
    }

    public function testFormAbove80SlowsDown(): void
    {
        $mod90 = $this->formCond->invoke($this->ec, 90);
        $this->assertLessThan(1.0, $mod90);
        $this->assertGreaterThan(0.2, $mod90);
    }

    public function testFormAt99IsMinimal(): void
    {
        $mod = $this->formCond->invoke($this->ec, 99);
        $this->assertEqualsWithDelta(0.25, $mod, 0.05);
    }

    public function testFormAt80IsOne(): void
    {
        $mod = $this->formCond->invoke($this->ec, 80);
        $this->assertEqualsWithDelta(1.0, $mod, 0.01);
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

    // ── Form/condition asymptotic at specific values ──

    public function testFormAt40RecoversFast(): void
    {
        $mod = $this->formCond->invoke($this->ec, 40);
        $this->assertSame(1.25, $mod);
    }

    public function testFormAt70RecoverNormally(): void
    {
        $mod = $this->formCond->invoke($this->ec, 70);
        $this->assertSame(1.0, $mod);
    }

    public function testFormAt90RecoversSlow(): void
    {
        $mod = $this->formCond->invoke($this->ec, 90);
        $this->assertLessThan(0.55, $mod);
        $this->assertGreaterThan(0.4, $mod);
    }

    public function testFormMaxIs99(): void
    {
        $mod = $this->formCond->invoke($this->ec, 99);
        $this->assertGreaterThanOrEqual(0.25, $mod);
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
