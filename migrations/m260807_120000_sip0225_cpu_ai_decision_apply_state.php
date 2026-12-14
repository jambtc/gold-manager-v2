<?php

use yii\db\Migration;

/**
 * SIP-0225 Phase 1: a CPU AI decision that fails to apply must NOT be marked as a successful
 * execution. Track attempts and the last error so a failure can retry a limited number of
 * times and, once given up, is clearly distinguishable from a success (apply_error != NULL).
 */
class m260807_120000_sip0225_cpu_ai_decision_apply_state extends Migration
{
    public function safeUp()
    {
        $this->addColumn('{{%cpu_ai_decision}}', 'apply_attempts', $this->integer()->notNull()->defaultValue(0)->after('executed_at'));
        $this->addColumn('{{%cpu_ai_decision}}', 'apply_error', $this->string(255)->null()->after('apply_attempts'));
    }

    public function safeDown()
    {
        $this->dropColumn('{{%cpu_ai_decision}}', 'apply_error');
        $this->dropColumn('{{%cpu_ai_decision}}', 'apply_attempts');
    }
}
