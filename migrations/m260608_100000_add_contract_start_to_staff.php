<?php

use yii\db\Migration;

final class m260608_100000_add_contract_start_to_staff extends Migration
{
    public function up(): void
    {
        $this->addColumn('{{%staff}}', 'contract_start', $this->integer()->notNull()->defaultValue(1)->after('contract_ends'));

        // Back-fill: assume 2-season contract, so start = ends - 1 (conservative: 1 season remaining)
        $this->execute('UPDATE {{%staff}} SET contract_start = GREATEST(1, contract_ends - 1)');
    }

    public function down(): void
    {
        $this->dropColumn('{{%staff}}', 'contract_start');
    }
}
