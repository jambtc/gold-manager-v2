<?php

declare(strict_types=1);

use app\components\ContractSeasonRepair;
use yii\db\Migration;

/**
 * Issue #100: active contracts that start before the season they were created in (teams
 * seeded at a rollover, contracts signed from the contracts page) are shifted forward to
 * the right seasons, keeping their length. See ContractSeasonRepair.
 */
class m261227_100000_shift_contracts_started_before_creation_season extends Migration
{
    public function safeUp(): void
    {
        $changed = ContractSeasonRepair::repair();
        echo "    > contracts shifted to their creation season: {$changed}\n";
    }

    public function safeDown(): bool
    {
        // A data repair: the previous seasons were already in the past when the contracts were signed.
        echo "m261227_100000_shift_contracts_started_before_creation_season cannot be reverted.\n";
        return false;
    }
}
