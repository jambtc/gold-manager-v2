<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\TeamTransaction;

final class TeamTransactionTest extends \Codeception\Test\Unit
{
    public function testPlayerAndStaffWageCategoriesHaveDedicatedMeta(): void
    {
        $player = TeamTransaction::meta(TeamTransaction::CAT_PLAYER_WAGES);
        $staff = TeamTransaction::meta(TeamTransaction::CAT_STAFF_WAGES);

        $this->assertSame('💼', $player['icon']);
        $this->assertSame('Player wages', $player['label']);
        $this->assertSame('🧑‍💼', $staff['icon']);
        $this->assertSame('Staff wages', $staff['label']);
    }

    public function testLegacyWagesCategoryRemainsLegacyMetaOnly(): void
    {
        $legacy = TeamTransaction::meta(TeamTransaction::CAT_WAGES);

        $this->assertSame('💼', $legacy['icon']);
        $this->assertSame('Wages', $legacy['label']);
    }

    public function testStadiumAmenityRevenueCategoryHasDedicatedMeta(): void
    {
        $meta = TeamTransaction::meta(TeamTransaction::CAT_STADIUM_AMENITY_REVENUE);

        $this->assertSame('🅿️', $meta['icon']);
        $this->assertSame('Stadium amenity revenue', $meta['label']);
    }
}
