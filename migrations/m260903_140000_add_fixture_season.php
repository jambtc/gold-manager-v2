<?php

declare(strict_types=1);

use yii\db\Migration;
use yii\db\Query;

/**
 * SIP-0250: aggiunge {{%fixture}}.season per distinguere le stagioni dentro la stessa
 * competizione (il rollover riusa il competition_id e conserva le fixture finite come storico).
 *
 * Backfill:
 *  - default: ogni fixture prende la stagione corrente della sua competizione;
 *  - competizioni di lega/youth con piu' fixture di una stagione intera (N*(N-1)) vengono
 *    ri-suddivise in blocchi ordinati per data: l'ultimo blocco = stagione corrente, i
 *    precedenti = stagioni anteriori (una stagione completa per blocco).
 */
final class m260903_140000_add_fixture_season extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%fixture}}', 'season', $this->smallInteger()->null()->after('status'));
        $this->createIndex('idx_fixture_comp_season', '{{%fixture}}', ['competition_id', 'season']);

        // Default: stagione corrente della competizione.
        $this->execute(
            'UPDATE {{%fixture}} f
             INNER JOIN {{%competition}} c ON c.id = f.competition_id
             SET f.season = c.season'
        );

        // Ri-suddivisione dei gironi con piu' stagioni accumulate.
        $competitions = (new Query())
            ->select(['id', 'season'])
            ->from('{{%competition}}')
            ->where(['type' => ['league', 'youth']])
            ->all($this->db);

        foreach ($competitions as $comp) {
            $compId  = (int) $comp['id'];
            $current = (int) $comp['season'];

            $teams = (int) (new Query())
                ->from('{{%standing}}')
                ->where(['competition_id' => $compId])
                ->count('*', $this->db);
            if ($teams < 2) {
                continue;
            }
            $perSeason = $teams * ($teams - 1);

            $ids = (new Query())
                ->select('id')
                ->from('{{%fixture}}')
                ->where(['competition_id' => $compId])
                ->orderBy(['match_date' => SORT_ASC, 'id' => SORT_ASC])
                ->column($this->db);
            $total = count($ids);
            if ($total <= $perSeason) {
                continue; // una sola stagione: gia' corretto dal default.
            }

            // Assegna dai piu' recenti: ultimo blocco = stagione corrente.
            $bySeason = [];
            foreach ($ids as $pos => $fixtureId) {
                $fromEnd = intdiv($total - 1 - $pos, $perSeason);
                $season  = $current - $fromEnd;
                $bySeason[$season][] = (int) $fixtureId;
            }
            foreach ($bySeason as $season => $chunk) {
                if ((int) $season === $current) {
                    continue; // gia' impostato dal default.
                }
                $this->update('{{%fixture}}', ['season' => (int) $season], ['id' => $chunk]);
            }
            echo "    > Competizione #{$compId}: {$total} fixture su "
                . count($bySeason) . " stagioni (blocco {$perSeason}).\n";
        }
    }

    public function safeDown(): void
    {
        $this->dropIndex('idx_fixture_comp_season', '{{%fixture}}');
        $this->dropColumn('{{%fixture}}', 'season');
    }
}
