<?php

use yii\db\Migration;

class m260609_090000_add_expires_at_to_transfer extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%transfer}}', 'expires_at', $this->integer()->null()->defaultValue(null)->after('listed_at'));
        // Backfill: listings older than 7 days get no expiry (grandfathered as indefinite).
        // New listings will have expires_at set at list time.
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%transfer}}', 'expires_at');
    }
}
