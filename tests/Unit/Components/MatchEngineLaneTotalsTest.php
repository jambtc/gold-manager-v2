<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;
use Codeception\Test\Unit;
use ReflectionMethod;

final class MatchEngineLaneTotalsTest extends Unit
{
    public function testAverageLaneAttackUsesCanonicalCaseSensitiveKeys(): void
    {
        $method = new ReflectionMethod(MatchEngine::class, 'averageLaneAttack');

        $average = $method->invoke(null, [
            'at_L' => 30,
            'at_C' => 60,
            'at_R' => 90,
        ]);

        self::assertSame(60.0, $average);
    }
}
