<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0121: Stadium construction timer.
 * Upgrades are no longer instant; capacity grows only when construction completes.
 */
class m260606_220000_add_construction_to_stadium extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%stadium}}', 'construction_started_at',        $this->integer()->null()->after('season_revenue'));
        $this->addColumn('{{%stadium}}', 'construction_ends_at',           $this->integer()->null()->after('construction_started_at'));
        $this->addColumn('{{%stadium}}', 'construction_capacity_delta',    $this->smallInteger()->notNull()->defaultValue(0)->after('construction_ends_at'));
        $this->addColumn('{{%stadium}}', 'construction_level_delta',       $this->tinyInteger()->notNull()->defaultValue(0)->after('construction_capacity_delta'));
        $this->addColumn('{{%stadium}}', 'construction_next_upgrade_cost', $this->integer()->notNull()->defaultValue(0)->after('construction_level_delta'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%stadium}}', 'construction_next_upgrade_cost');
        $this->dropColumn('{{%stadium}}', 'construction_level_delta');
        $this->dropColumn('{{%stadium}}', 'construction_capacity_delta');
        $this->dropColumn('{{%stadium}}', 'construction_ends_at');
        $this->dropColumn('{{%stadium}}', 'construction_started_at');
    }
}
