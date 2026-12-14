<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CpuDifficultyHelper;
use app\components\PhysicalHelper;
use app\components\TrainingPlayerHelper;
use app\models\Staff;
use Codeception\Test\Unit;

final class CpuAutonomyTest extends Unit
{
    public function testCpuTrainingPresetRecoversTiredPlayers(): void
    {
        $veryTired = TrainingPlayerHelper::automaticRolePreset('DF', 40);
        $tired = TrainingPlayerHelper::automaticRolePreset('DF', 65);
        $recovering = TrainingPlayerHelper::automaticRolePreset('DF', 80);
        $ready = TrainingPlayerHelper::automaticRolePreset('DF', 95);

        $this->assertSame(10, PhysicalHelper::dailyFreshnessDelta(
            $veryTired['alloc_forma'] + $veryTired['alloc_cond']
        ));
        $this->assertSame(7, PhysicalHelper::dailyFreshnessDelta(
            $tired['alloc_forma'] + $tired['alloc_cond']
        ));
        $this->assertSame(4, PhysicalHelper::dailyFreshnessDelta(
            $recovering['alloc_forma'] + $recovering['alloc_cond']
        ));
        $this->assertSame(0, PhysicalHelper::dailyFreshnessDelta(
            $ready['alloc_forma'] + $ready['alloc_cond']
        ));
        $this->assertSame(30, $recovering['alloc_df']);
    }

    public function testCpuDifficultySelectsStableModuleFromAppropriatePool(): void
    {
        $ranking = [
            ['module' => '3-5-2', 'strength' => ['starters' => 11]],
            ['module' => '4-4-2', 'strength' => ['starters' => 11]],
            ['module' => '4-3-3', 'strength' => ['starters' => 11]],
            ['module' => '5-3-2', 'strength' => ['starters' => 10]],
        ];

        $this->assertSame('3-5-2', CpuDifficultyHelper::selectRankedModule(
            $ranking,
            'hardcore',
            44
        ));
        $this->assertSame('4-4-2', CpuDifficultyHelper::selectRankedModule(
            $ranking,
            'normal',
            43
        ));
        $this->assertSame('4-3-3', CpuDifficultyHelper::selectRankedModule(
            $ranking,
            'casual',
            44
        ));
    }

    public function testCpuModuleSelectionMaximizesStartersWhenNoCompleteLineupExists(): void
    {
        $ranking = [
            ['module' => '3-5-2', 'score' => 45, 'strength' => ['starters' => 10]],
            ['module' => '4-4-2', 'score' => 60, 'strength' => ['starters' => 9]],
        ];

        $this->assertSame('3-5-2', CpuDifficultyHelper::selectRankedModule(
            $ranking,
            'casual',
            1,
            '4-2-3-1'
        ));
    }

    public function testCpuModuleSelectionFallsBackWhenRankingIsEmpty(): void
    {
        $this->assertSame('4-2-3-1', CpuDifficultyHelper::selectRankedModule(
            [],
            'casual',
            1,
            '4-2-3-1'
        ));
    }

    public function testCoachStyleBiasesModuleWithoutAcceptingIncompleteLineup(): void
    {
        $ranking = [
            ['module' => '4-4-2', 'score' => 50.0, 'strength' => ['starters' => 11]],
            ['module' => '4-3-3', 'score' => 49.0, 'strength' => ['starters' => 11]],
            ['module' => '5-3-2', 'score' => 49.0, 'strength' => ['starters' => 11]],
            ['module' => '3-4-3', 'score' => 60.0, 'strength' => ['starters' => 10]],
        ];

        $this->assertSame('4-3-3', CpuDifficultyHelper::selectRankedModule(
            $ranking,
            'hardcore',
            1,
            '4-4-2',
            Staff::STYLE_OFFENSIVE,
            100,
            10
        ));
        $this->assertSame('5-3-2', CpuDifficultyHelper::selectRankedModule(
            $ranking,
            'hardcore',
            1,
            '4-4-2',
            Staff::STYLE_DEFENSIVE,
            100,
            10
        ));
    }

    public function testWeeklyCpuModuleChoiceIsStable(): void
    {
        $ranking = [
            ['module' => '4-4-2w', 'score' => 50.0, 'strength' => ['starters' => 11]],
            ['module' => '4-3-3w', 'score' => 50.0, 'strength' => ['starters' => 11]],
            ['module' => '3-5-2w', 'score' => 50.0, 'strength' => ['starters' => 11]],
        ];

        $first = CpuDifficultyHelper::selectRankedModule(
            $ranking,
            'casual',
            12,
            '4-4-2',
            Staff::STYLE_WING_PLAY,
            100,
            7
        );
        $second = CpuDifficultyHelper::selectRankedModule(
            $ranking,
            'casual',
            12,
            '4-4-2',
            Staff::STYLE_WING_PLAY,
            100,
            7
        );

        $this->assertSame($first, $second);
        $this->assertContains($first, ['4-4-2w', '4-3-3w', '3-5-2w']);
    }

    public function testCoachTierControlsRankedModulePool(): void
    {
        $ranking = [
            ['module' => '4-4-2', 'score' => 60.0, 'strength' => ['starters' => 11]],
            ['module' => '4-3-3', 'score' => 59.0, 'strength' => ['starters' => 11]],
            ['module' => '3-5-2', 'score' => 58.0, 'strength' => ['starters' => 11]],
            ['module' => '5-3-2', 'score' => 57.0, 'strength' => ['starters' => 11]],
        ];

        $this->assertSame('4-4-2', CpuDifficultyHelper::selectRankedModule(
            $ranking,
            'casual',
            99,
            '4-2-3-1',
            Staff::STYLE_BALANCED,
            10,
            7,
            4
        ));
        $this->assertContains(CpuDifficultyHelper::selectRankedModule(
            $ranking,
            'hardcore',
            99,
            '4-2-3-1',
            Staff::STYLE_BALANCED,
            10,
            7,
            1
        ), ['4-4-2', '4-3-3', '3-5-2', '5-3-2']);
    }

    public function testTacticalCoachRecognizesFourOneThreeTwo(): void
    {
        $this->assertSame(2.5, CpuDifficultyHelper::coachModuleAffinity(
            Staff::STYLE_TACTICAL,
            '4-1-3-2'
        ));
    }
}
