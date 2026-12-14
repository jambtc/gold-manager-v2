<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Transfer;

final class TransferTest extends \Codeception\Test\Unit
{
    public function testListingDurationDefaultsToThreeDaysAndHonoursEnvironment(): void
    {
        $previous = getenv('GM_LISTING_DAYS');

        try {
            putenv('GM_LISTING_DAYS');
            $this->assertSame(3, Transfer::listingDays());

            putenv('GM_LISTING_DAYS=2');
            $this->assertSame(2, Transfer::listingDays());

            putenv('GM_LISTING_DAYS=5');
            $this->assertSame(3, Transfer::listingDays());

            putenv('GM_LISTING_DAYS=-2');
            $this->assertSame(1, Transfer::listingDays());
        } finally {
            if ($previous === false) {
                putenv('GM_LISTING_DAYS');
            } else {
                putenv('GM_LISTING_DAYS=' . $previous);
            }
        }
    }
}
