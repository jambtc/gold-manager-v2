<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0163: Paid stadium rename.
 * Tracks when the stadium name was last changed to enforce the rename cooldown.
 */
class m260612_100000_add_name_changed_at_to_stadium extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%stadium}}', 'name_changed_at', $this->integer()->null()->after('construction_next_upgrade_cost'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%stadium}}', 'name_changed_at');
    }
}
