<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0105 finalmente applicata: il motore PHP smette di simulare le partite ufficiali.
 *
 * `game.run_fixtures` fu schedulato il 2026-06-02 (SIP-0077, "replacing PHP cron") quando il
 * PHP era l'unico motore. Il 2026-06-06 SIP-0105 dichiaro' il Go source of truth — ma il job
 * non fu mai spento. Da allora i due motori hanno simulato le stesse partite: il Go ogni 5
 * secondi, il PHP ogni 5 minuti, con formule diverse. Circa 1 minuto su 90 di ogni gara di
 * campionato usava le formule legacy.
 *
 * Il Go copre gia' tutto cio' per cui il job esisteva: avvia le partite programmate,
 * garantisce le formazioni CPU e simula i tick.
 *
 * Analisi: docs/analysis/2026-07-17-audit-dichiarato-vs-reale.md
 */
class m260717_090000_sip0105_stop_php_tick_on_official_fixtures extends Migration
{
    private const JOB = 'game.run_fixtures';

    public function safeUp(): void
    {
        $this->delete('{{%orchestrator_schedule}}', ['job_name' => self::JOB]);
        echo "    > job '" . self::JOB . "' rimosso: le fixture ufficiali le simula solo il worker Go\n";
    }

    public function safeDown(): void
    {
        // Ripristina la riga com'era, per poter tornare indietro. Attenzione: riaccenderla
        // significa rimettere il motore PHP sulle partite ufficiali, che SIP-0105 vieta.
        $this->insert('{{%orchestrator_schedule}}', [
            'job_name' => self::JOB,
            'enabled' => 1,
            'schedule_type' => 'interval',
            'interval_seconds' => 300,
            'timezone' => 'Europe/Rome',
            'next_run_at' => time(),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }
}
