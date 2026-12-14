<?php

use yii\db\Migration;

/**
 * SIP-0221 — Recupero storico del bonus vittoria dello sponsor.
 *
 * Il `win_bonus` dello sponsor non e' mai stato erogato: la feature era incompleta
 * (nessun trigger post-partita). Questa migration accredita retroattivamente, una
 * sola volta, il bonus vittoria per ogni vittoria ufficiale (competizione di tipo
 * "league") gia' giocata, usando lo sponsor che risultava ATTIVO alla data della
 * partita.
 *
 * Idempotente: `team_transaction` non ha una colonna fixture_id, quindi ogni riga
 * di recupero porta nel campo description un marcatore univoco con l'id della
 * fixture. Rieseguire la migration non produce doppioni.
 *
 * Non erogato: pareggi (non esiste `draw_bonus`), amichevoli e youth (esibizione /
 * sistema separato), vittorie senza sponsor attivo alla data.
 */
class m260803_120000_backfill_sponsor_win_bonus extends Migration
{
    private const MARKER = '[recupero SIP-0221]';

    public function safeUp()
    {
        $db = $this->db;

        // Vittorie ufficiali con lo sponsor attivo alla data della partita.
        // In caso di contratti sovrapposti l'ORDER BY tiene per primo quello con
        // signed_at piu' recente; il dedup per fixture avviene sotto in PHP.
        $rows = $db->createCommand("
            SELECT w.fixture_id, w.winner_id, w.match_date, s.win_bonus
            FROM (
                SELECT f.id AS fixture_id, f.match_date,
                    CASE WHEN f.home_score > f.away_score
                         THEN f.home_team_id ELSE f.away_team_id END AS winner_id
                FROM {{%fixture}} f
                JOIN {{%competition}} c ON c.id = f.competition_id
                WHERE c.type = 'league'
                  AND f.home_score IS NOT NULL
                  AND f.away_score IS NOT NULL
                  AND f.home_score <> f.away_score
            ) w
            JOIN {{%team_sponsor}} ts
                 ON ts.team_id = w.winner_id
                AND w.match_date >= ts.signed_at
                AND w.match_date <  ts.ends_at
            JOIN {{%sponsor}} s ON s.id = ts.sponsor_id
            WHERE s.win_bonus > 0
            ORDER BY w.fixture_id ASC, ts.signed_at DESC
        ")->queryAll();

        // Fixture gia' recuperate in una precedente esecuzione (idempotenza).
        $already = [];
        $existing = $db->createCommand(
            "SELECT description FROM {{%team_transaction}} WHERE category = 'sponsor_bonus' AND description LIKE :m",
            [':m' => '%' . self::MARKER . '%']
        )->queryColumn();
        foreach ($existing as $desc) {
            if (preg_match('/#(\d+)/', (string) $desc, $mm)) {
                $already[(int) $mm[1]] = true;
            }
        }

        $now       = time();
        $seen      = [];
        $paid      = 0;
        $totalPaid = 0;
        $skipped   = 0;

        $tx = $db->beginTransaction();
        try {
            foreach ($rows as $r) {
                $fixtureId = (int) $r['fixture_id'];
                // Un solo pagamento per fixture (primo = contratto piu' recente).
                if (isset($seen[$fixtureId])) {
                    continue;
                }
                $seen[$fixtureId] = true;

                if (isset($already[$fixtureId])) {
                    $skipped++;
                    continue;
                }

                $teamId = (int) $r['winner_id'];
                $bonus  = (int) $r['win_bonus'];
                if ($bonus <= 0) {
                    continue;
                }

                $db->createCommand()->update(
                    '{{%team}}',
                    ['budget' => new \yii\db\Expression('budget + :b', [':b' => $bonus]), 'updated_at' => $now],
                    ['id' => $teamId]
                )->execute();

                $db->createCommand()->insert('{{%team_transaction}}', [
                    'team_id'     => $teamId,
                    'wallet'      => 'budget',
                    'category'    => 'sponsor_bonus',
                    'amount'      => $bonus,
                    'description' => sprintf('Bonus vittoria sponsor %s #%d', self::MARKER, $fixtureId),
                    'created_at'  => $now,
                ])->execute();

                $paid++;
                $totalPaid += $bonus;
            }
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }

        echo sprintf(
            "SIP-0221 recupero bonus vittoria: %d pagamenti (%s accreditato), %d gia' presenti saltati.\n",
            $paid,
            number_format($totalPaid, 0, ',', '.'),
            $skipped
        );
    }

    public function safeDown()
    {
        // Rimuove solo le transazioni di recupero create da questa migration e
        // storna il relativo budget. Sicuro grazie al marcatore univoco.
        $db  = $this->db;
        $now = time();

        $tx = $db->beginTransaction();
        try {
            $rows = $db->createCommand(
                "SELECT team_id, amount FROM {{%team_transaction}} WHERE category = 'sponsor_bonus' AND description LIKE :m",
                [':m' => '%' . self::MARKER . '%']
            )->queryAll();

            foreach ($rows as $r) {
                $db->createCommand()->update(
                    '{{%team}}',
                    ['budget' => new \yii\db\Expression('budget - :b', [':b' => (int) $r['amount']]), 'updated_at' => $now],
                    ['id' => (int) $r['team_id']]
                )->execute();
            }

            $db->createCommand()->delete(
                '{{%team_transaction}}',
                ['and', ['category' => 'sponsor_bonus'], ['like', 'description', self::MARKER]]
            )->execute();

            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }

        echo "SIP-0221 recupero bonus vittoria: stornato.\n";
    }
}
