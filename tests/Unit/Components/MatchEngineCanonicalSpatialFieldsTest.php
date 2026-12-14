<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;
use Codeception\Test\Unit;
use ReflectionMethod;

/**
 * SIP-0270 step 2: withCanonicalSpatialFields() adds attack_lane/attack_lane_source/attack_side
 * to an event's detail when it already carries the legacy `side` (L/C/R from pickAttackSide()),
 * mirroring the Go contract from step 1 — minus ball_position, which PHP has no data for.
 */
final class MatchEngineCanonicalSpatialFieldsTest extends Unit
{
    private function method(): ReflectionMethod
    {
        $method = new ReflectionMethod(MatchEngine::class, 'withCanonicalSpatialFields');
        $method->setAccessible(true);
        return $method;
    }

    public function testAddsCanonicalFieldsAndKeepsExistingKeysWhenSideIsPresent(): void
    {
        $detail = $this->method()->invoke(null, [
            'side' => 'L',
            'scorer_name' => 'Mario Rossi',
            'description' => 'Gol!',
        ], 'home');

        self::assertSame('L', $detail['side'], 'legacy side key must stay for old readers');
        self::assertSame('Mario Rossi', $detail['scorer_name']);
        self::assertSame('Gol!', $detail['description']);
        self::assertSame('l', $detail['attack_lane']);
        self::assertSame('selected', $detail['attack_lane_source']);
        self::assertSame('home', $detail['attack_side']);
    }

    /** @dataProvider laneCases */
    public function testLowercasesEachLane(string $side, string $expectedLane): void
    {
        $detail = $this->method()->invoke(null, ['side' => $side], 'away');
        self::assertSame($expectedLane, $detail['attack_lane']);
        self::assertSame('selected', $detail['attack_lane_source']);
    }

    public function laneCases(): array
    {
        return [
            ['L', 'l'],
            ['C', 'c'],
            ['R', 'r'],
        ];
    }

    public function testLeavesDetailUnchangedWhenSideIsMissing(): void
    {
        $detail = ['description' => 'Sostituzione: esce X, entra Y.'];

        $result = $this->method()->invoke(null, $detail, 'home');

        self::assertSame($detail, $result);
        self::assertArrayNotHasKey('attack_lane', $result);
        self::assertArrayNotHasKey('ball_position', $result, 'PHP must never invent ball_position');
    }

    public function testLeavesDetailUnchangedWhenSideIsNotAKnownLane(): void
    {
        $detail = ['side' => 'unexpected'];

        $result = $this->method()->invoke(null, $detail, 'home');

        self::assertSame($detail, $result);
        self::assertArrayNotHasKey('attack_lane', $result);
    }
}
