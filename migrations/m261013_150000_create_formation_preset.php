<?php

declare(strict_types=1);

use yii\db\Migration;

final class m261013_150000_create_formation_preset extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%formation_preset}}', [
            'id' => $this->primaryKey(), 'team_id' => $this->integer()->notNull(),
            'slot_index' => $this->integer()->notNull(), 'name' => $this->string(60),
            'payload' => $this->text(), 'version' => $this->integer()->notNull()->defaultValue(1),
            'created_at' => $this->integer()->notNull(), 'updated_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('uq-formation-preset-slot', '{{%formation_preset}}', ['team_id', 'slot_index'], true);
        $this->addForeignKey('fk-formation-preset-team', '{{%formation_preset}}', 'team_id', '{{%team}}', 'id', 'CASCADE');
        $this->execute('ALTER TABLE {{%formation_preset}} ADD CONSTRAINT chk_formation_preset_slot CHECK (slot_index BETWEEN 1 AND 3)');
    }
    public function safeDown(): void
    {
        $this->dropTable('{{%formation_preset}}');
    }
}
