<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Bugfix E2: ledger of real budget/academy_budget movements (income/expenses) with real dates.
 */
class m260611_000000_create_team_transaction extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%team_transaction}}', [
            'id'          => $this->primaryKey(),
            'team_id'     => $this->integer()->notNull(),
            'wallet'      => $this->string(20)->notNull()->defaultValue('budget'),
            'category'    => $this->string(40)->notNull(),
            'amount'      => $this->bigInteger()->notNull(),
            'description' => $this->string(255)->notNull()->defaultValue(''),
            'created_at'  => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx-tt-team_id-created_at', '{{%team_transaction}}', ['team_id', 'created_at']);
        $this->createIndex('idx-tt-category', '{{%team_transaction}}', 'category');

        $this->addForeignKey('fk-tt-team_id', '{{%team_transaction}}', 'team_id', '{{%team}}', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk-tt-team_id', '{{%team_transaction}}');
        $this->dropTable('{{%team_transaction}}');
    }
}
