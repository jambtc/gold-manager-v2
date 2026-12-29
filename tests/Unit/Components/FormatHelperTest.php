<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FormatHelper;
use Codeception\Test\Unit;

/**
 * Issue #88: numbers on screen follow the Italian convention of the money amounts
 * (dot for thousands, comma for decimals) instead of PHP's English default.
 */
final class FormatHelperTest extends Unit
{
    public function testIntegerUsesDotForThousands(): void
    {
        $this->assertSame('9.500', FormatHelper::int(9500));
        $this->assertSame('10.009', FormatHelper::int(10009));
        $this->assertSame('1.500.000', FormatHelper::int(1500000));
        $this->assertSame('0', FormatHelper::int(0));
    }

    public function testIntegerRoundsFloats(): void
    {
        $this->assertSame('29.467', FormatHelper::int(29466.6));
    }

    public function testDecimalUsesComma(): void
    {
        $this->assertSame('57,5', FormatHelper::dec(57.5));
        $this->assertSame('0,01', FormatHelper::dec(0.01, 2));
        $this->assertSame('-1,0', FormatHelper::dec(-1));
        $this->assertSame('1.234,6', FormatHelper::dec(1234.56));
    }

    public function testNegativeDecimalCountIsTreatedAsZero(): void
    {
        $this->assertSame('58', FormatHelper::dec(57.5, -1));
    }

    public function testEuroKeepsTheCanonicalFormat(): void
    {
        $this->assertSame('€1.500.000', FormatHelper::eur(1500000));
    }
}
