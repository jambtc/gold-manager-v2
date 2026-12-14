<?php

declare(strict_types=1);

use yii\db\Migration;
use yii\db\Query;

/**
 * Completa la riparazione avviata da m260903_090000_repair_cross_country_promotions.
 *
 * Quello swap human<->CPU (es. Diamante rientrato in IT al posto del CPU Folgore Litorale)
 * ha lasciato tre residui:
 *   1) la standing della squadra umana e' stata SPOSTATA nel girone di destinazione senza
 *      azzerarla -> mostra i punti/partite della stagione precedente (es. Diamante 30/55)
 *      mentre il resto del girone e' a 0 (stagione non ancora iniziata);
 *   2) e' rimasta una standing "orfana" del CPU nel girone youth del paese sbagliato
 *      (team.country_code <> competition.country_code);
 *   3) la Coppa Nazionale contiene ancora il CPU sostituito invece della squadra umana,
 *      che quindi non compare tra i partecipanti.
 *
 * La migration e' pattern-based e idempotente: agisce solo dove il pattern e' presente,
 * quindi su un DB gia' sano non fa nulla.
 */
final class m260903_120000_repair_promotion_leftovers extends Migration
{
    /** @var string[] contatori standing da azzerare */
    private const STAT_COLUMNS = [
        'played', 'won', 'drawn', 'lost', 'points',
        'goals_for', 'goals_against', 'penalties_for', 'penalties_against',
        'clean_sheets', 'biggest_win_home', 'biggest_win_away',
    ];

    public function safeUp(): void
    {
        $this->resetCarriedStandings();
        $this->deleteForeignOrphanStandings();
        $this->repairNationalCups();
    }

    /**
     * (1) Azzera le standing di lega di squadre umane con played>0 in un girone
     * la cui stagione non e' ancora iniziata (esistono fixture SCHEDULED e altre
     * standing a played=0). Sono numeri trascinati dal girone di provenienza.
     */
    private function resetCarriedStandings(): void
    {
        $rows = (new Query())
            ->select(['s.id'])
            ->from(['s' => '{{%standing}}'])
            ->innerJoin(['c' => '{{%competition}}'], 'c.id = s.competition_id')
            ->innerJoin(['t' => '{{%team}}'], 't.id = s.team_id')
            ->where(['c.type' => 'league', 't.is_cpu' => 0])
            ->andWhere(['>', 's.played', 0])
            ->andWhere(['exists', (new Query())
                ->from('{{%fixture}} f')
                ->where('f.competition_id = s.competition_id')
                ->andWhere(['f.status' => 0])])
            ->andWhere(['exists', (new Query())
                ->from('{{%standing}} z')
                ->where('z.competition_id = s.competition_id')
                ->andWhere(['z.played' => 0])])
            ->column($this->db);

        if ($rows === []) {
            return;
        }
        $zero = array_fill_keys(self::STAT_COLUMNS, 0);
        foreach ($rows as $standingId) {
            $this->update('{{%standing}}', $zero, ['id' => (int) $standingId]);
        }
        echo '    > Azzerate ' . count($rows) . " standing trascinate.\n";
    }

    /**
     * (2) Elimina standing orfane il cui team gioca in un paese diverso da quello
     * della competizione (league o youth). Sono residui dello swap: la squadra
     * corretta e' gia' presente nel girone.
     */
    private function deleteForeignOrphanStandings(): void
    {
        $orphans = (new Query())
            ->select(['s.id'])
            ->from(['s' => '{{%standing}}'])
            ->innerJoin(['c' => '{{%competition}}'], 'c.id = s.competition_id')
            ->innerJoin(['t' => '{{%team}}'], 't.id = s.team_id')
            ->where(['c.type' => ['league', 'youth']])
            ->andWhere('t.country_code <> c.country_code')
            ->column($this->db);

        foreach ($orphans as $standingId) {
            $this->delete('{{%standing}}', ['id' => (int) $standingId]);
        }
        if ($orphans !== []) {
            echo '    > Rimosse ' . count($orphans) . " standing orfane (paese errato).\n";
        }
    }

    /**
     * (3) In ogni Coppa Nazionale, sostituisce i partecipanti CPU non piu' presenti
     * nelle leghe del paese con le squadre umane del paese assenti dalla coppa.
     * Aggiorna partecipante, tie non ancora giocati e relative fixture programmate.
     * Procede solo con accoppiamento 1:1 sicuro per paese.
     */
    private function repairNationalCups(): void
    {
        $cups = (new Query())
            ->select(['id', 'competition_id', 'country_code'])
            ->from('{{%cup_tournament}}')
            ->where(['scope' => 'national'])
            ->all($this->db);

        foreach ($cups as $cup) {
            $cupId    = (int) $cup['id'];
            $compId   = (int) $cup['competition_id'];
            $country  = (string) $cup['country_code'];

            // Partecipanti CPU non piu' in una lega del paese.
            $orphanIds = (new Query())
                ->select('cp.team_id')
                ->from(['cp' => '{{%cup_participant}}'])
                ->where(['cp.cup_id' => $cupId])
                ->andWhere(['not exists', (new Query())
                    ->from(['s' => '{{%standing}}'])
                    ->innerJoin(['c' => '{{%competition}}'], 'c.id = s.competition_id')
                    ->where('s.team_id = cp.team_id')
                    ->andWhere(['c.type' => 'league', 'c.country_code' => $country])])
                ->orderBy(['cp.seed' => SORT_ASC, 'cp.team_id' => SORT_ASC])
                ->column($this->db);

            // Squadre umane del paese assenti dalla coppa.
            $missingHumans = (new Query())
                ->select('t.id')
                ->distinct()
                ->from(['t' => '{{%team}}'])
                ->innerJoin(['s' => '{{%standing}}'], 's.team_id = t.id')
                ->innerJoin(['c' => '{{%competition}}'], 'c.id = s.competition_id')
                ->where(['t.is_cpu' => 0, 'c.type' => 'league', 'c.country_code' => $country])
                ->andWhere(['not exists', (new Query())
                    ->from(['cp' => '{{%cup_participant}}'])
                    ->where('cp.cup_id = ' . $cupId . ' AND cp.team_id = t.id')])
                ->orderBy(['t.id' => SORT_ASC])
                ->column($this->db);

            $n = count($orphanIds);
            if ($n === 0 || $n !== count($missingHumans)) {
                if ($n !== 0) {
                    echo "    > Coppa {$country}: orfani {$n} != umani assenti "
                        . count($missingHumans) . " -> saltata (verifica manuale).\n";
                }
                continue;
            }

            foreach ($orphanIds as $i => $orphanId) {
                $orphanId = (int) $orphanId;
                $humanId  = (int) $missingHumans[$i];

                $this->update('{{%cup_participant}}', ['team_id' => $humanId],
                    ['cup_id' => $cupId, 'team_id' => $orphanId]);

                // Tie non ancora giocati (nessun vincitore): swap posizione.
                $this->update('{{%cup_tie}}', ['home_team_id' => $humanId],
                    ['cup_id' => $cupId, 'home_team_id' => $orphanId, 'winner_team_id' => null]);
                $this->update('{{%cup_tie}}', ['away_team_id' => $humanId],
                    ['cup_id' => $cupId, 'away_team_id' => $orphanId, 'winner_team_id' => null]);
                // Bye: la squadra che passa e' il "winner" del tie di tipo bye.
                $this->update('{{%cup_tie}}', ['winner_team_id' => $humanId],
                    ['cup_id' => $cupId, 'winner_team_id' => $orphanId, 'status' => 'bye']);

                // Fixture programmate del bracket coppa.
                $this->update('{{%fixture}}', ['home_team_id' => $humanId],
                    ['competition_id' => $compId, 'home_team_id' => $orphanId, 'status' => 0]);
                $this->update('{{%fixture}}', ['away_team_id' => $humanId],
                    ['competition_id' => $compId, 'away_team_id' => $orphanId, 'status' => 0]);

                echo "    > Coppa {$country}: #{$orphanId} (CPU) -> #{$humanId} (umana).\n";
            }
        }
    }

    public function safeDown(): bool
    {
        echo "m260903_120000_repair_promotion_leftovers: riparazione dati, non reversibile.\n";
        return false;
    }
}
