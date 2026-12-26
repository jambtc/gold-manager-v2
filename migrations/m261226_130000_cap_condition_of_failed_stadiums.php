<?php

declare(strict_types=1);

use app\models\Stadium;
use yii\db\Migration;

/**
 * Issue #77 (Sergio, option 3): while a stadium failure is active its condition does not
 * climb above the failure threshold; only the paid repair clears it. Paid maintenance used
 * to bring the condition back to 100% with the failure still active ("Condition 100%" next
 * to "Failure"). The rule is now in Stadium::conditionAfterPaidMaintenance(); this brings
 * the stadiums already in that state down to the threshold, the level a repair restores.
 */
class m261226_130000_cap_condition_of_failed_stadiums extends Migration
{
    public function safeUp(): void
    {
        $threshold = Stadium::failureConditionThreshold();
        $capped = $this->db->createCommand(
            'UPDATE {{%stadium}} SET `condition` = :cap WHERE failure_active = 1 AND `condition` > :cap',
            [':cap' => $threshold]
        )->execute();
        echo "    > failed stadiums capped to {$threshold}% condition: {$capped}\n";
    }

    public function safeDown(): bool
    {
        // A data repair: the previous values contradicted the active failure.
        echo "m261226_130000_cap_condition_of_failed_stadiums cannot be reverted.\n";
        return false;
    }
}
