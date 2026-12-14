<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260623_120000_add_is_academy_player_to_player extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%player}}', 'is_academy_player', $this->tinyInteger(1)->notNull()->defaultValue(0)->after('is_youth'));
        $this->createIndex('idx_player_academy_player', '{{%player}}', 'is_academy_player');
        $this->update('{{%player}}', ['is_academy_player' => 1], ['is_youth' => 1]);
    }

    public function safeDown(): void
    {
        $this->dropIndex('idx_player_academy_player', '{{%player}}');
        $this->dropColumn('{{%player}}', 'is_academy_player');
    }
}
