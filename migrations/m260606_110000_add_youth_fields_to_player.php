<?php

declare(strict_types=1);

use yii\db\Migration;

class m260606_110000_add_youth_fields_to_player extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%player}}', 'is_youth', $this->tinyInteger(1)->defaultValue(0)->notNull()->after('team_id'));
        $this->addColumn('{{%player}}', 'potential', $this->tinyInteger()->unsigned()->defaultValue(60)->notNull()->after('is_youth'));
        $this->addColumn('{{%player}}', 'growth_rate', $this->decimal(3, 2)->defaultValue('1.00')->notNull()->after('potential'));
        $this->createIndex('idx_player_youth', '{{%player}}', 'is_youth');
    }

    public function safeDown(): void
    {
        $this->dropIndex('idx_player_youth', '{{%player}}');
        $this->dropColumn('{{%player}}', 'growth_rate');
        $this->dropColumn('{{%player}}', 'potential');
        $this->dropColumn('{{%player}}', 'is_youth');
    }
}
