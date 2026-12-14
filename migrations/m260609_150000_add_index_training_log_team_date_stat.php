<?php

declare(strict_types=1);

use yii\db\Migration;

class m260609_150000_add_index_training_log_team_date_stat extends Migration
{
    public function up(): void
    {
        $this->createIndex(
            'idx_training_log_team_date_stat',
            '{{%training_log}}',
            ['team_id', 'created_at', 'stat']
        );
    }

    public function down(): void
    {
        $this->dropIndex('idx_training_log_team_date_stat', '{{%training_log}}');
    }
}
