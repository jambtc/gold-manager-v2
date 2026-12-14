<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CoachTraitService;
use app\models\Staff;

/**
 * SIP-0211 Part B: coach-trait catalog and passive modifiers (pure, no DB).
 */
final class CoachTraitTest extends \Codeception\Test\Unit
{
    public function testCatalogHasFiveTraits(): void
    {
        $this->assertCount(5, Staff::COACH_TRAITS);
    }

    public function testActiveTraitsAreRestDayAndMotivator(): void
    {
        $this->assertTrue(Staff::isActiveTrait(Staff::TRAIT_REST_DAY));
        $this->assertTrue(Staff::isActiveTrait(Staff::TRAIT_MOTIVATOR));
        $this->assertFalse(Staff::isActiveTrait(Staff::TRAIT_FITNESS_GURU));
        $this->assertFalse(Staff::isActiveTrait(Staff::TRAIT_DRESSING_ROOM));
        $this->assertFalse(Staff::isActiveTrait(Staff::TRAIT_TACTICIAN));
        $this->assertFalse(Staff::isActiveTrait(null));
    }

    /**
     * SIP-0211 bugfix: a friendly win kept re-granting the rest day.
     *
     * The nightly cycle both consumes the rest and re-grants it, and it read the last
     * finished fixture with no competition filter — so a won friendly handed the rest back
     * every morning. The Go engine had always refused friendlies; only this side had not.
     */
    public function testFriendlyWinDoesNotEarnARestDay(): void
    {
        $this->assertFalse(
            CoachTraitService::earnsRestDay(Staff::TRAIT_REST_DAY, true, true),
            'a friendly win must not hand back the rest day'
        );
    }

    public function testCompetitiveWinEarnsARestDay(): void
    {
        $this->assertTrue(CoachTraitService::earnsRestDay(Staff::TRAIT_REST_DAY, true, false));
    }

    public function testOnlyAWinEarnsARestDay(): void
    {
        $this->assertFalse(CoachTraitService::earnsRestDay(Staff::TRAIT_REST_DAY, false, false));
    }

    public function testOnlyTheRestDayTraitEarnsIt(): void
    {
        foreach ([Staff::TRAIT_MOTIVATOR, Staff::TRAIT_FITNESS_GURU, Staff::TRAIT_TACTICIAN, null] as $trait) {
            $this->assertFalse(CoachTraitService::earnsRestDay($trait, true, false));
        }
    }

    public function testRandomTraitIsInCatalog(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->assertContains(Staff::randomTrait(), Staff::COACH_TRAITS);
        }
    }

    public function testEveryTraitHasLabelAndDescription(): void
    {
        foreach (Staff::COACH_TRAITS as $t) {
            $this->assertNotSame('', Staff::traitLabel($t));
            $this->assertNotSame('', Staff::traitDescription($t));
        }
        $this->assertSame('', Staff::traitLabel(null));
    }

    public function testFitnessGuruHalvesInjuryRisk(): void
    {
        $this->assertSame(0.5, CoachTraitService::trainingInjuryMultiplier(Staff::TRAIT_FITNESS_GURU));
        $this->assertSame(1.0, CoachTraitService::trainingInjuryMultiplier(Staff::TRAIT_TACTICIAN));
        $this->assertSame(1.0, CoachTraitService::trainingInjuryMultiplier(null));
    }

    public function testDressingRoomKeepsBenchMorale(): void
    {
        $this->assertTrue(CoachTraitService::keepsBenchMorale(Staff::TRAIT_DRESSING_ROOM));
        $this->assertFalse(CoachTraitService::keepsBenchMorale(Staff::TRAIT_MOTIVATOR));
        $this->assertFalse(CoachTraitService::keepsBenchMorale(null));
    }

    public function testTacticianSpeedsTacticTraining(): void
    {
        $this->assertSame(1.15, CoachTraitService::tacticTrainingMultiplier(Staff::TRAIT_TACTICIAN));
        $this->assertSame(1.0, CoachTraitService::tacticTrainingMultiplier(Staff::TRAIT_FITNESS_GURU));
        $this->assertSame(1.0, CoachTraitService::tacticTrainingMultiplier(null));
    }
}
