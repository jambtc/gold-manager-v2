<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Bugfix F3: scout requests get an expiry once ready, like market bids.
 */
class m260611_010000_add_expires_at_to_academy_scout_request extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%academy_scout_request}}', 'expires_at', $this->integer()->null()->after('ready_at'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%academy_scout_request}}', 'expires_at');
    }
}
