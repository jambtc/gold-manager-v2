<?php

declare(strict_types=1);

use app\models\Fixture;
use yii\db\Migration;
use yii\db\Query;

/**
 * Ripristina i partecipanti mancanti nelle coppe nazionali in corso.
 *
 * La riparazione cross-country (m260903_090000) ha rimosso da una coppa nazionale la squadra
 * umana spostata in un altro paese, ma il CPU che ne ha preso il posto in campionato NON è stato
 * inserito in coppa: il tabellone è quindi rimasto con un tie dallo slot vuoto (una squadra senza
 * avversario né fixture) che non si può giocare, e il round non si chiude mai (coppa bloccata).
 *
 * Es. Coppa Nazionale GB S1: 47 partecipanti invece di 48; Folgore Litorale (subentrata a Diamante
 * in GB) mancava, e Cliffmere Albion era in un tie con l'altro slot NULL.
 *
 * Qui, per ogni coppa nazionale in corso con esattamente N squadre di campionato mancanti e N tie
 * del round corrente con uno slot vuoto, si riempie ciascuno slot con la squadra mancante e si crea
 * la fixture reale, così il round diventa giocabile e la coppa può avanzare (48 squadre, non 47).
 * Idempotente: senza slot vuoti non fa nulla.
 */
final class m260903_150000_restore_missing_cup_participants extends Migration
{
    public function safeUp(): void
    {
        $cups = (new Query())
            ->select(['id', 'competition_id', 'country_code', 'season', 'current_round'])
            ->from('{{%cup_tournament}}')
            ->where(['scope' => 'national', 'status' => 'in_progress'])
            ->all($this->db);

        foreach ($cups as $cup) {
            $this->repairCup(
                (int) $cup['id'],
                (int) $cup['competition_id'],
                (string) $cup['country_code'],
                (int) $cup['season'],
                (int) $cup['current_round']
            );
        }
    }

    private function repairCup(int $cupId, int $compId, string $country, int $season, int $round): void
    {
        // Tie del round corrente con esattamente uno slot vuoto e nessuna fixture.
        $emptyTies = (new Query())
            ->select(['id', 'tie_order', 'home_team_id', 'away_team_id'])
            ->from('{{%cup_tie}}')
            ->where(['cup_id' => $cupId, 'round_no' => $round, 'status' => 'scheduled'])
            ->andWhere(['fixture_id' => null])
            ->andWhere([
                'or',
                ['and', ['home_team_id' => null], ['not', ['away_team_id' => null]]],
                ['and', ['away_team_id' => null], ['not', ['home_team_id' => null]]],
            ])
            ->orderBy(['tie_order' => SORT_ASC])
            ->all($this->db);
        if ($emptyTies === []) {
            return;
        }

        // Squadre di campionato del paese assenti dalla coppa (le candidate a riempire gli slot).
        $missing = (new Query())
            ->select('t.id')
            ->distinct()
            ->from(['t' => '{{%team}}'])
            ->innerJoin(['s' => '{{%standing}}'], 's.team_id = t.id')
            ->innerJoin(['c' => '{{%competition}}'], 'c.id = s.competition_id')
            ->where(['c.type' => 'league', 'c.country_code' => $country, 'c.season' => $season])
            ->andWhere(['not exists', (new Query())
                ->from(['cp' => '{{%cup_participant}}'])
                ->where('cp.cup_id = ' . $cupId . ' AND cp.team_id = t.id')])
            ->orderBy(['t.id' => SORT_ASC])
            ->column($this->db);

        if (count($missing) !== count($emptyTies)) {
            echo "    > Coppa {$country}: slot vuoti " . count($emptyTies)
                . ' != squadre mancanti ' . count($missing) . " -> saltata (verifica manuale).\n";
            return;
        }

        // Data del round = ultima fixture dello stesso round, altrimenti adesso.
        $roundDate = (int) ((new Query())
            ->from(['f' => '{{%fixture}}'])
            ->innerJoin(['t' => '{{%cup_tie}}'], 't.fixture_id = f.id')
            ->where(['t.cup_id' => $cupId, 't.round_no' => $round])
            ->max('f.match_date', $this->db) ?? time());

        // Competizione di provenienza (per il source_competition_id del partecipante).
        foreach ($emptyTies as $i => $tie) {
            $teamId  = (int) $missing[$i];
            $present = $tie['home_team_id'] !== null ? (int) $tie['home_team_id'] : (int) $tie['away_team_id'];
            $fillIsHome = $tie['home_team_id'] === null;

            $srcComp = (int) ((new Query())
                ->select('s.competition_id')
                ->from(['s' => '{{%standing}}'])
                ->innerJoin(['c' => '{{%competition}}'], 'c.id = s.competition_id')
                ->where(['s.team_id' => $teamId, 'c.type' => 'league', 'c.country_code' => $country, 'c.season' => $season])
                ->scalar($this->db) ?: $compId);

            $this->insert('{{%cup_participant}}', [
                'cup_id' => $cupId,
                'team_id' => $teamId,
                'source_competition_id' => $srcComp,
                'qualification_rank' => 99,
                'seed' => 0,
                'eliminated_round' => null,
                'created_at' => time(),
            ]);

            $homeId = $fillIsHome ? $teamId : $present;
            $awayId = $fillIsHome ? $present : $teamId;

            $this->insert('{{%fixture}}', [
                'competition_id' => $compId,
                'home_team_id' => $homeId,
                'away_team_id' => $awayId,
                'match_date' => $roundDate,
                'status' => Fixture::STATUS_SCHEDULED,
                'season' => $season,
                'language' => Fixture::langFromHomeTeam($homeId),
                'created_at' => time(),
                'updated_at' => time(),
            ]);
            $fixtureId = (int) $this->db->getLastInsertID();

            $this->update('{{%cup_tie}}', [
                'home_team_id' => $homeId,
                'away_team_id' => $awayId,
                'fixture_id' => $fixtureId,
                'updated_at' => time(),
            ], ['id' => (int) $tie['id']]);

            echo "    > Coppa {$country}: slot vuoto del tie #{$tie['id']} riempito con squadra #{$teamId} (fixture #{$fixtureId}).\n";
        }
    }

    public function safeDown(): bool
    {
        echo "m260903_150000_restore_missing_cup_participants: riparazione dati, non reversibile.\n";
        return false;
    }
}
