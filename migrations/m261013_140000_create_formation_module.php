<?php
declare(strict_types=1);

use yii\db\Migration;

final class m261013_140000_create_formation_module extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%formation_module}}', [
            'id' => $this->primaryKey(), 'team_id' => $this->integer()->notNull(),
            'name' => $this->string(60)->notNull(), 'layout' => $this->text()->notNull(),
            'version' => $this->integer()->notNull()->defaultValue(1),
            'created_at' => $this->integer()->notNull(), 'updated_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('uq-formation-module-name', '{{%formation_module}}', ['team_id', 'name'], true);
        $this->addForeignKey('fk-formation-module-team', '{{%formation_module}}', 'team_id', '{{%team}}', 'id', 'CASCADE');
        $this->addColumn('{{%formation}}', 'custom_module_id', $this->integer());
        $this->addForeignKey('fk-formation-custom-module', '{{%formation}}', 'custom_module_id', '{{%formation_module}}', 'id', 'SET NULL');
    }
    public function safeDown(): void
    {
        $this->dropForeignKey('fk-formation-custom-module', '{{%formation}}');
        $this->dropColumn('{{%formation}}', 'custom_module_id');
        $this->dropTable('{{%formation_module}}');
    }
}
