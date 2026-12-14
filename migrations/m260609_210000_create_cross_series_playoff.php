<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0158: creates cross_series_playoff and cross_series_playoff_participant tables.
 */
class m260609_210000_create_cross_series_playoff extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%cross_series_playoff}}', [
            'id'                     => $this->primaryKey(),
            'season'                 => $this->integer()->notNull(),
            'tier'                   => $this->tinyInteger()->notNull(),
            'country_code'           => $this->char(2)->notNull()->defaultValue('IT'),
            'playoff_competition_id' => $this->integer()->notNull(),
            'status'                 => "ENUM('pending','in_progress','completed') NOT NULL DEFAULT 'pending'",
            'format'                 => "ENUM('final','semifinal_final','final_four','bracket') NOT NULL DEFAULT 'final'",
            'winner_team_id'         => $this->integer()->null(),
            'runner_up_team_id'      => $this->integer()->null(),
            'created_at'             => $this->integer()->notNull(),
            'updated_at'             => $this->integer()->notNull(),
        ]);

        $this->createIndex('uidx-csp-season-tier-country', '{{%cross_series_playoff}}', ['season', 'tier', 'country_code'], true);
        $this->createIndex('idx-csp-status', '{{%cross_series_playoff}}', 'status');

        $this->addForeignKey('fk-csp-playoff_competition_id', '{{%cross_series_playoff}}', 'playoff_competition_id', '{{%competition}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-csp-winner_team_id', '{{%cross_series_playoff}}', 'winner_team_id', '{{%team}}', 'id', 'SET NULL', 'CASCADE');
        $this->addForeignKey('fk-csp-runner_up_team_id', '{{%cross_series_playoff}}', 'runner_up_team_id', '{{%team}}', 'id', 'SET NULL', 'CASCADE');

        $this->createTable('{{%cross_series_playoff_participant}}', [
            'id'                   => $this->primaryKey(),
            'playoff_id'           => $this->integer()->notNull(),
            'team_id'              => $this->integer()->notNull(),
            'source_competition_id'=> $this->integer()->notNull(),
            'seed'                 => $this->tinyInteger()->notNull(),
            'regular_points'       => $this->integer()->notNull()->defaultValue(0),
            'regular_gd'           => $this->integer()->notNull()->defaultValue(0),
            'regular_goals_for'    => $this->integer()->notNull()->defaultValue(0),
            'created_at'           => $this->integer()->notNull(),
        ]);

        $this->createIndex('uidx-cspp-playoff-team', '{{%cross_series_playoff_participant}}', ['playoff_id', 'team_id'], true);
        $this->createIndex('idx-cspp-playoff-seed', '{{%cross_series_playoff_participant}}', ['playoff_id', 'seed']);

        $this->addForeignKey('fk-cspp-playoff_id', '{{%cross_series_playoff_participant}}', 'playoff_id', '{{%cross_series_playoff}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-cspp-team_id', '{{%cross_series_playoff_participant}}', 'team_id', '{{%team}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-cspp-source_competition_id', '{{%cross_series_playoff_participant}}', 'source_competition_id', '{{%competition}}', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk-cspp-source_competition_id', '{{%cross_series_playoff_participant}}');
        $this->dropForeignKey('fk-cspp-team_id', '{{%cross_series_playoff_participant}}');
        $this->dropForeignKey('fk-cspp-playoff_id', '{{%cross_series_playoff_participant}}');
        $this->dropTable('{{%cross_series_playoff_participant}}');

        $this->dropForeignKey('fk-csp-runner_up_team_id', '{{%cross_series_playoff}}');
        $this->dropForeignKey('fk-csp-winner_team_id', '{{%cross_series_playoff}}');
        $this->dropForeignKey('fk-csp-playoff_competition_id', '{{%cross_series_playoff}}');
        $this->dropTable('{{%cross_series_playoff}}');
    }
}
