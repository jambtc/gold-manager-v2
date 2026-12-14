<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0252: flag per notificare una sola volta a stagione i contratti staff in scadenza.
 * Contiene la stagione in cui il membro è già stato segnalato al manager (NULL = mai).
 */
final class m260903_180000_add_staff_expiry_notified_season extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%staff}}', 'expiry_notified_season', $this->smallInteger()->null()->after('contract_ends'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%staff}}', 'expiry_notified_season');
    }
}
