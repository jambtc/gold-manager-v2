<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * training_log had grown to 40M+ rows due to an orchestrator retry-storm
 * bug in economy/apply-daily-training (fixed separately). The table only
 * feeds a 14-day "momentum" widget and a per-player last-12 history list,
 * so it is safe to clear and let it refill normally.
 */
class m260614_180600_truncate_training_log extends Migration
{
    public function safeUp(): void
    {
        $this->execute('TRUNCATE TABLE {{%training_log}}');
    }

    public function safeDown(): void
    {
        // Data-only cleanup, nothing to restore.
    }
}
