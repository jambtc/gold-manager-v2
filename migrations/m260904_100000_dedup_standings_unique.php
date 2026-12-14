<?php

declare(strict_types=1);

use yii\db\Migration;
use yii\db\Query;

/**
 * Deduplica le classifiche e impedisce che si ripetano.
 *
 * Manca un vincolo UNIQUE su standing(competition_id, team_id): giri ripetuti del rollover (o
 * team_id con doppioni) hanno creato più righe per la stessa squadra nello stesso girone, gonfiando
 * i campionati (es. su localhost la Serie B IT risultava a 24 squadre invece di 16). Qui si tiene
 * una sola riga per (competizione, squadra) — quella con più partite/punti, altrimenti la più
 * vecchia — e si aggiunge l'indice UNIQUE per bloccare i duplicati futuri.
 */
final class m260904_100000_dedup_standings_unique extends Migration
{
    public function safeUp(): void
    {
        $dupes = (new Query())
            ->select(['competition_id', 'team_id'])
            ->from('{{%standing}}')
            ->groupBy(['competition_id', 'team_id'])
            ->having('COUNT(*) > 1')
            ->all($this->db);

        $removed = 0;
        foreach ($dupes as $d) {
            $rows = (new Query())
                ->select('id')
                ->from('{{%standing}}')
                ->where(['competition_id' => (int) $d['competition_id'], 'team_id' => (int) $d['team_id']])
                ->orderBy(['played' => SORT_DESC, 'points' => SORT_DESC, 'id' => SORT_ASC])
                ->column($this->db);
            array_shift($rows); // conserva la prima (migliore)
            if ($rows !== []) {
                $this->db->createCommand()->delete('{{%standing}}', ['id' => $rows])->execute();
                $removed += count($rows);
            }
        }
        if ($removed > 0) {
            echo "    > Rimosse {$removed} righe standing duplicate.\n";
        }

        $this->createIndex('uq_standing_competition_team', '{{%standing}}', ['competition_id', 'team_id'], true);
    }

    public function safeDown(): void
    {
        $this->dropIndex('uq_standing_competition_team', '{{%standing}}');
    }
}
