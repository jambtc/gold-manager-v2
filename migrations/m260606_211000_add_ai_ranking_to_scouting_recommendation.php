<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260606_211000_add_ai_ranking_to_scouting_recommendation extends Migration
{
    public function safeUp(): void
    {
        $table = '{{%scouting_recommendation}}';
        if ($this->db->getTableSchema($table, true) === null) {
            return;
        }

        $this->addColumn($table, 'ai_rank', $this->smallInteger()->unsigned()->null()->after('confidence'));
        $this->addColumn($table, 'ai_score', $this->smallInteger()->unsigned()->notNull()->defaultValue(0)->after('ai_rank'));
        $this->addColumn($table, 'ai_reason', $this->string(255)->null()->after('ai_score'));
        $this->addColumn($table, 'ai_payload_json', $this->text()->null()->after('ai_reason'));
        $this->addColumn($table, 'ai_model', $this->string(255)->null()->after('ai_payload_json'));
        $this->addColumn($table, 'ai_status', $this->string(20)->notNull()->defaultValue('pending')->after('ai_model'));
        $this->addColumn($table, 'ai_ranked_at', $this->integer()->null()->after('ai_status'));

        $this->createIndex('idx-scouting_recommendation-team-ai-rank', $table, ['team_id', 'ai_status', 'ai_rank']);
    }

    public function safeDown(): void
    {
        $table = '{{%scouting_recommendation}}';
        if ($this->db->getTableSchema($table, true) === null) {
            return;
        }

        $this->dropIndex('idx-scouting_recommendation-team-ai-rank', $table);
        $this->dropColumn($table, 'ai_ranked_at');
        $this->dropColumn($table, 'ai_status');
        $this->dropColumn($table, 'ai_model');
        $this->dropColumn($table, 'ai_payload_json');
        $this->dropColumn($table, 'ai_reason');
        $this->dropColumn($table, 'ai_score');
        $this->dropColumn($table, 'ai_rank');
    }
}
