<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0176: table for LLM-generated CPU manager decisions.
 */
final class m260616_100000_create_cpu_ai_decision extends Migration
{
    private const TABLE = '{{%cpu_ai_decision}}';

    public function safeUp(): void
    {
        $raw = $this->db->schema->getRawTableName(self::TABLE);
        $exists = $this->db->createCommand(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = :t",
            [':t' => $raw]
        )->queryScalar();

        if ($exists) {
            echo "    > table {$raw} already exists, skipping.\n";
            return;
        }

        $this->createTable(self::TABLE, [
            'id'            => $this->primaryKey(),
            'team_id'       => $this->integer()->notNull(),
            'decision_type' => "ENUM('formation','training','transfer_buy','transfer_sell','auction_bid','staff_fire','staff_hire_role','sponsor_bid','captain_set','contract_renew','contract_terminate') NOT NULL",
            'payload_json'  => $this->text()->notNull(),
            'rationale'     => $this->string(500)->null(),
            'season'        => $this->integer()->notNull(),
            'expires_at'    => $this->integer()->notNull(),
            'executed_at'   => $this->integer()->null(),
            'created_at'    => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx-cpu-ai-pending', self::TABLE, ['team_id', 'executed_at', 'expires_at']);
        $this->addForeignKey('fk-cpu-ai-decision-team', self::TABLE, 'team_id', '{{%team}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk-cpu-ai-decision-team', self::TABLE);
        $this->dropTable(self::TABLE);
    }
}
