<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\StaffMatchProfile;

final class StaffMatchProfileTest extends \Codeception\Test\Unit
{
    public function testSharedGoldenCases(): void
    {
        $path = dirname(__DIR__, 3) . '/resources/strength/staff-match-profile-v1-golden.json';
        $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        foreach ($fixture['cases'] as $case) {
            $actual = StaffMatchProfile::fromRows($case['staff']);
            $this->assertValues($case['expected'], $actual, (float) $fixture['tolerance'], $case['name']);
        }
    }

    private function assertValues(array $expected, array $actual, float $tolerance, string $path): void
    {
        foreach ($expected as $key => $expectedValue) {
            $currentPath = $path . '.' . $key;
            $this->assertArrayHasKey($key, $actual, $currentPath);
            if (is_array($expectedValue)) {
                $this->assertValues($expectedValue, $actual[$key], $tolerance, $currentPath);
            } elseif (is_numeric($expectedValue)) {
                $this->assertEqualsWithDelta((float) $expectedValue, (float) $actual[$key], $tolerance, $currentPath);
            } else {
                $this->assertSame($expectedValue, $actual[$key], $currentPath);
            }
        }
    }
}
