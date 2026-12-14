<?php
declare(strict_types=1);

use yii\db\Migration;

final class m261013_120000_create_competition_honour extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%competition_honour}}', [
            'id' => $this->primaryKey(),
            'source_kind' => $this->string(12)->notNull(),
            'source_id' => $this->integer()->notNull(),
            'season' => $this->integer()->notNull(),
            'series_key' => $this->string(64)->notNull(),
            'competition_id' => $this->integer(),
            'fixture_id' => $this->integer(),
            'country_code' => $this->string(2)->notNull(),
            'tier' => $this->integer(),
            'group_number' => $this->integer(),
            'competition_name' => $this->string(255)->notNull(),
            'winner_team_id' => $this->integer(),
            'winner_identity' => $this->integer()->notNull(),
            'winner_name' => $this->string(255)->notNull(),
            'color_left' => $this->string(7)->notNull(),
            'color_right' => $this->string(7)->notNull(),
            'manager_name' => $this->string(255),
            'points' => $this->integer(),
            'final_result' => $this->string(80),
            'completed_at' => $this->integer()->notNull(),
            'provenance' => $this->string(16)->notNull(),
            'version' => $this->integer()->notNull()->defaultValue(1),
            'created_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('uq-honour-source', '{{%competition_honour}}', ['source_kind', 'source_id', 'season'], true);
        $this->createIndex('idx-honour-series', '{{%competition_honour}}', ['series_key', 'season']);
        $this->addForeignKey('fk-honour-competition', '{{%competition_honour}}', 'competition_id', '{{%competition}}', 'id', 'SET NULL');
        $this->addForeignKey('fk-honour-team', '{{%competition_honour}}', 'winner_team_id', '{{%team}}', 'id', 'SET NULL');
        $this->addForeignKey('fk-honour-fixture', '{{%competition_honour}}', 'fixture_id', '{{%fixture}}', 'id', 'SET NULL');
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%competition_honour}}');
    }
}
