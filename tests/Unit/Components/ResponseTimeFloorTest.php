<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ResponseTimeFloor;

final class ResponseTimeFloorTest extends \Codeception\Test\Unit
{
    public function testWaitsUpToTheFloorWhenTheWorkWasFast(): void
    {
        $slept = null;
        $waited = ResponseTimeFloor::wait(microtime(true), 2000, 0, function (int $us) use (&$slept): void { $slept = $us; });
        $this->assertSame($waited, $slept);
        $this->assertGreaterThan(1_990_000, $waited);
        $this->assertLessThanOrEqual(2_000_000, $waited);
    }

    public function testDoesNotWaitWhenTheWorkAlreadyTookLonger(): void
    {
        $called = false;
        $waited = ResponseTimeFloor::wait(microtime(true) - 3.0, 2000, 0, function () use (&$called): void { $called = true; });
        $this->assertSame(0, $waited);
        $this->assertFalse($called);
    }

    public function testJitterStaysWithinItsBound(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $waited = ResponseTimeFloor::wait(microtime(true), 1000, 400, static function (): void {});
            $this->assertGreaterThan(990_000, $waited);
            $this->assertLessThanOrEqual(1_400_000, $waited);
        }
    }
}
