<?php

declare(strict_types=1);

use yii\db\Migration;

class m260606_100000_add_email_and_reset_token_to_user extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%user}}', 'email', $this->string(255)->null()->after('username'));
        $this->createIndex('idx_user_email', '{{%user}}', 'email', true);

        $this->addColumn('{{%user}}', 'password_reset_token', $this->string(128)->null()->after('password_hash'));
        $this->addColumn('{{%user}}', 'password_reset_at', $this->integer()->null()->after('password_reset_token'));
    }

    public function safeDown(): void
    {
        $this->dropIndex('idx_user_email', '{{%user}}');
        $this->dropColumn('{{%user}}', 'email');
        $this->dropColumn('{{%user}}', 'password_reset_token');
        $this->dropColumn('{{%user}}', 'password_reset_at');
    }
}
