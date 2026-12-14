<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0164: Stadium/infrastructure maintenance costs, condition decay and random failures.
 */
class m260612_110000_add_maintenance_fields_to_stadium_and_infrastructure extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%stadium}}', 'condition', $this->integer()->notNull()->defaultValue(100)->after('name_changed_at'));
        $this->addColumn('{{%stadium}}', 'maintenance_unpaid_weeks', $this->integer()->notNull()->defaultValue(0)->after('condition'));
        $this->addColumn('{{%stadium}}', 'failure_active', $this->tinyInteger()->notNull()->defaultValue(0)->after('maintenance_unpaid_weeks'));
        $this->addColumn('{{%stadium}}', 'last_maintenance_at', $this->integer()->null()->after('failure_active'));

        $this->addColumn('{{%club_infrastructure}}', 'condition', $this->integer()->notNull()->defaultValue(100)->after('demolition_ends_at'));
        $this->addColumn('{{%club_infrastructure}}', 'maintenance_unpaid_weeks', $this->integer()->notNull()->defaultValue(0)->after('condition'));
        $this->addColumn('{{%club_infrastructure}}', 'failure_active', $this->tinyInteger()->notNull()->defaultValue(0)->after('maintenance_unpaid_weeks'));
        $this->addColumn('{{%club_infrastructure}}', 'last_maintenance_at', $this->integer()->null()->after('failure_active'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%club_infrastructure}}', 'last_maintenance_at');
        $this->dropColumn('{{%club_infrastructure}}', 'failure_active');
        $this->dropColumn('{{%club_infrastructure}}', 'maintenance_unpaid_weeks');
        $this->dropColumn('{{%club_infrastructure}}', 'condition');

        $this->dropColumn('{{%stadium}}', 'last_maintenance_at');
        $this->dropColumn('{{%stadium}}', 'failure_active');
        $this->dropColumn('{{%stadium}}', 'maintenance_unpaid_weeks');
        $this->dropColumn('{{%stadium}}', 'condition');
    }
}
