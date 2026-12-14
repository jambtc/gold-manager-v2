<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PlayerAttributeHelper;

final class PlayerFreshnessAgeMultiplierTest extends \Codeception\Test\Unit
{
    private const ENV_KEYS = [
        'GM_FRESHNESS_AGE_YOUNG_MAX',
        'GM_FRESHNESS_AGE_PRIME_MAX',
        'GM_FRESHNESS_AGE_VETERAN_MAX',
        'GM_FRESHNESS_AGE_YOUNG_MULT',
        'GM_FRESHNESS_AGE_PRIME_MULT',
        'GM_FRESHNESS_AGE_VETERAN_MULT',
        'GM_FRESHNESS_AGE_OLDER_MULT',
    ];

    /** @var array<string,string|false> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_KEYS as $key) {
            $this->originalEnv[$key] = getenv($key);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        parent::tearDown();
    }

    /** @dataProvider ageMultiplierProvider */
    public function testMatchFreshnessAgeMultiplier(int $age, float $expected): void
    {
        $this->assertSame($expected, PlayerAttributeHelper::matchFreshnessAgeMultiplier($age));
    }

    /** @return array<string,array{int,float}> */
    public static function ageMultiplierProvider(): array
    {
        return [
            'young start' => [15, 0.90],
            'young end' => [21, 0.90],
            'prime start' => [22, 1.00],
            'prime end' => [28, 1.00],
            'veteran start' => [29, 1.07],
            'veteran end' => [32, 1.07],
            'older start' => [33, 1.15],
            'late career' => [42, 1.15],
        ];
    }

    public function testEnvironmentCanTuneCutoffsAndMultipliers(): void
    {
        putenv('GM_FRESHNESS_AGE_YOUNG_MAX=19');
        putenv('GM_FRESHNESS_AGE_PRIME_MAX=25');
        putenv('GM_FRESHNESS_AGE_VETERAN_MAX=30');
        putenv('GM_FRESHNESS_AGE_YOUNG_MULT=0.80');
        putenv('GM_FRESHNESS_AGE_PRIME_MULT=0.95');
        putenv('GM_FRESHNESS_AGE_VETERAN_MULT=1.10');
        putenv('GM_FRESHNESS_AGE_OLDER_MULT=1.25');

        $this->assertSame(0.80, PlayerAttributeHelper::matchFreshnessAgeMultiplier(19));
        $this->assertSame(0.95, PlayerAttributeHelper::matchFreshnessAgeMultiplier(20));
        $this->assertSame(1.10, PlayerAttributeHelper::matchFreshnessAgeMultiplier(30));
        $this->assertSame(1.25, PlayerAttributeHelper::matchFreshnessAgeMultiplier(31));
    }

    public function testInvalidEnvironmentFallsBackToCanonicalBands(): void
    {
        putenv('GM_FRESHNESS_AGE_YOUNG_MAX=30');
        putenv('GM_FRESHNESS_AGE_PRIME_MAX=20');
        putenv('GM_FRESHNESS_AGE_VETERAN_MAX=10');
        putenv('GM_FRESHNESS_AGE_YOUNG_MULT=1.20');
        putenv('GM_FRESHNESS_AGE_PRIME_MULT=0.80');
        putenv('GM_FRESHNESS_AGE_VETERAN_MULT=0.70');
        putenv('GM_FRESHNESS_AGE_OLDER_MULT=0.60');

        $this->assertSame(0.90, PlayerAttributeHelper::matchFreshnessAgeMultiplier(18));
        $this->assertSame(1.00, PlayerAttributeHelper::matchFreshnessAgeMultiplier(25));
        $this->assertSame(1.07, PlayerAttributeHelper::matchFreshnessAgeMultiplier(30));
        $this->assertSame(1.15, PlayerAttributeHelper::matchFreshnessAgeMultiplier(36));
    }
}
