<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260731_090000_create_cpu_coach_review extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%cpu_coach_review}}', [
            'id' => $this->primaryKey(),
            'team_id' => $this->integer()->notNull(),
            'season' => $this->integer()->notNull(),
            'coach_id' => $this->integer()->notNull(),
            'candidate_id' => $this->integer()->null(),
            'bid_id' => $this->integer()->null(),
            'actual_position' => $this->smallInteger()->notNull(),
            'expected_position' => $this->smallInteger()->notNull(),
            'recent_points' => $this->smallInteger()->notNull(),
            'coach_efficiency' => $this->smallInteger()->notNull(),
            'candidate_efficiency' => $this->smallInteger()->notNull(),
            'status' => $this->string(20)->notNull()->defaultValue('pending'),
            'reason' => $this->string(255)->notNull(),
            'created_at' => $this->integer()->notNull(),
            'resolved_at' => $this->integer()->null(),
        ]);
        $this->createIndex('idx_cpu_coach_review_team_season', '{{%cpu_coach_review}}', ['team_id', 'season']);
        $this->createIndex('idx_cpu_coach_review_status', '{{%cpu_coach_review}}', ['status', 'created_at']);
        $this->createIndex('idx_cpu_coach_review_bid', '{{%cpu_coach_review}}', 'bid_id');
        $this->addForeignKey(
            'fk_cpu_coach_review_team',
            '{{%cpu_coach_review}}',
            'team_id',
            '{{%team}}',
            'id',
            'CASCADE',
            'CASCADE'
        );
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_cpu_coach_review_team', '{{%cpu_coach_review}}');
        $this->dropTable('{{%cpu_coach_review}}');
    }
}
