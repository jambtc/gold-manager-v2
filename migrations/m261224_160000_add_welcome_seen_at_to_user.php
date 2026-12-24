<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Issue #38: the welcome page is shown once, to managers who register from now on.
 * Existing accounts are marked as already welcomed.
 */
class m261224_160000_add_welcome_seen_at_to_user extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%user}}', true)?->getColumn('welcome_seen_at') === null) {
            $this->addColumn('{{%user}}', 'welcome_seen_at', (string) $this->integer()->null()->after('last_activity_ip'));
        }
        $this->update('{{%user}}', ['welcome_seen_at' => time()], ['welcome_seen_at' => null]);
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%user}}', 'welcome_seen_at');
    }
}
