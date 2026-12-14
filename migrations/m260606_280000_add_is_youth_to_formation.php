<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260606_280000_add_is_youth_to_formation extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%formation}}', 'is_youth', $this->tinyInteger(1)->notNull()->defaultValue(0)->after('is_active'));
        $this->createIndex('idx_formation_is_youth', '{{%formation}}', 'is_youth');
    }

    public function safeDown(): void
    {
        $this->dropIndex('idx_formation_is_youth', '{{%formation}}');
        $this->dropColumn('{{%formation}}', 'is_youth');
    }
}
