<?php

declare(strict_types=1);

use yii\db\Migration;
use yii\db\Query;

/**
 * Allinea l'inizio di tutti i campionati di lega allo stesso giorno.
 *
 * Stato prod: le leghe IT (stagione 2) partono il 12/9, mentre le leghe degli altri
 * paesi (stagione 1) partono il 5/9. L'utente vuole che tutte inizino il 12/9.
 *
 * Riferimento = primo turno programmato delle leghe IT (il "12/9" canonico), letto dal DB
 * per essere indipendente da timezone/orario. Per ogni lega la cui prima giornata
 * programmata e' PRIMA del riferimento, tutte le sue fixture programmate (status=0) vengono
 * spostate in avanti dello stesso delta, preservando spaziatura e orario dei turni.
 *
 * Tocca solo type='league' e solo fixture non giocate. Coppe e amichevoli restano invariate.
 * Idempotente: una volta allineate, il delta e' 0 e non fa nulla.
 */
final class m260903_130000_align_league_start_dates extends Migration
{
    public function safeUp(): void
    {
        $referenceTs = (int) (new Query())
            ->from(['f' => '{{%fixture}}'])
            ->innerJoin(['c' => '{{%competition}}'], 'c.id = f.competition_id')
            ->where(['c.type' => 'league', 'c.country_code' => 'IT', 'f.status' => 0])
            ->min('f.match_date', $this->db);

        if ($referenceTs <= 0) {
            echo "    > Nessun riferimento IT programmato; migration saltata.\n";
            return;
        }

        $leagues = (new Query())
            ->select([
                'competition_id' => 'f.competition_id',
                'min_date' => 'MIN(f.match_date)',
            ])
            ->from(['f' => '{{%fixture}}'])
            ->innerJoin(['c' => '{{%competition}}'], 'c.id = f.competition_id')
            ->where(['c.type' => 'league', 'f.status' => 0])
            ->groupBy('f.competition_id')
            ->having(['<', 'MIN(f.match_date)', $referenceTs])
            ->all($this->db);

        $shifted = 0;
        foreach ($leagues as $league) {
            $delta = $referenceTs - (int) $league['min_date'];
            if ($delta <= 0) {
                continue;
            }
            $affected = $this->db->createCommand(
                'UPDATE {{%fixture}} SET match_date = match_date + :delta
                 WHERE competition_id = :cid AND status = 0',
                [':delta' => $delta, ':cid' => (int) $league['competition_id']]
            )->execute();
            $shifted++;
            echo '    > Lega #' . (int) $league['competition_id']
                . ' spostata di ' . (int) ($delta / 86400) . " gg ({$affected} fixture).\n";
        }

        echo "    > Allineate {$shifted} leghe al primo turno IT.\n";
    }

    public function safeDown(): bool
    {
        echo "m260903_130000_align_league_start_dates: shift date non reversibile.\n";
        return false;
    }
}
