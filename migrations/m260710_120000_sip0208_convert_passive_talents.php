<?php

declare(strict_types=1);

use yii\db\Migration;
use yii\db\Query;

/**
 * SIP-0208: passive personality talents overlapped with player characters and
 * are removed from the talent pool. Convert existing assignments to a random
 * ACTION talent the player does not already have, preserving talent slots so we
 * do not break existing rosters on the VPS.
 */
class m260710_120000_sip0208_convert_passive_talents extends Migration
{
    private const REMOVED = ['leadership', 'tenacia', 'disciplina', 'resistenza'];

    private const ACTION_TALENTS = [
        'creativita', 'dribbling', 'velocita', 'visione', 'marcatura',
        'riflessi', 'finalizzazione', 'freddezza', 'calci_piazzati', 'colpo_di_testa',
    ];

    public function safeUp(): void
    {
        $rows = (new Query())
            ->select(['id', 'player_id', 'code'])
            ->from('{{%player_talent}}')
            ->where(['code' => self::REMOVED])
            ->orderBy(['id' => SORT_ASC])
            ->all($this->db);

        $converted = 0;
        $deleted = 0;
        foreach ($rows as $row) {
            $playerId = (int) $row['player_id'];

            // Talents the player already has (excluding this row) — avoid duplicates.
            $existing = (new Query())
                ->select('code')
                ->from('{{%player_talent}}')
                ->where(['player_id' => $playerId])
                ->andWhere(['<>', 'id', (int) $row['id']])
                ->column($this->db);

            $candidates = array_values(array_diff(self::ACTION_TALENTS, $existing));
            if (empty($candidates)) {
                // Player already holds every action talent (shouldn't happen with max 2) — drop it.
                $this->db->createCommand()->delete('{{%player_talent}}', ['id' => (int) $row['id']])->execute();
                $deleted++;
                continue;
            }

            $newCode = $candidates[random_int(0, count($candidates) - 1)];
            $this->db->createCommand()->update(
                '{{%player_talent}}',
                ['code' => $newCode, 'updated_at' => time()],
                ['id' => (int) $row['id']]
            )->execute();
            $converted++;
        }

        echo "SIP-0208: converted {$converted} passive talents to action talents, deleted {$deleted} duplicates.\n";
    }

    public function safeDown(): void
    {
        echo "m260710_120000_sip0208_convert_passive_talents cannot be reverted safely (original codes not stored).\n";
    }
}
