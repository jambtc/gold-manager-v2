<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FormationAutoHelper;
use app\components\PitchZoneHelper;
use Codeception\Test\Unit;

final class FormationModuleLayoutTest extends Unit
{
    /**
     * @dataProvider moduleRoleCounts
     * @param array<string,int> $expectedCounts
     */
    public function testEveryModuleHasValidUniqueDisplaySlots(string $module, array $expectedCounts): void
    {
        $layout = FormationAutoHelper::moduleLayout($module);

        $this->assertCount(11, $layout);
        $zones = array_column($layout, 'zone');
        $this->assertCount(11, array_unique($zones), $module . ' contains duplicate cells');
        $this->assertSame(1, count(array_filter(
            $layout,
            static fn(array $slot): bool => $slot['role'] === 'GK'
                && $slot['zone'] === PitchZoneHelper::DISPLAY_GK_ZONE
        )));

        $counts = array_fill_keys(['GK', 'DF', 'MF', 'WG', 'FW'], 0);
        foreach ($layout as $slot) {
            $this->assertArrayHasKey($slot['role'], $counts, $module . ' has unknown role');
            $counts[$slot['role']]++;

            if ($slot['role'] === 'GK') {
                continue;
            }

            $this->assertGreaterThanOrEqual(1, $slot['zone']);
            $this->assertLessThanOrEqual(63, $slot['zone']);
            $row = intdiv($slot['zone'] - 1, 7) + 1;
            $this->assertTrue(match ($slot['role']) {
                'DF' => $row === 8,
                'MF' => $row >= 4 && $row <= 6,
                'WG' => $row >= 2 && $row <= 5,
                'FW' => $row >= 2 && $row <= 3,
                default => false,
            }, sprintf('%s places %s in invalid display row %d', $module, $slot['role'], $row));
        }

        $this->assertSame($expectedCounts, $counts);
    }

    public function testModuleCatalogMatchesValidatedLayouts(): void
    {
        $this->assertSame(array_keys($this->moduleRoleCounts()), FormationAutoHelper::moduleOptions());
    }

    public function testFourOneThreeTwoKeepsHoldingMidfielderSeparate(): void
    {
        $midfieldZones = array_values(array_map(
            static fn(array $slot): int => $slot['zone'],
            array_filter(
                FormationAutoHelper::moduleLayout('4-1-3-2'),
                static fn(array $slot): bool => $slot['role'] === 'MF'
            )
        ));

        $this->assertSame([39, 23, 25, 27], $midfieldZones);
    }

    /** @return array<string,array{0:string,1:array<string,int>}> */
    public function moduleRoleCounts(): array
    {
        return [
            '4-4-2' => ['4-4-2', ['GK' => 1, 'DF' => 4, 'MF' => 4, 'WG' => 0, 'FW' => 2]],
            '4-4-2w' => ['4-4-2w', ['GK' => 1, 'DF' => 4, 'MF' => 2, 'WG' => 2, 'FW' => 2]],
            '4-3-3' => ['4-3-3', ['GK' => 1, 'DF' => 4, 'MF' => 3, 'WG' => 0, 'FW' => 3]],
            '4-3-3w' => ['4-3-3w', ['GK' => 1, 'DF' => 4, 'MF' => 3, 'WG' => 2, 'FW' => 1]],
            '3-5-2' => ['3-5-2', ['GK' => 1, 'DF' => 3, 'MF' => 5, 'WG' => 0, 'FW' => 2]],
            '3-5-2w' => ['3-5-2w', ['GK' => 1, 'DF' => 3, 'MF' => 3, 'WG' => 2, 'FW' => 2]],
            '5-3-2' => ['5-3-2', ['GK' => 1, 'DF' => 5, 'MF' => 3, 'WG' => 0, 'FW' => 2]],
            '4-2-3-1' => ['4-2-3-1', ['GK' => 1, 'DF' => 4, 'MF' => 5, 'WG' => 0, 'FW' => 1]],
            '4-2-3-1w' => ['4-2-3-1w', ['GK' => 1, 'DF' => 4, 'MF' => 3, 'WG' => 2, 'FW' => 1]],
            '4-5-1' => ['4-5-1', ['GK' => 1, 'DF' => 4, 'MF' => 5, 'WG' => 0, 'FW' => 1]],
            '4-5-1w' => ['4-5-1w', ['GK' => 1, 'DF' => 4, 'MF' => 3, 'WG' => 2, 'FW' => 1]],
            '3-4-3' => ['3-4-3', ['GK' => 1, 'DF' => 3, 'MF' => 4, 'WG' => 0, 'FW' => 3]],
            '3-4-3w' => ['3-4-3w', ['GK' => 1, 'DF' => 3, 'MF' => 4, 'WG' => 2, 'FW' => 1]],
            '4-1-4-1' => ['4-1-4-1', ['GK' => 1, 'DF' => 4, 'MF' => 5, 'WG' => 0, 'FW' => 1]],
            '4-3-2-1' => ['4-3-2-1', ['GK' => 1, 'DF' => 4, 'MF' => 3, 'WG' => 0, 'FW' => 3]],
            '5-4-1' => ['5-4-1', ['GK' => 1, 'DF' => 5, 'MF' => 4, 'WG' => 0, 'FW' => 1]],
            '4-1-3-2' => ['4-1-3-2', ['GK' => 1, 'DF' => 4, 'MF' => 4, 'WG' => 0, 'FW' => 2]],
        ];
    }
}
