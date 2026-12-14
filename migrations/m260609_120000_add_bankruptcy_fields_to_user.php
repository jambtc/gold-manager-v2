<?php

declare(strict_types=1);

use yii\db\Migration;

class m260609_120000_add_bankruptcy_fields_to_user extends Migration
{
    public function up(): void
    {
        $this->addColumn('{{%user}}', 'bankrupt_at', $this->integer()->null()->defaultValue(null)->after('status'));
        $this->addColumn('{{%user}}', 'bankrupt_team_name', $this->string(255)->null()->defaultValue(null)->after('bankrupt_at'));
    }

    public function down(): void
    {
        $this->dropColumn('{{%user}}', 'bankrupt_team_name');
        $this->dropColumn('{{%user}}', 'bankrupt_at');
    }
}
