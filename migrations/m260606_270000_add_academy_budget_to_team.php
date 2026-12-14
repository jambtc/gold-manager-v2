<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260606_270000_add_academy_budget_to_team extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%team}}', 'academy_budget', $this->integer()->notNull()->defaultValue(0)->after('budget'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%team}}', 'academy_budget');
    }
}
