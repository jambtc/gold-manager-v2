<?php

declare(strict_types=1);

use yii\db\Migration;

class m260609_180000_add_demolition_ends_at_to_club_infrastructure extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%club_infrastructure}}', 'demolition_ends_at', $this->integer()->null()->after('build_next_cost'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%club_infrastructure}}', 'demolition_ends_at');
    }
}
