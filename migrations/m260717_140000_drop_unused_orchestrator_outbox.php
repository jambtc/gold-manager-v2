<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Rimuove `orchestrator_outbox`: progettata, creata, mai collegata.
 *
 * Nasce il 2026-06-01 da SIP-0077 insieme a schedule/event/run, come coda d'uscita verso
 * `sse | news | telegram` con `status`, `attempts`, `sent_at`. Le tre sorelle sono vive
 * (`orchestrator_run` ha 131.635 righe); questa ha **zero righe e zero riferimenti** in tutto
 * il repository: nessun modello, nessuna query, nessuna riga di Go. Esistevano solo la
 * migration che la creava e il SIP che la progettava.
 *
 * Il lavoro che doveva fare lo hanno preso `notification.dispatch` e l'Hub SSE del Go, per
 * vie proprie. Verificato prima di rimuoverla: nessuna FK, vista o trigger la coinvolge.
 *
 * Audit: docs/analysis/2026-07-17-audit-dichiarato-vs-reale.md
 */
class m260717_140000_drop_unused_orchestrator_outbox extends Migration
{
    public function safeUp(): void
    {
        $this->dropTable('{{%orchestrator_outbox}}');
        echo "    > orchestrator_outbox rimossa: creata da SIP-0077, mai collegata a nulla\n";
    }

    /**
     * Ricrea la tabella identica all'originale, cosi' il rollback resta coerente anche con il
     * `safeDown()` di m260601_120000, che si aspetta di trovarla per eliminarla.
     */
    public function safeDown(): void
    {
        $this->createTable('{{%orchestrator_outbox}}', [
            'id' => $this->bigPrimaryKey()->unsigned(),
            'channel' => $this->string(20)->notNull(),
            'topic' => $this->string(80)->null(),
            'payload_json' => $this->text()->null(),
            'status' => $this->string(20)->notNull()->defaultValue('pending'),
            'attempts' => $this->integer()->notNull()->defaultValue(0),
            'created_at' => $this->integer()->notNull(),
            'sent_at' => $this->integer()->null(),
            'last_error' => $this->string(255)->null(),
        ]);
        $this->createIndex('idx_orch_outbox_status', '{{%orchestrator_outbox}}', ['status', 'channel', 'id']);
    }
}
