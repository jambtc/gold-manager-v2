<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MemoryLimit;
use Codeception\Test\Unit;

final class MemoryLimitTest extends Unit
{
    private string $original = '';

    protected function _before(): void
    {
        $this->original = (string) ini_get('memory_limit');
    }

    protected function _after(): void
    {
        ini_set('memory_limit', $this->original);
    }

    public function testToBytes(): void
    {
        $this->assertSame(512 * 1024 * 1024, MemoryLimit::toBytes('512M'));
        $this->assertSame(1024 ** 3, MemoryLimit::toBytes('1G'));
        $this->assertSame(2048, MemoryLimit::toBytes('2k'));
        $this->assertSame(-1, MemoryLimit::toBytes('-1'));
    }

    /** A limit safely above what the test process already uses, in megabytes. */
    private function baseMb(): int
    {
        return (int) ceil(memory_get_usage(true) / 1048576) + 64;
    }

    public function testRaisesALowerLimit(): void
    {
        $base = $this->baseMb();
        ini_set('memory_limit', $base . 'M');
        MemoryLimit::raiseTo(($base + 64) . 'M');
        $this->assertSame(($base + 64) . 'M', ini_get('memory_limit'));
    }

    public function testNeverLowersAHigherLimit(): void
    {
        $base = $this->baseMb();
        ini_set('memory_limit', ($base + 64) . 'M');
        MemoryLimit::raiseTo($base . 'M');
        $this->assertSame(($base + 64) . 'M', ini_get('memory_limit'));
    }
}
