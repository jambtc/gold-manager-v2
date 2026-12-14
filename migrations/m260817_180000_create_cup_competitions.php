<?php

declare(strict_types=1);

use yii\db\Migration;

/** SIP-0214: national cups + international Champions Cup knockout brackets. */
final class m260817_180000_create_cup_competitions extends Migration
{
    private const JOB = 'game.cup_progress';

    public function safeUp(): void
    {
        $this->createTable('{{%cup_tournament}}', [
            'id' => $this->primaryKey(),
            'competition_id' => $this->integer()->notNull(),
            'scope' => $this->string(20)->notNull(),
            'country_code' => $this->string(2)->notNull(),
            'season' => $this->integer()->notNull(),
            'status' => $this->string(20)->notNull()->defaultValue('in_progress'),
            'current_round' => $this->integer()->notNull()->defaultValue(1),
            'total_rounds' => $this->integer()->notNull(),
            'winner_team_id' => $this->integer()->null(),
            'runner_up_team_id' => $this->integer()->null(),
            'prize_paid' => $this->tinyInteger(1)->notNull()->defaultValue(0),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('uq-cup-tournament-competition', '{{%cup_tournament}}', 'competition_id', true);
        $this->createIndex('uq-cup-tournament-scope-country-season', '{{%cup_tournament}}', ['scope', 'country_code', 'season'], true);
        $this->addForeignKey('fk-cup-tournament-competition', '{{%cup_tournament}}', 'competition_id', '{{%competition}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-cup-tournament-winner', '{{%cup_tournament}}', 'winner_team_id', '{{%team}}', 'id', 'SET NULL', 'CASCADE');
        $this->addForeignKey('fk-cup-tournament-runner', '{{%cup_tournament}}', 'runner_up_team_id', '{{%team}}', 'id', 'SET NULL', 'CASCADE');

        $this->createTable('{{%cup_participant}}', [
            'id' => $this->primaryKey(),
            'cup_id' => $this->integer()->notNull(),
            'team_id' => $this->integer()->notNull(),
            'source_competition_id' => $this->integer()->null(),
            'qualification_rank' => $this->integer()->notNull()->defaultValue(0),
            'seed' => $this->integer()->notNull(),
            'eliminated_round' => $this->integer()->null(),
            'created_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('uq-cup-participant-team', '{{%cup_participant}}', ['cup_id', 'team_id'], true);
        $this->createIndex('uq-cup-participant-seed', '{{%cup_participant}}', ['cup_id', 'seed'], true);
        $this->addForeignKey('fk-cup-participant-cup', '{{%cup_participant}}', 'cup_id', '{{%cup_tournament}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-cup-participant-team', '{{%cup_participant}}', 'team_id', '{{%team}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-cup-participant-source', '{{%cup_participant}}', 'source_competition_id', '{{%competition}}', 'id', 'SET NULL', 'CASCADE');

        $this->createTable('{{%cup_tie}}', [
            'id' => $this->primaryKey(),
            'cup_id' => $this->integer()->notNull(),
            'round_no' => $this->integer()->notNull(),
            'tie_order' => $this->integer()->notNull(),
            'home_team_id' => $this->integer()->null(),
            'away_team_id' => $this->integer()->null(),
            'fixture_id' => $this->integer()->null(),
            'winner_team_id' => $this->integer()->null(),
            'status' => $this->string(20)->notNull()->defaultValue('scheduled'),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('uq-cup-tie-round-order', '{{%cup_tie}}', ['cup_id', 'round_no', 'tie_order'], true);
        $this->createIndex('uq-cup-tie-fixture', '{{%cup_tie}}', 'fixture_id', true);
        $this->addForeignKey('fk-cup-tie-cup', '{{%cup_tie}}', 'cup_id', '{{%cup_tournament}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-cup-tie-home', '{{%cup_tie}}', 'home_team_id', '{{%team}}', 'id', 'SET NULL', 'CASCADE');
        $this->addForeignKey('fk-cup-tie-away', '{{%cup_tie}}', 'away_team_id', '{{%team}}', 'id', 'SET NULL', 'CASCADE');
        $this->addForeignKey('fk-cup-tie-winner', '{{%cup_tie}}', 'winner_team_id', '{{%team}}', 'id', 'SET NULL', 'CASCADE');
        $this->addForeignKey('fk-cup-tie-fixture', '{{%cup_tie}}', 'fixture_id', '{{%fixture}}', 'id', 'SET NULL', 'CASCADE');

        $this->addColumn('{{%fixture}}', 'home_penalties', $this->tinyInteger()->unsigned()->null()->after('away_score'));
        $this->addColumn('{{%fixture}}', 'away_penalties', $this->tinyInteger()->unsigned()->null()->after('home_penalties'));

        $now = time();
        $this->upsert('{{%orchestrator_schedule}}', [
            'job_name' => self::JOB,
            'enabled' => 1,
            'schedule_type' => 'interval',
            'cron_expr' => null,
            'interval_seconds' => 60,
            'timezone' => 'Europe/Rome',
            'next_run_at' => $now + 30,
            'payload_json' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            'enabled' => 1,
            'interval_seconds' => 60,
            'next_run_at' => $now + 30,
            'updated_at' => $now,
        ]);
    }

    public function safeDown(): void
    {
        $this->delete('{{%orchestrator_schedule}}', ['job_name' => self::JOB]);
        $competitionIds = $this->db->createCommand(
            'SELECT competition_id FROM {{%cup_tournament}}'
        )->queryColumn();
        if ($competitionIds !== []) {
            $this->delete('{{%fixture}}', ['competition_id' => $competitionIds]);
            $this->delete('{{%cup_tournament}}', ['competition_id' => $competitionIds]);
            $this->delete('{{%competition}}', ['id' => $competitionIds]);
        }
        $this->dropColumn('{{%fixture}}', 'away_penalties');
        $this->dropColumn('{{%fixture}}', 'home_penalties');
        $this->dropTable('{{%cup_tie}}');
        $this->dropTable('{{%cup_participant}}');
        $this->dropTable('{{%cup_tournament}}');
    }
}
