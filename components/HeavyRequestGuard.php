<?php

declare(strict_types=1);

namespace app\components;

use Yii;

/**
 * SIP-0251: igiene memoria per operazioni admin pesanti in un'unica richiesta (rollover di
 * stagione, avanzamento coppe, simulazione di giornate).
 *
 * Il container gira con memory_limit 128M e in dev il pannello yii2-debug trattiene in memoria
 * ogni messaggio/query fino a fine richiesta: migliaia di query in una sola richiesta esauriscono
 * la memoria. Qui alziamo il limite, disattiviamo logging/profiling DB e i target di log per la
 * durata dell'operazione, ripristinando tutto alla fine.
 */
final class HeavyRequestGuard
{
    /**
     * Esegue `$fn` con logging/profiling e target di log disattivati e memory_limit alzato.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function run(callable $fn, string $memoryLimit = '512M')
    {
        @ini_set('memory_limit', $memoryLimit);

        $db = Yii::$app->db;
        $prevLogging = $db->enableLogging;
        $prevProfiling = $db->enableProfiling;
        $db->enableLogging = false;
        $db->enableProfiling = false;

        $logTargets = Yii::$app->has('log') ? Yii::$app->log->targets : [];
        $prevTargetEnabled = [];
        foreach ($logTargets as $key => $target) {
            $prevTargetEnabled[$key] = $target->enabled;
            $target->enabled = false;
        }

        try {
            return $fn();
        } finally {
            $db->enableLogging = $prevLogging;
            $db->enableProfiling = $prevProfiling;
            foreach ($logTargets as $key => $target) {
                $target->enabled = $prevTargetEnabled[$key];
            }
            Yii::getLogger()->flush();
        }
    }
}
