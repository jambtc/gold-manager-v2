<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;

final class MatchEngineTalentParityTest extends \Codeception\Test\Unit
{
    /** @dataProvider talentZoneProvider */
    public function testTalentActivationUsesActualPitchZone(string $code, int $zone, bool $expected): void
    {
        $method = new \ReflectionMethod(MatchEngine::class, 'talentZoneRelevant');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(new MatchEngine(), $code, $zone));
    }

    /** @return iterable<string,array{string,int,bool}> */
    public static function talentZoneProvider(): iterable
    {
        yield 'goalkeeper reflexes' => ['riflessi', 10, true];
        yield 'reflexes outside goal' => ['riflessi', 92, false];
        yield 'marking in defence' => ['marcatura', 32, true];
        yield 'marking in midfield' => ['marcatura', 62, true];
        yield 'marking in attack' => ['marcatura', 92, false];
        yield 'finishing in attack' => ['finalizzazione', 92, true];
        yield 'finishing in defence' => ['finalizzazione', 32, false];
        yield 'stored display attacking cell' => ['finalizzazione', 1004, true];
        yield 'stored display defensive cell' => ['finalizzazione', 1060, false];
        yield 'heading outside goal' => ['colpo_di_testa', 52, true];
        yield 'heading in goal' => ['colpo_di_testa', 10, false];
    }
}
