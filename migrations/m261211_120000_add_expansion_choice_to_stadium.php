<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0293 point 2: lets the manager pick between +5,000 (standard price)
 * and +10,000 seats (random 0-30% discount off double price, rolled once
 * and locked until construction starts or the choice reverts to 5,000)
 * for the next stadium upgrade step.
 */
class m261211_120000_add_expansion_choice_to_stadium extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%stadium}}', 'pending_expansion_size', $this->integer()->null()->after('construction_next_upgrade_cost'));
        $this->addColumn('{{%stadium}}', 'pending_expansion_cost', $this->integer()->null()->after('pending_expansion_size'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%stadium}}', 'pending_expansion_cost');
        $this->dropColumn('{{%stadium}}', 'pending_expansion_size');
    }
}
