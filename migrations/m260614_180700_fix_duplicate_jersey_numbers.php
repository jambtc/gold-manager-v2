<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Resolves duplicate (team_id, number) jersey assignments on rosters.
 * For each duplicate, the lowest player id keeps the number; the rest are
 * moved to the lowest free number in their squad's range
 * (1-99 for senior players, 101+ for youth, per existing convention).
 * number=0 means "unassigned" and is not treated as a conflict.
 */
class m260614_180700_fix_duplicate_jersey_numbers extends Migration
{
    public function safeUp(): void
    {
        $duplicates = $this->db->createCommand('
            SELECT team_id, number
            FROM {{%player}}
            WHERE team_id IS NOT NULL AND number > 0
            GROUP BY team_id, number
            HAVING COUNT(*) > 1
        ')->queryAll();

        foreach ($duplicates as $dup) {
            $teamId = (int) $dup['team_id'];
            $number = (int) $dup['number'];

            $playerIds = $this->db->createCommand('
                SELECT id FROM {{%player}} WHERE team_id=:t AND number=:n ORDER BY id
            ', [':t' => $teamId, ':n' => $number])->queryColumn();

            // Keep the original owner (lowest id), reassign the rest.
            array_shift($playerIds);

            foreach ($playerIds as $playerId) {
                $isYouth = (int) $this->db->createCommand(
                    'SELECT is_youth FROM {{%player}} WHERE id=:id',
                    [':id' => $playerId]
                )->queryScalar();

                $used = array_map('intval', $this->db->createCommand(
                    'SELECT number FROM {{%player}} WHERE team_id=:t AND is_youth=:y',
                    [':t' => $teamId, ':y' => $isYouth]
                )->queryColumn());

                if ($isYouth) {
                    $free = 101;
                    while (in_array($free, $used, true)) {
                        $free++;
                    }
                } else {
                    $free = 1;
                    while (in_array($free, $used, true) && $free <= 99) {
                        $free++;
                    }
                    if ($free > 99) {
                        continue; // no free slot 1-99, leave as-is
                    }
                }

                $this->update('{{%player}}', ['number' => $free], ['id' => $playerId]);
            }
        }
    }

    public function safeDown(): void
    {
        // Data-only fix, original conflicting numbers are not restored.
    }
}
