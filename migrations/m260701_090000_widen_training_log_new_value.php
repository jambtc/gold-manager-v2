<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260701_090000_widen_training_log_new_value extends Migration
{
    public function safeUp(): void
    {
        $this->alterColumn('{{%training_log}}', 'new_value', $this->integer()->notNull()->defaultValue(0));
    }

    public function safeDown(): void
    {
        $this->alterColumn('{{%training_log}}', 'new_value', $this->tinyInteger()->notNull()->defaultValue(0));
    }
}
