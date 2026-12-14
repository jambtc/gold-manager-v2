<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0128: creates manager_trophy table for trophy room and career archive.
 */
class m260609_220000_create_manager_trophy extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%manager_trophy}}', [
            'id'             => $this->primaryKey(),
            'user_id'        => $this->integer()->notNull(),
            'type'           => $this->string(60)->notNull(),
            'season'         => $this->integer()->notNull()->defaultValue(0),
            'competition_id' => $this->integer()->null(),
            'team_id'        => $this->integer()->null(),
            'description'    => $this->string(255)->notNull()->defaultValue(''),
            'earned_at'      => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx-mt-user_id', '{{%manager_trophy}}', 'user_id');
        $this->createIndex('idx-mt-type-season', '{{%manager_trophy}}', ['type', 'season']);
        $this->createIndex('uidx-mt-user-type-season-team', '{{%manager_trophy}}', ['user_id', 'type', 'season', 'team_id'], true);

        $this->addForeignKey('fk-mt-user_id', '{{%manager_trophy}}', 'user_id', '{{%user}}', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk-mt-user_id', '{{%manager_trophy}}');
        $this->dropTable('{{%manager_trophy}}');
    }
}
