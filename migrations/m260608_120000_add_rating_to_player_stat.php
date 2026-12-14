<?php

use yii\db\Migration;

class m260608_120000_add_rating_to_player_stat extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%player_stat}}', 'rating', $this->decimal(3, 1)->notNull()->defaultValue(6.0)->after('clean_sheet'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%player_stat}}', 'rating');
    }
}
